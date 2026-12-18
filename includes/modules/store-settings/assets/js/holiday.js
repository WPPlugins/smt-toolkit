/* Seasonal assets load only after interaction. A single WebP holds both corner ornaments. */
(function () {
    'use strict';
    const config = window.SMTTOOL_HOLIDAY;
    if (!config || document.getElementById('smttool-holiday')) return;
    const sessionKey = 'smttool-holiday-hidden-' + config.key + '-' + config.date;
    function dismissed() {
        try { return !!sessionStorage.getItem(sessionKey); } catch (_) { return false; }
    }
    if (dismissed()) return;

    // Tiny local vector accents remain sharp at cursor size. The arrow tip is the hotspot.
    const gold = '<path fill="#e5b353" stroke="#a36b22" stroke-width="1" d="M12 0l2 8 6-4-4 6 8 2-8 2 4 6-6-4-2 8-2-8-6 4 4-6-8-2 8-2-4-6 6 4z"/>' +
        '<circle cx="12" cy="12" r="3" fill="#fff6df"/>';
    const crystal = '<g fill="none" stroke="white" stroke-width="1.6" stroke-linecap="round">' +
        [0,60,120].map(angle => '<path transform="rotate(' + angle + ' 12 12)" d="M12 1v22M9 4l3 3 3-3M9 20l3-3 3 3"/>').join('') + '</g>';
    const petal = '<path fill="#ef98aa" d="M4 20Q-2 5 20 2Q26 20 4 20Z"/><path fill="#fff0e6" d="M4 20L18 5Q13 15 4 20"/>';
    const bat = '<path fill="#402d46" stroke="#bc8747" d="M1 6Q6 6 10 10L10 6L12 8L14 6V10Q18 6 23 6L21 16Q17 13 16 18Q13 16 12 21Q11 16 8 18Q7 13 3 16Z"/>';
    const bow = '<path fill="#91143c" d="M10 12Q4 4 2 8T3 16L10 14 4 22 10 20 12 14 16 22 20 21 14 14Q24 18 22 9T13 11Z"/>' +
        '<circle cx="12" cy="12" r="3" fill="#ffefd7" stroke="#bf8442"/>';
    const flower = '<path fill="#f7bd32" d="M12 0l3 5 6-2-2 6 5 3-5 3 2 6-6-2-3 5-3-5-6 2 2-6-5-3 5-3-2-6 6 2z"/>' +
        '<circle cx="12" cy="12" r="5" fill="#724320"/>';
    const motifs = {
        luxury: { ink: '#811234', icon: bow, particle: crystal },
        fashion: { ink: '#533123', icon: gold, particle: crystal },
        halloween: { ink: '#342337', icon: bat, particle: bat },
        independence: { ink: '#1658a5', icon: flower, particle: flower },
        easter: { ink: '#8a2332', icon: '<path fill="#af2337" stroke="#e3b55a" d="M12 1C5 1 -3 23 12 23S19 1 12 1Z"/>' +
            '<path fill="#ffe99f" d="M12 6l2 4 4 2-4 2-2 5-2-5-4-2 4-2Z"/>', particle: petal },
        womens_day: { ink: '#9a3f5b', icon: '<path fill="#ec90ad" stroke="#ab6550" d="M12 11C-5 -7 0 15 6 14Q1 25 12 16Q23 25 18 14C24 15 29 -7 12 11Z"/>', particle: petal }
    };
    const christmas = config.key === 'christmas';
    if (!christmas && !Object.prototype.hasOwnProperty.call(motifs, config.key)) return;
    const fine = matchMedia('(hover: hover) and (pointer: fine)');
    const reduced = matchMedia('(prefers-reduced-motion: reduce)');
    const deadline = config.end * 1000;
    const automatic = christmas && config.mode !== 'fashion' && config.mode !== 'luxury';
    const switchAt = automatic ? config.switchAt * 1000 : 0;
    const host = document.createElement('div');
    host.id = 'smttool-holiday';
    host.style.cssText = 'position:fixed;inset:0;pointer-events:none;z-index:40;contain:layout style;';
    const root = host.attachShadow({mode: 'open'});
    const sheet = document.createElement('link');
    sheet.rel = 'stylesheet';
    sheet.href = config.style;
    const scene = document.createElement('div');
    scene.setAttribute('aria-hidden', 'true');
    const close = document.createElement('button');
    close.type = 'button';
    close.className = 'dismiss';
    close.textContent = '×';
    close.setAttribute('aria-label', config.close);
    close.title = config.close;
    close.onclick = function () {
        try { sessionStorage.setItem(sessionKey, '1'); } catch (_) { /* Storage may be blocked. */ }
        destroy();
    };
    const headers = Array.from(document.querySelectorAll('.truffle-site-header,#masthead,header[role="banner"],#wpadminbar'));
    let headerFrame = 0;
    function positionTop() {
        headerFrame = 0;
        let bottom = 32;
        headers.forEach(header => {
            const rect = header.getBoundingClientRect();
            if (rect.width && rect.height && rect.bottom > 0 && rect.bottom < innerHeight * .6) bottom = Math.max(bottom, rect.bottom);
        });
        host.style.setProperty('--smt-holiday-top', Math.ceil(bottom + 16) + 'px');
    }
    function queuePosition() { if (!headerFrame) headerFrame = requestAnimationFrame(positionTop); }
    const headerObserver = typeof ResizeObserver === 'function' ? new ResizeObserver(queuePosition) : null;

    let style, timer, cursorStyle;
    function render(next) {
        style = next;
        scene.className = 'scene ' + config.key + (christmas ? ' ' + style : '');
        scene.replaceChildren();
        for (const corner of ['top', 'bottom']) {
            const item = document.createElement('div');
            item.className = 'corner ' + corner;
            scene.appendChild(item);
        }
        const count = christmas ? (fine.matches ? 10 : 5) : (fine.matches ? 12 : 6);
        for (let i = 0; i < count; i++) {
            const flake = document.createElement('div');
            const glint = christmas && i % 5 === 3;
            flake.className = glint ? 'particle glint' : 'particle';
            flake.style.setProperty('--x', (5 + i * 90 / count) + 'vw');
            const duration = 18 + i % 5 * 3;
            // Stagger by a fraction of the individual fall time to fill the entire viewport.
            const phase = ((i * 7) % count + .5) / count;
            flake.style.setProperty('--duration', duration + 's');
            flake.style.setProperty('--delay', (-phase * duration) + 's');
            flake.style.setProperty('--size', (glint ? 12 : 14 + i % 3 * 5) + 'px');
            flake.style.setProperty('--drift', (i % 2 ? 52 : -52) + 'px');
            // Only fixed, local SVG fragments are inserted here.
            flake.innerHTML = '<svg viewBox="0 0 24 24">' + (glint ? gold : motifs[style].particle) + '</svg>';
            scene.appendChild(flake);
        }
    }

    function updateCursor() {
        const enabled = fine.matches && !reduced.matches;
        document.documentElement.classList.toggle('smttool-holiday-cursor', enabled);
        if (!enabled) {
            if (cursorStyle) cursorStyle.remove();
            cursorStyle = null;
            return;
        }
        const art = motifs[style];
        const cursor = '<svg xmlns="http://www.w3.org/2000/svg" width="32" height="32" viewBox="0 0 32 32">' +
            '<path fill="' + art.ink + '" stroke="white" stroke-width="1.4" stroke-linejoin="round" d="M1 1L3 22 8 17 12 26 16 24 12 15 20 15Z"/>' +
            '<g transform="translate(15 14) scale(.7)">' + art.icon + '</g></svg>';
        if (!cursorStyle) {
            cursorStyle = document.createElement('style');
            document.head.appendChild(cursorStyle);
        }
        const url = 'url("data:image/svg+xml,' + encodeURIComponent(cursor) + '") 1 1,';
        const prefix = 'html.smttool-holiday-cursor ';
        cursorStyle.textContent = prefix + 'body{cursor:' + url + 'auto}' +
            prefix + 'a[href]:not([aria-disabled="true"]),' + prefix +
            'button:enabled:not([aria-disabled="true"]){cursor:' + url + 'pointer}';
    }

    // Also run on tab restoration. Background timers can be throttled for hours.
    function sync() {
        clearTimeout(timer);
        const now = Date.now();
        if (now >= deadline || !host.isConnected || dismissed()) return destroy();
        const next = automatic ? (now < switchAt ? 'luxury' : 'fashion') : (christmas ? config.mode : config.key);
        const countChanged = host.hasAttribute('fine') !== fine.matches;
        host.toggleAttribute('fine', fine.matches);
        host.toggleAttribute('paused', document.hidden || reduced.matches);
        if (style !== next || countChanged) render(next);
        updateCursor();
        const until = now < switchAt ? Math.min(switchAt, deadline) : deadline;
        timer = setTimeout(sync, Math.min(until - now, 2147483647));
    }

    function destroy() {
        window.removeEventListener('scroll', queuePosition);
        window.removeEventListener('resize', queuePosition);
        if (headerObserver) headerObserver.disconnect();
        cancelAnimationFrame(headerFrame);
        host.remove();
        if (cursorStyle) cursorStyle.remove();
        document.documentElement.classList.remove('smttool-holiday-cursor');
        document.removeEventListener('visibilitychange', sync);
        window.removeEventListener('pageshow', sync);
        reduced.removeEventListener('change', sync);
        fine.removeEventListener('change', sync);
        clearTimeout(timer);
    }
    sheet.onerror = destroy;
    sheet.onload = function () {
        if (headerObserver) headers.forEach(header => headerObserver.observe(header));
        window.addEventListener('scroll', queuePosition, {passive: true});
        window.addEventListener('resize', queuePosition, {passive: true});
        positionTop();
        root.append(scene, close);
        document.addEventListener('visibilitychange', sync);
        window.addEventListener('pageshow', sync);
        reduced.addEventListener('change', sync);
        fine.addEventListener('change', sync);
        sync();
    };
    document.body.appendChild(host);
    root.appendChild(sheet);
})();
