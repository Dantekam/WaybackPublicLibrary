<?php
header('Content-Type: application/json; charset=utf-8');

require __DIR__ . '/db_connect.php';

date_default_timezone_set('America/New_York');

const ROOM_MAX_ATTENDANCE = 15;
const ROOM_OPEN_TIME = '09:00';
const ROOM_CLOSE_TIME = '21:00';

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
        throw new DomainException(
            'A valid positive number is required.'
        );
    }

    return (int)$value;
}

function parseDateTime($value)
{
    if (!is_string($value)) {
        throw new DomainException('Invalid date or time.');
    }

    $date = DateTimeImmutable::createFromFormat(
        '!Y-m-d\TH:i',
        $value
    );

    if (!$date ||
        $date->format('Y-m-d\TH:i') !== $value) {
        throw new DomainException('Invalid date or time.');
    }

    return $date;
}

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $rooms = $pdo->query(
            'SELECT r.RoomID,
                    r.RoomName,
                    r.Capacity,
                    r.BranchID,
                    b.BranchName
             FROM ROOM r
             JOIN Branch b
                ON b.BranchID = r.BranchID
             ORDER BY b.BranchName, r.RoomName'
        )->fetchAll();

        $reservations = $pdo->query(
            "SELECT rr.RoomReservationID AS reservationID,
                    rr.RoomID AS roomID,
                    rr.PatronID AS patronID,
                    CONCAT(p.FirstName, ' ', p.LastName)
                        AS patronName,
                    rr.EventName AS eventName,
                    rr.ExpectedAttendance AS attendance,
                    rr.StartDateTime AS startDateTime,
                    rr.EndDateTime AS endDateTime,
                    rr.Status AS storedStatus,
                    r.RoomName AS roomName,
                    r.Capacity AS capacity,
                    r.BranchID AS branchID,
                    b.BranchName AS branchName,
                    CASE
                        WHEN rr.Status = 'Cancelled'
                            THEN 'Cancelled'
                        WHEN rr.Status = 'Confirmed'
                             AND rr.EndDateTime <= NOW()
                            THEN 'Completed'
                        WHEN rr.Status = 'Confirmed'
                             AND rr.StartDateTime <= NOW()
                            THEN 'In Progress'
                        WHEN rr.Status = 'Confirmed'
                            THEN 'Upcoming'
                        ELSE COALESCE(rr.Status, 'Unknown')
                    END AS status
             FROM Room_Reservation rr
             LEFT JOIN ROOM r
                ON r.RoomID = rr.RoomID
             LEFT JOIN Branch b
                ON b.BranchID = r.BranchID
             LEFT JOIN Patron p
                ON p.PatronID = rr.PatronID
             ORDER BY rr.StartDateTime DESC,
                      rr.RoomReservationID DESC"
        )->fetchAll();

        respond([
            'ok' => true,
            'rooms' => $rooms,
            'reservations' => $reservations
        ]);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        respond([
            'ok' => false,
            'error' => 'Unsupported request method.'
        ], 405);
    }

    $action = $_POST['action'] ?? '';

    if ($action === 'create') {
        $patronID = positiveID($_POST['patronID'] ?? '');
        $roomID = positiveID($_POST['roomID'] ?? '');

        $attendance = positiveID(
            $_POST['expectedAttendance'] ?? ''
        );

        $rawEvent = $_POST['eventName'] ?? '';

        if (!is_string($rawEvent)) {
            throw new DomainException('Invalid event name.');
        }

        $eventName = trim($rawEvent);

        if ($eventName === '' ||
            mb_strlen($eventName) > 150) {
            throw new DomainException(
                'Enter an event name of up to 150 characters.'
            );
        }

        $start = parseDateTime(
            $_POST['startDateTime'] ?? ''
        );

        $end = parseDateTime(
            $_POST['endDateTime'] ?? ''
        );

        if ($start <= new DateTimeImmutable('now')) {
            throw new DomainException(
                'The reservation must start in the future.'
            );
        }

        if ($end <= $start) {
            throw new DomainException(
                'End time must be after the start time.'
            );
        }
        
        if ($start->format('Y-m-d') !== $end->format('Y-m-d')) {
            throw new DomainException(
                'Reservations must begin and end on the same day.'
            );
        }
        
        if (
            $start->format('H:i') < ROOM_OPEN_TIME ||
            $end->format('H:i') > ROOM_CLOSE_TIME
        ) {
            throw new DomainException(
                'Room reservations must occur between 9:00 AM and 9:00 PM.'
            );
        }
        
        if ($attendance > ROOM_MAX_ATTENDANCE) {
            throw new DomainException(
                'Community rooms accommodate a maximum of 15 people.'
            );
        }

        $startValue = $start->format('Y-m-d H:i:s');
        $endValue = $end->format('Y-m-d H:i:s');

        $pdo->beginTransaction();

        $stmt = $pdo->prepare(
            'SELECT PatronID, MembershipExpiration
             FROM Patron
             WHERE PatronID = ?
             FOR UPDATE'
        );

        $stmt->execute([$patronID]);
        $patron = $stmt->fetch();

        if (!$patron) {
            throw new DomainException('Patron not found.');
        }

        if (!$patron['MembershipExpiration'] ||
            $patron['MembershipExpiration'] <
                $end->format('Y-m-d')) {
            throw new DomainException(
                'Patron membership must remain active through the event.'
            );
        }

        $stmt = $pdo->prepare(
            'SELECT RoomID, RoomName, Capacity, BranchID
             FROM ROOM
             WHERE RoomID = ?
             FOR UPDATE'
        );

        $stmt->execute([$roomID]);
        $room = $stmt->fetch();

        if (!$room || !$room['BranchID']) {
            throw new DomainException(
                'Selected room is not available.'
            );
        }

        if ((int)$room['Capacity'] <= 0) {
            throw new DomainException(
                'Room capacity has not been configured.'
            );
        }

        if ($attendance > (int)$room['Capacity']) {
            throw new DomainException(
                'Expected attendance exceeds the room capacity of ' .
                $room['Capacity'] . '.'
            );
        }

        $stmt = $pdo->prepare(
            "SELECT RoomReservationID
             FROM Room_Reservation
             WHERE RoomID = ?
               AND (Status IS NULL OR Status <> 'Cancelled')
               AND StartDateTime < ?
               AND EndDateTime > ?
             FOR UPDATE"
        );

        $stmt->execute([
            $roomID,
            $endValue,
            $startValue
        ]);

        if ($stmt->fetch()) {
            throw new DomainException(
                'This room is already reserved during the selected time.'
            );
        }

        $stmt = $pdo->prepare(
            'INSERT INTO Room_Reservation
                (RoomID, PatronID, EventName,
                 ExpectedAttendance, StartDateTime,
                 EndDateTime, Status)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );

        $stmt->execute([
            $roomID,
            $patronID,
            $eventName,
            $attendance,
            $startValue,
            $endValue,
            'Confirmed'
        ]);

        $reservationID = (int)$pdo->lastInsertId();

        $pdo->commit();

        respond([
            'ok' => true,
            'message' => 'Room reservation confirmed.',
            'reservationID' => $reservationID
        ]);
    }

    if ($action === 'cancel') {
        $reservationID = positiveID(
            $_POST['reservationID'] ?? ''
        );

        $pdo->beginTransaction();

        $stmt = $pdo->prepare(
            'SELECT RoomID
             FROM Room_Reservation
             WHERE RoomReservationID = ?'
        );

        $stmt->execute([$reservationID]);
        $roomID = $stmt->fetchColumn();

        if (!$roomID) {
            throw new DomainException(
                'Reservation not found.'
            );
        }

        $stmt = $pdo->prepare(
            'SELECT RoomID
             FROM ROOM
             WHERE RoomID = ?
             FOR UPDATE'
        );

        $stmt->execute([$roomID]);

        if (!$stmt->fetch()) {
            throw new DomainException('Room not found.');
        }

        $stmt = $pdo->prepare(
            "UPDATE Room_Reservation
             SET Status = 'Cancelled'
             WHERE RoomReservationID = ?
               AND Status = 'Confirmed'
               AND StartDateTime > NOW()"
        );

        $stmt->execute([$reservationID]);

        if ($stmt->rowCount() !== 1) {
            throw new DomainException(
                'Only upcoming confirmed reservations can be cancelled.'
            );
        }

        $pdo->commit();

        respond([
            'ok' => true,
            'message' => 'Room reservation cancelled.'
        ]);
    }

    throw new DomainException('Unknown reservation action.');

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

    error_log('roomReservations: ' . $e->getMessage());

    respond([
        'ok' => false,
        'error' => 'Unable to process room reservation.'
    ], 500);
}
