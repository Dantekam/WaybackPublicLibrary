(() => {
    'use strict';

    const renewBtn = document.getElementById('renew-membership-btn');
    const statusEl = document.getElementById('patron-action-message');

    function localToday() {
        const date = new Date();

        const year = date.getFullYear();

        const month = String(
            date.getMonth() + 1
        ).padStart(2, '0');

        const day = String(
            date.getDate()
        ).padStart(2, '0');

        return `${year}-${month}-${day}`;
    }

    function setStatus(text, error = false) {
        if (!statusEl) return;

        statusEl.textContent = text;

        statusEl.classList.toggle(
            'is-error',
            error
        );
    }

    if (renewBtn) {
        const lastRenewedOn =
            renewBtn.dataset.lastRenewedOn || '';

        const patronId =
            renewBtn.dataset.patronId || '';

        renewBtn.addEventListener('click', async () => {
            if (lastRenewedOn === localToday()) {
                setStatus(
                    'Membership already renewed today. No changes made.'
                );

                return;
            }

            if (!patronId) {
                setStatus('Missing patron ID.', true);
                return;
            }

            renewBtn.disabled = true;

            setStatus('Renewing membership…');

            try {
                const response = await fetch(
                    'process-patron-action.php',
                    {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            'Content-Type': 'application/json'
                        },
                        body: JSON.stringify({
                            action: 'renew_membership',
                            patron_id: Number(patronId),
                            months: 24
                        })
                    }
                );

                const data = await response.json();

                if (!response.ok || !data.ok) {
                    throw new Error(
                        data.error || 'Membership renewal failed.'
                    );
                }

                if (data.already_renewed) {
                    setStatus(
                        'Membership already renewed today. No changes made.'
                    );
                } else {
                    setStatus(
                        `Membership now expires ${data.new_expiration}.`
                    );

                    setTimeout(() => {
                        window.location.reload();
                    }, 1000);

                    return;
                }

            } catch (error) {
                setStatus(error.message, true);
            }

            renewBtn.disabled = false;
        });
    }

    const panel = document.getElementById('patron-circulation');

    if (!panel) return;

    const message = document.getElementById(
        'patron-circulation-message'
    );

    const form = document.getElementById(
        'patron-reservation-form'
    );

    let busy = false;

    function showMessage(text, error = false) {
        if (!message) return;

        message.textContent = text;

        message.classList.toggle(
            'is-error',
            error
        );
    }

    function reloadPatron() {
        location.assign(
            'patron.php?q=' +
            encodeURIComponent(panel.dataset.patronId)
        );
    }

    async function run(url, data, button) {
        if (busy) return;

        busy = true;
        button.disabled = true;

        showMessage('Processing…');

        try {
            const response = await fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                body: data
            });

            const result = await response.json();

            if (!response.ok || !result.ok) {
                const errorMessage =
                    result.error || 'Operation failed.';

                showMessage(errorMessage, true);

                if (
                    url === 'script/renewItem.php' &&
                    errorMessage.startsWith(
                        'Overdue item cannot be renewed.'
                    )
                ) {
                    sessionStorage.setItem(
                        'patron-circulation-notice-' +
                        panel.dataset.patronId,
                        errorMessage
                    );

                    reloadPatron();

                    return;
                }

                throw new Error(errorMessage);
            }

            showMessage(
                result.message || 'Completed.'
            );

            setTimeout(reloadPatron, 800);

        } catch (error) {
            showMessage(error.message, true);

            busy = false;
            button.disabled = false;
        }
    }

    const noticeKey =
        'patron-circulation-notice-' +
        panel.dataset.patronId;

    const savedNotice =
        sessionStorage.getItem(noticeKey);

    if (savedNotice) {
        showMessage(savedNotice, true);
        sessionStorage.removeItem(noticeKey);
    }

    document.querySelectorAll('[data-renew-copy]')
        .forEach(button => {
            button.addEventListener('click', () => {
                run(
                    'script/renewItem.php',
                    new URLSearchParams({
                        itemCopyID: button.dataset.renewCopy,
                        patronID: panel.dataset.patronId
                    }),
                    button
                );
            });
        });

    panel.querySelectorAll('[data-cancel-hold]')
        .forEach(button => {
            button.addEventListener('click', () => {
                if (!confirm('Cancel this reservation?')) {
                    return;
                }

                run(
                    'script/reservations.php',
                    new URLSearchParams({
                        action: 'cancel',
                        reservationID: button.dataset.cancelHold
                    }),
                    button
                );
            });
        });

    if (form) {
        form.addEventListener('submit', event => {
            event.preventDefault();

            const data = new FormData(form);

            data.set('action', 'create');

            run(
                'script/reservations.php',
                data,
                form.querySelector('button[type="submit"]')
            );
        });
    }
})();