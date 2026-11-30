(function () {
    'use strict';

    const renewBtn = document.getElementById('renew-membership-btn');
    const renewMonths = document.getElementById('patron-renew-months');
    const statusEl = document.getElementById('patron-action-message');

    if (!renewBtn || !renewMonths) return;

    const lastRenewedOn = renewBtn.dataset.lastRenewedOn || '';
    const patronId = renewBtn.dataset.patronId || '';

    function localToday() {
        const d = new Date();
        const y = d.getFullYear();
        const m = String(d.getMonth() + 1).padStart(2, '0');
        const day = String(d.getDate()).padStart(2, '0');

        return `${y}-${m}-${day}`;
    }

    function setStatus(text, isError) {
        if (!statusEl) return;

        statusEl.textContent = text;
        statusEl.classList.toggle('is-error', !!isError);
    }

    renewBtn.addEventListener('click', async () => {
        const today = localToday();

        if (lastRenewedOn === today) {
            setStatus('Membership already renewed today. No changes made.');
            return;
        }

        const months = parseInt(renewMonths.value, 10) || 12;

        if (!patronId) {
            setStatus('Missing patron ID.', true);
            return;
        }

        renewBtn.disabled = true;
        setStatus('Renewing…');

        try {
            const res = await fetch('process-patron-action.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json'
                },
                body: JSON.stringify({
                    action: 'renew_membership',
                    patron_id: parseInt(patronId, 10),
                    months
                })
            });

            const data = await res.json();

            if (!data.ok) {
                throw new Error(data.error || 'Renewal failed.');
            }

            if (data.already_renewed) {
                setStatus('Membership already renewed today. No changes made.');
            } else {
                setStatus(`Membership now expires ${data.new_expiration}. Reloading…`);

                setTimeout(() => window.location.reload(), 800);
            }

        } catch (err) {
            setStatus(err.message, true);

        } finally {
            renewBtn.disabled = false;
        }
    });
})();

(() => {
    const panel = document.getElementById('patron-circulation');

    if (!panel) return;

    const message = document.getElementById('patron-circulation-message');
    const form = document.getElementById('patron-reservation-form');

    async function run(url, data, button) {
        button.disabled = true;

        message.textContent = 'Processing…';
        message.classList.remove('is-error');

        try {
            const response = await fetch(url, {
                method: 'POST',
                body: data
            });

            const result = await response.json();

            if (!response.ok || !result.ok) {
                throw new Error(result.error || 'Operation failed.');
            }

            message.textContent = result.message || 'Completed.';

            setTimeout(() => {
                location.assign(
                    'patron.php?q=' +
                    encodeURIComponent(panel.dataset.patronId)
                );
            }, 700);

        } catch (error) {
            message.textContent = error.message;
            message.classList.add('is-error');
            button.disabled = false;
        }
    }

    document.querySelectorAll('[data-renew-copy]').forEach(button => {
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

    panel.querySelectorAll('[data-cancel-hold]').forEach(button => {
        button.addEventListener('click', () => {
            if (!confirm('Cancel this reservation?')) return;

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
})();