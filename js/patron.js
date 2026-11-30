(() => {
    'use strict';

    const $ = id => document.getElementById(id);

    const renewBtn = $('renew-membership-btn');
    const statusEl = $('patron-action-message');

    function localToday() {
        const date = new Date();

        return [
            date.getFullYear(),
            String(date.getMonth() + 1).padStart(2, '0'),
            String(date.getDate()).padStart(2, '0')
        ].join('-');
    }

    function setStatus(text, error = false) {
        if (!statusEl) return;

        statusEl.textContent = text;
        statusEl.classList.toggle('is-error', error);
    }

    function confirmAction(button, label, callback) {
        if (button.dataset.confirming === 'true') {
            button.dataset.confirming = 'false';
            button.textContent = button.dataset.originalLabel;

            callback();

            return;
        }

        button.dataset.originalLabel = button.textContent;
        button.dataset.confirming = 'true';
        button.textContent = label;
        button.classList.add('confirm-action');

        setTimeout(() => {
            if (button.dataset.confirming === 'true') {
                button.dataset.confirming = 'false';
                button.textContent = button.dataset.originalLabel;
                button.classList.remove('confirm-action');
            }
        }, 8000);
    }

    document.querySelectorAll('form[data-confirm-payment]')
        .forEach(form => {
            const button = form.querySelector(
                'button[type="submit"], button:not([type])'
            );

            if (!button) return;

            form.addEventListener('submit', event => {
                if (form.dataset.confirmed === 'true') {
                    button.disabled = true;
                    button.textContent = 'Processing...';
                    return;
                }

                event.preventDefault();

                confirmAction(
                    button,
                    form.dataset.confirmPayment,
                    () => {
                        form.dataset.confirmed = 'true';
                        form.requestSubmit();
                    }
                );
            });

            form.querySelectorAll('input').forEach(input => {
                input.addEventListener('input', () => {
                    if (button.dataset.confirming === 'true') {
                        button.dataset.confirming = 'false';
                        button.textContent =
                            button.dataset.originalLabel;

                        button.classList.remove('confirm-action');
                    }
                });
            });
        });

    if (renewBtn) {
        renewBtn.addEventListener('click', () => {
            if (renewBtn.dataset.lastRenewedOn === localToday()) {
                setStatus(
                    'Membership already renewed today. No changes made.'
                );

                return;
            }

            confirmAction(
                renewBtn,
                'Confirm renewal',
                async () => {
                    renewBtn.disabled = true;

                    setStatus('Renewing membership...');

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
                                    patron_id: Number(
                                        renewBtn.dataset.patronId
                                    ),
                                    months: 24
                                })
                            }
                        );

                        const data = await response.json();

                        if (!response.ok || !data.ok) {
                            throw new Error(
                                data.error ||
                                'Membership renewal failed.'
                            );
                        }

                        if (data.already_renewed) {
                            setStatus(
                                'Membership already renewed today.'
                            );
                        } else {
                            setStatus(
                                `Membership now expires ${data.new_expiration}.`
                            );

                            setTimeout(() => {
                                location.reload();
                            }, 700);

                            return;
                        }

                    } catch (error) {
                        setStatus(error.message, true);
                    }

                    renewBtn.disabled = false;
                    renewBtn.classList.remove('confirm-action');
                }
            );
        });
    }

    const panel = $('patron-circulation');

    if (!panel) return;

    const message = $('patron-circulation-message');
    const form = $('patron-reservation-form');
    const patronID = panel.dataset.patronId;

    const noticeKey =
        'patron-circulation-notice-' + patronID;

    let busy = false;

    function showMessage(text, error = false, button = null) {
        let target = message;

        if (button) {
            const section = button.closest('section');

            if (section) {
                target = section.querySelector(
                    '.local-operation-message'
                );

                if (!target) {
                    target = document.createElement('p');

                    target.className =
                        'patron-message local-operation-message';

                    target.setAttribute('role', 'status');

                    section.appendChild(target);
                }
            }
        }

        if (!target) return;

        target.textContent = text;
        target.hidden = !text;

        target.classList.toggle('is-error', error);
    }

    function reloadPatron() {
        location.assign(
            'patron.php?q=' +
            encodeURIComponent(patronID)
        );
    }

    function saveNotice(text, error) {
        sessionStorage.setItem(
            noticeKey,
            JSON.stringify({ text, error })
        );
    }

    const savedNotice = sessionStorage.getItem(noticeKey);

    if (savedNotice) {
        sessionStorage.removeItem(noticeKey);

        try {
            const notice = JSON.parse(savedNotice);

            showMessage(notice.text, notice.error);
        } catch {
            showMessage(savedNotice, true);
        }
    }

    async function run(url, data, button) {
        if (busy) return;

        busy = true;
        button.disabled = true;

        showMessage('Processing...', false, button);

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

                if (
                    url === 'script/renewItem.php' &&
                    (
                        errorMessage.startsWith(
                            'Overdue item cannot be renewed.'
                        ) ||
                        errorMessage.startsWith(
                            'Renewal denied. Outstanding fines:'
                        )
                    )
                ) {
                    saveNotice(errorMessage, true);
                    reloadPatron();

                    return;
                }

                throw new Error(errorMessage);
            }

            saveNotice(
                result.message || 'Completed successfully.',
                false
            );

            reloadPatron();

        } catch (error) {
            showMessage(error.message, true, button);

            busy = false;
            button.disabled = false;
            button.classList.remove('confirm-action');
        }
    }

    document.querySelectorAll('[data-renew-copy]')
        .forEach(button => {
            button.addEventListener('click', () => {
                confirmAction(
                    button,
                    'Confirm renewal',
                    () => run(
                        'script/renewItem.php',
                        new URLSearchParams({
                            itemCopyID: button.dataset.renewCopy,
                            patronID
                        }),
                        button
                    )
                );
            });
        });

    panel.querySelectorAll('[data-cancel-hold]')
        .forEach(button => {
            button.addEventListener('click', () => {
                confirmAction(
                    button,
                    'Confirm cancellation',
                    () => run(
                        'script/reservations.php',
                        new URLSearchParams({
                            action: 'cancel',
                            reservationID: button.dataset.cancelHold
                        }),
                        button
                    )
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