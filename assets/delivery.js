/* global ajaxurl */
(function () {
    'use strict';
    document.querySelectorAll('.caravel-pay-delivery').forEach(function (button) {
        button.addEventListener('click', async function () {
            const output = button.parentElement.querySelector('[role=status]');
            button.disabled = true;
            output.textContent = '…';
            try {
                const response = await fetch(ajaxurl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    redirect: 'error',
                    body: new URLSearchParams({
                        action: 'caravel_pay_delivery',
                        order: button.dataset.order,
                        nonce: button.dataset.nonce
                    })
                });
                const reply = await response.json();
                output.textContent = response.ok && reply.success === true && typeof reply.data === 'string'
                    ? reply.data : button.dataset.error;
            } catch (error) {
                output.textContent = button.dataset.error;
            } finally {
                button.disabled = false;
            }
        });
    });
}());
