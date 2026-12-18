(() => {
    const root = document.getElementById('smt-product-feeds');
    if (!root) return;

    const links = root.querySelectorAll('.smt-settings-nav a');
    const panels = root.querySelectorAll('.smt-settings-tab');
    function showTab() {
        const hash = Array.from(links).some(link => link.hash === location.hash) ? location.hash : '#general';
        links.forEach(link => link.classList.toggle('active', link.hash === hash));
        panels.forEach(panel => panel.classList.toggle('active', '#' + panel.dataset.tab === hash));
    }

    window.addEventListener('hashchange', showTab);
    showTab();
    root.addEventListener('invalid', event => {
        const panel = event.target.closest('.smt-settings-tab');
        if (panel) {
            location.hash = panel.dataset.tab;
            showTab();
        }
    }, true);

    const copy = root.querySelector('[data-copy-feed]');
    if (copy) {
        const label = copy.textContent;
        copy.addEventListener('click', async () => {
            const input = root.querySelector('input[readonly]');
            try {
                await navigator.clipboard.writeText(input.value);
                copy.textContent = copy.dataset.copied;
                setTimeout(() => { copy.textContent = label; }, 1800);
            } catch {
                input.select();
            }
        });
    }
})();
