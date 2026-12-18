(function () {
    'use strict';

    if ( typeof SMTTOOL_REWARDS_ADMIN === 'undefined' ) { return; }

    /* =================================================================
     * Helpers
     * ================================================================= */

    function esc(str) {
        return String(str || '').replace(/[&<>"']/g, function (s) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[s];
        });
    }

    function req(endpoint, data, callback) {
        window.SMTTOOLRequest(SMTTOOL_REWARDS_ADMIN.rest_url + endpoint, {
            method:  'POST',
            headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': SMTTOOL_REWARDS_ADMIN.nonce },
            body:    JSON.stringify(data),
        })
            .then(function (r) { return r.json(); })
            .then(callback)
            .catch(function () { callback({ success: false }); });
    }

    function showMsg(el, type, text) {
        el.textContent = text;
        el.className   = 'smt-rw-msg smt-rw-msg-' + type;
        el.style.display = 'inline-block';
        setTimeout(function () { el.style.display = 'none'; }, 3500);
    }

    /* =================================================================
     * Tab switching
     * ================================================================= */

    var navLinks = document.querySelectorAll('.smt-settings-nav a[data-tab]');
    var tabs     = document.querySelectorAll('.smt-settings-tab[data-tab]');

    function activateTab(key) {
        navLinks.forEach(function (a) {
            a.classList.toggle('active', a.dataset.tab === key);
        });
        tabs.forEach(function (t) {
            t.classList.toggle('active', t.dataset.tab === key);
        });
        localStorage.setItem('smttool_rewards_tab', key);

        // Load balance table on first visit to that tab
        if (key === 'balance' && !balanceLoaded) {
            loadUsers(1, '');
        }
    }

    navLinks.forEach(function (a) {
        a.addEventListener('click', function (e) {
            e.preventDefault();
            activateTab(a.dataset.tab);
        });
    });

    activateTab(localStorage.getItem('smttool_rewards_tab') || 'settings');

    /* =================================================================
     * Save Settings
     * ================================================================= */

    var saveBtn = document.getElementById('smt-rewards-save-btn');
    var saveMsg = document.getElementById('smt-rewards-save-msg');

    function collectSettings() {
        var s = {};

        s.point_name_singular = (document.getElementById('smt-rw-name-singular') || {}).value || '';
        s.point_name_plural   = (document.getElementById('smt-rw-name-plural')   || {}).value || '';
        s.earning_mode        = (document.getElementById('smt-rw-earning-mode')  || {}).value || 'percentage';
        s.earn_percentage     = parseFloat((document.getElementById('smt-rw-earn-pct') || {}).value || 0);
        s.expiry_days         = parseInt((document.getElementById('smt-rw-expiry-days')    || {}).value || 0, 10);
        s.max_pay_percentage  = parseInt((document.getElementById('smt-rw-max-pay-pct')    || {}).value || 30, 10);
        s.emails_per_hour     = parseInt((document.getElementById('smt-rw-emails-per-hour') || {}).value || 10, 10);

        var disableStyles = document.getElementById('smt-rw-disable-frontend-styles');
        s.disable_frontend_styles = disableStyles && disableStyles.checked ? 1 : 0;

        // Roles
        s.user_roles = [];
        document.querySelectorAll('.smt-rw-role:checked').forEach(function (cb) {
            s.user_roles.push(cb.value);
        });

        // Auto actions
        s.auto_actions = {};
        ['registration', 'review', 'birthday', 'level_up'].forEach(function (ak) {
            var enabled = document.querySelector('.smt-rw-action-enabled[data-action="' + ak + '"]');
            var pts     = document.querySelector('.smt-rw-action-points[data-action="' + ak + '"]');
            var notify  = document.querySelector('.smt-rw-action-notify[data-action="' + ak + '"]');
            s.auto_actions[ak] = {
                enabled: enabled && enabled.checked ? 1 : 0,
                points:  pts    ? parseInt(pts.value, 10) : 0,
                notify:  notify ? notify.value : 'none',
            };
        });

        // Notification template
        s.notification = {
            popup_enabled: document.getElementById('smt-rw-notif-popup') && document.getElementById('smt-rw-notif-popup').checked ? 1 : 0,
            email_enabled: document.getElementById('smt-rw-notif-email') && document.getElementById('smt-rw-notif-email').checked ? 1 : 0,
            subject:       (document.getElementById('smt-rw-notif-subject') || {}).value || '',
            body:          (document.getElementById('smt-rw-notif-body')    || {}).value || '',
        };

        return s;
    }

    if (saveBtn) {
        saveBtn.addEventListener('click', function () {
            saveBtn.disabled = true;
            req('settings', collectSettings(), function (res) {
                saveBtn.disabled = false;
                if (res.success) {
                    showMsg(saveMsg, 'success', SMTTOOL_REWARDS_ADMIN.i18n.saved);
                } else {
                    showMsg(saveMsg, 'error', res.message || SMTTOOL_REWARDS_ADMIN.i18n.error);
                }
            });
        });
    }

    /* -----------------------------------------------------------------
     * Hide/show earn % row based on earning mode
     * ----------------------------------------------------------------- */

    var modeSelect       = document.getElementById('smt-rw-earning-mode');
    var pctRow           = document.getElementById('smt-rw-earn-pct-row');
    var userRolesSection = document.getElementById('smt-rw-user-roles-section');

    function syncEarnMode() {
        if (!modeSelect) return;
        var isLevel = modeSelect.value === 'user_level';
        if (pctRow)           pctRow.style.display           = isLevel ? 'none' : '';
        // When using User Level rate, roles and earn% come from Discounts module - hide both.
        if (userRolesSection) userRolesSection.style.display = isLevel ? 'none' : '';
    }

    if (modeSelect) {
        modeSelect.addEventListener('change', syncEarnMode);
        syncEarnMode();
    }

    /* =================================================================
     * User Balance Table
     * ================================================================= */

    var balanceLoaded = false;
    var currentPage   = 1;
    var currentSearch = '';

    var tbody      = document.getElementById('smt-rw-users-tbody');
    var pagination = document.getElementById('smt-rw-pagination');
    var searchInp  = document.getElementById('smt-rw-user-search');
    var searchBtn  = document.getElementById('smt-rw-user-search-btn');

    function loadUsers(page, search) {
        if (!tbody) return;

        tbody.innerHTML = '<tr><td colspan="6" class="smt-rw-loading">' + esc(SMTTOOL_REWARDS_ADMIN.i18n.loading) + '</td></tr>';
        if (pagination) pagination.innerHTML = '';

        req('users', { page: page, search: search }, function (res) {
            balanceLoaded  = true;
            currentPage    = page;
            currentSearch  = search;

            if (!res.success) {
                tbody.innerHTML = '<tr><td colspan="6">' + esc(res.message || SMTTOOL_REWARDS_ADMIN.i18n.error) + '</td></tr>';
                return;
            }

            var d = res.data;
            if (!d.users || !d.users.length) {
                tbody.innerHTML = '<tr><td colspan="6">' + esc(SMTTOOL_REWARDS_ADMIN.i18n.no_users) + '</td></tr>';
                return;
            }

            var html = '';
            d.users.forEach(function (u) {
                html += '<tr>'
                    + '<td>' + esc(u.id) + '</td>'
                    + '<td>' + esc(u.name) + '</td>'
                    + '<td>' + esc(u.email) + '</td>'
                    + '<td>' + esc(u.role) + '</td>'
                    + '<td><strong class="smt-rw-balance-cell" data-uid="' + esc(u.id) + '">' + esc(u.balance) + '</strong></td>'
                    + '<td>'
                    + '<button type="button" class="button smt-rw-btn-add" data-uid="' + esc(u.id) + '" data-name="' + esc(u.name) + '">' + esc(SMTTOOL_REWARDS_ADMIN.i18n.add) + '</button> '
                    + '<button type="button" class="button smt-rw-btn-remove" data-uid="' + esc(u.id) + '" data-name="' + esc(u.name) + '">' + esc(SMTTOOL_REWARDS_ADMIN.i18n.remove) + '</button> '
                    + '<button type="button" class="button smt-rw-btn-reset-birthday" data-uid="' + esc(u.id) + '" data-name="' + esc(u.name) + '">' + esc(SMTTOOL_REWARDS_ADMIN.i18n.reset_birthday) + '</button> '
                    + '<button type="button" class="button smt-rw-btn-history" data-uid="' + esc(u.id) + '" data-name="' + esc(u.name) + '">' + esc(SMTTOOL_REWARDS_ADMIN.i18n.history) + '</button>'
                    + '</td>'
                    + '</tr>';
            });
            tbody.innerHTML = html;

            renderPagination(d.page, d.total_pages);
        });
    }

    function renderPagination(page, totalPages) {
        if (!pagination) return;
        if (totalPages <= 1) { pagination.innerHTML = ''; return; }

        var html = '';
        if (page > 1) {
            html += '<button type="button" class="button smt-rw-page-btn" data-page="' + (page - 1) + '">&laquo;</button> ';
        }
        for (var p = Math.max(1, page - 2); p <= Math.min(totalPages, page + 2); p++) {
            html += '<button type="button" class="button smt-rw-page-btn' + (p === page ? ' button-primary' : '') + '" data-page="' + p + '">' + p + '</button> ';
        }
        if (page < totalPages) {
            html += '<button type="button" class="button smt-rw-page-btn" data-page="' + (page + 1) + '">&raquo;</button>';
        }
        pagination.innerHTML = html;
    }

    // Pagination click delegation
    if (pagination) {
        pagination.addEventListener('click', function (e) {
            var btn = e.target.closest('.smt-rw-page-btn');
            if (!btn) return;
            loadUsers(parseInt(btn.dataset.page, 10), currentSearch);
        });
    }

    // Search
    function doSearch() {
        var q = searchInp ? searchInp.value.trim() : '';
        loadUsers(1, q);
    }

    if (searchBtn) searchBtn.addEventListener('click', doSearch);
    if (searchInp) {
        searchInp.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') doSearch();
        });
    }

    /* =================================================================
     * Adjust Points Modal
     * ================================================================= */

    var adjustModal     = document.getElementById('smt-rw-adjust-modal');
    var adjustTitle     = document.getElementById('smt-rw-adjust-modal-title');
    var adjustAmount    = document.getElementById('smt-rw-adjust-amount');
    var adjustNote      = document.getElementById('smt-rw-adjust-note');
    var adjustConfirm   = document.getElementById('smt-rw-adjust-confirm');
    var adjustMsg       = document.getElementById('smt-rw-adjust-msg');
    var adjustUserId    = 0;
    var adjustType      = 'add'; // 'add' | 'remove'

    function openAdjust(uid, name, type) {
        if (!adjustModal) return;
        adjustUserId = uid;
        adjustType   = type;
        if (adjustTitle) adjustTitle.textContent = (type === 'add' ? SMTTOOL_REWARDS_ADMIN.i18n.add_points_for : SMTTOOL_REWARDS_ADMIN.i18n.remove_points_for) + ' ' + name;
        if (adjustAmount) adjustAmount.value = 10;
        if (adjustNote)   adjustNote.value   = '';
        if (adjustMsg)    adjustMsg.style.display = 'none';
        adjustModal.hidden = false;
    }

    function closeAdjust() {
        if (adjustModal) adjustModal.hidden = true;
    }

    // Open from table (delegation on tbody)
    if (tbody) {
        tbody.addEventListener('click', function (e) {
            var addBtn    = e.target.closest('.smt-rw-btn-add');
            var removeBtn = e.target.closest('.smt-rw-btn-remove');
            var resetBtn  = e.target.closest('.smt-rw-btn-reset-birthday');
            var histBtn   = e.target.closest('.smt-rw-btn-history');

            if (addBtn)    openAdjust(parseInt(addBtn.dataset.uid, 10), addBtn.dataset.name, 'add');
            if (removeBtn) openAdjust(parseInt(removeBtn.dataset.uid, 10), removeBtn.dataset.name, 'remove');
            if (resetBtn)  resetBirthday(parseInt(resetBtn.dataset.uid, 10), resetBtn.dataset.name);
            if (histBtn)   openHistory(parseInt(histBtn.dataset.uid, 10), histBtn.dataset.name, 1);
        });
    }

    function resetBirthday(uid, name) {
        if (!confirm((SMTTOOL_REWARDS_ADMIN.i18n.reset_birthday_confirm || 'Reset birthday for') + ' ' + name + '?')) {
            return;
        }

        req('reset-birthday', { user_id: uid }, function (res) {
            if (res.success) {
                alert(SMTTOOL_REWARDS_ADMIN.i18n.birthday_reset_done || SMTTOOL_REWARDS_ADMIN.i18n.saved);
            } else {
                alert((res && res.message) || SMTTOOL_REWARDS_ADMIN.i18n.error);
            }
        });
    }

    // Close buttons
    document.querySelectorAll('.smt-rewards-modal-close').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var modal = btn.closest('.smt-rewards-modal');
            if (modal) modal.hidden = true;
        });
    });

    // Close on backdrop
    document.querySelectorAll('.smt-rewards-modal').forEach(function (modal) {
        modal.addEventListener('click', function (e) {
            if (e.target === modal) modal.hidden = true;
        });
    });

    // Confirm adjust
    if (adjustConfirm) {
        adjustConfirm.addEventListener('click', function () {
            var amount = parseInt(adjustAmount ? adjustAmount.value : 0, 10);
            if (amount <= 0) {
                if (adjustMsg) showMsg(adjustMsg, 'error', SMTTOOL_REWARDS_ADMIN.i18n.amount_positive);
                return;
            }

            adjustConfirm.disabled = true;
            req('adjust', {
                user_id:     adjustUserId,
                amount:      amount,
                action_type: adjustType,
                note:        adjustNote ? adjustNote.value : '',
            }, function (res) {
                adjustConfirm.disabled = false;
                if (res.success) {
                    if (adjustMsg) showMsg(adjustMsg, 'success', SMTTOOL_REWARDS_ADMIN.i18n.saved);
                    // Update balance cell in table
                    var cell = tbody ? tbody.querySelector('.smt-rw-balance-cell[data-uid="' + adjustUserId + '"]') : null;
                    if (cell && res.data && res.data.balance !== undefined) {
                        cell.textContent = res.data.balance;
                    }
                    setTimeout(closeAdjust, 1200);
                } else {
                    if (adjustMsg) showMsg(adjustMsg, 'error', res.message || SMTTOOL_REWARDS_ADMIN.i18n.error);
                }
            });
        });
    }

    /* =================================================================
     * History Modal
     * ================================================================= */

    var historyModal     = document.getElementById('smt-rw-history-modal');
    var historyTitle     = document.getElementById('smt-rw-history-modal-title');
    var historyTbody     = document.getElementById('smt-rw-history-tbody');
    var historyPagination = document.getElementById('smt-rw-history-pagination');
    var historyUserId    = 0;

    function openHistory(uid, name, page) {
        if (!historyModal) return;
        historyUserId = uid;
        if (historyTitle) historyTitle.textContent = SMTTOOL_REWARDS_ADMIN.i18n.history_for + ' ' + name;
        historyModal.hidden = false;
        loadHistory(uid, page);
    }

    function loadHistory(uid, page) {
        if (!historyTbody) return;
        historyTbody.innerHTML = '<tr><td colspan="5" class="smt-rw-loading">' + esc(SMTTOOL_REWARDS_ADMIN.i18n.loading) + '</td></tr>';
        if (historyPagination) historyPagination.innerHTML = '';

        req('history-admin', { user_id: uid, page: page }, function (res) {
            if (!res.success || !res.data) {
                historyTbody.innerHTML = '<tr><td colspan="5">' + esc(res.message || SMTTOOL_REWARDS_ADMIN.i18n.error) + '</td></tr>';
                return;
            }

            var d = res.data;
            if (!d.rows || !d.rows.length) {
                historyTbody.innerHTML = '<tr><td colspan="5">' + esc(SMTTOOL_REWARDS_ADMIN.i18n.no_history) + '</td></tr>';
                return;
            }

            var html = '';
            d.rows.forEach(function (row) {
                var pts = parseInt(row.points, 10);
                html += '<tr>'
                    + '<td>' + esc(row.created_at ? row.created_at.substring(0, 10) : '') + '</td>'
                    + '<td><span class="smt-rewards-type smt-rewards-type-' + esc(row.type) + '">' + esc(row.type) + '</span></td>'
                    + '<td class="' + (pts > 0 ? 'smt-rewards-plus' : 'smt-rewards-minus') + '">'
                    + (pts > 0 ? '+' : '') + esc(pts.toLocaleString()) + '</td>'
                    + '<td>' + esc(row.order_id || '-') + '</td>'
                    + '<td>' + esc(row.note) + '</td>'
                    + '</tr>';
            });
            historyTbody.innerHTML = html;

            renderHistoryPagination(d.page, d.total_pages);
        });
    }

    function renderHistoryPagination(page, totalPages) {
        if (!historyPagination) return;
        if (totalPages <= 1) { historyPagination.innerHTML = ''; return; }

        var html = '';
        if (page > 1) {
            html += '<button type="button" class="button smt-rw-hist-page" data-page="' + (page - 1) + '">&laquo;</button> ';
        }
        for (var p = Math.max(1, page - 2); p <= Math.min(totalPages, page + 2); p++) {
            html += '<button type="button" class="button smt-rw-hist-page' + (p === page ? ' button-primary' : '') + '" data-page="' + p + '">' + p + '</button> ';
        }
        if (page < totalPages) {
            html += '<button type="button" class="button smt-rw-hist-page" data-page="' + (page + 1) + '">&raquo;</button>';
        }
        historyPagination.innerHTML = html;
    }

    if (historyPagination) {
        historyPagination.addEventListener('click', function (e) {
            var btn = e.target.closest('.smt-rw-hist-page');
            if (!btn) return;
            loadHistory(historyUserId, parseInt(btn.dataset.page, 10));
        });
    }

})();
