
<?php
require __DIR__ . '/script/db_connect.php';

$q = trim($_GET['q'] ?? '');
$filterFines = $_GET['fines'] ?? '';
$filterStatus = $_GET['status'] ?? '';

$patronId = 0;
$patron = null;
$fines = [];
$checkouts = [];
$matches = [];
$holds = [];
$branches = [];
$message = '';
$error = '';
$homeName = 'Unassigned';

$esc = fn($v) => htmlspecialchars(
    (string)$v,
    ENT_QUOTES,
    'UTF-8'
);

if ($q !== '') {
    try {
        if (ctype_digit($q)) {
            $patronId = (int)$q;
        } else {
            $like = '%' . addcslashes($q, '%_\\') . '%';

            $sql = 'SELECT
                        p.PatronID,
                        p.FirstName,
                        p.LastName,
                        p.MembershipExpiration
                    FROM Patron p
                    WHERE (
                        p.FirstName LIKE ?
                        OR p.LastName LIKE ?
                        OR CONCAT(
                            p.FirstName, " ", p.LastName
                        ) LIKE ?
                    )';

            $params = [$like, $like, $like];

            if ($filterFines === 'yes') {
                $sql .= ' AND EXISTS (
                    SELECT 1
                    FROM Fine f
                    WHERE f.PatronID = p.PatronID
                      AND COALESCE(f.AmountPaid, 0) < f.Amount
                )';
            } elseif ($filterFines === 'no') {
                $sql .= ' AND NOT EXISTS (
                    SELECT 1
                    FROM Fine f
                    WHERE f.PatronID = p.PatronID
                      AND COALESCE(f.AmountPaid, 0) < f.Amount
                )';
            }

            if ($filterStatus === 'active') {
                $sql .= '
                    AND p.MembershipExpiration >= CURDATE()';
            } elseif ($filterStatus === 'expired') {
                $sql .= ' AND (
                    p.MembershipExpiration IS NULL
                    OR p.MembershipExpiration < CURDATE()
                )';
            }

            $sql .= '
                ORDER BY p.LastName, p.FirstName
                LIMIT 25';

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            $matches = $stmt->fetchAll();

            if (count($matches) === 1) {
                $patronId = (int)$matches[0]['PatronID'];
                $matches = [];
            } elseif (!$matches) {
                $error = 'No patrons match those criteria.';
            }
        }

    } catch (Throwable $e) {
        error_log('patron search: ' . $e->getMessage());

        $error = 'Search failed. Please try again.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' &&
    $patronId > 0) {

    $action = $_POST['action'] ?? '';

    try {
        if (!in_array(
            $action,
            ['pay_fine', 'pay_all_fines'],
            true
        )) {
            throw new DomainException(
                'Invalid patron action.'
            );
        }

        $pdo->beginTransaction();

        $stmt = $pdo->prepare(
            'SELECT PatronID
             FROM Patron
             WHERE PatronID = ?
             FOR UPDATE'
        );

        $stmt->execute([$patronId]);

        if (!$stmt->fetch()) {
            throw new DomainException(
                'Patron not found.'
            );
        }

        if ($action === 'pay_fine') {
            $rawFine = $_POST['fine_id'] ?? '';
            $rawAmount = $_POST['amount'] ?? '';

            if (!is_scalar($rawFine) ||
                !ctype_digit((string)$rawFine) ||
                (int)$rawFine <= 0) {
                throw new DomainException(
                    'Invalid fine ID.'
                );
            }

            if (!is_scalar($rawAmount) ||
                !preg_match(
                    '/^\d+(?:\.\d{1,2})?$/',
                    (string)$rawAmount
                )) {
                throw new DomainException(
                    'Enter a valid payment amount.'
                );
            }

            $fineId = (int)$rawFine;
            $amount = round((float)$rawAmount, 2);

            $stmt = $pdo->prepare(
                'SELECT
                    FineID,
                    Amount,
                    COALESCE(AmountPaid, 0) AS AmountPaid
                 FROM Fine
                 WHERE FineID = ?
                   AND PatronID = ?
                 FOR UPDATE'
            );

            $stmt->execute([
                $fineId,
                $patronId
            ]);

            $fine = $stmt->fetch();

            if (!$fine) {
                throw new DomainException(
                    'Fine not found for this patron.'
                );
            }

            $remaining = round(
                (float)$fine['Amount'] -
                (float)$fine['AmountPaid'],
                2
            );

            if ($remaining <= 0) {
                throw new DomainException(
                    'This fine has already been paid.'
                );
            }

            if ($amount <= 0 || $amount > $remaining) {
                throw new DomainException(
                    sprintf(
                        'Payment must be between $0.01 and $%.2f.',
                        $remaining
                    )
                );
            }

            $stmt = $pdo->prepare(
                'INSERT INTO FinePayment
                    (
                        FineID,
                        PaymentAmount,
                        PaymentDateTime,
                        PaymentMethod
                    )
                 VALUES (?, ?, NOW(), ?)'
            );

            $stmt->execute([
                $fineId,
                $amount,
                'Unspecified'
            ]);

            $stmt = $pdo->prepare(
                'UPDATE Fine
                 SET AmountPaid =
                        COALESCE(AmountPaid, 0) + ?,
                     Status = ?
                 WHERE FineID = ?'
            );

            $stmt->execute([
                $amount,
                $amount >= $remaining
                    ? 'Resolved'
                    : 'Outstanding',
                $fineId
            ]);

            $pdo->commit();

            $message = sprintf(
                'Payment of $%.2f recorded successfully.',
                $amount
            );

        } elseif ($action === 'pay_all_fines') {
            $stmt = $pdo->prepare(
                'SELECT
                    FineID,
                    Amount,
                    COALESCE(AmountPaid, 0) AS AmountPaid
                 FROM Fine
                 WHERE PatronID = ?
                   AND COALESCE(AmountPaid, 0) < Amount
                 ORDER BY FineID
                 FOR UPDATE'
            );

            $stmt->execute([$patronId]);

            $rows = $stmt->fetchAll();

            if (!$rows) {
                throw new DomainException(
                    'This patron has no outstanding fines.'
                );
            }

            $total = 0.0;
            $paidCount = 0;

            $update = $pdo->prepare(
                "UPDATE Fine
                 SET AmountPaid = Amount,
                     Status = 'Resolved'
                 WHERE FineID = ?"
            );

            $log = $pdo->prepare(
                'INSERT INTO FinePayment
                    (
                        FineID,
                        PaymentAmount,
                        PaymentDateTime,
                        PaymentMethod
                    )
                 VALUES (?, ?, NOW(), ?)'
            );

            foreach ($rows as $row) {
                $remaining = round(
                    (float)$row['Amount'] -
                    (float)$row['AmountPaid'],
                    2
                );

                if ($remaining <= 0) {
                    continue;
                }

                $log->execute([
                    $row['FineID'],
                    $remaining,
                    'Unspecified'
                ]);

                $update->execute([
                    $row['FineID']
                ]);

                $total += $remaining;
                $paidCount++;
            }

            $pdo->commit();

            $message = sprintf(
                'Collected $%.2f across %d fine(s).',
                $total,
                $paidCount
            );
        }

        if ($message !== '') {
            header(
                'Location: patron.php?q=' .
                $patronId .
                '&notice=' .
                rawurlencode($message),
                true,
                303
            );

            exit;
        }

    } catch (DomainException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        $error = $e->getMessage();

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log('patron action: ' . $e->getMessage());

        $error = 'Action failed. Please try again.';
    }
}

