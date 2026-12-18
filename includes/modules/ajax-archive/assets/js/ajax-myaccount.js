/**
 * SMT Ajax Engine - My Account AJAX Tabs
 * Intercepts My Account tab link clicks and swaps content without full reload.
 */
(function () {
    'use strict';

    const contentEl = document.querySelector('.woocommerce-MyAccount-content');
    const navLinks  = document.querySelectorAll('.woocommerce-MyAccount-navigation-link a');

    if (!contentEl || !navLinks.length) return;

    let controller = null;

    function setActive(link) {
        navLinks.forEach(l => {
            const li = l.closest('li');
            if (li) {
                li.classList.remove(
                    'is-active',
                    'woocommerce-MyAccount-navigation-link--is-active'
                );
            }
        });
        const li = link.closest('li');
        if (li) {
            li.classList.add(
                'is-active',
                'woocommerce-MyAccount-navigation-link--is-active'
            );
        }
    }

    function scrollWithHeaderOffset(target) {
        if (!target) return;

        const header = document.querySelector('[data-truffle-header], .truffle-site-header');
        const adminBar = document.getElementById('wpadminbar');
        const headerOffset = header ? header.getBoundingClientRect().height : 0;
        const adminOffset = adminBar ? adminBar.getBoundingClientRect().height : 0;
        const offset = Math.max(0, headerOffset + adminOffset - 28);
        const targetTop = target.getBoundingClientRect().top + window.pageYOffset - offset;

        window.scrollTo({
            top: Math.max(0, targetTop),
            behavior: 'smooth',
        });
    }

    function loadTab(href, link) {
        if (controller) controller.abort();
        controller = new AbortController();

        contentEl.classList.add('smt-myaccount-loading');

        window.SMTTOOLRequest(href, {
            signal:      controller.signal,
            credentials: 'same-origin',
            headers:     { 'X-Requested-With': 'XMLHttpRequest' },
        })
        .then(r => r.text())
        .then(html => {
            const doc = new DOMParser().parseFromString(html, 'text/html');
            const newContent = doc.querySelector('.woocommerce-MyAccount-content');
            if (newContent) contentEl.innerHTML = newContent.innerHTML;
            contentEl.classList.remove('smt-myaccount-loading');
            history.pushState({ smtTab: href }, '', href);

            const scrollTarget =
                document.querySelector('.truffle-entry-content') ||
                contentEl.closest('.woocommerce') ||
                contentEl;
            scrollWithHeaderOffset(scrollTarget);
        })
        .catch(err => {
            if (err.name !== 'AbortError') {
                // Graceful fallback
                contentEl.classList.remove('smt-myaccount-loading');
                window.location.href = href;
            }
        })
        .finally(() => { controller = null; });
    }

    navLinks.forEach(link => {
        link.addEventListener('click', function (e) {
            const href = this.href;
            if (!href || href.includes('#')) return;
            e.preventDefault();
            setActive(this);
            loadTab(href, this);
        });
    });

    // Browser back/forward: reload page for full consistency
    window.addEventListener('popstate', function (e) {
        if (e.state && e.state.smtTab) {
            window.location.reload();
        }
    });
})();
