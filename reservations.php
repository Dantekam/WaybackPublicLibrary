<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">
    <title>Wayback Public Library - Room Reservations</title>
    <link rel="stylesheet" href="style/style.css">
</head>
<body>

<header class="site-header">
    <h1>Wayback Public Library</h1>
    <h4>Community Room Reservations</h4>
    <?php require __DIR__ . '/includes/navigation.php'; ?>
</header>

<main class="page-container">

    <section class="lookup-card">
        <h2>Create Room Reservation</h2>

        <p>
            Reserve a community room for a library patron.
            Room capacity and availability will be verified
            before the reservation is confirmed.
        </p>

        <form id="roomReservationForm">

            <div class="wpl-form-grid">

                <label>
                    Patron ID
                    <input type="number"
                           name="patronID"
                           id="roomPatronID"
                           min="1"
                           required>
                </label>

                <label>
                    Community Room
                    <select name="roomID"
                            id="roomSelect"
                            required>
                        <option value="">Select a room</option>
                    </select>
                </label>

                <label>
                    Event Name
                    <input type="text"
                           name="eventName"
                           maxlength="150"
                           required>
                </label>

                <label>
                    Expected Attendance
                    <input type="number"
                           name="expectedAttendance"
                           id="roomAttendance"
                           min="1"
                           required>
                </label>

                <label>
                    Start Date and Time
                    <input type="datetime-local"
                           name="startDateTime"
                           id="roomStart"
                           required>
                </label>

                <label>
                    End Date and Time
                    <input type="datetime-local"
                           name="endDateTime"
                           id="roomEnd"
                           required>
                </label>

            </div>

            <p id="roomCapacityMessage"></p>

            <button type="submit"
                    id="createRoomReservation">
                Create Reservation
            </button>

        </form>

        <p id="roomCreateMessage"
           class="operation-message"
           role="status"
           hidden></p>

    </section>

    <section class="lookup-card">
        <h2>Manage Room Reservations</h2>

        <div class="wpl-form-grid">

            <label>
                Search Reservations
                <input type="search"
                       id="roomSearch"
                       placeholder="Patron, event, branch or ID">
            </label>

            <label>
                Branch
                <select id="roomBranchFilter">
                    <option value="">All branches</option>
                </select>
            </label>

            <label>
                Reservation Status
                <select id="roomStatusFilter">
                    <option value="">All reservations</option>
                    <option value="Upcoming">Upcoming</option>
                    <option value="In Progress">In progress</option>
                    <option value="Completed">Completed</option>
                    <option value="Cancelled">Cancelled</option>
                </select>
            </label>

        </div>

        <button type="button"
                id="refreshRoomReservations">
            Refresh Reservations
        </button>

        <p id="roomManageMessage"
           class="operation-message"
           role="status"
           hidden></p>

        <div class="table-container">
            <table>
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Patron</th>
                        <th>Branch / Room</th>
                        <th>Event</th>
                        <th>Attendance</th>
                        <th>Start</th>
                        <th>End</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>

                <tbody id="roomReservationRows"></tbody>
            </table>
        </div>

    </section>

</main>

<script src="js/roomReservations.js?v=20261130-1" defer></script>

<footer class="site-footer" aria-hidden="true"></footer>

</body>
</html>