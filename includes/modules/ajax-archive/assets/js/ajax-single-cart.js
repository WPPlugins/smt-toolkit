/**
 * SMT Ajax Engine - Single Product AJAX Add to Cart
 *
 * Uses a native capture-phase listener so we fire BEFORE:
 *   - wc-add-to-cart-variation.js  (bound directly on the form element, bubble phase)
 *   - any other jQuery submit handlers (all bubble phase)
 *
 * stopImmediatePropagation() in capture prevents ALL remaining handlers
 * (capture + bubble) from running, making this the sole add-to-cart path.
 *
 * We call preventDefault() + stopImmediatePropagation() IMMEDIATELY for every
 * form.cart (not in modal).  This prevents the native form POST that would cause
 * a full-page navigation for both simple and variable products, even when we
 * subsequently decide not to fire our own AJAX (e.g. no variation selected yet).
 * We handle the "no variation" case ourselves with an inline message.
 *
 * Double-fire guard:
 *   If the submit button already has the .loading class before we set it, a
 *   prior event handler (e.g. wc-add-to-cart.js click-AJAX on themes that add
 *   add_to_cart_button to the single-product button) already fired its AJAX.
 *   We detect this via `!$form.data('smt-processing')`: if .loading is present
 *   but we haven't set smt-processing, it was placed by someone else -> skip.
 */
