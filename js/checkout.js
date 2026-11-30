(() => {
    'use strict';

    const $ = id => document.getElementById(id);

    const queue = new Map();

    let patron = null;
    let busy = false;
    let patronRequest = 0;
    let itemRequest = 0;

    const patronForm = $('patronForm');
    const itemForm = $('itemForm');
    const recordButton = $('recordCheckout');
    const confirmButton = $('confirmCheckout');

    async function request(url, options = {}) {
        const response = await fetch(url, {
            cache: 'no-store',
            ...options
        });

        const data = await response.json();

        if (!response.ok || !data.ok) {
            throw new Error(data.error || 'Operation failed.');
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

    function field(name, value) {
        const element = $('patronResult')
            .querySelector(`[data-field="${name}"]`);

        if (element) {
            element.textContent = value ?? '--';
        }
    }

    function addRow(body, values) {
        const row = document.createElement('tr');

        values.forEach(value => {
            const cell = document.createElement('td');

            cell.textContent = value ?? '--';

            row.appendChild(cell);
        });

        body.appendChild(row);

        return row;
    }

    function emptyRow(body, count, text) {
        body.replaceChildren();

        const row = addRow(body, [text]);

        row.firstChild.colSpan = count;
    }

    function hideConfirmation() {
        $('checkoutConfirmation').hidden = true;
    }

    function renderPatron() {
        $('patronResult').hidden = !patron;

        if (!patron) return;

        field('name', patron.name);
        field('expiration', patron.expiration);
        field('email', patron.email);
        field('phone_number', patron.phone_number);

        field(
            'activeCheckouts',
            `${patron.activeCheckouts} / 20`
        );

        field(
            'outstandingFines',
            `$${Number(patron.outstandingFines).toFixed(2)}`
        );

        field(
            'eligibility',
            patron.eligible
                ? 'Eligible'
                : (patron.eligibilityReasons || []).join(', ')
        );
    }

    function renderQueue() {
        const body = $('checkoutQueue');

        body.replaceChildren();

        $('selectedPatron').textContent =
            patron ? patron.name : 'None';

        const active = patron
            ? Number(patron.activeCheckouts)
            : 0;

        const total = active + queue.size;

        $('checkoutCapacity').textContent = patron
            ? `${active} active + ${queue.size} queued = ${total} / 20 items`
            : 'Select a patron to begin.';

        if (queue.size === 0) {
            emptyRow(body, 6, 'No items in the checkout queue.');
        }

        for (const [id, item] of queue) {
            const row = addRow(body, [
                id,
                item.title,
                item.author,
                item.itemType,
                item.branchName || item.branchID
            ]);

            const cell = document.createElement('td');
            const button = document.createElement('button');

            button.type = 'button';
            button.title = 'Remove item';
            button.setAttribute(
                'aria-label',
                `Remove ${item.title}`
            );

            button.textContent = '🗑';
            button.disabled = busy;

            button.addEventListener('click', () => {
                queue.delete(id);
                hideConfirmation();
                renderQueue();
            });

            cell.appendChild(button);
            row.appendChild(cell);
        }

        $('clearQueue').disabled =
            busy || queue.size === 0;

        recordButton.disabled =
            busy ||
            !patron ||
            !patron.eligible ||
            queue.size === 0 ||
            total > 20;

        confirmButton.disabled = recordButton.disabled;

        if (patron && total > 20) {
            message(
                'checkoutMessage',
                `Checkout limit exceeded. Remove ${total - 20} item(s).`,
                true
            );
        } else {
            message('checkoutMessage');
        }
    }

    async function loadCheckouts(id) {
        const body = $('checkoutsBody');

        try {
            const data = await request(
                'script/getPatronCheckouts.php?patronID=' +
                encodeURIComponent(id)
            );

            if (!patron ||
                Number(patron.patronID) !== Number(id)) {
                return;
            }

            body.replaceChildren();

            if (!data.checkouts.length) {
                emptyRow(body, 10, 'No active checkouts.');
                return;
            }

            data.checkouts.forEach(item => {
                addRow(body, [
                    item.checkoutID,
                    item.patron,
                    item.title,
                    item.author,
                    item.itemCopyID,
                    item.itemType,
                    item.homeBranch,
                    item.checkoutDate,
                    item.dueDate,
                    item.renewalCount
                ]);
            });

        } catch (error) {
            emptyRow(body, 10, error.message);
        }
    }

    patronForm.addEventListener('submit', async event => {
        event.preventDefault();

        if (busy) return;

        const token = ++patronRequest;

        ++itemRequest;

        patron = null;
        queue.clear();

        hideConfirmation();
        renderPatron();
        renderQueue();

        $('checkoutReceipt').hidden = true;

        message('patronLookupMessage');
        message('itemLookupMessage');

        emptyRow(
            $('checkoutsBody'),
            10,
            'Loading patron checkouts...'
        );

        try {
            const data = await request(
                'script/findPatron.php?patronID=' +
                encodeURIComponent($('patronID').value)
            );

            if (token !== patronRequest) return;

            patron = data.patron;

            renderPatron();
            renderQueue();

            await loadCheckouts(patron.patronID);

            $('itemCopyID').focus();

        } catch (error) {
            if (token !== patronRequest) return;

            message(
                'patronLookupMessage',
                error.message,
                true
            );

            emptyRow(
                $('checkoutsBody'),
                10,
                'No patron selected.'
            );
        }
    });

    itemForm.addEventListener('submit', async event => {
        event.preventDefault();

        if (busy) return;

        if (!patron) {
            message(
                'itemLookupMessage',
                'Select a patron first.',
                true
            );

            return;
        }

        const token = ++itemRequest;
        const id = Number($('itemCopyID').value);

        if (queue.has(id)) {
            message(
                'itemLookupMessage',
                'This item is already in the queue.',
                true
            );

            return;
        }

        if (queue.size >= 20) {
            message(
                'itemLookupMessage',
                'The queue cannot contain more than 20 items.',
                true
            );

            return;
        }

        try {
            const data = await request(
                'script/findItem.php?itemCopyID=' +
                encodeURIComponent(id)
            );

            if (token !== itemRequest || busy) return;

            const item = data.item;

            if (!item.available ||
                item.routingStatus !== 'NotApplicable') {
                throw new Error(
                    'This item is not available for checkout.'
                );
            }

            queue.set(Number(item.itemCopyID), item);

            hideConfirmation();
            renderQueue();

            message(
                'itemLookupMessage',
                `${item.title} added to the queue.`
            );

            itemForm.reset();
            $('itemCopyID').focus();

        } catch (error) {
            if (token !== itemRequest) return;

            message(
                'itemLookupMessage',
                error.message,
                true
            );
        }
    });

    $('clearQueue').addEventListener('click', () => {
        ++itemRequest;

        queue.clear();

        hideConfirmation();
        renderQueue();

        message('itemLookupMessage');
    });

    recordButton.addEventListener('click', () => {
        if (recordButton.disabled) return;

        $('confirmationText').textContent =
            `Check out ${queue.size} item(s) to ${patron.name}?`;

        $('checkoutConfirmation').hidden = false;
    });

    $('cancelCheckout').addEventListener(
        'click',
        hideConfirmation
    );

    confirmButton.addEventListener('click', async () => {
        if (busy || confirmButton.disabled) return;

        busy = true;

        ++itemRequest;

        const patronID = patron.patronID;
        const data = new FormData();

        data.append('patronID', patronID);

        for (const id of queue.keys()) {
            data.append('itemCopyIDs[]', id);
        }

        patronForm.querySelectorAll('input, button')
            .forEach(el => el.disabled = true);

        itemForm.querySelectorAll('input, button')
            .forEach(el => el.disabled = true);

        renderQueue();

        let completed = false;

        try {
            const result = await request(
                'script/recordCheckout.php',
                {
                    method: 'POST',
                    body: data
                }
            );

            completed = true;

            queue.clear();
            hideConfirmation();

            patron.activeCheckouts =
                result.activeCheckouts;

            patron.eligible =
                patron.activeCheckouts < 20 &&
                !patron.expired &&
                Number(patron.outstandingFines) === 0;

            if (patron.activeCheckouts >= 20) {
                patron.eligibilityReasons = [
                    '20-item limit reached'
                ];
            }

            const body = $('receiptRows');

            body.replaceChildren();

            result.checkouts.forEach(item => {
                addRow(body, [
                    item.checkoutID,
                    item.itemCopyID,
                    item.title,
                    item.checkoutDate,
                    item.dueDate
                ]);
            });

            $('checkoutReceipt').hidden = false;

            renderPatron();

            await loadCheckouts(patronID);

            busy = false;

            renderQueue();

            message('checkoutMessage', result.message);

        } catch (error) {
            busy = false;

            hideConfirmation();
            renderQueue();

            message(
                'checkoutMessage',
                completed
                    ? 'Checkout saved. Refresh the patron information.'
                    : error.message +
                      ' Verify current checkouts before retrying.',
                true
            );

        } finally {
            busy = false;

            patronForm.querySelectorAll('input, button')
                .forEach(el => el.disabled = false);

            itemForm.querySelectorAll('input, button')
                .forEach(el => el.disabled = false);
        }
    });

    renderQueue();

    emptyRow(
        $('checkoutsBody'),
        10,
        'Search for a patron to view current checkouts.'
    );
})();