(function () {
    'use strict';

    if (typeof SMTTOOL_REWARDS === 'undefined') return;

    var cfg = SMTTOOL_REWARDS;

    /* =================================================================
     * Helpers
     * ================================================================= */

    function ajax(endpoint, data, callback) {
        window.SMTTOOLRequest(cfg.rest_url + endpoint, {
            method:  'POST',
            headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce },
            body:    JSON.stringify(data),
        })
            .then(function (r) { return r.json(); })
            .then(callback)
            .catch(function () { callback({ success: false }); });
    }

    function postAjax(action, data, callback) {
        var body = new URLSearchParams();
        body.append('action', action);
        body.append('nonce', cfg.ajax_nonce);

        Object.keys(data || {}).forEach(function (key) {
            body.append(key, data[key]);
        });

        window.SMTTOOLRequest(cfg.ajax_url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            credentials: 'same-origin',
            body: body.toString(),
        })
            .then(function (r) { return r.json(); })
            .then(callback)
            .catch(function () { callback({ success: false }); });
    }

    /* =================================================================
     * Pending popup display
     * ================================================================= */

    var popupEl = document.getElementById('smt-rewards-popups');
    if (popupEl) {
        var raw = popupEl.getAttribute('data-messages');
        var messages = [];
        try { messages = JSON.parse(raw) || []; } catch (e) {}

        if (messages.length) {
            ajax('clear-popups', {}, function () {});
            showNextPopup(messages.slice());
        }
    }

    function escapeHtml(s) {
        return String(s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function showNextPopup(queue) {
        if (!queue.length) return;

        var item = queue.shift();
        var subject = '';
        var body = '';

        // Accept either legacy string entries or new {subject, body} objects.
        if (typeof item === 'string') {
            body = item;
        } else if (item && typeof item === 'object') {
            subject = item.subject || '';
            body    = item.body || '';
        }

        if (!subject && !body) {
            showNextPopup(queue);
            return;
        }

        var overlay = document.createElement('div');
        overlay.className = 'smt-rewards-popup-overlay';

        var box = document.createElement('div');
        box.className = 'smt-rewards-popup-box';

        var parts = [];
        if (subject) {
            parts.push('<h3 class="smt-rewards-popup-title">' + escapeHtml(subject) + '</h3>');
        }
        if (body) {
            // body comes from wp_kses_post in PHP — safe to inject as HTML.
            parts.push('<div class="smt-rewards-popup-body">' + body + '</div>');
        }
        parts.push('<button type="button" class="smt-rewards-popup-close" aria-label="Close">&#x2715;</button>');
        box.innerHTML = parts.join('');

        overlay.appendChild(box);
        document.body.appendChild(overlay);

        // Animate in
        requestAnimationFrame(function () {
            requestAnimationFrame(function () {
                overlay.classList.add('smt-rewards-popup-visible');
            });
        });

        var dismissed = false;
        function dismiss() {
            if (dismissed) return;
            dismissed = true;
            overlay.classList.remove('smt-rewards-popup-visible');
            setTimeout(function () {
                if (overlay.parentNode) overlay.parentNode.removeChild(overlay);
                showNextPopup(queue);
            }, 300);
        }

        var closeBtn = box.querySelector('.smt-rewards-popup-close');
        if (closeBtn) closeBtn.addEventListener('click', dismiss);

        overlay.addEventListener('click', function (e) {
            if (e.target === overlay) dismiss();
        });

        document.addEventListener('keydown', function onKey(e) {
            if (e.key === 'Escape') {
                document.removeEventListener('keydown', onKey);
                dismiss();
            }
        });

        // Auto-dismiss after 12 seconds (long enough for users to actually read it).
        setTimeout(dismiss, 12000);
    }

    /* =================================================================
     * Cart / Checkout: Redemption field
     * ================================================================= */

    function getRedeemElements() {
        return {
            input: document.getElementById('smt-rewards-redeem-input'),
            button: document.getElementById('smt-rewards-apply-btn'),
            message: document.querySelector('.smt-rewards-redeem-msg'),
        };
    }

    function setMsg(text, type) {
        var els = getRedeemElements();
        if (!els.message) return;
        els.message.textContent   = text;
        els.message.className     = 'smt-rewards-redeem-msg smt-rewards-msg-' + (type || '');
        els.message.style.display = text ? 'block' : 'none';
    }

    function syncRedeemUi(points, message) {
        var els = getRedeemElements();
        if (els.input) els.input.value = points > 0 ? points : '';
        if (els.button) els.button.textContent = cfg.i18n.apply || 'Apply';
        if (message) setMsg(message, 'success');
        hideNativePointsFeeRows();
    }

    function hideNativePointsFeeRows() {
        document.querySelectorAll('.smt-rewards-fee-marker').forEach(function (marker) {
            var row = marker.closest('tr');
            if (row) row.style.display = 'none';
        });
    }

    function refreshCartTotals(callback) {
        window.SMTTOOLRequest(window.location.href, {
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
        })
            .then(function (r) { return r.text(); })
            .then(function (html) {
                var parser = new DOMParser();
                var doc = parser.parseFromString(html, 'text/html');
                var newTotals = doc.querySelector('.cart_totals');
                var curTotals = document.querySelector('.cart_totals');

                if (newTotals && curTotals) {
                    curTotals.replaceWith(newTotals);
                    if (typeof jQuery !== 'undefined') {
                        jQuery(document.body).trigger('updated_cart_totals');
                    }
                    if (typeof callback === 'function') callback();
                    return;
                }

                window.location.reload();
            })
            .catch(function () {
                window.location.reload();
            });
    }

    function triggerCartUpdate(callback) {
        if (cfg.is_checkout && typeof jQuery !== 'undefined') {
            var $body = jQuery('body');
            $body.one('updated_checkout', function () {
                hideNativePointsFeeRows();
                if (typeof callback === 'function') callback();
            });
            $body.trigger('update_checkout');
            return;
        }

        if (cfg.is_cart) {
            refreshCartTotals(callback);
            return;
        }

        if (typeof callback === 'function') callback();
    }

    hideNativePointsFeeRows();

    if (typeof jQuery !== 'undefined') {
        jQuery(document.body).on('updated_checkout updated_cart_totals', hideNativePointsFeeRows);
    }

    document.addEventListener('click', function (e) {
        var applyBtn = e.target && e.target.closest ? e.target.closest('#smt-rewards-apply-btn') : null;
        var removeBtn = e.target && e.target.closest ? e.target.closest('.smt-rewards-remove-points') : null;
        if (!applyBtn && !removeBtn) return;

        e.preventDefault();

        if (removeBtn) {
            removeBtn.disabled = true;
            postAjax('smttool_rewards_apply_points', { points: 0 }, function (res) {
                removeBtn.disabled = false;
                if (res.success) {
                    triggerCartUpdate(function () {
                        syncRedeemUi(0, cfg.i18n.removed);
                    });
                } else {
                    setMsg((res.data && res.data.message) || res.message || cfg.i18n.error, 'error');
                }
            });
            return;
        }

        var redeemInput = document.getElementById('smt-rewards-redeem-input');
        if (!redeemInput) return;

        var points  = parseInt(redeemInput.value, 10) || 0;
        var applied = points > 0;

        if (!applied) {
            setMsg(cfg.i18n.error, 'error');
            return;
        }

        if (points > cfg.balance) {
            redeemInput.value = cfg.balance;
            points = cfg.balance;
        }

        applyBtn.disabled = true;
        postAjax('smttool_rewards_apply_points', { points: points }, function (res) {
            applyBtn.disabled = false;
            if (res.success) {
                var appliedPoints = res.data && res.data.applied !== undefined ? parseInt(res.data.applied, 10) : points;
                syncRedeemUi(appliedPoints, cfg.i18n.applied);
                setTimeout(function () {
                    triggerCartUpdate(function () {
                        syncRedeemUi(appliedPoints, cfg.i18n.applied);
                    });
                }, 250);
            } else {
                setMsg((res.data && res.data.message) || res.message || cfg.i18n.error, 'error');
            }
        });
    });

    document.addEventListener('input', function (e) {
        if (!e.target || e.target.id !== 'smt-rewards-redeem-input') return;
        var v = parseInt(e.target.value, 10);
        if (!isNaN(v) && v > cfg.balance) e.target.value = cfg.balance;
        if (!isNaN(v) && v < 0)           e.target.value = 0;
    });

    /* =================================================================
     * My Account - enroll form (AJAX)
     * ================================================================= */

    var enrollForm = document.getElementById('smt-rewards-enroll-form');
    var enrollMsg  = enrollForm ? enrollForm.querySelector('.smt-rewards-enroll-msg') : null;
    var enrollSave = enrollForm ? enrollForm.querySelector('.smt-rewards-enroll-save') : null;

    if (enrollForm) {
        enrollForm.addEventListener('submit', function (e) {
            e.preventDefault();
            var cb = document.getElementById('smt-rewards-enrolled');
            if (enrollSave) enrollSave.disabled = true;

            ajax('enroll', {
                enrolled: cb && cb.checked ? 1 : 0,
            }, function (res) {
                if (enrollSave) enrollSave.disabled = false;
                if (enrollMsg) {
                    enrollMsg.textContent   = res.success ? (cfg.i18n.saved || 'OK Saved') : (res.message || cfg.i18n.error || 'Error');
                    enrollMsg.style.display = 'inline';
                    setTimeout(function () { enrollMsg.style.display = 'none'; }, 2500);
                }
                if (res.success) {
                    setTimeout(function () { window.location.reload(); }, 800);
                }
            });
        });
    }

    /* =================================================================
     * My Account - birthday form (AJAX)
     * ================================================================= */

    var bdayForm = document.getElementById('smt-rewards-birthday-form');
    var bdayMsg  = bdayForm ? bdayForm.querySelector('.smt-rewards-birthday-msg') : null;
    var bdaySave = bdayForm ? bdayForm.querySelector('[type="submit"]') : null;

    if (bdayForm) {
        bdayForm.addEventListener('submit', function (e) {
            e.preventDefault();
            var inp = document.getElementById('smt-rewards-birthday');
            if (!inp || !inp.value) return;
            if (bdaySave) bdaySave.disabled = true;

            ajax('birthday', { birthday: inp.value }, function (res) {
                if (bdaySave) bdaySave.disabled = false;
                if (bdayMsg) {
                    bdayMsg.textContent   = res.success
                        ? (cfg.i18n.birthday_saved || 'OK Saved')
                        : (res.message || cfg.i18n.error);
                    bdayMsg.style.display = 'inline';
                }
                if (res.success) {
                    setTimeout(function () { window.location.reload(); }, 800);
                }
            });
        });
    }

    /* =================================================================
     * My Account - load more history
     * ================================================================= */

    var loadMoreBtn = document.querySelector('.smt-rewards-load-more');

    if (loadMoreBtn) {
        // Find the closest table body (previous table)
        var histTable = loadMoreBtn.closest('.smt-rewards-account') ?
            loadMoreBtn.closest('.smt-rewards-account').querySelector('.smt-rewards-history-table tbody') : null;

        var histOffset = parseInt(loadMoreBtn.getAttribute('data-offset') || 20, 10);

        loadMoreBtn.addEventListener('click', function () {
            loadMoreBtn.disabled    = true;
            loadMoreBtn.textContent = cfg.i18n.loading || 'Loading...';

            ajax('history', { offset: histOffset }, function (res) {
                loadMoreBtn.disabled    = false;
                loadMoreBtn.textContent = cfg.i18n.load_more || 'Load more';

                if (res.success && res.data && res.data.html) {
                    if (histTable) {
                        histTable.insertAdjacentHTML('beforeend', res.data.html);
                    }
                    histOffset += 20;
                    loadMoreBtn.setAttribute('data-offset', histOffset);

                    if (!res.data.has_more) {
                        loadMoreBtn.style.display = 'none';
                    }
                }
            });
        });
    }

})();
