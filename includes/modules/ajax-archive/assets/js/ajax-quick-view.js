/**
 * SMT Ajax Engine - Quick View
 *
 * Opens a modal with WooCommerce gallery + summary rendered server-side.
 * Add-to-cart is handled entirely by this script (no wc-single-product dependency):
 *   - simple products  -> WC AJAX endpoint -> fragment refresh -> close modal
 *   - variable products -> variation form re-initialised -> same AJAX flow
 *
 * Add-to-cart interception strategy (capture phase):
 *   A native document-level capture listener intercepts form.cart submissions
 *   inside #smt-quick-view-modal.  Capture fires BEFORE wc-add-to-cart-variation.js
 *   (which uses bubble-phase jQuery handlers), so stopImmediatePropagation()
 *   fully defeats any competing WC submit handler regardless of when it was bound.
 *   This is more reliable than $varForm.off('submit') alone, which can miss
 *   handlers that WC 8+ binds asynchronously after wc_variation_form() returns.
 *
 * Trigger: any element with .smt-quick-view-btn and data-product-id="N"
 */
(function ($) {
    'use strict';

    const CFG  = window.SMTTOOL_QUICK_VIEW || {};
    const I18N = CFG.i18n || {};

    let $modal = null;

    /**
     * Refresh the page-baked nonces (wp_rest + add-to-cart). They go stale
     * when the page is served from a full-page cache older than the nonce
     * lifetime. Resolves to true when fresh nonces were obtained.
     */
    function refreshNonces() {
        if (!CFG.nonceUrl || typeof window.fetch !== 'function') {
            return Promise.resolve(false);
        }
        return window.SMTTOOLRequest(CFG.nonceUrl, { method: 'POST', credentials: 'same-origin' })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (d) {
                if (!d || !d.nonce) return false;
                CFG.nonce = d.nonce;
                if (d.atc) CFG.atcNonce = d.atc;
                return true;
            })
            .catch(function () { return false; });
    }

    /* ============================================================
       MODAL - build once, reuse
    ============================================================ */

    function getModal() {
        if ($modal) return $modal;

        $modal = $('<div>', {
            id:           'smt-quick-view-modal',
            class:        'smt-qv-modal',
            role:         'dialog',
            'aria-modal': 'true',
            'aria-label': I18N.quick_view || 'Quick View',
        }).html(
            '<div class="smt-qv-backdrop"></div>' +
            '<div class="smt-qv-wrap">' +
                '<div class="smt-qv-head">' +
                    '<span class="smt-qv-title">' + esc(I18N.quick_view || 'Quick View') + '</span>' +
                    '<button class="smt-qv-close" type="button" aria-label="' + esc(I18N.close || 'Close') + '"></button>' +
                '</div>' +
                '<div class="smt-qv-body"></div>' +
                '<div class="smt-qv-footer" style="display:none;">' +
                    '<a class="smt-qv-goto" href="#">' +
                        esc(I18N.view_product || 'Go to Product') +
                        ' <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></svg>' +
                    '</a>' +
                '</div>' +
                '<div class="smt-qv-loading"><div class="smt-qv-spinner"></div></div>' +
            '</div>'
        );

        $('body').append($modal);

        $modal.on('click', '.smt-qv-backdrop, .smt-qv-close', closeModal);
        $modal.on('click', '.smt-qv-wrap', function (e) { e.stopPropagation(); });
        $(document).on('keydown.smtQv', function (e) {
            if (e.key === 'Escape') closeModal();
        });

        return $modal;
    }

    /* ============================================================
       OPEN / CLOSE
    ============================================================ */

    function openModal() {
        const $m = getModal();
        requestAnimationFrame(function () { $m.addClass('smt-qv-open'); });
        $('body').addClass('smt-qv-locked');
    }

    function closeModal() {
        if (!$modal) return;
        $modal.removeClass('smt-qv-open');
        $('body').removeClass('smt-qv-locked');
    }

    function showLoading() {
        const $m = getModal();
        $m.find('.smt-qv-body').empty().hide();
        $m.find('.smt-qv-footer').hide();
        $m.find('.smt-qv-loading').show();
        openModal();
    }

    function showModalError(message) {
        const $m = getModal();
        const $body = $m.find('.smt-qv-body');

        $m.find('.smt-qv-loading').hide();
        $m.find('.smt-qv-footer').hide();
        $body
            .html('<div class="smt-qv-atc-notice woocommerce-error">' + esc(message || I18N.error || 'Could not load product.') + '</div>')
            .show();
        openModal();
    }

    function initQuickViewGallery($body) {
        var $gallery = $body.find('.woocommerce-product-gallery');
        if (!$gallery.length) return;

        $gallery.addClass('smt-qv-gallery');
        $gallery.find('.woocommerce-product-gallery__image a').on('click.smtQvImage', function (event) {
            event.preventDefault();
        });

        var $images = $gallery.find('.woocommerce-product-gallery__image');
        if (!$images.length) return;

        var activeIndex = 0;

        // Hidden modal slides are not reliably promoted by native lazy loading
        // on iOS. Match the product-page gallery: load only the selected image.
        function loadActiveImage(index) {
            var image = $images.eq(index).find('img').first().get(0);
            if (image) image.loading = 'eager';
        }

        $images.each(function (index) {
            $(this).attr('data-smt-qv-slide', index).toggleClass('is-active', index === 0);
        });
        loadActiveImage(0);

        function setActiveSlide(target, scrollThumb) {
            var total = $images.length;
            if (!total) return;

            activeIndex = ((target % total) + total) % total;
            loadActiveImage(activeIndex);

            $images.removeClass('is-active')
                .filter('[data-smt-qv-slide="' + activeIndex + '"]')
                .addClass('is-active');

            var $buttons = $thumbs.find('.smt-qv-thumb');
            $buttons.removeClass('is-active')
                .filter('[data-smt-qv-target="' + activeIndex + '"]')
                .addClass('is-active');

            if (scrollThumb) {
                var btn = $buttons.filter('[data-smt-qv-target="' + activeIndex + '"]').get(0);
                if (btn) btn.scrollIntoView({ block: 'nearest', inline: 'nearest', behavior: 'smooth' });
            }
        }

        var $thumbs = $('<ol class="smt-qv-thumbs" aria-label="Product gallery"></ol>');
        $images.each(function (index) {
            var $image = $(this).find('img').first();
            var thumb = $(this).attr('data-thumb') || $image.attr('src') || '';
            var alt = $(this).attr('data-thumb-alt') || $image.attr('alt') || '';
            var $button = $('<button type="button" class="smt-qv-thumb" aria-label="' + esc(alt || 'Product image') + '"></button>')
                .attr('data-smt-qv-target', index)
                .toggleClass('is-active', index === 0)
                .append($('<img>', { src: thumb, alt: alt, loading: 'lazy' }));
            $thumbs.append($('<li></li>').append($button));
        });

        $gallery.find('.smt-qv-thumbs').remove();
        $gallery.prepend($thumbs);
        $thumbs.on('click', '.smt-qv-thumb', function () {
            var target = parseInt($(this).attr('data-smt-qv-target'), 10);
            if (isNaN(target)) return;
            setActiveSlide(target, false);
        });

        if ($images.length > 1) {
            var $prev = $('<button type="button" class="smt-qv-gallery-nav smt-qv-gallery-prev" aria-label="' + esc(I18N.prevImage || 'Previous product image') + '"></button>');
            var $next = $('<button type="button" class="smt-qv-gallery-nav smt-qv-gallery-next" aria-label="' + esc(I18N.nextImage || 'Next product image') + '"></button>');
            $gallery.append($prev, $next);
            $prev.on('click', function () { setActiveSlide(activeIndex - 1, true); });
            $next.on('click', function () { setActiveSlide(activeIndex + 1, true); });
        }
    }

    /* ============================================================
       POPULATE - inject server-rendered HTML and re-init WC JS
    ============================================================ */

    function populate(data) {
        const $m    = getModal();
        const $body = $m.find('.smt-qv-body');

        $body.html(data.html || '');
        $m.find('.smt-qv-goto').attr('href', data.permalink || '#');
        $m.find('.smt-qv-loading').hide();
        $m.find('.smt-qv-footer').show();
        $body.show();

        initQuickViewGallery($body);

        // Re-init WC variation form (handles attribute selects, price/image updates,
        // found_variation event which populates input[name="variation_id"]).
        // Strip WC's own submit handler both immediately and after a tick:
        //   - Immediately catches the synchronous jQuery .on('submit') binding
        //   - setTimeout(0) catches any async re-binding that WC 8+ may do
        // Our capture-phase listener (initCartCaptureHandler) handles the actual
        // add-to-cart submission, so WC's submit handler is not needed.
        var $varForm = $body.find('form.variations_form');
        if ($varForm.length && typeof $.fn.wc_variation_form === 'function') {
            $varForm.wc_variation_form();
            $varForm.off('submit');
            setTimeout(function () { $varForm.off('submit'); }, 0);
        }

        // Notify other scripts that new product content is in the DOM
        $(document.body).trigger('wc_product_added_to_cart_button');
        document.body.dispatchEvent(new CustomEvent('smttool_quick_view_loaded', {
            detail: { container: $body[0] }
        }));
    }

    /* ============================================================
       ADD-TO-CART - capture-phase document listener (set up once)
    ============================================================ */

    /**
     * Fire AJAX add-to-cart for a form inside the quick-view modal.
     * Called from the capture-phase listener below.
     *
     * @param {Event}  e     The native submit event (already prevented + stopped).
     * @param {jQuery} $form jQuery-wrapped form element.
     */
    function doModalCartAjax(e, $form, retried) {
        // Variable product - validate that a variation has been selected.
        // WC's submit-validation was killed by stopImmediatePropagation in the
        // capture listener, so we provide inline feedback ourselves.
        var $varId = $form.find('input[name="variation_id"]');
        if ($varId.length && !(parseInt($varId.val(), 10) > 0)) {
            showNotice($form, I18N.select_options || 'Please select product options.', 'info');
            return;
        }

        // Skip forms with file upload inputs
        if ($form.find('input[type="file"]').length) return;

        if (typeof wc_add_to_cart_params === 'undefined') return;

        var $btn = $form.find('[type="submit"]');

        // Double-fire guard: if button has .loading but we didn't set it,
        // a prior click-AJAX handler already fired - don't duplicate.
        if ($btn.hasClass('loading') && !$form.data('smt-processing')) {
            return;
        }

        // Re-entry guard (rapid double-click)
        if ($form.data('smt-processing')) return;
        $form.data('smt-processing', true);

        $btn.prop('disabled', true).addClass('loading');
        $form.find('.smt-qv-atc-notice').remove();

        // FormData captures all hidden inputs (variation_id, attribute_*, nonce)
        var fd = new FormData($form[0]);
        if (CFG.atcNonce) {
            fd.set('security', CFG.atcNonce);
        }

        // Strip 'add-to-cart' - see ajax-single-cart.js for full explanation.
        // WC_Form_Handler::add_to_cart_action() runs on wp_loaded for every
        // request and would cause a duplicate server-side add if this key is present.
        fd.delete('add-to-cart');

        // Determine product_id for WC's AJAX handler.
        var parentId   = $form.find('input[name="product_id"]').val()      || '';
        var fallbackId = $form.find('input[name="add-to-cart"]').val()
                      || $form.find('button[name="add-to-cart"]').val()     || '';
        var productId  = parentId || fallbackId;

        if (productId && !fd.get('product_id')) {
            fd.set('product_id', productId);
        }

        $.ajax({
            url:         wc_add_to_cart_params.wc_ajax_url.replace('%%endpoint%%', 'smttool_atc'),
            method:      'POST',
            data:        fd,
            processData: false,
            contentType: false,
        })
        .done(function (resp) {
            if (!resp || resp.error) {
                var errMsg = (resp && resp.message)
                    ? resp.message
                    : (I18N.error || 'Could not add to cart. Please try again.');

                // Stale page-cached nonce — refresh and resubmit once. The
                // .always() handler below resets the processing guards before
                // the async retry re-enters doModalCartAjax.
                if (resp && resp.code === 'bad_nonce' && !retried) {
                    refreshNonces().then(function (ok) {
                        if (ok) {
                            doModalCartAjax(e, $form, true);
                        } else {
                            showNotice($form, errMsg, 'error');
                        }
                    });
                    return;
                }

                showNotice($form, errMsg, 'error');
                return;
            }

            $(document.body).trigger('added_to_cart', [resp.fragments, resp.cart_hash, $btn]);
            if (!resp.fragments || !Object.keys(resp.fragments).length) {
                $(document.body).trigger('wc_fragment_refresh');
            }

            closeModal();
        })
        .fail(function () {
            showNotice($form, I18N.error || 'Could not add to cart. Please try again.', 'error');
        })
        .always(function () {
            $form.data('smt-processing', false);
            $btn.prop('disabled', false).removeClass('loading');
        });
    }

    /**
     * Register a single capture-phase listener that intercepts form.cart submissions
     * inside #smt-quick-view-modal. Registered once at script load - no rebinding
     * needed when the modal is re-populated.
     *
     * Capture fires before any bubble-phase jQuery handler (including any that
     * wc-add-to-cart-variation.js may have re-bound asynchronously after
     * wc_variation_form() returned).
     */
    function initCartCaptureHandler() {
        document.addEventListener('submit', function (e) {
            var $form = $(e.target);

            // Only intercept form.cart elements inside our modal
            if (!$form.is('form.cart')) return;
            if (!$form.closest('#smt-quick-view-modal').length) return;

            // We own this submission - kill native form POST and all other handlers
            e.preventDefault();
            e.stopImmediatePropagation();

            doModalCartAjax(e, $form);
        }, true); // true = capture phase
    }

    /* ============================================================
       HELPERS
    ============================================================ */

    function showNotice($form, msg, type) {
        $form.find('.smt-qv-atc-notice').remove();
        var cssClass = type === 'error' ? 'woocommerce-error' : 'woocommerce-info';
        var $notice = $('<div class="smt-qv-atc-notice ' + cssClass + '" style="margin:0 0 10px">' +
            esc(msg) + '</div>');
        $form.before($notice);
        setTimeout(function () { $notice.fadeOut(400, function () { $notice.remove(); }); }, 4000);
    }

    function esc(str) { return $('<div>').text(str || '').html(); }

    /* ============================================================
       TRIGGER
    ============================================================ */

    function loadQuickView(productId, retried) {
        $.ajax({
            url:         CFG.rest_url,
            method:      'POST',
            contentType: 'application/json',
            beforeSend:  function (xhr) { xhr.setRequestHeader('X-WP-Nonce', CFG.nonce); },
            data:        JSON.stringify({ product_id: productId }),
        })
        .done(function (resp) {
            if (resp && resp.success && resp.data && resp.data.html !== undefined) {
                populate(resp.data);
            } else {
                var msg = (resp && resp.message) ? resp.message : (I18N.error || 'Could not load product.');
                showModalError(msg);
            }
        })
        .fail(function (xhr) {
            // 403 = stale page-cached nonce → refresh it and retry once.
            if (xhr && xhr.status === 403 && !retried) {
                refreshNonces().then(function (ok) {
                    if (ok) {
                        loadQuickView(productId, true);
                    } else {
                        showModalError(I18N.error || 'Could not load product.');
                    }
                });
                return;
            }
            showModalError(I18N.error || 'Could not load product.');
        });
    }

    $(document).on('click', '.smt-quick-view-btn', function () {
        var productId = parseInt($(this).data('product-id'), 10);
        if (!productId || !CFG.rest_url) return;

        showLoading();
        loadQuickView(productId, false);
    });

    // Set up the capture-phase cart handler once at script load
    initCartCaptureHandler();

})(jQuery);
