(function () {
    'use strict';
    if (window.SMTTOOLRequest) return;
    var nonceRefresh;
    async function freshNonces() {
        if (!nonceRefresh) nonceRefresh = window.SMTTOOLRequest(window.SMTTOOL_REQUEST.nonceUrl, {method: 'POST', smtNoRefresh: true})
            .then(function (r) { return r.json(); }).then(function (r) { return r.data; }).finally(function () { nonceRefresh = null; });
        return nonceRefresh;
    }
    // Never retry a mutation automatically: a timeout does not prove it failed.
    window.SMTTOOLRequest = async function (url, options) {
        options = Object.assign({credentials: 'same-origin'}, options || {});
        var original = Object.assign({}, options);
        var upstream = options.signal;
        var controller = new AbortController();
        var abort = function () { controller.abort(); };
        if (upstream) {
            if (upstream.aborted) abort();
            else upstream.addEventListener('abort', abort, {once: true});
        }
        options.signal = controller.signal;
        var timer = window.setTimeout(abort, 45000);
        try {
            var response = await window.fetch(url, options);
            var body = await response.arrayBuffer();
            if (response.status === 403 && !original.smtNoRefresh && window.SMTTOOL_REQUEST && new URL(url, location.href).origin === location.origin) {
                var text = new TextDecoder().decode(body), error;
                try { error = JSON.parse(text); } catch (_) { error = null; }
                var restNonceFailure = error && error.code === 'rest_cookie_invalid_nonce';
                var params = typeof original.body === 'string' || original.body instanceof URLSearchParams ? new URLSearchParams(original.body) : null;
                var action = params && params.get('action');
                var kind = action && action.indexOf('smttool_wishlist_') === 0 ? 'wishlist' : action === 'smttool_promo_add_reward' ? 'promo' : action === 'smttool_rewards_apply_points' ? 'rewards' : '';
                // Only retry a proven nonce rejection, never an ambiguous payment/HTTP failure.
                if (restNonceFailure || (text.trim() === '-1' && kind)) {
                    var nonces = await freshNonces();
                    original.smtNoRefresh = true;
                    if (restNonceFailure) { original.headers = new Headers(original.headers); original.headers.set('X-WP-Nonce', nonces.rest); }
                    else { params.set('nonce', nonces[kind]); original.body = params.toString(); }
                    return window.SMTTOOLRequest(url, original);
                }
            }
            // Buffer under the timeout too: receiving headers is not completion.
            return new Response(response.status === 204 || response.status === 205 || response.status === 304 ? null : body, {
                status: response.status, statusText: response.statusText, headers: response.headers
            });
        } finally {
            window.clearTimeout(timer);
            if (upstream) upstream.removeEventListener('abort', abort);
        }
    };
})();
