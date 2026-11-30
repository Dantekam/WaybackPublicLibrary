
(() => {
    'use strict';

    const $ = id => document.getElementById(id);

    const lookup = $('checkinLookupForm');
    const form = $('checkinForm');
    const branch = $('returnBranchID');

    if (!lookup || !form || !branch) return;

    const queue = new Map();

    let busy = false;
    let pending = null;
    let preferredBranch = null;
    let branchesLoaded = false;

    branch.required = true;

    const list = document.createElement('div');

    form.before(list);

    // Display dates in MM/DD/YYYY format without changing
    // the original database values.
    function formatDate(value) {
        if (!value) return '--';

        const match = String(value).match(
            /^(\d{4})-(\d{2})-(\d{2})/
        );

        if (!match) return value;

        const [, year, month, day] = match;

        return `${month}/${day}/${year}`;
    }

    function field(key, value) {
        document.querySelectorAll(`[data-field="${key}"]`)
            .forEach(element => {
                element.textContent = value ?? '--';
            });
    }

    function message(text, error = false) {
        const element = $('checkinMessage');

        element.textContent = text;
        element.className =
            'operation-message ' + (error ? 'error' : 'success');

        element.hidden = !text;
    }

    function cancel() {
        pending = null;
        $('checkinConfirmation').hidden = true;
    }

    // Automatically select the first patron's home branch.
    // Staff may still choose another return location.
    function selectDefaultBranch() {
        if (!branchesLoaded || !preferredBranch || branch.value) {
            return;
        }

        const matchingBranch = [...branch.options].find(
            option => option.value === String(preferredBranch)
        );

        if (matchingBranch) {
            branch.value = matchingBranch.value;
        }
    }

    function render() {
        list.replaceChildren();

        const heading = document.createElement('h3');

        heading.textContent = `Return queue (${queue.size})`;

        list.append(heading);

        for (const [id, item] of queue) {
            const row = document.createElement('p');
            const remove = document.createElement('button');

            row.textContent =
                `#${id} — ${item.title} (${item.activeCheckout.patronName}) `;

            remove.type = 'button';
            remove.textContent = '🗑';
            remove.disabled = busy;

            remove.setAttribute(
                'aria-label',
                `Remove copy ${id}`
            );

            remove.onclick = () => {
                if (busy) return;

                queue.delete(id);

                if (!queue.size) {
                    preferredBranch = null;
                    branch.value = '';
                }

                cancel();
                render();
            };

            row.append(remove);
            list.append(row);
        }

        $('checkinLibraryItem').disabled =
            busy || !queue.size || !branch.value;

        $('findCheckinItem').disabled = busy;
    }

    async function api(url, options = {}) {
        const response = await fetch(url, {
            cache: 'no-store',
            ...options
        });

        const data = await response.json();

        if (!response.ok || !data.ok) {
            throw new Error(
                data.error || 'Request failed.'
            );
        }

        return data;
    }

    lookup.addEventListener('submit', async event => {
        event.preventDefault();

        if (busy) return;

        cancel();

        busy = true;

        render();

        try {
            const input = lookup.elements.namedItem('itemCopyID');

            const { item } = await api(
                'script/findItem.php?itemCopyID=' +
                encodeURIComponent(input.value)
            );

            for (const key of [
                'author',
                'title',
                'itemCopyID',
                'itemType',
                'status'
            ]) {
                field(key, item[key]);
            }

            field('branchName', item.homeBranchName);
            field('patronName', item.activeCheckout?.patronName);

            field(
                'dueDate',
                formatDate(item.activeCheckout?.dueDate)
            );

            if (!item.activeCheckout ||
                item.status !== 'CheckedOut') {
                throw new Error('No valid active checkout.');
            }

            const id = String(item.itemCopyID);

            if (queue.has(id)) {
                throw new Error('Copy already queued.');
            }

            if (queue.size >= 100) {
                throw new Error('Return queue limit reached.');
            }

            // Default to the patron's home branch for the
            // first item in the return queue.
            if (!queue.size) {
                preferredBranch =
                    item.activeCheckout.patronHomeBranchID ?? null;

                selectDefaultBranch();
            }

            queue.set(id, item);

            input.value = '';
            input.focus();

            if (!branch.value) {
                message(
                    'Item added to return queue. Please select a return branch.'
                );
            } else {
                message('Item added to return queue.');
            }

        } catch (error) {
            message(error.message, true);

        } finally {
            busy = false;
            render();
        }
    });

    form.addEventListener('submit', event => {
        event.preventDefault();

        if (busy || !queue.size) {
            return;
        }

        if (!branch.value) {
            message(
                'Please select a valid return branch.',
                true
            );

            branch.focus();
            return;
        }

        pending = {
            ids: [...queue.keys()],
            branch: branch.value
        };

        $('checkinConfirmationText').textContent =
            `Return ${queue.size} item(s) at ` +
            `${branch.selectedOptions[0].textContent}?`;

        $('checkinConfirmation').hidden = false;
    });

    $('cancelCheckinBtn').onclick = cancel;

    branch.onchange = () => {
        cancel();
        render();
    };

    $('confirmCheckinBtn').onclick = async () => {
        if (busy || !pending) return;

        const request = pending;

        cancel();

        busy = true;

        render();

        branch.disabled = true;

        try {
            const data = new FormData();

            request.ids.forEach(id => {
                data.append('itemCopyIDs[]', id);
            });

            data.append('returnBranchID', request.branch);

            const result = await api(
                'script/returnItem.php',
                {
                    method: 'POST',
                    body: data
                }
            );

            const returned = result.checkouts;

            queue.clear();

            preferredBranch = null;
            branch.value = '';

            field(
                'summaryCopyID',
                returned.map(r => r.itemCopyID).join(', ')
            );

            field(
                'summaryDueDate',
                returned.map(r =>
                    formatDate(r.dueDate)
                ).join(', ')
            );

            field(
                'summaryCheckinDate',
                formatDate(returned[0].returnDate)
            );

            field(
                'summaryDaysOverdue',
                returned.map(r =>
                    `#${r.itemCopyID}: ${r.daysOverdue}`
                ).join('; ')
            );

            field(
                'summaryFine',
                '$' + returned.reduce(
                    (total, r) => total + Number(r.fineAssessed),
                    0
                ).toFixed(2)
            );

            field(
                'summaryReturnBranch',
                returned[0].returnBranchName
            );

            field(
                'summaryRoutingInstruction',
                returned.map(r =>
                    `#${r.itemCopyID}: ${r.routingInstruction}`
                ).join(' ')
            );

            message(result.message);

        } catch (error) {
            message(error.message, true);

        } finally {
            busy = false;
            branch.disabled = false;
            render();
        }
    };

    $('unscannableMode').onchange = () => {
        $('findCheckinItem').textContent =
            $('unscannableMode').checked
                ? 'Find Manually Identified Item'
                : 'Find Item';
    };

    api('script/catalogData.php')
        .then(data => {
            for (const b of data.branches) {
                branch.add(
                    new Option(b.BranchName, b.BranchID)
                );
            }

            branchesLoaded = true;

            selectDefaultBranch();
            render();
        })
        .catch(error => {
            message(error.message, true);
        });

    render();
})();
