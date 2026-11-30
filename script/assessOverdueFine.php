<?php

function assessOverdueFine(
    PDO $pdo,
    array $loan,
    int $days,
    float $rate
): float {
    $periodAmount = round($days * $rate, 2);

    if ($periodAmount <= 0) {
        return 0.0;
    }

    $stmt = $pdo->prepare(
        'SELECT OverdueFineBaseline
         FROM CheckOut
         WHERE CheckOutID = ?
         FOR UPDATE'
    );

    $stmt->execute([$loan['CheckOutID']]);

    $baseline = $stmt->fetchColumn();

    if ($baseline === false) {
        throw new RuntimeException(
            'Checkout not found during fine assessment.'
        );
    }

    $amount = round(
        (float)$baseline + $periodAmount,
        2
    );

    $stmt = $pdo->prepare(
        'SELECT FineID, Amount, AmountPaid
         FROM Fine
         WHERE OverdueChargeKey = ?
         FOR UPDATE'
    );

    $stmt->execute([$loan['CheckOutID']]);

    $fine = $stmt->fetch();

    if ($fine) {
        $amount = max(
            $amount,
            (float)$fine['Amount']
        );

        $paid = (float)$fine['AmountPaid'];

        $stmt = $pdo->prepare(
            'UPDATE Fine
             SET Amount = ?,
                 Status = ?
             WHERE FineID = ?'
        );

        $stmt->execute([
            $amount,
            $amount > $paid
                ? 'Outstanding'
                : 'Resolved',
            $fine['FineID']
        ]);

    } else {
        $stmt = $pdo->prepare(
            'INSERT INTO Fine
                (PatronID,
                 CheckOutID,
                 Amount,
                 AmountPaid,
                 Status,
                 OverdueChargeKey)
             VALUES (?, ?, ?, 0, ?, ?)'
        );

        $stmt->execute([
            $loan['PatronID'],
            $loan['CheckOutID'],
            $amount,
            'Outstanding',
            $loan['CheckOutID']
        ]);
    }

    return $amount;
}