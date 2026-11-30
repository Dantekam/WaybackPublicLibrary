<?php
require __DIR__ . '/script/db_connect.php';

session_start();

header('Content-Type: application/json; charset=utf-8');

function respond(array $data, int $code = 200): void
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

$input = json_decode(
    file_get_contents('php://input'),
    true
) ?? $_POST;

if (!is_array($input)) {
    respond([
        'ok' => false,
        'error' => 'Invalid request.'
    ], 400);
}

$action = $input['action'] ?? '';
$patronId = (int)($input['patron_id'] ?? 0);

if ($patronId <= 0) {
    respond([
        'ok' => false,
        'error' => 'Missing patron ID.'
    ], 400);
}

try {
    switch ($action) {
        case 'pay_fine':
            handlePayFine($pdo, $patronId, $input);
            break;

        case 'pay_all_fines':
            handlePayAllFines($pdo, $patronId, $input);
            break;

        case 'renew_membership':
            handleRenewMembership($pdo, $patronId);
            break;

        default:
            respond([
                'ok' => false,
                'error' => 'Unknown action.'
            ], 400);
    }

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

    error_log('patron-action: ' . $e->getMessage());

    respond([
        'ok' => false,
        'error' => 'Action failed. Please try again.'
    ], 500);
}

function handlePayFine(
    PDO $pdo,
    int $patronId,
    array $input
): void {
    $fineId = (int)($input['fine_id'] ?? 0);
    $amount = round((float)($input['amount'] ?? 0), 2);

    if ($fineId <= 0 || $amount <= 0) {
        respond([
            'ok' => false,
            'error' => 'Invalid fine or amount.'
        ], 400);
    }

    $pdo->beginTransaction();

    $stmt = $pdo->prepare(
        'SELECT FineID, Amount, AmountPaid
         FROM Fine
         WHERE FineID = ?
           AND PatronID = ?
         FOR UPDATE'
    );

    $stmt->execute([$fineId, $patronId]);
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

    if ($amount > $remaining) {
        throw new DomainException(
            sprintf(
                'Payment exceeds remaining balance of $%.2f.',
                $remaining
            )
        );
    }

    $newBalance = round($remaining - $amount, 2);

    $pdo->prepare(
        'UPDATE Fine
         SET AmountPaid = AmountPaid + ?,
             Status = ?
         WHERE FineID = ?'
    )->execute([
        $amount,
        $newBalance <= 0
            ? 'Resolved'
            : 'Outstanding',
        $fineId
    ]);

    $pdo->prepare(
        'INSERT INTO FinePayment
            (FineID, PaymentAmount,
             PaymentDateTime, PaymentMethod)
         VALUES (?, ?, NOW(), ?)'
    )->execute([
        $fineId,
        $amount,
        $input['method'] ?? 'Unspecified'
    ]);

    $pdo->commit();

    respond([
        'ok' => true,
        'fine_id' => $fineId,
        'amount_paid' => $amount,
        'new_balance' => $newBalance
    ]);
}

function handlePayAllFines(
    PDO $pdo,
    int $patronId,
    array $input
): void {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare(
        'SELECT FineID, Amount, AmountPaid
         FROM Fine
         WHERE PatronID = ?
           AND AmountPaid < Amount
         ORDER BY FineID
         FOR UPDATE'
    );

    $stmt->execute([$patronId]);
    $fines = $stmt->fetchAll();

    $total = 0.0;
    $count = 0;

    $update = $pdo->prepare(
        "UPDATE Fine
         SET AmountPaid = Amount,
             Status = 'Resolved'
         WHERE FineID = ?"
    );

    $log = $pdo->prepare(
        'INSERT INTO FinePayment
            (FineID, PaymentAmount,
             PaymentDateTime, PaymentMethod)
         VALUES (?, ?, NOW(), ?)'
    );

    foreach ($fines as $fine) {
        $remaining = round(
            (float)$fine['Amount'] -
            (float)$fine['AmountPaid'],
            2
        );

        if ($remaining <= 0) continue;

        $update->execute([$fine['FineID']]);

        $log->execute([
            $fine['FineID'],
            $remaining,
            $input['method'] ?? 'Unspecified'
        ]);

        $total += $remaining;
        $count++;
    }

    $pdo->commit();

    respond([
        'ok' => true,
        'amount_paid' => round($total, 2),
        'fines_paid' => $count
    ]);
}

function handleRenewMembership(
    PDO $pdo,
    int $patronId
): void {
    $months = 24;

    $today = new DateTimeImmutable('today');
    $todayStr = $today->format('Y-m-d');

    $pdo->beginTransaction();

    $stmt = $pdo->prepare(
        'SELECT
            PatronID,
            MembershipExpiration,
            MembershipRenewalCount,
            MembershipLastRenewedOn
         FROM Patron
         WHERE PatronID = ?
         FOR UPDATE'
    );

    $stmt->execute([$patronId]);
    $patron = $stmt->fetch();

    if (!$patron) {
        throw new DomainException('Patron not found.');
    }

    if ($patron['MembershipLastRenewedOn'] === $todayStr) {
        $pdo->rollBack();

        respond([
            'ok' => true,
            'already_renewed' => true,
            'old_expiration' => $patron['MembershipExpiration'],
            'new_expiration' => $patron['MembershipExpiration'],
            'months_added' => 0,
            'renewal_count' => (int)$patron['MembershipRenewalCount']
        ]);
    }

    $oldExpiration = $patron['MembershipExpiration'];

    $newExpiration = $today
        ->modify('+2 years')
        ->format('Y-m-d');

    $update = $pdo->prepare(
        'UPDATE Patron
         SET MembershipExpiration = ?,
             MembershipRenewalCount =
                 COALESCE(MembershipRenewalCount, 0) + 1,
             MembershipLastRenewedOn = ?
         WHERE PatronID = ?'
    );

    $update->execute([
        $newExpiration,
        $todayStr,
        $patronId
    ]);

    $log = $pdo->prepare(
        'INSERT INTO Membership_Renewal_Log
            (PatronID, OldExpiration,
             NewExpiration, FeeCharged, ProcessedBy)
         VALUES (?, ?, ?, ?, ?)'
    );

    $log->execute([
        $patronId,
        $oldExpiration,
        $newExpiration,
        0,
        $_SESSION['staff_id'] ?? null
    ]);

    $pdo->commit();

    respond([
        'ok' => true,
        'already_renewed' => false,
        'old_expiration' => $oldExpiration,
        'new_expiration' => $newExpiration,
        'months_added' => $months,
        'renewal_count' =>
            (int)$patron['MembershipRenewalCount'] + 1
    ]);
}