
(() => {
    'use strict';

    const $ = id => document.getElementById(id);

    const form = $('roomReservationForm');
    const roomSelect = $('roomSelect');
    const branchFilter = $('roomBranchFilter');
    const statusFilter = $('roomStatusFilter');
    const search = $('roomSearch');
    const rows = $('roomReservationRows');

    // Proposed operating hours; confirm with client and PHP.
    const ROOM_OPEN_TIME = '09:00';
    const ROOM_CLOSE_TIME = '21:00';
    const MAX_ATTENDANCE = 15;

    let rooms = [];
    let reservations = [];
    let busy = false;

    async function request(options = {}) {
        const response = await fetch(
            'script/roomReservations.php',
            {
                cache: 'no-store',
                ...options
            }
        );

        const data = await response.json();

        if (!response.ok || !data.ok) {
            throw new Error(
                data.error || 'Reservation operation failed.'
            );
        }

        return data;
    }

    function message(id, text = '', error = false) {
        const element = $(id);

        element.textContent = text;
        element.hidden = !text;

        element.classList.toggle('error', error);
        element.classList.toggle('success', !error);
    }

    function option(select, value, label) {
        const element = document.createElement('option');

        element.value = value;
        element.textContent = label;

        select.appendChild(element);
    }

    function renderRooms() {
        const selectedRoom = roomSelect.value;
        const selectedBranch = branchFilter.value;

        roomSelect.replaceChildren();
        branchFilter.replaceChildren();

        option(roomSelect, '', 'Select a room');
        option(branchFilter, '', 'All branches');

        const branches = new Map();

        rooms.forEach(room => {
            option(
                roomSelect,
                room.RoomID,
                `${room.BranchName} — ${room.RoomName} (${Math.min(Number(room.Capacity), MAX_ATTENDANCE)} people)`
            );

            branches.set(
                room.BranchID,
                room.BranchName
            );
        });

        for (const [id, name] of branches) {
            option(branchFilter, id, name);
        }

        if ([...roomSelect.options].some(item => item.value === selectedRoom)) {
            roomSelect.value = selectedRoom;
        }

        if ([...branchFilter.options].some(item => item.value === selectedBranch)) {
            branchFilter.value = selectedBranch;
        }

        updateCapacity();
    }

    function updateCapacity() {
        const room = rooms.find(
            item => String(item.RoomID) === roomSelect.value
        );

        const attendance = $('roomAttendance');
        const capacityMessage = $('roomCapacityMessage');
        attendance.min = 1;

        if (!room) {
            attendance.max = MAX_ATTENDANCE;
            capacityMessage.textContent =
                'Proposed operating hours: 9:00 AM–9:00 PM (pending confirmation).';
            return;
        }

        const capacity = Math.min(Number(room.Capacity), MAX_ATTENDANCE);
        attendance.max = capacity;

        capacityMessage.textContent =
            `Maximum capacity: ${capacity} people. Proposed hours: ` +
            '9:00 AM–9:00 PM (pending confirmation).';
    }

    function validateReservation(data) {
        const patronID = String(data.get('patronID') || '').trim();
        const roomID = String(data.get('roomID') || '').trim();
        const eventName = String(data.get('eventName') || '').trim();
        const attendanceText = String(data.get('expectedAttendance') || '').trim();
        const attendance = Number(attendanceText);
        const start = String(data.get('startDateTime') || '');
        const end = String(data.get('endDateTime') || '');

        if (!/^\d+$/.test(patronID) || Number(patronID) <= 0) {
            return 'Enter a valid patron ID.';
        }

        const room = rooms.find(item => String(item.RoomID) === roomID);

        if (!room) {
            return 'Select a valid community room.';
        }

        if (!eventName || eventName.length > 150) {
            return 'Enter an event name of up to 150 characters.';
        }

        const allowedCapacity = Math.min(
            Number(room.Capacity),
            MAX_ATTENDANCE
        );

        if (
            !attendanceText ||
            !Number.isInteger(attendance) ||
            attendance < 1 ||
            attendance > allowedCapacity
        ) {
            return `Expected attendance must be between 1 and ${allowedCapacity}.`;
        }

        const dateTimePattern = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/;

        if (
            !dateTimePattern.test(start) ||
            !dateTimePattern.test(end) ||
            Number.isNaN(new Date(start).getTime()) ||
            Number.isNaN(new Date(end).getTime())
        ) {
            return 'Enter valid reservation start and end dates.';
        }

        if (start >= end) {
            return 'End time must be after the start time.';
        }

        if (start.slice(0, 10) !== end.slice(0, 10)) {
            return 'Reservations must begin and end on the same day.';
        }

        // Server remains authoritative for eligibility, overlaps,
        // room capacity, dates, and operating hours.
        if (
            start.slice(11, 16) < ROOM_OPEN_TIME ||
            end.slice(11, 16) > ROOM_CLOSE_TIME
        ) {
            return 'Reservations must occur between 9:00 AM and 9:00 PM ' +
                '(proposed hours pending client confirmation).';
        }

        if (new Date(start).getTime() <= Date.now()) {
            return 'Reservation start time must be in the future.';
        }

        return null;
    }

    function formatDate(value) {
        if (!value) return '--';

        const date = new Date(
            value.replace(' ', 'T')
        );

        return Number.isNaN(date.getTime())
            ? value
            : date.toLocaleString([], {
                year: 'numeric',
                month: 'short',
                day: 'numeric',
                hour: 'numeric',
                minute: '2-digit'
            });
    }

    function cell(row, value) {
        const element = document.createElement('td');

        element.textContent = value ?? '--';

        row.appendChild(element);

        return element;
    }

    function renderReservations() {
        rows.replaceChildren();

        const query = search.value.trim().toLowerCase();

        const filtered = reservations.filter(item => {
            const matchesSearch = [
                item.reservationID,
                item.patronID,
                item.patronName,
                item.eventName,
                item.branchName,
                item.roomName
            ].join(' ').toLowerCase().includes(query);

            const matchesBranch =
                !branchFilter.value ||
                String(item.branchID) === branchFilter.value;

            const matchesStatus =
                !statusFilter.value ||
                item.status === statusFilter.value;

            return matchesSearch &&
                matchesBranch &&
                matchesStatus;
        });

        if (!filtered.length) {
            const row = document.createElement('tr');

            const element = cell(
                row,
                'No matching room reservations.'
            );

            element.colSpan = 9;

            rows.appendChild(row);
            return;
        }

        filtered.forEach(item => {
            const row = document.createElement('tr');

            cell(row, item.reservationID);

            cell(
                row,
                `${item.patronName || 'Unknown'} (#${item.patronID})`
            );

            cell(
                row,
                `${item.branchName || '--'} / ${item.roomName || '--'}`
            );

            cell(row, item.eventName);

            cell(
                row,
                `${item.attendance} / ${item.capacity}`
            );

            cell(row, formatDate(item.startDateTime));
            cell(row, formatDate(item.endDateTime));
            cell(row, item.status);

            const action = cell(row, '');

            if (item.status === 'Upcoming') {
                const button = document.createElement('button');

                button.type = 'button';
                button.textContent = 'Cancel';
                button.disabled = busy;

                button.addEventListener('click', async () => {
                    if (busy) return;

                    if (button.dataset.confirming !== 'true') {
                        button.dataset.confirming = 'true';
                        button.textContent = 'Confirm cancellation';
                        button.classList.add('confirm-action');

                        setTimeout(() => {
                            if (button.dataset.confirming === 'true') {
                                button.dataset.confirming = 'false';
                                button.textContent = 'Cancel';

                                button.classList.remove(
                                    'confirm-action'
                                );
                            }
                        }, 8000);

                        return;
                    }

                    busy = true;
                    button.disabled = true;

                    try {
                        const data = await request({
                            method: 'POST',
                            body: new URLSearchParams({
                                action: 'cancel',
                                reservationID: item.reservationID
                            })
                        });

                        message(
                            'roomManageMessage',
                            data.message
                        );

                        await load();

                    } catch (error) {
                        message(
                            'roomManageMessage',
                            error.message,
                            true
                        );

                    } finally {
                        busy = false;
                        renderReservations();
                    }
                });

                action.appendChild(button);

            } else {
                action.textContent = '--';
            }

            rows.appendChild(row);
        });
    }

    async function load() {
        try {
            const data = await request();

            rooms = Array.isArray(data.rooms) ? data.rooms : [];
            reservations = Array.isArray(data.reservations)
                ? data.reservations
                : [];

            renderRooms();
            renderReservations();

        } catch (error) {
            message(
                'roomManageMessage',
                error.message,
                true
            );
        }
    }

    form.addEventListener('submit', async event => {
        event.preventDefault();

        if (busy) return;

        const data = new FormData(form);
        const validationError = validateReservation(data);

        if (validationError) {
            message('roomCreateMessage', validationError, true);
            return;
        }

        data.set('action', 'create');

        const button = $('createRoomReservation');

        busy = true;
        button.disabled = true;
        button.textContent = 'Creating...';

        message('roomCreateMessage');

        try {
            const result = await request({
                method: 'POST',
                body: data
            });

            message(
                'roomCreateMessage',
                result.message
            );

            form.reset();
            updateCapacity();

            await load();

        } catch (error) {
            message(
                'roomCreateMessage',
                error.message,
                true
            );

        } finally {
            busy = false;
            button.disabled = false;
            button.textContent = 'Create Reservation';

            renderReservations();
        }
    });

    roomSelect.addEventListener(
        'change',
        updateCapacity
    );

    search.addEventListener(
        'input',
        renderReservations
    );

    branchFilter.addEventListener(
        'change',
        renderReservations
    );

    statusFilter.addEventListener(
        'change',
        renderReservations
    );

    $('refreshRoomReservations').addEventListener(
        'click',
        () => {
            if (!busy) load();
        }
    );

    $('roomStart').addEventListener('change', () => {
        $('roomEnd').min = $('roomStart').value;

        if (
            $('roomEnd').value &&
            $('roomEnd').value < $('roomStart').value
        ) {
            $('roomEnd').value = '';
        }
    });

    load();
})();
