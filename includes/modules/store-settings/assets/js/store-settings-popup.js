/**
 * SMT Store - Promotional Popup
 * Shows popup on configured pages after a delay.
 * Dismissed state stored in localStorage for 7 days.
 */
(function () {
    'use strict';

    var cfg     = (window.SMTTOOL_POPUP || {}).settings || {};
    var context = (window.SMTTOOL_POPUP || {}).context   || '';

    if (!cfg.pages || !Array.isArray(cfg.pages)) return;
    if (!cfg.pages.length || !context) return;
    if (cfg.pages.indexOf(context) === -1) return;

    // Dismissed check (7-day suppression)
    var storageKey = 'smttool_popup_dismissed';
    try {
        var dismissedAt = parseInt(localStorage.getItem(storageKey) || '0', 10);
        if (dismissedAt && (Date.now() - dismissedAt) < 7 * 24 * 60 * 60 * 1000) return;
    } catch (e) {}

    var delay = Math.max(0, parseInt(cfg.delay, 10) || 3) * 1000;

    setTimeout(showPopup, delay);

    function showPopup() {
        var overlay = document.getElementById('smt-popup-overlay');
        if (!overlay) return;
        overlay.hidden = false;
        requestAnimationFrame(function () {
            overlay.classList.add('smt-popup-visible');
        });
    }

    function dismissPopup() {
        var overlay = document.getElementById('smt-popup-overlay');
        if (!overlay) return;
        overlay.classList.remove('smt-popup-visible');
        overlay.addEventListener('transitionend', function handler(e) {
            if (e.target !== overlay || e.propertyName !== 'opacity') return;
            overlay.hidden = true;
            overlay.removeEventListener('transitionend', handler);
        });
        try {
            localStorage.setItem(storageKey, String(Date.now()));
        } catch (e) {}
    }

    // Close button
    document.addEventListener('click', function (e) {
        if (e.target.closest('.smt-popup-close') || e.target.closest('.smt-popup-dismiss')) {
            dismissPopup();
        }
        // Backdrop click
        if (e.target.id === 'smt-popup-overlay') {
            dismissPopup();
        }
    });

    // Escape key
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') dismissPopup();
    });

    // btn1 with URL - dismiss after navigating
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('.smt-popup-btn-primary[href]');
        if (btn) {
            try { localStorage.setItem(storageKey, String(Date.now())); } catch (ex) {}
        }
    });

}());
