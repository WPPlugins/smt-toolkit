(function () {
    'use strict';

    if (typeof SMTTOOL_SVG_REGISTRY === 'undefined') return;

    const form = document.getElementById('smt-svg-registry-form');
    const list = document.getElementById('smt-svg-registry-list');

    if (!form || !list) return;

    /* ----------------------------------------------------------
       UTIL: Preview Sanitizer (Admin-only lightweight layer)
    ---------------------------------------------------------- */

    function sanitizeForPreview(svgString) {

        try {
            const parser = new DOMParser();
            const doc = parser.parseFromString(svgString, 'image/svg+xml');
			
			const parseError = doc.querySelector('parsererror');
			if (parseError) return null;

            // Remove scripts
            const dangerous = [
				'script', 'foreignObject', 'iframe', 'object',
				'embed', 'a', 'animate', 'set', 'animateTransform'
			];
			dangerous.forEach(tag => {
				doc.querySelectorAll(tag).forEach(el => el.remove());
			});

            // Remove on* attributes + javascript:
            doc.querySelectorAll('*').forEach(el => {
                [...el.attributes].forEach(attr => {
                    const name = attr.name.toLowerCase();
					const value = attr.value.toLowerCase();

					// Event handlers
					if (name.startsWith('on')) {
						el.removeAttribute(attr.name);
						return;
					}

					// javascript: / data: URLs
					if (value.includes('javascript:') || value.includes('data:text/html')) {
						el.removeAttribute(attr.name);
						return;
					}

					// xlink:href
					if ((name === 'href' || name === 'xlink:href') && 
						!value.startsWith('#')) {
						el.removeAttribute(attr.name);
					}
                });
            });

            return doc.documentElement;
        } catch (e) {
            return null;
        }
    }

    /* ----------------------------------------------------------
       Preview Renderer
    ---------------------------------------------------------- */

    function updatePreview(item) {

        const textarea = item.querySelector('.smt-svg-markup');
        const preview  = item.querySelector('.smt-svg-preview');

        if (!textarea || !preview) return;

        preview.innerHTML = '';

        const raw = textarea.value.trim();
        if (!raw) return;

        const cleaned = sanitizeForPreview(raw);
        if (!cleaned) return;

        preview.appendChild(cleaned);
    }

    function initAllPreviews() {
        list.querySelectorAll('.smt-svg-item').forEach(item => {
            updatePreview(item);
        });
    }

    /* ----------------------------------------------------------
       Add New SVG Item
    ---------------------------------------------------------- */

    function createItem(index) {

		const wrapper = document.createElement('div');
		wrapper.className = 'smt-svg-item';

		// === Top Row ===
		const topRow = document.createElement('div');
		topRow.className = 'smt-svg-row smt-svg-row-top';

		// Selector input
		const selectorCol = document.createElement('div');
		selectorCol.className = 'smt-svg-col smt-svg-col-selector';

		const selectorInput = document.createElement('input');
		selectorInput.type = 'text';
		selectorInput.name = `items[${index}][selector]`;
		selectorInput.className = 'smt-svg-selector';
		selectorInput.placeholder = '.smttool_badge or #smt-svg';
		selectorCol.appendChild(selectorInput);

		// Preview
		const previewCol = document.createElement('div');
		previewCol.className = 'smt-svg-col smt-svg-col-preview';

		const previewDiv = document.createElement('div');
		previewDiv.className = 'smt-svg-preview';
		previewCol.appendChild(previewDiv);

		// Remove button
		const removeCol = document.createElement('div');
		removeCol.className = 'smt-svg-col smt-svg-col-remove';

		const removeBtn = document.createElement('button');
		removeBtn.type = 'button';
		removeBtn.className = 'button-link-delete smt-remove-svg-item';
		removeBtn.textContent = SMTTOOL_SVG_REGISTRY.i18n?.remove || 'Remove';
		removeCol.appendChild(removeBtn);

		topRow.append(selectorCol, previewCol, removeCol);

		// === Bottom Row ===
		const bottomRow = document.createElement('div');
		bottomRow.className = 'smt-svg-row smt-svg-row-bottom';

		const textarea = document.createElement('textarea');
		textarea.name = `items[${index}][svg]`;
		textarea.rows = 2;
		textarea.className = 'smt-svg-markup';
		textarea.placeholder = "<svg viewBox='0 0 100 40'>...</svg>";
		bottomRow.appendChild(textarea);

		wrapper.append(topRow, bottomRow);

		return wrapper;
	}

    function addItem() {
		const index = list.children.length;
		const item = createItem(index);

		item.style.opacity = '0';
		item.style.transform = 'translateY(6px)';
		list.appendChild(item);

		requestAnimationFrame(() => {
			item.style.transition = 'all .25s ease';
			item.style.opacity = '1';
			item.style.transform = 'translateY(0)';
		});
	}

    /* ----------------------------------------------------------
       Remove Item
    ---------------------------------------------------------- */

    function removeItem(button) {
        const item = button.closest('.smt-svg-item');
        if (!item) return;
		button.disabled = true;

        item.style.transition = 'all .2s ease';
        item.style.opacity = '0';
        item.style.transform = 'translateY(-4px)';
		
		const cleanup = () => item.remove();
		item.addEventListener('transitionend', cleanup, { once: true });
		setTimeout(() => { if (item.parentNode) cleanup(); }, 350);
    }

    /* ----------------------------------------------------------
       Collect Form Data
    ---------------------------------------------------------- */

    function collectItems() {

        const items = [];
		const seen = new Set();
		let hasDuplicates = false;

        list.querySelectorAll('.smt-svg-item').forEach(item => {

            const selector = item.querySelector('.smt-svg-selector')?.value.trim();
            const svg      = item.querySelector('.smt-svg-markup')?.value.trim();

            if (!selector || !svg) return;
			
			if (seen.has(selector)) {
				hasDuplicates = true;
				item.querySelector('.smt-svg-selector')
					.style.borderColor = '#d63638';
				return;
			}

			seen.add(selector);
			item.querySelector('.smt-svg-selector').style.borderColor = '';

            items.push({ selector, svg: svg || '' });
        });
		
		if (hasDuplicates) {
			alert(SMTTOOL_SVG_REGISTRY.i18n?.duplicate_selectors || 'Duplicate selectors found. Please fix before saving.');
			return null;
		}

        return items;
    }

    /* ----------------------------------------------------------
       Save via AJAX
    ---------------------------------------------------------- */

    function showSuccessNotice() {

        let notice = document.querySelector('.smt-svg-success');
        if (notice) notice.remove();

        notice = document.createElement('div');
        notice.className = 'smt-svg-success';
        notice.textContent = SMTTOOL_SVG_REGISTRY.i18n?.saved || 'SVG Registry saved successfully.';

        form.appendChild(notice);

        setTimeout(() => notice.remove(), 2500);
    }
	
	function setSavingState(isSaving) {

		const button  = document.getElementById('smt-svg-registry-save');
		if (!button) return;

		const text    = button.querySelector('.smt-save-text');
		const spinner = button.querySelector('.smt-save-spinner');

		if (isSaving) {
			button.disabled = true;
			if (text) text.style.display = 'none';
			if (spinner) spinner.style.display = 'inline-block';
		} else {
			button.disabled = false;
			if (text) text.style.display = 'inline';
			if (spinner) spinner.style.display = 'none';
		}
	}

    function saveRegistry() {

		const items = collectItems();
		if (items === null) return;
		if (!items.length) {
			if (!confirm(SMTTOOL_SVG_REGISTRY.i18n?.confirm_clear || 'No items to save. Clear all SVG rules?')) return;
		}

		setSavingState(true);

		window.SMTTOOLRequest(SMTTOOL_SVG_REGISTRY.ajax.url, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/x-www-form-urlencoded'
			},
			body: new URLSearchParams({
				action: 'smttool_save_svg_registry',
				nonce: SMTTOOL_SVG_REGISTRY.ajax.nonce,
				items: JSON.stringify(items)
			})
		})
		.then(res => res.json())
		.then(response => {

			if (!response.success) {
				alert(SMTTOOL_SVG_REGISTRY.i18n?.save_failed || 'Save failed.');
				setSavingState(false);
				return;
			}

			list.innerHTML = '';
			response.data.items.forEach((item, index) => {
				const el = createItem(index);
				el.querySelector('.smt-svg-selector').value = item.selector;
				el.querySelector('.smt-svg-markup').value = item.svg;
				list.appendChild(el);
				updatePreview(el);
			});

			showSuccessNotice();
			setSavingState(false);
		})
		.catch(() => {
			alert(SMTTOOL_SVG_REGISTRY.i18n?.ajax_error || 'Ajax error.');
			setSavingState(false);
		});
	}

    /* ----------------------------------------------------------
       Event Binding
    ---------------------------------------------------------- */

    document.querySelector('.smt-add-svg-item')
        ?.addEventListener('click', addItem);

    list.addEventListener('click', (e) => {
        if (e.target.classList.contains('smt-remove-svg-item')) {
            removeItem(e.target);
        }
    });

    list.addEventListener('input', (e) => {
        if (e.target.classList.contains('smt-svg-markup')) {
            updatePreview(e.target.closest('.smt-svg-item'));
        }
    });

    form.addEventListener('submit', function (e) {
        e.preventDefault();
        saveRegistry();
    });

    /* ----------------------------------------------------------
       Initial Render
    ---------------------------------------------------------- */

    initAllPreviews();

})();
