(function () {
    'use strict';

    var cfg     = window.SMTTOOL_PROMO || {};
    var ajaxurl = cfg.ajaxurl || '';
    var nonce   = cfg.nonce   || '';
    var i18n    = cfg.i18n   || {};

    /* ------------------------------------------------------------------
     * Add reward product to cart via AJAX
     * After success: trigger WC fragment refresh (updates promo notices
     * block + mini-cart) - no full page reload needed.
     * ------------------------------------------------------------------ */
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('.smt-promo-add-reward');
        if (!btn) return;

        var productId = btn.dataset.productId;
        var profileId = btn.dataset.profileId;
        if (!productId || !profileId) return;

        btn.disabled    = true;
        btn.textContent = i18n.adding || 'Adding...';

        var body = new URLSearchParams();
        body.append('action',     'smttool_promo_add_reward');
        body.append('nonce',      nonce);
        body.append('product_id', productId);
        body.append('profile_id', profileId);

        window.SMTTOOLRequest(ajaxurl, {
            method:      'POST',
            credentials: 'same-origin',
            headers:     { 'Content-Type': 'application/x-www-form-urlencoded' },
            body:        body.toString()
        })
        .then(function (r) { return r.json(); })
        .then(function (res) {
            if (res.success) {
                btn.textContent = i18n.added || 'Added!';
                btn.classList.add('smt-promo-added');

                // On the cart page the table itself is not a WC fragment - a full reload
                // is needed to show the new item. On all other pages (product page,
                // mini-cart) fragments are enough.
                if (document.body.classList.contains('woocommerce-cart')) {
                    location.reload();
                    return;
                }

                // Refresh WC cart fragments - updates .smt-promo-notices-wrapper + mini-cart
                if (typeof jQuery !== 'undefined') {
                    jQuery(document.body).trigger('wc_fragment_refresh');
                    jQuery(document.body).trigger('added_to_cart', [
                        {},
                        res.data && res.data.cart_count ? res.data.cart_count : 0,
                        btn
                    ]);
                }
            } else {
                btn.disabled    = false;
                btn.textContent = i18n.error || 'Error';
            }
        })
        .catch(function () {
            btn.disabled    = false;
            btn.textContent = i18n.error || 'Error';
        });
    });

    /* ------------------------------------------------------------------
     * Re-check promo notices after WC updates cart quantities (covers the
     * built-in quantity spinner in the cart table).
     * WC fires 'updated_cart_totals' after every AJAX cart update.
     * ------------------------------------------------------------------ */
    if (typeof jQuery !== 'undefined') {
        var refreshTimer;
        var $body = jQuery(document.body);
        $body.on('updated_cart_totals', function () {
            clearTimeout(refreshTimer);
            refreshTimer = setTimeout(function () { $body.trigger('wc_fragment_refresh'); }, 0);
        });
        // Woo refreshes fragments itself when the entire form is replaced.
        $body.on('updated_wc_div wc_fragment_refresh', function () { clearTimeout(refreshTimer); });
    }
}());
