
<?php
header('Content-Type: application/json; charset=utf-8');

require __DIR__ . '/db_connect.php';
require __DIR__ . '/assessOverdueFine.php';

function respond($data, $code = 200)
{
    http_response_code($code);
    echo json_encode($data);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond([
        'ok' => false,
        'error' => 'POST required.'
    ], 405);
}

$raw = $_POST['itemCopyID'] ?? '';

if (!is_string($raw) ||
    !ctype_digit($raw) ||
    (int)$raw <= 0) {
    respond([
        'ok' => false,
        'error' => 'Valid item copy ID required.'
    ], 400);
}

$copyID = (int)$raw;

try {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare(
        'SELECT
            ic.ItemCopyID,
            ic.Status,
            i.ItemType,
            i.ItemTypeID
         FROM Item_Copy ic
         JOIN ITEM i
            ON i.ItemID = ic.ItemID
         WHERE ic.ItemCopyID = ?
         FOR UPDATE'
    );

    $stmt->execute([$copyID]);

    $copy = $stmt->fetch();

    if (!$copy || $copy['Status'] !== 'CheckedOut') {
        throw new DomainException(
            'Copy is not currently checked out.'
        );
    }

    $stmt = $pdo->prepare(
        'SELECT
            c.CheckOutID,
            c.PatronID,
            c.DueDate,
            c.OverdueFineBaseline,
            COALESCE(c.RenewalCount, 0) AS renewalCount,
            p.MembershipExpiration,
            CONCAT(p.FirstName, " ", p.LastName) AS patronName
         FROM CheckOut c
         JOIN Patron p
            ON p.PatronID = c.PatronID
         WHERE c.ItemCopyID = ?
           AND c.ReturnDate IS NULL
         FOR UPDATE'
    );

    $stmt->execute([$copyID]);

    $loans = $stmt->fetchAll();

    if (count($loans) !== 1) {
        throw new DomainException(
            'Exactly one active checkout is required.'
        );
    }

    $loan = $loans[0];

    $checkoutID = (int)$loan['CheckOutID'];
    $patronID = (int)$loan['PatronID'];
    $renewalCount = (int)$loan['renewalCount'];

    if (isset($_POST['patronID']) &&
        (!is_scalar($_POST['patronID']) ||
         !ctype_digit((string)$_POST['patronID']) ||
         (int)$_POST['patronID'] !== $patronID)) {
        throw new DomainException(
            'Checkout does not belong to the selected patron.'
        );
    }

    if (isset($_POST['checkoutID']) &&
        (!is_scalar($_POST['checkoutID']) ||
         !ctype_digit((string)$_POST['checkoutID']) ||
         (int)$_POST['checkoutID'] !== $checkoutID)) {
        throw new DomainException(
            'The selected checkout is no longer active.'
        );
    }

    if (!$loan['DueDate']) {
        throw new DomainException(
            'Checkout has no due date.'
        );
    }

    $today = new DateTimeImmutable('today');

    $currentDue = new DateTimeImmutable(
        substr($loan['DueDate'], 0, 10)
    );

    $stmt = $pdo->prepare(
        'SELECT
            TypeName,
            LoanPeriodDays,
            DailyFineRate
         FROM Item_Type
         WHERE ItemTypeID = ?
            OR LOWER(TRIM(TypeName)) =
               LOWER(TRIM(?))
         ORDER BY
            CASE
                WHEN ItemTypeID = ? THEN 0
                ELSE 1
            END
         LIMIT 1'
    );

    $stmt->execute([
        $copy['ItemTypeID'],
        $copy['ItemType'],
        $copy['ItemTypeID']
    ]);

    $policy = $stmt->fetch();

    if (!$policy ||
        (int)$policy['LoanPeriodDays'] <= 0) {
        throw new DomainException(
            'No valid loan period configured for this item type.'
        );
    }

    $days = (int)$policy['LoanPeriodDays'];

    $daysOverdue = 0;
    $fineAssessed = 0.0;

    if ($currentDue < $today) {
        $daysOverdue = (int)$currentDue
            ->diff($today)->days;

        $rate = $policy['DailyFineRate'];

        if ($rate === null ||
            !is_numeric($rate) ||
            (float)$rate < 0) {
            throw new DomainException(
                'No valid fine policy configured.'
            );
        }

        $fineAssessed = assessOverdueFine(
            $pdo,
            $loan,
            $daysOverdue,
            (float)$rate
        );
    }

    $stmt = $pdo->prepare(
        'SELECT COALESCE(
            SUM(GREATEST(
                COALESCE(Amount, 0) -
                COALESCE(AmountPaid, 0), 0
            )), 0)
         FROM Fine
         WHERE PatronID = ?'
    );

    $stmt->execute([$patronID]);

    $outstanding = round(
        (float)$stmt->fetchColumn(),
        2
    );

    if ($outstanding > 0) {
        $pdo->commit();

        respond([
            'ok' => false,
            'error' =>
                'Renewal denied. Outstanding fines: $' .
                number_format($outstanding, 2) .
                '. Pay all outstanding fines before renewing.',
            'outstandingFines' => $outstanding,
            'daysOverdue' => $daysOverdue,
            'fineAssessed' => $fineAssessed
        ], 409);
    }

    if (!$loan['MembershipExpiration'] ||
        substr(
            $loan['MembershipExpiration'],
            0,
            10
        ) < $today->format('Y-m-d')) {
        $pdo->commit();

        respond([
            'ok' => false,
            'error' => 'Patron membership has expired.'
        ], 409);
    }

    if ($renewalCount >= 2) {
        $pdo->commit();

        respond([
            'ok' => false,
            'error' => 'Two-renewal limit reached.'
        ], 409);
    }

    $stmt = $pdo->prepare(
        "SELECT COUNT(*)
         FROM Reservation
         WHERE ItemCopyID = ?
           AND PatronID <> ?
           AND Status IN ('Pending', 'Ready')"
    );

    $stmt->execute([
        $copyID,
        $patronID
    ]);

    if ((int)$stmt->fetchColumn() > 0) {
        $pdo->commit();

        respond([
            'ok' => false,
            'error' => 'Another patron has reserved this copy.'
        ], 409);
    }

    $newDue = $today
        ->modify('+' . $days . ' days')
        ->format('Y-m-d');

    $stmt = $pdo->prepare(
        'SELECT COALESCE(MAX(Amount), 0)
         FROM Fine
         WHERE OverdueChargeKey = ?'
    );

    $stmt->execute([$checkoutID]);

    $fineBaseline = max(
        (float)$loan['OverdueFineBaseline'],
        (float)$stmt->fetchColumn()
    );

    $stmt = $pdo->prepare(
        'UPDATE CheckOut
         SET DueDate = ?,
             RenewalCount =
                COALESCE(RenewalCount, 0) + 1,
             OverdueFineBaseline = ?
         WHERE CheckOutID = ?
           AND ReturnDate IS NULL'
    );

    $stmt->execute([
        $newDue,
        $fineBaseline,
        $checkoutID
    ]);

    if ($stmt->rowCount() !== 1) {
        throw new RuntimeException(
            'Could not update renewal.'
        );
    }

    $pdo->commit();

    respond([
        'ok' => true,
        'message' =>
            'Renewal completed successfully. New due date: ' .
            $newDue . '.',
        'checkout' => [
            'checkoutID' => $checkoutID,
            'patronID' => $patronID,
            'itemCopyID' => $copyID,
            'patronName' => $loan['patronName'],
            'itemType' => $policy['TypeName'],
            'previousDueDate' => $loan['DueDate'],
            'dueDate' => $newDue,
            'renewalCount' => $renewalCount + 1,
            'loanPeriodDays' => $days,
            'daysOverdue' => $daysOverdue,
            'fineAssessed' => $fineAssessed,
            'status' => 'CheckedOut'
        ]
    ]);

} catch (DomainException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    respond([
        'ok' => false,
        'error' => $e->getMessage()
    ], 409);

} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('renewItem: ' . $e->getMessage());

    respond([
        'ok' => false,
        'error' => 'Could not renew checkout.'
    ], 500);
}