if ($patronId > 0) {
    try {
        $stmt = $pdo->prepare(
            'SELECT
                p.PatronID,
                p.FirstName,
                p.LastName,
                p.MembershipExpiration,
                p.MembershipRenewalCount,
                p.MembershipLastRenewedOn,
                p.HomeBranchID,
                p.email,
                p.phone_number,
                b.BranchName AS HomeBranchName
             FROM Patron p
             LEFT JOIN Branch b
                ON b.BranchID = p.HomeBranchID
             WHERE p.PatronID = ?'
        );

        $stmt->execute([$patronId]);

        $patron = $stmt->fetch() ?: null;

        if (!$patron) {
            $error = 'No patron with that ID.';
        } else {
            $homeName =
                $patron['HomeBranchName'] ?: 'Unassigned';

            $stmt = $pdo->prepare(
                'SELECT
                    f.FineID,
                    f.Amount,
                    COALESCE(f.AmountPaid, 0) AS AmountPaid,
                    COALESCE(
                        i.Title,
                        ic.Title,
                        "Account fine"
                    ) AS item_title
                 FROM Fine f
                 LEFT JOIN CheckOut c
                    ON c.CheckOutID = f.CheckOutID
                 LEFT JOIN Item_Copy ic
                    ON ic.ItemCopyID = c.ItemCopyID
                 LEFT JOIN ITEM i
                    ON i.ItemID = ic.ItemID
                 WHERE f.PatronID = ?
                 ORDER BY f.FineID DESC'
            );

            $stmt->execute([$patronId]);

            foreach ($stmt->fetchAll() as $row) {
                $assessed = (float)$row['Amount'];
                $paid = (float)$row['AmountPaid'];

                $fines[] = [
                    'id' => (int)$row['FineID'],
                    'item' => $row['item_title'],
                    'assessed' => $assessed,
                    'paid' => $paid,
                    'balance' => round(
                        max(0, $assessed - $paid),
                        2
                    )
                ];
            }

            $stmt = $pdo->prepare(
                'SELECT
                    c.CheckOutID,
                    c.ItemCopyID,
                    c.CheckOutDate,
                    c.DueDate,
                    COALESCE(
                        c.RenewalCount, 0
                    ) AS RenewalCount,
                    COALESCE(
                        i.Title,
                        ic.Title,
                        "Untitled item"
                    ) AS item_title
                 FROM CheckOut c
                 LEFT JOIN Item_Copy ic
                    ON ic.ItemCopyID = c.ItemCopyID
                 LEFT JOIN ITEM i
                    ON i.ItemID = ic.ItemID
                 WHERE c.PatronID = ?
                   AND c.ReturnDate IS NULL
                 ORDER BY c.DueDate ASC,
                          c.CheckOutID ASC'
            );

            $stmt->execute([$patronId]);

            $checkouts = $stmt->fetchAll();

            $branches = $pdo->query(
                'SELECT BranchID, BranchName
                 FROM Branch
                 ORDER BY BranchName'
            )->fetchAll();

            $stmt = $pdo->prepare(
                "SELECT
                    r.ReservationID,
                    r.ItemCopyID,
                    r.Status,
                    r.PickupBranchID,
                    r.ReservationDateTime,
                    r.ReadyForPickupDateTime,
                    r.ExpirationDateTime,
                    COALESCE(i.Title, ic.Title) AS title,
                    b.BranchName
                 FROM Reservation r
                 JOIN Item_Copy ic
                    ON ic.ItemCopyID = r.ItemCopyID
                 LEFT JOIN ITEM i
                    ON i.ItemID = ic.ItemID
                 LEFT JOIN Branch b
                    ON b.BranchID = r.PickupBranchID
                 WHERE r.PatronID = ?
                   AND r.Status IN ('Pending', 'Ready')
                 ORDER BY r.ReservationID DESC"
            );

            $stmt->execute([$patronId]);

            $holds = $stmt->fetchAll();
        }

    } catch (Throwable $e) {
        error_log('patron load: ' . $e->getMessage());

        $error = 'Could not load patron information.';
        $patron = null;
    }
}

