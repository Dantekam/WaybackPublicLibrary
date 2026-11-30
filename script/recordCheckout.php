<?php
header('Content-Type: application/json; charset=utf-8');

require __DIR__ . '/db_connect.php';

function respond($data, $code = 200)
{
    http_response_code($code);
    echo json_encode($data);
    exit;
}

function positiveID($value)
{
    if (!is_scalar($value) ||
        !ctype_digit((string)$value) ||
        (int)$value <= 0) {
        throw new DomainException('Invalid ID supplied.');
    }

    return (int)$value;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['ok' => false, 'error' => 'POST required.'], 405);
}

try {
    $patronID = positiveID($_POST['patronID'] ?? '');

    $rawCopies = $_POST['itemCopyIDs'] ??
        [$_POST['itemCopyID'] ?? ''];

    if (!is_array($rawCopies) ||
        count($rawCopies) < 1 ||
        count($rawCopies) > 20) {
        throw new DomainException(
            'Select between 1 and 20 items.'
        );
    }

    $copyIDs = array_map('positiveID', $rawCopies);

    if (count(array_unique($copyIDs)) !== count($copyIDs)) {
        throw new DomainException(
            'Duplicate item copies are not permitted.'
        );
    }

    sort($copyIDs, SORT_NUMERIC);

    $pdo->beginTransaction();

    $stmt = $pdo->prepare(
        'SELECT PatronID, FirstName, LastName,
                MembershipExpiration
         FROM Patron
         WHERE PatronID = ?
         FOR UPDATE'
    );

    $stmt->execute([$patronID]);
    $patron = $stmt->fetch();

    if (!$patron) {
        throw new DomainException('Patron not found.');
    }

    $today = new DateTimeImmutable('today');
    $checkoutDate = $today->format('Y-m-d');

    if (!$patron['MembershipExpiration'] ||
        $patron['MembershipExpiration'] < $checkoutDate) {
        throw new DomainException(
            'Patron membership has expired.'
        );
    }

    $stmt = $pdo->prepare(
        'SELECT COALESCE(SUM(GREATEST(
            COALESCE(Amount, 0) -
            COALESCE(AmountPaid, 0), 0
         )), 0)
         FROM Fine
         WHERE PatronID = ?'
    );

    $stmt->execute([$patronID]);

    if ((float)$stmt->fetchColumn() > 0) {
        throw new DomainException(
            'Checkout denied: patron has outstanding fines.'
        );
    }

    $stmt = $pdo->prepare(
        'SELECT COUNT(*)
         FROM CheckOut
         WHERE PatronID = ?
           AND ReturnDate IS NULL'
    );

    $stmt->execute([$patronID]);
    $active = (int)$stmt->fetchColumn();

    if ($active + count($copyIDs) > 20) {
        throw new DomainException(
            'Checkout denied. Patron has ' . $active .
            ' active checkout(s) and can borrow only ' .
            max(0, 20 - $active) .
            ' additional item(s). Remove items from the queue.'
        );
    }

    $checkouts = [];

    foreach ($copyIDs as $copyID) {
        $stmt = $pdo->prepare(
            'SELECT ic.ItemCopyID,
                    ic.Status,
                    ic.RoutingStatus,
                    ic.CurrentBranchID,
                    i.ItemID,
                    i.Title,
                    i.ItemType,
                    i.ItemTypeID,
                    b.BranchName
             FROM Item_Copy ic
             JOIN ITEM i ON i.ItemID = ic.ItemID
             LEFT JOIN Branch b
                ON b.BranchID = ic.CurrentBranchID
             WHERE ic.ItemCopyID = ?
             FOR UPDATE'
        );

        $stmt->execute([$copyID]);
        $copy = $stmt->fetch();

        if (!$copy) {
            throw new DomainException(
                'Item copy ' . $copyID . ' was not found.'
            );
        }

        if ($copy['Status'] !== 'Available' ||
            $copy['RoutingStatus'] !== 'NotApplicable') {
            throw new DomainException(
                $copy['Title'] . ' (#' . $copyID .
                ') is not available for checkout.'
            );
        }

        $stmt = $pdo->prepare(
            'SELECT COUNT(*)
             FROM CheckOut
             WHERE ItemCopyID = ?
               AND ReturnDate IS NULL'
        );

        $stmt->execute([$copyID]);

        if ((int)$stmt->fetchColumn() > 0) {
            throw new DomainException(
                'Copy #' . $copyID .
                ' already has an active checkout.'
            );
        }

        $stmt = $pdo->prepare(
            "SELECT COUNT(*)
             FROM Reservation
             WHERE ItemCopyID = ?
               AND Status IN ('Pending', 'Ready')"
        );

        $stmt->execute([$copyID]);

        if ((int)$stmt->fetchColumn() > 0) {
            throw new DomainException(
                'Copy #' . $copyID .
                ' has an active reservation.'
            );
        }

        $stmt = $pdo->prepare(
            'SELECT LoanPeriodDays
             FROM Item_Type
             WHERE ItemTypeID = ?
                OR LOWER(TRIM(TypeName)) =
                   LOWER(TRIM(?))
             ORDER BY CASE
                WHEN ItemTypeID = ? THEN 0 ELSE 1 END
             LIMIT 1'
        );

        $stmt->execute([
            $copy['ItemTypeID'],
            $copy['ItemType'],
            $copy['ItemTypeID']
        ]);

        $loanDays = (int)$stmt->fetchColumn();

        if ($loanDays <= 0) {
            throw new DomainException(
                'No loan period configured for copy #' .
                $copyID . '.'
            );
        }

        $dueDate = $today
            ->modify('+' . $loanDays . ' days')
            ->format('Y-m-d');

        $stmt = $pdo->prepare(
            'INSERT INTO CheckOut
             (PatronID, ItemCopyID, CheckOutDate,
              DueDate, ReturnDate, RenewalCount)
             VALUES (?, ?, ?, ?, NULL, 0)'
        );

        $stmt->execute([
            $patronID,
            $copyID,
            $checkoutDate,
            $dueDate
        ]);

        $checkoutID = (int)$pdo->lastInsertId();

        $stmt = $pdo->prepare(
            "UPDATE Item_Copy
             SET Status = 'CheckedOut',
                 RoutingStatus = 'NotApplicable',
                 DestinationBranchID = NULL
             WHERE ItemCopyID = ?
               AND Status = 'Available'"
        );

        $stmt->execute([$copyID]);

        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException(
                'Could not update copy status.'
            );
        }

        $stmt = $pdo->prepare(
            'SELECT GROUP_CONCAT(
                DISTINCT CONCAT(a.FirstName, " ", a.LastName)
                ORDER BY a.LastName, a.FirstName
                SEPARATOR ", "
             )
             FROM Item_Author ia
             JOIN Author a ON a.AuthorID = ia.AuthorID
             WHERE ia.ItemID = ?'
        );

        $stmt->execute([$copy['ItemID']]);

        $checkouts[] = [
            'checkoutID' => $checkoutID,
            'patronID' => $patronID,
            'patron' => trim(
                $patron['FirstName'] . ' ' .
                $patron['LastName']
            ),
            'itemCopyID' => $copyID,
            'title' => $copy['Title'],
            'author' => $stmt->fetchColumn() ?: 'Unknown',
            'itemType' => $copy['ItemType'],
            'branchID' => $copy['CurrentBranchID'],
            'branchName' => $copy['BranchName'],
            'checkoutDate' => $checkoutDate,
            'dueDate' => $dueDate,
            'renewalCount' => 0,
            'status' => 'CheckedOut'
        ];
    }

    $pdo->commit();

    respond([
        'ok' => true,
        'message' => count($checkouts) .
            ' item(s) checked out successfully.',
        'checkout' => $checkouts[0],
        'checkouts' => $checkouts,
        'activeCheckouts' => $active + count($checkouts)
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

    error_log('recordCheckout: ' . $e->getMessage());

    respond([
        'ok' => false,
        'error' => 'Checkout failed. No items were checked out.'
    ], 500);
}