(function ($) {
    'use strict';

    if (typeof wc_add_to_cart_params === 'undefined') return;

    const CFG  = (typeof SMTTOOL_SINGLE_CART !== 'undefined' && SMTTOOL_SINGLE_CART) || {};
    const I18N = CFG.i18n || {};

    /**
     * Refresh the add-to-cart nonce — the one baked into the page goes stale
     * when the product page is served from a full-page cache older than the
     * nonce lifetime. Resolves to the fresh nonce or '' on failure.
     */
    function refreshAtcNonce() {
        if (!CFG.nonceUrl || typeof window.fetch !== 'function') {
            return Promise.resolve('');
        }
        return window.SMTTOOLRequest(CFG.nonceUrl, { method: 'POST', credentials: 'same-origin' })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (d) {
                var atc = (d && d.atc) || '';
                if (atc) CFG.atcNonce = atc;
                return atc;
            })
            .catch(function () { return ''; });
    }

    document.addEventListener('submit', function (e) {
        var form  = e.target;
        var $form = $(form);

        // Only intercept WooCommerce single-product forms
        if (!$form.is('form.cart')) return;

        // Forms inside the Quick View modal are handled by ajax-quick-view.js
        if ($form.closest('#smt-quick-view-modal').length) return;

        // Skip forms with file upload inputs (WC handles those natively)
        if ($form.find('input[type="file"]').length) return;

        // ── We own this submission ─────────────────────────────────────────────
        // Prevent the native form POST and kill all remaining capture + bubble
        // handlers.  This must happen BEFORE any early-return so that we never
        // accidentally let the browser do a full-page navigation.
        e.preventDefault();
        e.stopImmediatePropagation();

        var $btn = $form.find('[type="submit"]');

        // Variable product - validate that a variation has been selected.
        // WC's own validation message was killed by stopImmediatePropagation, so
        // we provide inline feedback ourselves.
        // IMPORTANT: check parseInt() > 0, not just !val().  The hidden input's
        // initial value is the string "0" (set by WC template), which is truthy
        // in JavaScript, so !$varId.val() would be false even when no variation
        // has been chosen yet.
        var $varId   = $form.find('input[name="variation_id"]');
        var varIdVal = $varId.length ? parseInt($varId.val(), 10) : NaN;
        if ($varId.length && !(varIdVal > 0)) {
            $form.find('.smt-atc-notice').remove();
            var $hint = $('<p class="smt-atc-notice woocommerce-info" style="margin:0 0 8px">' +
                (I18N.select_options || 'Please select product options.') + '</p>');
            $form.prepend($hint);
            setTimeout(function () { $hint.fadeOut(400, function () { $hint.remove(); }); }, 3000);
            return;
        }

        // Double-fire guard:
        // If the button already has .loading but smt-processing is NOT set by us,
        // a prior event (e.g. wc-add-to-cart.js click AJAX) already fired AJAX.
        // Don't send a second request.
        if ($btn.hasClass('loading') && !$form.data('smt-processing')) {
            return;
        }

        // Re-entry guard (rapid double-click / keyboard spam)
        if ($form.data('smt-processing')) return;
        $form.data('smt-processing', true);

        $btn.prop('disabled', true).addClass('loading');
        $form.find('.smt-atc-notice').remove();
        $form.closest('.product').find('.smt-atc-notice').remove();

        // FormData captures all hidden inputs (variation_id, attribute_*, nonce)
        // without the double-encode issues of $.serialize().
        var fd = new FormData(form);
        if (CFG.atcNonce) {
            fd.set('security', CFG.atcNonce);
        }

        // ── CRITICAL: strip 'add-to-cart' from the payload ────────────────────
        // WC_Form_Handler::add_to_cart_action() is hooked to wp_loaded and fires
        // on EVERY request - including ?wc-ajax=add_to_cart - whenever
        // $_REQUEST['add-to-cart'] is set.  If we leave that key in the POST
        // body the form handler adds the product ONCE on wp_loaded, then WC's
        // AJAX endpoint adds it AGAIN -> quantity ×2 for simple products, and
        // {error:true} for variable products (second add blocked by validation).
        // WC's AJAX handler only reads product_id / variation_id / attribute_*.
        fd.delete('add-to-cart');

        // Determine product_id for WC's AJAX handler.
        //   Variable : form has a hidden input[name="product_id"] with the parent id.
        //   Simple   : no hidden product_id input - the id lives in the submit
        //              button value which FormData omits without a submitter ref.
        var parentId   = $form.find('input[name="product_id"]').val()      || '';
        var fallbackId = $form.find('input[name="add-to-cart"]').val()
                      || $btn.val()                                         || '';
        var productId  = parentId || fallbackId;

        if (productId && !fd.get('product_id')) {
            fd.set('product_id', productId);
        }

        // Explicitly push the variation_id we validated from the DOM.
        // Guarantees the correct value reaches the server even when a theme
        // renders the hidden input outside the <form> element (FormData only
        // captures fields that are descendants of the form).
        if ($varId.length && varIdVal > 0) {
            fd.set('variation_id', String(varIdVal));
        }

        // Wrapped so a stale page-cached nonce can be refreshed and the same
        // FormData resubmitted exactly once.
        function sendRequest(retried) {
            $.ajax({
                url:         wc_add_to_cart_params.wc_ajax_url.replace('%%endpoint%%', 'smttool_atc'),
                method:      'POST',
                data:        fd,
                processData: false,
                contentType: false,
                success: function (resp) {
                    if (!resp || resp.error) {
                        if (resp && resp.code === 'bad_nonce' && !retried) {
                            refreshAtcNonce().then(function (fresh) {
                                if (fresh) {
                                    fd.set('security', fresh);
                                    $form.data('smt-processing', true);
                                    $btn.prop('disabled', true).addClass('loading');
                                    sendRequest(true);
                                    return;
                                }
                                $form.prepend(
                                    $('<div class="smt-atc-notice woocommerce-error"></div>').text(I18N.error || 'Could not add to cart.')
                                );
                            });
                            return;
                        }

                        // Our endpoint returns resp.message with the actual WC notice text.
                        // Use .text() so server-provided strings can never be reinterpreted as HTML.
                        var msg = (resp && resp.message) ? resp.message : (I18N.error || 'Could not add to cart.');
                        $form.prepend(
                            $('<div class="smt-atc-notice woocommerce-error"></div>').text(msg)
                        );
                        return;
                    }

                    // Trigger WC's added_to_cart event - WC core's own listener applies
                    // resp.fragments to the DOM, so we don't apply them ourselves to
                    // avoid replaceWith() running twice on the same selectors.
                    $(document.body).trigger('added_to_cart', [resp.fragments, resp.cart_hash, $btn]);
                },
                error: function () {
                    $form.prepend(
                        $('<div class="smt-atc-notice woocommerce-error"></div>').text(I18N.error || 'Error. Please try again.')
                    );
                },
                complete: function () {
                    $form.data('smt-processing', false);
                    $btn.prop('disabled', false).removeClass('loading');
                }
            });
        }

        sendRequest(false);

    }, true); // ← true = capture phase: fires before ANY bubble-phase handler

})(jQuery);