$totalBalance = 0.0;

foreach ($fines as $fine) {
    $totalBalance += $fine['balance'];
}

$totalBalance = round($totalBalance, 2);

$openFines = array_values(
    array_filter(
        $fines,
        fn($fine) => $fine['balance'] > 0
    )
);

$expired = $patron && (
    !$patron['MembershipExpiration'] ||
    substr(
        $patron['MembershipExpiration'],
        0,
        10
    ) < date('Y-m-d')
);

if ($message === '' &&
    isset($_GET['notice']) &&
    is_string($_GET['notice'])) {

    $notice = $_GET['notice'];

    if (preg_match(
        '/^(Payment of \$\d+\.\d{2} recorded successfully\.|Collected \$\d+\.\d{2} across \d+ fine\(s\)\.)$/',
        $notice
    )) {
        $message = $notice;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>Wayback Public Library - Patron Management</title>

    <link rel="stylesheet" href="style/style.css">
</head>

<body>

<header class="site-header">
    <h1>Wayback Public Library</h1>
    <h4>Patron Management</h4>

    <?php require __DIR__ . '/includes/navigation.php'; ?>
</header>

<main class="page-container patron-page">

    <section class="patron-search-panel">

        <div class="patron-panel-heading">
            <div>
                <p class="dashboard-eyebrow">
                    PATRON MANAGEMENT
                </p>

                <h2>Find a patron</h2>
            </div>
        </div>

        <form class="patron-search-form"
              method="get"
              action="patron.php">

            <div>
                <label for="q">
                    Patron ID or name
                </label>

                <input id="q"
                       name="q"
                       type="text"
                       value="<?= $esc($q) ?>"
                       placeholder="e.g. 42 or Jane Doe"
                       required>
            </div>

            <div>
                <label for="fines">Fines</label>

                <select id="fines" name="fines">

                    <option value=""
                        <?= $filterFines === '' ? 'selected' : '' ?>>
                        All patrons
                    </option>

                    <option value="yes"
                        <?= $filterFines === 'yes' ? 'selected' : '' ?>>
                        Has unpaid fines
                    </option>

                    <option value="no"
                        <?= $filterFines === 'no' ? 'selected' : '' ?>>
                        No unpaid fines
                    </option>

                </select>
            </div>

            <div>
                <label for="status">
                    Membership
                </label>

                <select id="status" name="status">

                    <option value=""
                        <?= $filterStatus === '' ? 'selected' : '' ?>>
                        All memberships
                    </option>

                    <option value="active"
                        <?= $filterStatus === 'active' ? 'selected' : '' ?>>
                        Active only
                    </option>

                    <option value="expired"
                        <?= $filterStatus === 'expired' ? 'selected' : '' ?>>
                        Expired only
                    </option>

                </select>
            </div>

            <button type="submit">
                Search
            </button>

        </form>

        <?php if ($message): ?>

            <p class="patron-message" role="status">
                <?= $esc($message) ?>
            </p>

        <?php endif; ?>

        <?php if ($error): ?>

            <p class="patron-message is-error" role="alert">
                <?= $esc($error) ?>
            </p>

        <?php elseif ($q === ''): ?>

            <p class="patron-message" role="status">
                Enter a Patron ID or name to view the record.
            </p>

        <?php endif; ?>

    </section>

    <?php if ($matches): ?>

    <section class="patron-record">

        <div class="patron-record-heading">

            <div>
                <p class="dashboard-eyebrow">
                    SEARCH RESULTS
                </p>

                <h2>
                    <?= count($matches) ?> patrons match
                    &ldquo;<?= $esc($q) ?>&rdquo;
                </h2>

                <p class="patron-id-line">
                    Select a patron to open their record.
                </p>
            </div>

        </div>

        <div class="patron-table-wrap">

            <table class="patron-table">

                <thead>
                    <tr>
                        <th>Patron ID</th>
                        <th>Name</th>
                        <th>Membership expires</th>
                        <th>Action</th>
                    </tr>
                </thead>

                <tbody>

                    <?php foreach ($matches as $match): ?>

                    <tr>

                        <td>
                            <?= (int)$match['PatronID'] ?>
                        </td>

                        <td>
                            <?= $esc(
                                $match['FirstName'] . ' ' .
                                $match['LastName']
                            ) ?>
                        </td>

                        <td>
                            <?= $esc(
                                $match['MembershipExpiration']
                                    ?: '—'
                            ) ?>
                        </td>

                        <td>
                            <a class="patron-action-button"
                               href="patron.php?q=<?= (int)$match['PatronID'] ?>">
                                View patron
                            </a>
                        </td>

                    </tr>

                    <?php endforeach; ?>

                </tbody>

            </table>

        </div>

    </section>

    <?php endif; ?>

    <?php if ($patron): ?>

    <section class="patron-record">

        <div class="patron-record-heading">

            <div>

                <p class="dashboard-eyebrow">
                    PATRON RECORD
                </p>

                <h2>
                    <?= $esc(
                        trim(
                            $patron['FirstName'] . ' ' .
                            $patron['LastName']
                        )
                    ) ?>
                </h2>

                <p class="patron-id-line">
                    Patron ID <?= (int)$patron['PatronID'] ?>
                    · <?= $esc($homeName) ?>
                </p>

                <p class="patron-id-line">
                    Email:
                    <?= $esc(
                        $patron['email'] ?: 'Not recorded'
                    ) ?>
                </p>

                <p class="patron-id-line">
                    Phone:
                    <?= $esc(
                        $patron['phone_number'] ?: 'Not recorded'
                    ) ?>
                </p>

            </div>

            <span class="patron-status<?= $expired ? ' is-blocked' : '' ?>">
                <?= $expired ? 'Expired' : 'Active' ?>
            </span>

        </div>

        <div class="patron-summary-grid">

            <article class="patron-summary-item">

                <p>Membership</p>

                <strong>
                    <?= $expired ? 'Expired' : 'Active' ?>
                </strong>

                <small>
                    Expires
                    <?= $esc(
                        $patron['MembershipExpiration'] ?: '—'
                    ) ?>
                </small>

            </article>

            <article class="patron-summary-item">

                <p>Active checkouts</p>

                <strong>
                    <?= count($checkouts) ?> / 20
                </strong>

                <small>
                    Items currently on loan
                </small>

            </article>

            <article class="patron-summary-item">

                <p>Outstanding fines</p>

                <strong<?= $totalBalance > 0 ? ' class="is-error"' : '' ?>>
                    $<?= number_format($totalBalance, 2) ?>
                </strong>

                <small>Unpaid balance</small>

            </article>

        </div>

        <?php if ($totalBalance > 0): ?>

            <p class="patron-message is-error">
                Checkout and item renewal are restricted until
                outstanding fines are paid.
            </p>

        <?php endif; ?>

        <?php if ($expired): ?>

            <p class="patron-message is-error">
                This patron's membership has expired.
                Renew the membership before borrowing items.
            </p>

        <?php endif; ?>

        <?php if (count($checkouts) >= 20): ?>

            <p class="patron-message is-error">
                This patron has reached or exceeded the
                20-item checkout limit.
            </p>

        <?php endif; ?>

        <section class="patron-loans-section">

            <div class="patron-panel-heading">

                <div>
                    <p class="dashboard-eyebrow">
                        CIRCULATION
                    </p>

                    <h2>Active checkouts</h2>
                </div>

                <span class="patron-loan-count">
                    <?= count($checkouts) ?> / 20 items
                </span>

            </div>

            <?php if (!$checkouts): ?>

                <p class="patron-empty">
                    This patron has no active checkouts.
                </p>

            <?php else: ?>

                <div class="patron-table-wrap">

                    <table class="patron-table">

                        <thead>
                            <tr>
                                <th>Item</th>
                                <th>Copy ID</th>
                                <th>Checked out</th>
                                <th>Due date</th>
                                <th>Renewals</th>
                                <th>Action</th>
                            </tr>
                        </thead>

                        <tbody>

                        <?php foreach ($checkouts as $checkout): ?>

                            <?php
                            $overdue =
                                $checkout['DueDate'] &&
                                substr(
                                    $checkout['DueDate'],
                                    0,
                                    10
                                ) < date('Y-m-d');

                            $renewDisabled =
                                !$checkout['DueDate'] ||
                                (!$overdue && (
                                    $expired ||
                                    $totalBalance > 0 ||
                                    (int)$checkout['RenewalCount'] >= 2
                                ));

                            $renewReason = '';

                            if (!$checkout['DueDate']) {
                                $renewReason = 'Missing due date';
                            } elseif (!$overdue && $expired) {
                                $renewReason = 'Membership expired';
                            } elseif (!$overdue && $totalBalance > 0) {
                                $renewReason = 'Outstanding fines';
                            } elseif (!$overdue &&
                                      (int)$checkout['RenewalCount'] >= 2) {
                                $renewReason = 'Renewal limit reached';
                            }
                            ?>

                            <tr>

                                <td>
                                    <?= $esc($checkout['item_title']) ?>
                                </td>

                                <td>
                                    <?= (int)$checkout['ItemCopyID'] ?>
                                </td>

                                <td>
                                    <?= $esc(
                                        $checkout['CheckOutDate'] ?: '—'
                                    ) ?>
                                </td>

                                <td>

                                    <span<?= $overdue ? ' class="is-error"' : '' ?>>

                                        <?= $esc(
                                            $checkout['DueDate'] ?: '—'
                                        ) ?>

                                    </span>

                                    <?php if ($overdue): ?>

                                        <small class="is-error">
                                            Overdue
                                        </small>

                                    <?php endif; ?>

                                </td>

                                <td>
                                    <?= (int)$checkout['RenewalCount'] ?>
                                    / 2
                                </td>

                                <td>

                                    <button
                                        type="button"
                                        class="patron-action-button"
                                        data-renew-copy="<?= (int)$checkout['ItemCopyID'] ?>"
                                        data-checkout-id="<?= (int)$checkout['CheckOutID'] ?>"
                                        title="<?= $esc($renewReason) ?>"
                                        <?= $renewDisabled ? 'disabled' : '' ?>>

                                        Renew

                                    </button>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                        </tbody>

                    </table>

                </div>

            <?php endif; ?>

        </section>

        <section class="patron-loans-section"
                 id="patron-circulation"
                 data-patron-id="<?= $patronId ?>">

            <div class="patron-panel-heading">

                <div>

                    <p class="dashboard-eyebrow">
                        RESERVATIONS
                    </p>

                    <h2>Active item reservations</h2>

                </div>

                <span class="patron-loan-count">
                    <?= count($holds) ?> active
                </span>

            </div>

            <?php if (!$holds): ?>

                <p class="patron-empty">
                    This patron has no active item reservations.
                </p>

            <?php else: ?>

                <div class="patron-table-wrap">

                    <table class="patron-table">

                        <thead>
                            <tr>
                                <th>Item</th>
                                <th>Copy ID</th>
                                <th>Pickup branch</th>
                                <th>Status</th>
                                <th>Pickup deadline</th>
                                <th>Action</th>
                            </tr>
                        </thead>

                        <tbody>

                        <?php foreach ($holds as $hold): ?>

                            <tr>

                                <td>
                                    <?= $esc($hold['title']) ?>
                                </td>

                                <td>
                                    <?= (int)$hold['ItemCopyID'] ?>
                                </td>

                                <td>
                                    <?= $esc(
                                        $hold['BranchName']
                                            ?: 'Unassigned'
                                    ) ?>
                                </td>

                                <td>
                                    <?= $esc($hold['Status']) ?>
                                </td>

                                <td>
                                    <?= $esc(
                                        $hold['ExpirationDateTime']
                                            ?: '—'
                                    ) ?>
                                </td>

                                <td>

                                    <button
                                        type="button"
                                        class="patron-action-button"
                                        data-cancel-hold="<?= (int)$hold['ReservationID'] ?>">

                                        Cancel

                                    </button>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                        </tbody>

                    </table>

                </div>

            <?php endif; ?>

            <h3>Create item reservation</h3>

            <form id="patron-reservation-form"
                  class="patron-search-form">

                <input type="hidden"
                       name="patronID"
                       value="<?= $patronId ?>">

                <label>

                    Item Copy ID

                    <input type="number"
                           name="itemCopyID"
                           min="1"
                           required>

                </label>

                <label>

                    Pickup branch

                    <select name="pickupBranchID"
                        <?= !$patron['HomeBranchID'] ? 'required' : '' ?>>

                        <option value="">

                            <?= $patron['HomeBranchID']
                                ? 'Home branch (' .
                                  $esc($homeName) . ')'
                                : 'Select pickup branch' ?>

                        </option>

                        <?php foreach ($branches as $branch): ?>

                            <option value="<?= (int)$branch['BranchID'] ?>">

                                <?= $esc($branch['BranchName']) ?>

                            </option>

                        <?php endforeach; ?>

                    </select>

                </label>

                <button type="submit"
                    <?= $expired ? 'disabled' : '' ?>>

                    Create reservation

                </button>

            </form>

            <p class="patron-message"
               id="patron-circulation-message"
               role="status"
               aria-live="polite"></p>

        </section>

        <section class="patron-loans-section">

            <div class="patron-panel-heading">

                <div>

                    <p class="dashboard-eyebrow">
                        FINES
                    </p>

                    <h2>Outstanding fines</h2>

                </div>

                <span class="patron-loan-count">

                    $<?= number_format($totalBalance, 2) ?>

                </span>

            </div>

            <?php if (!$openFines): ?>

                <p class="patron-empty">
                    This patron has no outstanding fines.
                </p>

            <?php else: ?>

                <div class="patron-table-wrap">

                    <table class="patron-table">

                        <thead>
                            <tr>
                                <th>Item</th>
                                <th>Assessed</th>
                                <th>Paid</th>
                                <th>Balance</th>
                                <th>Action</th>
                            </tr>
                        </thead>

                        <tbody>

                        <?php foreach ($openFines as $fine): ?>

                            <tr>

                                <td>
                                    <?= $esc($fine['item']) ?>
                                </td>

                                <td>
                                    $<?= number_format(
                                        $fine['assessed'], 2
                                    ) ?>
                                </td>

                                <td>
                                    $<?= number_format(
                                        $fine['paid'], 2
                                    ) ?>
                                </td>

                                <td>
                                    $<?= number_format(
                                        $fine['balance'], 2
                                    ) ?>
                                </td>

                                <td>

                                    <form
                                        method="post"
                                        action="patron.php?q=<?= $patronId ?>"
                                        class="patron-inline-form"
                                        data-confirm-payment="Confirm payment">

                                        <input type="hidden"
                                               name="action"
                                               value="pay_fine">

                                        <input type="hidden"
                                               name="fine_id"
                                               value="<?= $fine['id'] ?>">

                                        <input
                                            type="number"
                                            name="amount"
                                            min="0.01"
                                            max="<?= number_format(
                                                $fine['balance'],
                                                2,
                                                '.',
                                                ''
                                            ) ?>"
                                            step="0.01"
                                            value="<?= number_format(
                                                $fine['balance'],
                                                2,
                                                '.',
                                                ''
                                            ) ?>"
                                            aria-label="Payment amount"
                                            required>

                                        <button
                                            type="submit"
                                            class="patron-action-button">

                                            Pay fine

                                        </button>

                                    </form>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                        </tbody>

                    </table>

                </div>

                <form
                    method="post"
                    action="patron.php?q=<?= $patronId ?>"
                    class="patron-form-actions"
                    data-confirm-payment="Confirm all payments">

                    <input type="hidden"
                           name="action"
                           value="pay_all_fines">

                    <button type="submit"
                            class="patron-action-button">

                        Pay all fines
                        ($<?= number_format($totalBalance, 2) ?>)

                    </button>

                </form>

            <?php endif; ?>

        </section>

        <section class="patron-loans-section">

            <div class="patron-panel-heading">

                <div>

                    <p class="dashboard-eyebrow">
                        MEMBERSHIP
                    </p>

                    <h2>Membership actions</h2>

                </div>

                <span class="patron-loan-count">

                    Renewed
                    <?= (int)$patron['MembershipRenewalCount'] ?>
                    time(s)

                </span>

            </div>

            <p>

                Current expiration:

                <strong>

                    <?= $esc(
                        $patron['MembershipExpiration'] ?: '—'
                    ) ?>

                </strong>

            </p>

            <form class="patron-membership-actions"
                  onsubmit="return false;">

                <input type="hidden"
                       id="patron-renew-months"
                       name="months"
                       value="24">

                <p>
                    Membership will be renewed for two years
                    from today's date.
                </p>

                <button
                    type="submit"
                    id="renew-membership-btn"
                    data-patron-id="<?= $patronId ?>"
                    data-last-renewed-on="<?= $esc(
                        $patron['MembershipLastRenewedOn'] ?? ''
                    ) ?>"
                    class="patron-action-button">

                    <?= $expired
                        ? 'Re-establish membership'
                        : 'Renew membership' ?>

                </button>

            </form>

            <p class="patron-message"
               id="patron-action-message"
               role="status"
               aria-live="polite"></p>

        </section>

    </section>

    <?php endif; ?>

</main>

<footer class="site-footer" aria-hidden="true"></footer>

<script src="js/patron.js?v=20261130-4"></script>

</body>
</html>
