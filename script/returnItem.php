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
    respond(['ok' => false, 'error' => 'POST required.'], 405);
}

$rawIDs = $_POST['itemCopyIDs'] ?? [$_POST['itemCopyID'] ?? ''];
$branchRaw = $_POST['returnBranchID'] ?? '';

if (!is_array($rawIDs) || !$rawIDs || count($rawIDs) > 100) {
    respond(['ok' => false, 'error' => 'Invalid return queue.'], 400);
}

foreach ($rawIDs as $id) {
    if (!is_string($id) || !ctype_digit($id) || (int)$id <= 0) {
        respond(['ok' => false, 'error' => 'Invalid copy ID.'], 400);
    }
}

$ids = array_map('intval', $rawIDs);

if (count(array_unique($ids)) !== count($ids)) {
    respond(['ok' => false, 'error' => 'Duplicate copy.'], 400);
}

if (!is_string($branchRaw) ||
    !ctype_digit($branchRaw) ||
    (int)$branchRaw <= 0) {
    respond([
        'ok' => false,
        'error' => 'Valid return branch ID required.'
    ], 400);
}

sort($ids);
$branchID = (int)$branchRaw;

try {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare(
        'SELECT BranchID, BranchName
         FROM Branch
         WHERE BranchID = ?'
    );

    $stmt->execute([$branchID]);
    $branch = $stmt->fetch();

    if (!$branch) {
        throw new DomainException('Return branch not found.');
    }

    $results = [];
    $today = new DateTimeImmutable('today');
    $returnDate = $today->format('Y-m-d');

    foreach ($ids as $copyID) {
        $stmt = $pdo->prepare(
            'SELECT
                ic.ItemCopyID,
                ic.Status,
                ic.HomeBranchID,
                ic.ItemID,
                i.ItemType,
                i.ItemTypeID
             FROM Item_Copy ic
             JOIN ITEM i ON i.ItemID = ic.ItemID
             WHERE ic.ItemCopyID = ?
             FOR UPDATE'
        );

        $stmt->execute([$copyID]);
        $copy = $stmt->fetch();

        if (!$copy) {
            throw new DomainException(
                "Copy #{$copyID} was not found."
            );
        }

        $stmt = $pdo->prepare(
            'SELECT CheckOutID, PatronID, DueDate
             FROM CheckOut
             WHERE ItemCopyID = ?
               AND ReturnDate IS NULL
             FOR UPDATE'
        );

        $stmt->execute([$copyID]);
        $loans = $stmt->fetchAll();

        if (count($loans) !== 1) {
            throw new DomainException(
                "Copy #{$copyID} must have exactly one active checkout."
            );
        }

        if ($copy['Status'] !== 'CheckedOut') {
            throw new DomainException(
                "Copy #{$copyID} has an inconsistent checkout status."
            );
        }

        $checkout = $loans[0];

        $stmt = $pdo->prepare(
            "SELECT ReservationID, PickupBranchID
             FROM Reservation
             WHERE ItemCopyID = ?
               AND Status = 'Pending'
             ORDER BY ReservationDateTime, ReservationID
             FOR UPDATE"
        );

        $stmt->execute([$copyID]);
        $holds = $stmt->fetchAll();

        if (count($holds) > 1) {
            throw new DomainException(
                "Copy #{$copyID} has multiple pending reservations."
            );
        }

        $hold = $holds[0] ?? null;
        $homeBranchID = (int)$copy['HomeBranchID'];

        if ($homeBranchID <= 0) {
            throw new DomainException(
                "Copy #{$copyID} has no valid home branch."
            );
        }

        $destinationID = $hold
            ? (int)$hold['PickupBranchID']
            : $homeBranchID;

        $stmt = $pdo->prepare(
            'SELECT BranchName
             FROM Branch
             WHERE BranchID = ?'
        );

        $stmt->execute([$destinationID]);
        $destinationName = $stmt->fetchColumn();

        if ($destinationName === false) {
            throw new DomainException(
                "Copy #{$copyID} has no valid destination branch."
            );
        }

        $daysOverdue = 0;
        $dueDate = $checkout['DueDate'];

        if ($dueDate) {
            $due = new DateTimeImmutable(
                substr($dueDate, 0, 10)
            );

            if ($today > $due) {
                $daysOverdue = (int)$due->diff($today)->days;
            }
        }

        $stmt = $pdo->prepare(
            'SELECT DailyFineRate
             FROM Item_Type
             WHERE ItemTypeID = ?
                OR LOWER(TRIM(TypeName)) = LOWER(TRIM(?))
             ORDER BY
                CASE WHEN ItemTypeID = ? THEN 0 ELSE 1 END
             LIMIT 1'
        );

        $stmt->execute([
            $copy['ItemTypeID'],
            $copy['ItemType'],
            $copy['ItemTypeID']
        ]);

        $fineRate = $stmt->fetchColumn();

        if ($fineRate === false || $fineRate === null ||
            !is_numeric($fineRate) || (float)$fineRate < 0) {
            throw new DomainException(
                "No valid fine policy exists for copy #{$copyID}."
            );
        }

        $fineRate = (float)$fineRate;
        $fineUnits = round($daysOverdue * $fineRate, 2);

        $fineAssessed = assessOverdueFine(
            $pdo,
            $checkout,
            $daysOverdue,
            $fineRate
        );

        $stmt = $pdo->prepare(
            'UPDATE CheckOut
             SET ReturnDate = ?, ReturnBranchID = ?
             WHERE CheckOutID = ?
               AND ReturnDate IS NULL'
        );

        $stmt->execute([
            $returnDate,
            $branchID,
            $checkout['CheckOutID']
        ]);

        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException(
                "Could not record return for copy #{$copyID}."
            );
        }

        $sameBranch = $branchID === $destinationID;

        $routing = $sameBranch
            ? 'AwaitingReshelving'
            : 'AwaitingTransport';

        $nextDestination = $sameBranch
            ? null
            : $destinationID;

        $stmt = $pdo->prepare(
            'UPDATE Item_Copy
             SET CurrentBranchID = ?,
                 Status = ?,
                 RoutingStatus = ?,
                 DestinationBranchID = ?
             WHERE ItemCopyID = ?'
        );

        $stmt->execute([
            $branchID,
            'Processing',
            $routing,
            $nextDestination,
            $copyID
        ]);

        if ($sameBranch && $hold) {
            $instruction =
                'Move copy to reservation processing. ' .
                'Mark the hold Ready after physically verifying it.';
        } elseif ($sameBranch) {
            $instruction = 'Place copy on the reshelving cart.';
        } elseif ($hold) {
            $instruction =
                'Send copy to the reservation pickup branch: ' .
                $destinationName . '.';
        } else {
            $instruction =
                'Send copy to its home branch: ' .
                $destinationName . '.';
        }

        $results[] = [
            'checkoutID' => (int)$checkout['CheckOutID'],
            'itemCopyID' => $copyID,
            'patronID' => (int)$checkout['PatronID'],
            'returnBranchID' => $branchID,
            'returnBranchName' => $branch['BranchName'],
            'homeBranchID' => $homeBranchID,
            'destinationBranchID' => $nextDestination,
            'destinationBranchName' => $destinationName,
            'reservationID' => $hold
                ? (int)$hold['ReservationID']
                : null,
            'dueDate' => $dueDate,
            'returnDate' => $returnDate,
            'daysOverdue' => $daysOverdue,
            'dailyFineRate' => $fineRate,
            'calculatedFineUnits' => $fineUnits,
            'fineAssessed' => $fineAssessed,
            'status' => 'Processing',
            'routingStatus' => $routing,
            'routingInstruction' => $instruction
        ];
    }

    $pdo->commit();

    respond([
        'ok' => true,
        'message' => count($results) . ' item(s) checked in successfully.',
        'checkout' => $results[0],
        'checkouts' => $results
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

    error_log('returnItem: ' . $e->getMessage());

    respond([
        'ok' => false,
        'error' => 'Could not record return.'
    ], 500);
}