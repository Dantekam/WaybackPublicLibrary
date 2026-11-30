(() => {
    'use strict';

    const $ = id => document.getElementById(id);

    const form = $('roomReservationForm');
    const roomSelect = $('roomSelect');
    const branchFilter = $('roomBranchFilter');
    const statusFilter = $('roomStatusFilter');
    const search = $('roomSearch');
    const rows = $('roomReservationRows');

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
                `${room.BranchName} — ${room.RoomName} (${room.Capacity} people)`
            );

            branches.set(
                room.BranchID,
                room.BranchName
            );
        });

        for (const [id, name] of branches) {
            option(branchFilter, id, name);
        }

        roomSelect.value = selectedRoom;
        branchFilter.value = selectedBranch;

        updateCapacity();
    }

    function updateCapacity() {
        const room = rooms.find(
            item => String(item.RoomID) === roomSelect.value
        );

        const attendance = $('roomAttendance');

        if (!room) {
            $('roomCapacityMessage').textContent = '';
            attendance.removeAttribute('max');
            return;
        }

        attendance.max = room.Capacity;

        $('roomCapacityMessage').textContent =
            `Maximum room capacity: ${room.Capacity} people.`;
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

            rooms = data.rooms;
            reservations = data.reservations;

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
    });

    load();
})();