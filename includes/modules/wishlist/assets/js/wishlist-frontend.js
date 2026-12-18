/* global SMTTOOL_WL */
(function () {
    'use strict';

    var cfg        = window.SMTTOOL_WL || {};
    var ajaxurl    = cfg.ajaxurl    || '';
    var nonce      = cfg.nonce      || '';
    var isLoggedIn = cfg.logged_in  || false;
    var loginUrl   = cfg.login_url  || '';
    var i18n       = cfg.i18n       || {};
    var settings   = cfg.settings   || {};

    /* ------------------------------------------------------------------
     * HTML escape helper
     * ------------------------------------------------------------------ */

    function escHtml(str) {
        var d = document.createElement('div');
        d.textContent = str;
        return d.innerHTML;
    }

    /* ------------------------------------------------------------------
     * AJAX helper
     * ------------------------------------------------------------------ */

    function ajax(action, data, callback) {
        var body = new URLSearchParams();
        body.append('action', action);
        body.append('nonce', nonce);
        if (data) {
            Object.keys(data).forEach(function (k) { body.append(k, data[k]); });
        }
        window.SMTTOOLRequest(ajaxurl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body.toString(),
        })
        .then(function (r) { return r.json(); })
        .then(function (res) { if (callback) callback(res); })
        .catch(function () { if (callback) callback({ success: false, data: null }); });
    }

    /* ------------------------------------------------------------------
     * Counter
     * ------------------------------------------------------------------ */

    function updateCounter(count) {
        document.querySelectorAll('.smt-wl-counter').forEach(function (span) {
            span.textContent = count;
            span.style.display = count > 0 ? '' : 'none';
        });
    }

    updateCounter(cfg.total_count || 0);

    /* ------------------------------------------------------------------
     * Button state
     * ------------------------------------------------------------------ */

    var wishlistedIds = (cfg.wishlisted_ids || []).slice();

    function setButtonState(btn, added) {
        var label = added ? (i18n.added || 'In wishlist') : (i18n.add_to_wishlist || 'Add to wishlist');
        btn.classList.toggle('added', added);
        btn.setAttribute('aria-label', label);
        var txtEl = btn.querySelector('.smt-wl-btn-text');
        if (txtEl) txtEl.textContent = label;
    }

    function updateAllButtons(productId, added) {
        document.querySelectorAll('.smt-wl-btn[data-product-id="' + productId + '"]').forEach(function (b) {
            setButtonState(b, added);
        });
        var pid = parseInt(productId, 10);
        var idx = wishlistedIds.indexOf(pid);
        if (added && idx === -1) wishlistedIds.push(pid);
        if (!added && idx !== -1) wishlistedIds.splice(idx, 1);
    }

    function applyInitialButtonStates() {
        document.querySelectorAll('.smt-wl-btn').forEach(function (btn) {
            var pid = parseInt(btn.dataset.productId, 10);
            setButtonState(btn, wishlistedIds.indexOf(pid) !== -1);
        });
    }

    /* ------------------------------------------------------------------
     * Guest message
     * ------------------------------------------------------------------ */

    function showGuestMsg(btn) {
        var existing = document.getElementById('smt-wl-guest-msg');
        if (existing) existing.remove();
        var msg = document.createElement('div');
        msg.id = 'smt-wl-guest-msg';
        msg.className = 'smt-wl-guest-msg';
        msg.innerHTML = escHtml(i18n.guest_msg || 'Please log in.') +
            ' <a href="' + escHtml(loginUrl) + '">' + escHtml(i18n.login || 'Log in') + '</a>';
        document.body.appendChild(msg);

        var rect = btn.getBoundingClientRect();
        var msgRect = msg.getBoundingClientRect();
        var top = rect.bottom + 10;
        if (top + msgRect.height > window.innerHeight - 16) {
            top = rect.top - msgRect.height - 10;
        }
        var left = Math.min(
            Math.max(16, rect.left + (rect.width / 2) - (msgRect.width / 2)),
            window.innerWidth - msgRect.width - 16
        );
        msg.style.top = Math.max(16, top) + 'px';
        msg.style.left = left + 'px';
        window.requestAnimationFrame(function () {
            msg.classList.add('is-visible');
        });
        setTimeout(function () { if (msg.parentNode) msg.remove(); }, 4000);
    }

    /* ------------------------------------------------------------------
     * Toggle helper
     * ------------------------------------------------------------------ */

    function doToggle(productId, wishlistId, callback) {
        var data = { product_id: productId };
        if (wishlistId) data.wishlist_id = wishlistId;
        ajax('smttool_wl_toggle', data, function (res) {
            if (callback) callback(res.success ? res.data : null);
        });
    }

    /* ------------------------------------------------------------------
     * Add to cart via AJAX (simple products)
     * Removes from wishlist on server side automatically.
     * Triggers WC fragment refresh so cart icon updates.
     * ------------------------------------------------------------------ */

    function doAddToCart(productId, wishlistId, onSuccess) {
        ajax('smttool_wl_add_to_cart', { product_id: productId, wishlist_id: wishlistId || '' }, function (res) {
            if (!res.success) { if (onSuccess) onSuccess(null); return; }
            updateAllButtons(productId, false);
            updateCounter(res.data.total_count);
            // Refresh WC cart widget fragments
            if (typeof jQuery !== 'undefined') {
                jQuery(document.body).trigger('wc_fragment_refresh');
            }
            if (onSuccess) onSuccess(res.data);
        });
    }

    /* ------------------------------------------------------------------
     * Multi-wishlist picker (shown on button click when multi_wishlist on)
     * ------------------------------------------------------------------ */

    var pickerEl      = null;
    var pickerProductId = null;
    var pickerAnchor = null;

    function closePicker() {
        if (pickerEl) { pickerEl.remove(); pickerEl = null; pickerProductId = null; pickerAnchor = null; }
    }

    function positionPicker() {
        if (!pickerEl || !pickerAnchor) return;

        var rect = pickerAnchor.getBoundingClientRect();
        var pickerRect = pickerEl.getBoundingClientRect();
        var gap = 10;
        var viewportWidth = window.innerWidth || document.documentElement.clientWidth;
        var viewportHeight = window.innerHeight || document.documentElement.clientHeight;
        var left = rect.right - pickerRect.width;
        var top = rect.bottom + gap;

        left = Math.min(Math.max(12, left), viewportWidth - pickerRect.width - 12);
        if (top + pickerRect.height > viewportHeight - 12) {
            top = rect.top - pickerRect.height - gap;
        }
        top = Math.min(Math.max(12, top), viewportHeight - pickerRect.height - 12);

        pickerEl.style.left = left + 'px';
        pickerEl.style.top = top + 'px';
    }

    function openPicker(btn, productId) {
        closePicker();
        pickerProductId = productId;
        pickerAnchor = btn;

        pickerEl = document.createElement('div');
        pickerEl.className = 'smt-wl-picker';
        pickerEl.innerHTML = '<div class="smt-wl-picker-loading">' + (i18n.loading || 'Loading...') + '</div>';
        document.body.appendChild(pickerEl);
        window.requestAnimationFrame(positionPicker);

        ajax('smttool_wl_wishlists_for_product', { product_id: productId }, function (res) {
            if (!res.success) { closePicker(); return; }
            renderPicker(res.data, productId);
        });
    }

    function renderPicker(wishlists, productId) {
        if (!pickerEl) return;

        var max = settings.max_wishlists || 3;
        var html = '<div class="smt-wl-picker-title">' + (i18n.save_to_wishlist || 'Save to wishlist') + '</div>';
        html += '<ul class="smt-wl-picker-list">';
        wishlists.forEach(function (wl) {
            html += '<li class="smt-wl-picker-item' + (wl.has_product ? ' has-product' : '') + '"' +
                ' data-wishlist-id="' + wl.id + '" data-product-id="' + productId + '">' +
                '<span class="smt-wl-picker-check"></span>' +
                '<span class="smt-wl-picker-name">' + escHtml(wl.name) + '</span>' +
                '</li>';
        });
        if (wishlists.length < max) {
            html += '<li class="smt-wl-picker-new" data-product-id="' + productId + '">' +
                '<span class="smt-wl-picker-plus">+</span>' +
                '<span class="smt-wl-picker-name">' + (i18n.new_wishlist || '+ New wishlist') + '</span>' +
                '</li>';
        }
        html += '</ul>';
        pickerEl.innerHTML = html;
        window.requestAnimationFrame(positionPicker);
    }

    /* ------------------------------------------------------------------
     * Handle add-to-wishlist button click
     * ------------------------------------------------------------------ */

    function onButtonClick(btn) {
        if (!isLoggedIn) { showGuestMsg(btn); return; }
        var productId = btn.dataset.productId;

        if (settings.multi_wishlist) {
            openPicker(btn, productId);
            return;
        }

        btn.disabled = true;
        doToggle(productId, '', function (data) {
            btn.disabled = false;
            if (!data) return;
            updateAllButtons(productId, data.added);
            updateCounter(data.total_count);
        });
    }

    /* ------------------------------------------------------------------
     * Picker item click
     * ------------------------------------------------------------------ */

    function onPickerItemClick(item) {
        var wishlistId = item.dataset.wishlistId;
        var productId  = item.dataset.productId;

        // Optimistic UI - flip checkmark immediately, then close
        var wasAdded = item.classList.contains('has-product');
        item.classList.toggle('has-product', !wasAdded);

        doToggle(productId, wishlistId, function (data) {
            if (!data) return;
            // Correct button state with actual server response
            updateAllButtons(productId, data.added);
            updateCounter(data.total_count);
        });

        // Close picker right away (optimistic)
        setTimeout(closePicker, 200);
    }

    function onPickerNewClick(item) {
        var productId = item.dataset.productId;
        closePicker();
        var name = window.prompt(i18n.new_wishlist_name || 'New wishlist name:');
        if (!name) return;
        ajax('smttool_wl_create', { name: name }, function (res) {
            if (!res.success) {
                window.alert(res.data && res.data.message ? res.data.message : (i18n.error || 'Error'));
                return;
            }
            doToggle(productId, res.data.wishlist_id, function (data) {
                if (data) { updateAllButtons(productId, true); updateCounter(data.total_count); }
            });
        });
    }

    /* ------------------------------------------------------------------
     * Modal
     * ------------------------------------------------------------------ */

    var modal      = null;
    var modalBody  = null;

    function buildModal() {
        modal = document.createElement('div');
        modal.id        = 'smt-wl-modal';
        modal.className = 'smt-wl-modal';
        modal.setAttribute('hidden', '');
        modal.setAttribute('role', 'dialog');
        modal.setAttribute('aria-label', i18n.wishlist || 'Wishlist');

        var pageLink = cfg.wishlist_page_url
            ? '<div class="smt-wl-modal-footer"><a href="' + cfg.wishlist_page_url + '" class="smt-wl-view-all-link">' + (i18n.view_all || 'View wishlist') + '</a></div>'
            : '';

        modal.innerHTML =
            '<div class="smt-wl-modal-overlay"></div>' +
            '<div class="smt-wl-modal-inner">' +
              '<div class="smt-wl-modal-header">' +
                '<span class="smt-wl-modal-title">' + (i18n.wishlist || 'Wishlist') + '</span>' +
                '<button class="smt-wl-modal-close" type="button" aria-label="' + (i18n.close || 'Close') + '">&times;</button>' +
              '</div>' +
              '<div class="smt-wl-modal-body"></div>' +
              pageLink +
            '</div>';

        document.body.appendChild(modal);
        modalBody = modal.querySelector('.smt-wl-modal-body');
        modal.querySelector('.smt-wl-modal-close').addEventListener('click', closeModal);
        modal.querySelector('.smt-wl-modal-overlay').addEventListener('click', closeModal);
    }

    function openModal() {
        if (!isLoggedIn) return;
        if (!modal) buildModal();
        modal.removeAttribute('hidden');
        document.body.classList.add('smt-wl-modal-open');
        loadModalContent(0);
    }

    function closeModal() {
        if (modal) modal.setAttribute('hidden', '');
        document.body.classList.remove('smt-wl-modal-open');
    }

    function loadModalContent(wishlistId) {
        modalBody.innerHTML = '<div class="smt-wl-loading">' + (i18n.loading || 'Loading...') + '</div>';
        var data = {};
        if (wishlistId) data.wishlist_id = wishlistId;
        ajax('smttool_wl_get_modal', data, function (res) {
            if (!res.success) {
                modalBody.innerHTML = '<p class="smt-wl-error">' + (i18n.error || 'Error') + '</p>';
                return;
            }
            renderModalContent(res.data);
            updateCounter(res.data.total_count);
        });
    }

    function renderModalContent(data) {
        var items      = data.items      || [];
        var wishlists  = data.wishlists  || [];
        var wishlistId = data.wishlist_id || 0;

        var html = '';

        // Wishlist tabs - show when multi_wishlist and user has >1 wishlist
        if (settings.multi_wishlist && wishlists.length > 1) {
            html += '<div class="smt-wl-modal-tabs">';
            wishlists.forEach(function (wl) {
                var tabLabel = escHtml(wl.name) + (typeof wl.count !== 'undefined' ? ' (' + wl.count + ')' : '');
                html += '<button class="smt-wl-modal-tab' + (wl.active ? ' active' : '') + '" type="button" data-wishlist-id="' + wl.id + '">' + tabLabel + '</button>';
            });
            html += '</div>';
        }

        if (!items.length) {
            html += '<p class="smt-wl-empty">' + (i18n.empty || 'Your wishlist is empty.') + '</p>';
            modalBody.innerHTML = html;
            bindModalTabClicks();
            return;
        }

        html += '<div class="smt-wl-modal-list">';
        items.forEach(function (item) {
            var thumb = item.thumbnail
                ? '<img src="' + escHtml(item.thumbnail) + '" alt="" class="smt-wl-modal-thumb" loading="lazy">'
                : '';

            var stockHtml = item.in_stock
                ? '<span class="smt-wl-stock-in">' + (i18n.in_stock || 'In stock') + '</span>'
                : '<span class="smt-wl-stock-out">' + (i18n.out_of_stock || 'Out of stock') + '</span>';

            // Add to cart: AJAX button for simple, link for variable, nothing if out of stock
            var cartBtn = '';
            if (item.can_ajax_atc) {
                cartBtn = '<button class="button smt-wl-modal-atc" type="button"' +
                    ' data-product-id="' + item.product_id + '"' +
                    ' data-wishlist-id="' + wishlistId + '">' +
                    (i18n.add_to_cart || 'Add to cart') + '</button>';
            } else if (item.is_variable && item.in_stock) {
                cartBtn = '<a href="' + escHtml(item.url) + '" class="button smt-wl-modal-atc-link">' + (i18n.choose_options || 'Choose options') + '</a>';
            }

            html += '<article class="smt-wl-modal-row" data-product-id="' + item.product_id + '">';
            html += '<a href="' + escHtml(item.url) + '" class="smt-wl-modal-img">' + thumb + '</a>';
            html += '<div class="smt-wl-modal-info">' +
                      (item.brand ? '<span class="smt-wl-modal-brand">' + escHtml(item.brand) + '</span>' : '') +
                      '<a href="' + escHtml(item.url) + '" class="smt-wl-modal-name">' + escHtml(item.name) + '</a>' +
                      // item.price is price_html — server-side wp_kses_post()'d. Safe for innerHTML.
                      '<span class="smt-wl-modal-price">' + item.price + '</span>' +
                      '<span class="smt-wl-modal-meta">' + stockHtml + '<span class="smt-wl-modal-date">' + (i18n.added_date || 'Added') + ': ' + escHtml(item.added_at) + '</span></span>' +
                    '</div>';
            html += '<div class="smt-wl-modal-action">' + cartBtn + '</div>';
            html += '<button class="smt-wl-modal-remove" type="button" data-product-id="' + item.product_id + '" aria-label="' + (i18n.remove || 'Remove') + '">&times;</button>';
            html += '</article>';
        });
        html += '</div>';
        html += '<div class="smt-wl-modal-actions"><button class="smt-wl-modal-clear button" type="button">' + (i18n.clear_all || 'Clear all') + '</button></div>';

        modalBody.innerHTML = html;

        bindModalTabClicks();

        // Add to cart (AJAX)
        modalBody.querySelectorAll('.smt-wl-modal-atc').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var pid   = this.dataset.productId;
                var wlId  = this.dataset.wishlistId;
                var $btn  = this;
                $btn.disabled    = true;
                $btn.textContent = i18n.adding || 'Adding...';

                doAddToCart(pid, wlId, function (data) {
                    $btn.disabled = false;
                    if (!data) { $btn.textContent = i18n.add_to_cart || 'Add to cart'; return; }
                    var row = modalBody.querySelector('.smt-wl-modal-row[data-product-id="' + pid + '"]');
                    if (row) row.remove();
                    if (!modalBody.querySelector('.smt-wl-modal-row')) {
                        var tbl = modalBody.querySelector('.smt-wl-modal-table, .smt-wl-modal-list');
                        var acts = modalBody.querySelector('.smt-wl-modal-actions');
                        if (tbl) tbl.remove();
                        if (acts) acts.remove();
                        modalBody.insertAdjacentHTML('beforeend', '<p class="smt-wl-empty">' + (i18n.empty || '') + '</p>');
                    }
                });
            });
        });

        // Remove single item
        modalBody.querySelectorAll('.smt-wl-modal-remove').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var pid = this.dataset.productId;
                ajax('smttool_wl_remove', { product_id: pid, wishlist_id: wishlistId }, function (res) {
                    if (!res.success) return;
                    var row = modalBody.querySelector('.smt-wl-modal-row[data-product-id="' + pid + '"]');
                    if (row) row.remove();
                    updateCounter(res.data.total_count);
                    updateAllButtons(pid, false);
                    if (!modalBody.querySelector('.smt-wl-modal-row')) {
                        var tbl = modalBody.querySelector('.smt-wl-modal-table, .smt-wl-modal-list');
                        var acts = modalBody.querySelector('.smt-wl-modal-actions');
                        if (tbl) tbl.remove();
                        if (acts) acts.remove();
                        modalBody.insertAdjacentHTML('beforeend', '<p class="smt-wl-empty">' + (i18n.empty || '') + '</p>');
                    }
                });
            });
        });

        // Clear all
        var clearBtn = modalBody.querySelector('.smt-wl-modal-clear');
        if (clearBtn) {
            clearBtn.addEventListener('click', function () {
                if (!window.confirm(i18n.confirm_clear || 'Clear all?')) return;
                ajax('smttool_wl_clear', { wishlist_id: wishlistId }, function (res) {
                    if (!res.success) return;
                    updateCounter(res.data.total_count);
                    wishlistedIds = [];
                    document.querySelectorAll('.smt-wl-btn').forEach(function (b) { setButtonState(b, false); });
                    modalBody.innerHTML = '<p class="smt-wl-empty">' + (i18n.empty || '') + '</p>';
                });
            });
        }
    }

    function bindModalTabClicks() {
        if (!modalBody) return;
        modalBody.querySelectorAll('.smt-wl-modal-tab').forEach(function (tab) {
            tab.addEventListener('click', function () {
                loadModalContent(parseInt(this.dataset.wishlistId, 10));
            });
        });
    }

    /* ------------------------------------------------------------------
     * Wishlist page: add to cart (AJAX, no page reload)
     * ------------------------------------------------------------------ */

    function initPageAddToCart() {
        document.addEventListener('click', function (e) {
            var btn = e.target.closest('.smt-wl-atc-btn');
            if (!btn) return;
            e.preventDefault();
            var pid  = btn.dataset.productId;
            var wlId = btn.dataset.wishlistId;

            btn.disabled    = true;
            btn.textContent = i18n.adding || 'Adding...';

            doAddToCart(pid, wlId, function (data) {
                btn.disabled = false;
                if (!data) { btn.textContent = i18n.add_to_cart || 'Add to cart'; return; }
                var row = btn.closest('.smt-wl-item-row');
                if (row) row.remove();

                var section = document.querySelector('.smt-wl-section[data-wishlist-id="' + wlId + '"]');
                if (section && !section.querySelector('.smt-wl-item-row')) {
                    var tbl = section.querySelector('.smt-wl-items-table');
                    if (tbl) { tbl.insertAdjacentHTML('afterend', '<p class="smt-wl-empty">' + (i18n.empty || '') + '</p>'); tbl.remove(); }
                    var footer = section.querySelector('.smt-wl-section-footer');
                    if (footer) footer.remove();
                }
            });
        });
    }

    /* ------------------------------------------------------------------
     * Wishlist page: other interactions
     * ------------------------------------------------------------------ */

    function initPageInteractions() {

        // Tab switching (multi-wishlist)
        document.addEventListener('click', function (e) {
            var tabBtn = e.target.closest('.smt-wl-tab-btn');
            if (!tabBtn) return;
            var wlId = tabBtn.dataset.wishlistId;
            var page = tabBtn.closest('.smt-wl-page');
            if (!page) return;
            page.querySelectorAll('.smt-wl-tab-btn').forEach(function (b) { b.classList.remove('active'); });
            tabBtn.classList.add('active');
            page.querySelectorAll('.smt-wl-section').forEach(function (sec) {
                sec.dataset.wishlistId === wlId ? sec.removeAttribute('hidden') : sec.setAttribute('hidden', '');
            });
        });

        // Remove item from page table
        document.addEventListener('click', function (e) {
            var btn = e.target.closest('.smt-wl-remove-page-btn');
            if (!btn) return;
            var pid  = btn.dataset.productId;
            var wlId = btn.dataset.wishlistId;
            ajax('smttool_wl_remove', { product_id: pid, wishlist_id: wlId }, function (res) {
                if (!res.success) return;
                var row = btn.closest('.smt-wl-item-row');
                if (row) row.remove();
                updateCounter(res.data.total_count);
                updateAllButtons(pid, false);
                var section = btn.closest('.smt-wl-section');
                if (section && !section.querySelector('.smt-wl-item-row')) {
                    var tbl = section.querySelector('.smt-wl-items-table');
                    if (tbl) { tbl.insertAdjacentHTML('afterend', '<p class="smt-wl-empty">' + (i18n.empty || '') + '</p>'); tbl.remove(); }
                    var footer = section.querySelector('.smt-wl-section-footer');
                    if (footer) footer.remove();
                }
            });
        });

        // Clear section
        document.addEventListener('click', function (e) {
            var btn = e.target.closest('.smt-wl-clear-page-btn');
            if (!btn) return;
            if (!window.confirm(i18n.confirm_clear || 'Clear all?')) return;
            var wlId = btn.dataset.wishlistId;
            ajax('smttool_wl_clear', { wishlist_id: wlId }, function (res) {
                if (!res.success) return;
                updateCounter(res.data.total_count);
                wishlistedIds = [];
                document.querySelectorAll('.smt-wl-btn').forEach(function (b) { setButtonState(b, false); });
                var section = btn.closest('.smt-wl-section');
                if (section) {
                    var tbl = section.querySelector('.smt-wl-items-table');
                    if (tbl) { tbl.insertAdjacentHTML('afterend', '<p class="smt-wl-empty">' + (i18n.empty || '') + '</p>'); tbl.remove(); }
                    var footer = section.querySelector('.smt-wl-section-footer');
                    if (footer) footer.remove();
                }
            });
        });

        // Comment autosave
        var commentTimers = {};
        document.addEventListener('input', function (e) {
            var input = e.target.closest('.smt-wl-comment-input');
            if (!input) return;
            var pid  = input.dataset.productId;
            var wlId = input.dataset.wishlistId;
            clearTimeout(commentTimers[pid]);
            commentTimers[pid] = setTimeout(function () {
                ajax('smttool_wl_update_comment', { product_id: pid, wishlist_id: wlId, comment: input.value }, null);
            }, 800);
        });

        // Copy share link
        document.addEventListener('click', function (e) {
            var btn = e.target.closest('.smt-wl-copy-link-btn');
            if (!btn) return;
            var url = btn.dataset.url;
            if (navigator.clipboard && url) {
                navigator.clipboard.writeText(url).then(function () {
                    var orig = btn.textContent;
                    btn.textContent = i18n.copied || 'Copied!';
                    setTimeout(function () { btn.textContent = orig; }, 2000);
                });
            }
        });

        // Create new wishlist
        document.addEventListener('click', function (e) {
            var btn = e.target.closest('.smt-wl-create-btn');
            if (!btn) return;
            var name = window.prompt(i18n.new_wishlist_name || 'New wishlist name:');
            if (!name) return;
            ajax('smttool_wl_create', { name: name }, function (res) {
                if (!res.success) { window.alert(res.data && res.data.message ? res.data.message : (i18n.error || 'Error')); return; }
                window.location.reload();
            });
        });

        // Rename wishlist
        document.addEventListener('click', function (e) {
            var btn = e.target.closest('.smt-wl-rename-btn');
            if (!btn) return;
            var wlId = btn.dataset.wishlistId;
            var name = window.prompt(i18n.rename_wishlist || 'New name:');
            if (!name) return;
            ajax('smttool_wl_rename', { wishlist_id: wlId, name: name }, function (res) {
                if (!res.success) return;
                var section = document.querySelector('.smt-wl-section[data-wishlist-id="' + wlId + '"]');
                if (section) { var el = section.querySelector('.smt-wl-section-name'); if (el) el.textContent = name; }
                var tabBtn = document.querySelector('.smt-wl-tab-btn[data-wishlist-id="' + wlId + '"]');
                if (tabBtn) { var cs = tabBtn.querySelector('.smt-wl-tab-count'); tabBtn.textContent = name + ' '; if (cs) tabBtn.appendChild(cs); }
            });
        });

        // Delete wishlist
        document.addEventListener('click', function (e) {
            var btn = e.target.closest('.smt-wl-delete-wl-btn');
            if (!btn) return;
            if (!window.confirm(i18n.confirm_delete_wl || 'Delete this wishlist?')) return;
            var wlId = btn.dataset.wishlistId;
            ajax('smttool_wl_delete', { wishlist_id: wlId }, function (res) {
                if (!res.success) { window.alert(res.data && res.data.message ? res.data.message : (i18n.error || 'Error')); return; }
                updateCounter(res.data.total_count);
                window.location.reload();
            });
        });
    }

    /* ------------------------------------------------------------------
     * Global click delegation
     * ------------------------------------------------------------------ */

    function initGlobalClicks() {
        document.addEventListener('click', function (e) {

            // Add-to-wishlist button
            var wlBtn = e.target.closest('.smt-wl-btn');
            if (wlBtn) { e.preventDefault(); closePicker(); onButtonClick(wlBtn); return; }

            // Picker: wishlist row
            var pickerItem = e.target.closest('.smt-wl-picker-item');
            if (pickerItem) { onPickerItemClick(pickerItem); return; }

            // Picker: new wishlist row
            var pickerNew = e.target.closest('.smt-wl-picker-new');
            if (pickerNew) { onPickerNewClick(pickerNew); return; }

            // Counter -> open modal
            var counterWrap = e.target.closest('.smt-wl-counter-wrap');
            if (counterWrap) {
                e.preventDefault();
                closePicker();
                if (!isLoggedIn) { showGuestMsg(counterWrap); return; }
                openModal();
                return;
            }

            // Click outside picker -> close
            if (pickerEl && !e.target.closest('.smt-wl-picker') && !e.target.closest('.smt-wl-btn')) {
                closePicker();
            }
        });

        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') { closeModal(); closePicker(); }
        });

        window.addEventListener('resize', positionPicker);
        window.addEventListener('scroll', positionPicker, true);
    }

    /* ------------------------------------------------------------------
     * Init
     * ------------------------------------------------------------------ */

    function init() {
        applyInitialButtonStates();
        initGlobalClicks();
        initPageInteractions();
        initPageAddToCart();

        // Activate first tab on wishlist page
        var firstTabBtn = document.querySelector('.smt-wl-tab-btn');
        if (firstTabBtn) firstTabBtn.classList.add('active');
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

}());
