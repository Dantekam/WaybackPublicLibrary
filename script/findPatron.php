
<?php
header('Content-Type: application/json; charset=utf-8');

require __DIR__ . '/db_connect.php';

function respond($data, $code = 200)
{
    http_response_code($code);
    echo json_encode($data);
    exit;
}

$id = $_GET['patronID'] ?? '';

if (!is_string($id) ||
    !ctype_digit($id) ||
    (int)$id <= 0) {
    respond([
        'ok' => false,
        'error' => 'Please enter a valid numeric Patron ID.'
    ], 400);
}

try {
    $stmt = $pdo->prepare(
        'SELECT
            p.PatronID,
            p.FirstName,
            p.LastName,
            p.MembershipExpiration,
            p.email,
            p.phone_number,
            p.HomeBranchID,
            b.BranchName AS HomeBranchName
         FROM Patron p
         LEFT JOIN Branch b
            ON b.BranchID = p.HomeBranchID
         WHERE p.PatronID = ?'
    );

    $stmt->execute([(int)$id]);

    $patron = $stmt->fetch();

    if (!$patron) {
        respond([
            'ok' => false,
            'error' => 'Patron not found.'
        ], 404);
    }

    $stmt = $pdo->prepare(
        'SELECT COUNT(*)
         FROM CheckOut
         WHERE PatronID = ?
           AND ReturnDate IS NULL'
    );

    $stmt->execute([(int)$id]);

    $active = (int)$stmt->fetchColumn();

    $stmt = $pdo->prepare(
        'SELECT COALESCE(
            SUM(GREATEST(
                COALESCE(Amount, 0) -
                COALESCE(AmountPaid, 0), 0
            )), 0)
         FROM Fine
         WHERE PatronID = ?'
    );

    $stmt->execute([(int)$id]);

    $fines = round(
        (float)$stmt->fetchColumn(),
        2
    );

    $expiration = $patron['MembershipExpiration'];

    $expired = !$expiration ||
        substr($expiration, 0, 10) < date('Y-m-d');

    $checkoutLimit = 20;

    $reasons = [];

    if ($expired) {
        $reasons[] = 'Membership expired';
    }

    if ($fines > 0) {
        $reasons[] = 'Outstanding fines';
    }

    if ($active >= $checkoutLimit) {
        $reasons[] = '20-item limit reached';
    }

    respond([
        'ok' => true,
        'patron' => [
            'patronID' => (int)$patron['PatronID'],
            'name' => trim(
                $patron['FirstName'] . ' ' .
                $patron['LastName']
            ),
            'expiration' => $expiration,
            'email' => $patron['email'],
            'phone_number' => $patron['phone_number'],
            'homeBranchID' => $patron['HomeBranchID'] !== null
                ? (int)$patron['HomeBranchID']
                : null,
            'homeBranchName' => $patron['HomeBranchName'],
            'expired' => $expired,
            'activeCheckouts' => $active,
            'checkoutLimit' => $checkoutLimit,
            'remainingCheckouts' => max(
                0,
                $checkoutLimit - $active
            ),
            'outstandingFines' => $fines,
            'eligible' => count($reasons) === 0,
            'eligibilityReasons' => $reasons
        ]
    ]);

} catch (Throwable $e) {
    error_log('findPatron: ' . $e->getMessage());

    respond([
        'ok' => false,
        'error' => 'Unable to retrieve patron information.'
    ], 500);
}
