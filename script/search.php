<?php
/**
 * Search catalog items and patrons.
 *
 */
header('Content-Type: application/json; charset=utf-8');
require __DIR__ . '/db_connect.php';

function respond($data, $code = 200) {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function getStringParam($name, $default = '') {
    $value = $_GET[$name] ?? $default;
    return is_string($value) ? trim($value) : null;
}

function validPositiveId($value) {
    return is_string($value) && ctype_digit($value) && (int)$value > 0;
}

function spellingSuggestion(PDO $pdo, $table, $columns, $query) {
    if ($query === '' || strlen($query) < 4) {
        return null;
    }

    $select = implode(', ', $columns);
    $stmt = $pdo->query("SELECT $select FROM $table LIMIT 250");
    $best = null;
    $bestDistance = PHP_INT_MAX;
    $needle = strtolower($query);

    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $candidate = '';
        if ($table === 'ITEM') {
            $candidate = (string)($row['Title'] ?? '');
        } else {
            $candidate = trim(
                (string)($row['FirstName'] ?? '') . ' ' .
                (string)($row['LastName'] ?? '')
            );
        }

        if ($candidate === '') {
            continue;
        }

        $distance = levenshtein($needle, strtolower($candidate));
        $limit = max(2, (int)floor(strlen($needle) * 0.35));

        if ($distance < $bestDistance && $distance <= $limit) {
            $bestDistance = $distance;
            $best = $candidate;
        }
    }

    return $best;
}

