(function () {
    'use strict';
    document.addEventListener('click', async function (event) {
        var button = event.target.closest('.smttool-bank-action');
        if (!button) return;
        var panel = button.closest('.smttool-payment-operations');
        if (panel.dataset.busy === '1') return;
        if (button.dataset.confirm && !window.confirm(button.dataset.confirm)) return;
        var result = panel.querySelector('.smttool-payment-result');
        var confirmation = button.closest('.smttool-bank-confirmation');
        var value = function (selector) { var el = panel.querySelector(selector); return el ? el.value : ''; };
        var body = new URLSearchParams({
            action: 'smttool_payment_' + panel.dataset.provider, order_id: panel.dataset.order,
            nonce: panel.dataset.nonce, command: button.dataset.command, confirmed: '1',
            request_id: confirmation ? confirmation.dataset.refund : panel.dataset.request,
            amount: value('.smttool-refund-amount'), reason: value('.smttool-refund-reason'),
            evidence: confirmation ? confirmation.querySelector('.smttool-refund-evidence').value : ''
        });
        panel.dataset.busy = '1';
        panel.querySelectorAll('button').forEach(function (el) { el.disabled = true; });
        result.textContent = '…';
        try {
            var response = await window.SMTTOOLRequest(window.ajaxurl, {method: 'POST', credentials: 'same-origin', body: body});
            var data = await response.json();
            result.textContent = data.data && data.data.message ? data.data.message : 'HTTP ' + response.status;
            if (data.success && data.data.pdf) {
                var bytes = Uint8Array.from(atob(data.data.pdf), function (c) { return c.charCodeAt(0); });
                var url = URL.createObjectURL(new Blob([bytes], {type: 'application/pdf'}));
                var link = document.createElement('a');
                link.href = url;
                link.download = 'payment-' + panel.dataset.order + '.pdf';
                document.body.appendChild(link);
                link.click();
                link.remove();
                window.setTimeout(function () { URL.revokeObjectURL(url); }, 10000);
            }
        } catch (error) {
            // Do not retry automatically: the bank may already have accepted the operation.
            result.textContent = panel.dataset.networkError;
        } finally {
            panel.dataset.busy = '0';
            panel.querySelectorAll('button').forEach(function (el) { el.disabled = false; });
        }
    });
})();