try {
    $itemID = getStringParam('itemID');
    if ($itemID !== '') {
        if (!validPositiveId($itemID)) {
            respond(['ok' => false, 'error' => 'Please enter a valid numeric Item ID.'], 400);
        }

        $stmt = $pdo->prepare(
            'SELECT ic.ItemCopyID, ic.Status
             FROM Item_Copy ic
             WHERE ic.ItemID = ?
             ORDER BY ic.ItemCopyID ASC'
        );
        $stmt->execute([(int)$itemID]);
        $copies = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (!$copies) {
            respond(['ok' => false, 'error' => 'No copies found for this item.']);
        }

        respond([
            'ok' => true,
            'itemID' => (int)$itemID,
            'copies' => array_map(function ($copy) {
                return [
                    'itemCopyID' => (int)$copy['ItemCopyID'],
                    'status' => $copy['Status']
                ];
            }, $copies)
        ]);
    }

    $patronID = getStringParam('patronID');
    if ($patronID !== '') {
        if (!validPositiveId($patronID)) {
            respond(['ok' => false, 'error' => 'Please enter a valid numeric Patron ID.'], 400);
        }

        $stmt = $pdo->prepare(
            'SELECT PatronID, FirstName, LastName
             FROM Patron
             WHERE PatronID = ?'
        );
        $stmt->execute([(int)$patronID]);
        $patron = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$patron) {
            respond(['ok' => false, 'error' => 'Patron not found.']);
        }

        $stmt = $pdo->prepare(
            'SELECT co.ItemCopyID, co.DueDate, i.ItemID, i.Title
             FROM CheckOut co
             JOIN Item_Copy ic ON ic.ItemCopyID = co.ItemCopyID
             JOIN ITEM i ON i.ItemID = ic.ItemID
             WHERE co.PatronID = ?
               AND co.ReturnDate IS NULL
             ORDER BY co.DueDate ASC'
        );
        $stmt->execute([(int)$patronID]);
        $checkouts = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $stmt = $pdo->prepare(
            'SELECT COALESCE(SUM(GREATEST(
                COALESCE(Amount, 0) - COALESCE(AmountPaid, 0), 0
            )), 0)
             FROM Fine
             WHERE PatronID = ?'
        );
        $stmt->execute([(int)$patronID]);
        $fines = (float)$stmt->fetchColumn();

        respond([
            'ok' => true,
            'patron' => [
                'patronID' => (int)$patron['PatronID'],
                'name' => trim($patron['FirstName'] . ' ' . $patron['LastName']),
                'currentCheckouts' => array_map(function ($checkout) {
                    return [
                        'itemID' => (int)$checkout['ItemID'],
                        'itemCopyID' => (int)$checkout['ItemCopyID'],
                        'title' => $checkout['Title'],
                        'dueDate' => $checkout['DueDate']
                    ];
                }, $checkouts),
                'outstandingFines' => $fines
            ]
        ]);
    }

    $searchFor = getStringParam('searchFor', 'items');
    $query = getStringParam('q', '');
    if ($searchFor === null || $query === null) {
        respond(['ok' => false, 'error' => 'Search parameters must be text values.'], 400);
    }
    if (!in_array($searchFor, ['items', 'patrons'], true)) {
        respond(['ok' => false, 'error' => 'Search for must be items or patrons.'], 400);
    }
    if (strlen($query) > 100) {
        respond(['ok' => false, 'error' => 'Search text must be 100 characters or fewer.'], 400);
    }

    $like = '%' . $query . '%';

    if ($searchFor === 'items') {
        $type = getStringParam('type', 'any');
        $availability = getStringParam('availability', 'any');
        $sortBy = getStringParam('sortBy', 'title_asc');

        $where = [];
        $params = [];

        if ($query !== '') {
            $where[] = '(i.Title LIKE ? OR i.Author LIKE ? OR CAST(i.ItemID AS CHAR) LIKE ?)';
            array_push($params, $like, $like, $like);
        }
        if ($type !== '' && strtolower($type) !== 'any') {
            $where[] = 'i.ItemType = ?';
            $params[] = $type;
        }

        $having = '';
        if ($availability === 'available') {
            $having = ' HAVING availableCopies > 0';
        } elseif ($availability === 'unavailable') {
            $having = ' HAVING availableCopies = 0';
        } elseif (!in_array($availability, ['any', ''], true)) {
            respond(['ok' => false, 'error' => 'Invalid availability filter.'], 400);
        }

        $orderBy = [
            'title_asc' => 'i.Title ASC',
            'title_desc' => 'i.Title DESC',
            'author_asc' => 'i.Author ASC',
            'id_asc' => 'i.ItemID ASC',
            'id_desc' => 'i.ItemID DESC'
        ];
        if (!isset($orderBy[$sortBy])) {
            respond(['ok' => false, 'error' => 'Invalid item sort option.'], 400);
        }

        $sql = 'SELECT i.ItemID, i.Title, i.Author, i.ItemType,
                       COUNT(ic.ItemCopyID) AS totalCopies,
                       COALESCE(SUM(CASE WHEN ic.Status = ? THEN 1 ELSE 0 END), 0) AS availableCopies
                FROM ITEM i
                LEFT JOIN Item_Copy ic ON ic.ItemID = i.ItemID';
        array_unshift($params, 'Available');
        if ($where) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' GROUP BY i.ItemID, i.Title, i.Author, i.ItemType';
        $sql .= $having . ' ORDER BY ' . $orderBy[$sortBy] . ' LIMIT 100';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $suggestion = null;
        if (!$items && $query !== '') {
            $suggestion = spellingSuggestion($pdo, 'ITEM', ['Title'], $query);
        }

        respond([
            'ok' => true,
            'searchFor' => 'items',
            'query' => $query,
            'count' => count($items),
            'items' => array_map(function ($item) {
                return [
                    'itemID' => (int)$item['ItemID'],
                    'title' => $item['Title'],
                    'author' => $item['Author'],
                    'type' => $item['ItemType'],
                    'availableCopies' => (int)$item['availableCopies'],
                    'totalCopies' => (int)$item['totalCopies']
                ];
            }, $items),
            'message' => $items ? null : 'No items matched your search.',
            'suggestion' => $suggestion
        ]);
    }

    // Patron search
    $membership = getStringParam('membership', 'any');
    $finesFilter = getStringParam('fines', 'any');
    $sortBy = getStringParam('sortBy', 'last_name_asc');

    $where = [];
    $params = [];

    if ($query !== '') {
        $where[] = '(p.FirstName LIKE ? OR p.LastName LIKE ?
                     OR CONCAT(p.FirstName, " ", p.LastName) LIKE ?
                     OR CAST(p.PatronID AS CHAR) LIKE ?)';
        array_push($params, $like, $like, $like, $like);
    }

    if ($membership === 'active') {
        $where[] = 'p.MembershipExpiration >= CURDATE()';
    } elseif ($membership === 'expired') {
        $where[] = '(p.MembershipExpiration IS NULL OR p.MembershipExpiration < CURDATE())';
    } elseif (!in_array($membership, ['any', ''], true)) {
        respond(['ok' => false, 'error' => 'Invalid membership filter.'], 400);
    }

    if (!in_array($finesFilter, ['any', 'owing', 'none', ''], true)) {
        respond(['ok' => false, 'error' => 'Invalid fines filter.'], 400);
    }

    $orderBy = [
        'last_name_asc' => 'p.LastName ASC, p.FirstName ASC',
        'last_name_desc' => 'p.LastName DESC, p.FirstName DESC',
        'first_name_asc' => 'p.FirstName ASC, p.LastName ASC',
        'id_asc' => 'p.PatronID ASC',
        'id_desc' => 'p.PatronID DESC'
    ];
    if (!isset($orderBy[$sortBy])) {
        respond(['ok' => false, 'error' => 'Invalid patron sort option.'], 400);
    }

    $sql = 'SELECT p.PatronID, p.FirstName, p.LastName, p.MembershipExpiration,
                   COALESCE(f.outstandingFines, 0) AS outstandingFines,
                   COALESCE(c.activeCheckouts, 0) AS activeCheckouts
            FROM Patron p
            LEFT JOIN (
                SELECT PatronID,
                       SUM(GREATEST(COALESCE(Amount, 0) - COALESCE(AmountPaid, 0), 0)) AS outstandingFines
                FROM Fine
                GROUP BY PatronID
            ) f ON f.PatronID = p.PatronID
            LEFT JOIN (
                SELECT PatronID, COUNT(*) AS activeCheckouts
                FROM CheckOut
                WHERE ReturnDate IS NULL
                GROUP BY PatronID
            ) c ON c.PatronID = p.PatronID';

    if ($where) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    if ($finesFilter === 'owing') {
        $sql .= ($where ? ' AND ' : ' WHERE ') . 'COALESCE(f.outstandingFines, 0) > 0';
    } elseif ($finesFilter === 'none') {
        $sql .= ($where ? ' AND ' : ' WHERE ') . 'COALESCE(f.outstandingFines, 0) = 0';
    }
    $sql .= ' ORDER BY ' . $orderBy[$sortBy] . ' LIMIT 100';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $patrons = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $suggestion = null;
    if (!$patrons && $query !== '') {
        $suggestion = spellingSuggestion($pdo, 'Patron', ['FirstName', 'LastName'], $query);
    }

    respond([
        'ok' => true,
        'searchFor' => 'patrons',
        'query' => $query,
        'count' => count($patrons),
        'patrons' => array_map(function ($patron) {
            $expiration = $patron['MembershipExpiration'];
            return [
                'patronID' => (int)$patron['PatronID'],
                'name' => trim($patron['FirstName'] . ' ' . $patron['LastName']),
                'membership' => (!$expiration || $expiration < date('Y-m-d')) ? 'Expired' : 'Active',
                'outstandingFines' => (float)$patron['outstandingFines'],
                'activeCheckouts' => (int)$patron['activeCheckouts']
            ];
        }, $patrons),
        'message' => $patrons ? null : 'No patrons matched your search.',
        'suggestion' => $suggestion
    ]);

} catch (Throwable $e) {
    error_log('search: ' . $e->getMessage());
    respond([
        'ok' => false,
        'error' => 'Unable to search library records.'
    ], 500);
}
