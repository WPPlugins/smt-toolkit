(function () {
    'use strict';

    class SmtAjaxExperimental {

        constructor(url) {

            this.engine = window.SMTTOOL_Ajax_Archive_Instance;
            if (!this.engine) return;

            this.panel = document.getElementById('smt-filter-panel');
            if (!this.panel) return;

            this.currentUrl = url || window.location.href;
			this._listeners = [];
			this.lastUsedDropdownKey = null;
			this.init();
        }

        init() {
			this.loadLastDropdownKey();
			this.makeDropdowns();
			this.syncUIWithUrl();
			this.initPriceSlider();
            this.bindCheckboxes();
            this.bindPriceSlider();
			this.initClearButton();
			this.initChipRemoval();
			this.bindDropdownTracking();
			this.bindArchiveUpdated();
        }
		
		_on(target, event, handler, options) {
			target.addEventListener(event, handler, options);
			this._listeners.push({ target, event, handler, options });
		}

		destroy() {
			this._listeners.forEach(({ target, event, handler, options }) => {
				target.removeEventListener(event, handler, options);
			});
			this._listeners = [];
		}

		/**
		 * After archive content updates (via fetchArchive with page=true),
		 * sync filter panel checkbox states with the current URL without
		 * re-rendering the panel.
		 */
		bindArchiveUpdated() {
			const handler = () => {
				this.syncUIWithUrl(window.location.href);
			};
			this._on(document, 'smttool_archive_updated', handler);
		}
		
		syncUIWithUrl(urlStr) {

			if (!this.panel) return;

			const url = new URL(urlStr || this.currentUrl || window.location.href);
			const params = url.searchParams;

			// --- CHECKBOXES ---
			const inputs = this.panel.querySelectorAll('input[type="checkbox"]');

			inputs.forEach(input => {

				const item = this.getFilterItemFromInput(input);
				if (!item?.type) return;

				const type = item.type;
				const value = item.value;

				let isActive = false;

				// CATEGORY
				if (type === 'taxonomy/product_cat') {
					isActive = this.isValueInParam(params, 'categories', value);
				}

				// TAG
				else if (type === 'taxonomy/product_tag') {
					isActive = this.isValueInParam(params, 'tags', value);
				}

				// GENERIC TAXONOMY
				else if (type.startsWith('taxonomy/')) {
					const tax = type.replace('taxonomy/', '');
					isActive = this.isValueInParam(params, this.getTaxonomyParamName(tax), value);
				}

				// ATTRIBUTE
				else if (type.startsWith('attribute/')) {
					const attr = type.replace('attribute/', '');
					isActive = this.isValueInParam(params, `filter_${attr}`, value);
				}

				// RATING
				else if (type === 'rating') {
					isActive = this.isValueInParam(params, 'rating_filter', value);
				}

				// STOCK
				else if (type === 'status') {
					isActive = this.isValueInParam(params, 'filter_stock_status', value);
				}

				input.checked = isActive;
			});

			this.syncPriceFromUrl(params);
			this.renderGenericTaxonomyChips(params);
		}
		
		isValueInParam(params, key, value) {

			if (!params.has(key)) return false;

			return params.get(key)
				.split(',')
				.includes(value);
		}

		getFilterItemFromInput(input) {

			const contextEl = input.closest('[data-wp-context]');
			const contextRaw = input.dataset.wpContext || contextEl?.getAttribute('data-wp-context');

			if (!contextRaw) return null;

			try {
				const context = JSON.parse(contextRaw);
				return context?.item || null;
			} catch (e) {
				return null;
			}
		}

		getFilterItemFromContextElement(el) {

			const contextEl = el?.closest('[data-wp-context]');
			const contextRaw = contextEl?.getAttribute('data-wp-context');

			if (!contextRaw) return null;

			try {
				const context = JSON.parse(contextRaw);
				return context?.item || null;
			} catch (e) {
				return null;
			}
		}

		renderGenericTaxonomyChips(params) {

			const activeBlock = this.panel.querySelector('[data-block-name="woocommerce/product-filter-active"]');
			const list = activeBlock?.querySelector('.wc-block-product-filter-removable-chips__items');
			if (!activeBlock || !list) return;

			list.querySelectorAll('[data-smt-generic-taxonomy-chip="1"]').forEach(el => el.remove());

			const existing = new Set(
				[...list.querySelectorAll('[data-wp-context]')]
					.map(el => this.getFilterItemFromContextElement(el))
					.filter(Boolean)
					.map(item => `${item.type}:${item.value}`)
			);

			const activeItems = [];
			this.panel.querySelectorAll('input[type="checkbox"]').forEach(input => {
				const item = this.getFilterItemFromInput(input);
				if (!item?.type || !item.type.startsWith('taxonomy/')) return;
				if (item.type === 'taxonomy/product_cat' || item.type === 'taxonomy/product_tag' || item.type === 'taxonomy/product_brand') return;

				const tax = item.type.replace('taxonomy/', '');
				if (!this.isValueInParam(params, this.getTaxonomyParamName(tax), item.value)) return;
				if (existing.has(`${item.type}:${item.value}`)) return;

				activeItems.push(item);
			});

			if (!activeItems.length) {
				this.updateActiveFilterVisibility(activeBlock, list);
				return;
			}

			activeItems.forEach(item => {
				const li = document.createElement('li');
				li.className = 'wc-block-product-filter-removable-chips__item';
				li.dataset.smtGenericTaxonomyChip = '1';
				li.setAttribute('data-wp-context', JSON.stringify({ item }));

				const label = document.createElement('span');
				label.className = 'wc-block-product-filter-removable-chips__label';
				label.textContent = item.label || item.ariaLabel || item.value;

				const button = document.createElement('button');
				button.type = 'button';
				button.className = 'wc-block-product-filter-removable-chips__remove';
				button.setAttribute('aria-label', label.textContent);
				button.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="25" height="25" class="wc-block-product-filter-removable-chips__remove-icon" aria-hidden="true" focusable="false"><path d="M12 13.06l3.712 3.713 1.061-1.06L13.061 12l3.712-3.712-1.06-1.06L12 10.938 8.288 7.227l-1.061 1.06L10.939 12l-3.712 3.712 1.06 1.061L12 13.061z"></path></svg><span class="screen-reader-text"></span>';
				button.querySelector('.screen-reader-text').textContent = label.textContent;

				li.append(label, button);
				list.appendChild(li);
			});

			this.updateActiveFilterVisibility(activeBlock, list);
		}

		updateActiveFilterVisibility(activeBlock, list) {

			const hasChips = !!list.querySelector('.wc-block-product-filter-removable-chips__item:not(template *)');
			activeBlock.hidden = !hasChips;
			activeBlock.classList.toggle('wc-block-product-filter--hidden', !hasChips);
		}

		getTaxonomyParamName(tax) {
			return tax === 'product_brand' ? 'brands' : `filter_${tax}`;
		}
		
		syncPriceFromUrl(params) {

			const priceBlock = this.panel.querySelector('[data-wp-context*="price"]');
			if (!priceBlock) return;

			let context;
			try {
				context = JSON.parse(priceBlock.dataset.wpContext);
			} catch {
				return;
			}

			const minRange = context.minRange;
			const maxRange = context.maxRange;

			const minInput = priceBlock.querySelector('input.min[type="range"]');
			const maxInput = priceBlock.querySelector('input.max[type="range"]');

			if (!minInput || !maxInput) return;

			const minValue = parseInt(params.get('min_price') ?? minRange, 10);
			const maxValue = parseInt(params.get('max_price') ?? maxRange, 10);

			minInput.value = minValue;
			maxInput.value = maxValue;

			minInput.dispatchEvent(new Event('input'));
			maxInput.dispatchEvent(new Event('input'));
		}
		
		makeDropdowns() {

			if (!this.panel) return;

			/* ===============================
			   CLEAN OVERLAY WRAPPER
			=============================== */
			
			this.panel.querySelectorAll('[data-wp-interactive]').forEach(el => {
				el.removeAttribute('data-wp-interactive');
			});

			this.panel.querySelectorAll('[data-wp-bind--checked]').forEach(el => {
				el.removeAttribute('data-wp-bind--checked');
			});

			this.panel.querySelectorAll('[data-wp-on--change]').forEach(el => {
				el.removeAttribute('data-wp-on--change');
			});

			this.panel.querySelectorAll('[data-wp-on--click]').forEach(el => {
				el.removeAttribute('data-wp-on--click');
			});

			this.panel.querySelectorAll('[data-wp-on--input]').forEach(el => {
				el.removeAttribute('data-wp-on--input');
			});

			const openBtn = this.panel.querySelector('.wc-block-product-filters__open-overlay');
			if (openBtn) openBtn.remove();

			this.panel.querySelectorAll(
				'.wc-block-product-filters__overlay-header,' +
				'.wc-block-product-filters__overlay-footer'
			).forEach(el => el.remove());

			const overlayContent = this.panel.querySelector(
				'.wc-block-product-filters__overlay-content'
			);

			if (overlayContent) {
				this.panel.replaceChildren(overlayContent);
			}

			/* ===============================
			   WRAP ATTRIBUTE + TAXONOMY BLOCKS
			=============================== */

			const blocks = this.panel.querySelectorAll(
				'[data-block-name="woocommerce/product-filter-attribute"],' +
				'[data-block-name="woocommerce/product-filter-taxonomy"]'
			);

			blocks.forEach(block => {

				if (block.querySelector('.smt-filter-dropdown')) return;

				const heading = block.querySelector('.wp-block-heading');
				if (!heading) return;

				// Remove "Show more"
				const showMoreBtn = block.querySelector(
					'.wc-block-product-filter-checkbox-list__show-more'
				);
				if (showMoreBtn) showMoreBtn.remove();

				// Remove Woo hidden bindings
				block.querySelectorAll('[data-wp-bind--hidden]').forEach(el => {
					el.removeAttribute('data-wp-bind--hidden');
					el.removeAttribute('hidden');
				});

				const details = document.createElement('details');
				details.className = 'smt-filter-dropdown';

				const summary = document.createElement('summary');
				summary.textContent = heading.textContent.trim();

				details.appendChild(summary);

				while (block.firstChild) {
					const child = block.firstChild;
					if (child !== heading) {
						details.appendChild(child);
					} else {
						block.removeChild(child);
					}
				}

				block.appendChild(details);
			});

			this.enableAutoCloseDropdowns();
			this.restoreLastOpenDropdown(this.panel);
		}
		
		enableAutoCloseDropdowns() {
			if (!this.panel) return;

			const dropdowns = this.panel.querySelectorAll('.smt-filter-dropdown');

			dropdowns.forEach(current => {
				const handler = () => {
					if (!current.open) return;

					dropdowns.forEach(other => {
						if (other !== current) {
							other.open = false;
						}
					});
				};

				this._on(current, 'toggle', handler);
			});
		}
		
		saveLastDropdownKey(key) {
			if (!key) return;
			this.lastUsedDropdownKey = key;
			sessionStorage.setItem('smttool_last_dropdown_key', key);
		}

		loadLastDropdownKey() {
			const key = sessionStorage.getItem('smttool_last_dropdown_key');
			this.lastUsedDropdownKey = key || null;
		}

		getSupportedFilterBlock(details) {
			return details.closest(
				'[data-block-name="woocommerce/product-filter-attribute"], ' +
				'[data-block-name="woocommerce/product-filter-taxonomy"]'
			);
		}

		getDropdownKey(details) {
			const block = this.getSupportedFilterBlock(details);

			if (!block) {
				return null;
			}

			try {
				const context = JSON.parse(block.getAttribute('data-wp-context') || '{}');
				return context.filterType || null;
			} catch (e) {
				return null;
			}
		}

		captureLastOpenDropdown() {
			if (!this.panel) return;

			const openDropdowns = this.panel.querySelectorAll('details.smt-filter-dropdown[open]');
			let lastKey = null;

			openDropdowns.forEach((details) => {
				const key = this.getDropdownKey(details);
				if (key) {
					lastKey = key;
				}
			});

			if (lastKey) {
				this.saveLastDropdownKey(lastKey);
			}
		}

		restoreLastOpenDropdown(scope = this.panel) {
			if (!this.lastUsedDropdownKey || !scope) {
				return;
			}

			const blocks = scope.querySelectorAll(
				'[data-block-name="woocommerce/product-filter-attribute"], ' +
				'[data-block-name="woocommerce/product-filter-taxonomy"]'
			);

			for (const block of blocks) {
				try {
					const context = JSON.parse(block.getAttribute('data-wp-context') || '{}');

					if (context.filterType === this.lastUsedDropdownKey) {
						const details = block.querySelector('details.smt-filter-dropdown');
						if (details) {
							details.open = true;
						}
						break;
					}
				} catch (e) {}
			}
		}

		bindDropdownTracking() {
			if (!this.panel) return;

			const handler = (e) => {
				const details = e.target.closest('details.smt-filter-dropdown');
				if (!details) return;

				const key = this.getDropdownKey(details);
				if (key) {
					this.saveLastDropdownKey(key);
				}
			};

			this._on(this.panel, 'click', handler);
			this._on(this.panel, 'change', handler);
			this._on(this.panel, 'input', handler);
		}
		
		initPriceSlider() {
			const slider = this.panel?.querySelector(
				'.wc-block-product-filter-price-slider__range'
			);

			if (!slider) return;

			const minRange = parseInt(slider.querySelector('input.min').min, 10);
			const maxRange = parseInt(slider.querySelector('input.max').max, 10);

			const minInput = slider.querySelector('input.min');
			const maxInput = slider.querySelector('input.max');

			const minText = this.panel.querySelector(
				'.wc-block-product-filter-price-slider__left input'
			);

			const maxText = this.panel.querySelector(
				'.wc-block-product-filter-price-slider__right input'
			);

			const updateUI = () => {
				let minVal = parseInt(minInput.value, 10);
				let maxVal = parseInt(maxInput.value, 10);

				if (minVal > maxVal) {
					[minVal, maxVal] = [maxVal, minVal];
				}

				minInput.value = minVal;
				maxInput.value = maxVal;

				if (minText) minText.value = minVal;
				if (maxText) maxText.value = maxVal;

				const lowPercent =
					((minVal - minRange) / (maxRange - minRange)) * 100;

				const highPercent =
					((maxVal - minRange) / (maxRange - minRange)) * 100;

				slider.style.setProperty('--low', lowPercent + '%');
				slider.style.setProperty('--high', highPercent + '%');
			};

			this._on(minInput, 'input', updateUI);
			this._on(maxInput, 'input', updateUI);

			updateUI();
		}
		
		bindCheckboxes() {
			let debounceTimer;

			const handler = (e) => {
				const checkbox = e.target.closest('input[type="checkbox"]');
				if (!checkbox) return;

				clearTimeout(debounceTimer);
				debounceTimer = setTimeout(() => {
					this.captureLastOpenDropdown();
					const url = this.buildUrlFromFilters();
					// sidebar=true: re-render panel so chips + filter variations refresh
					this.engine.fetchArchive(url, true, true, true);
				}, 300);
			};

			this._on(this.panel, 'change', handler);
		}
		
		bindPriceSlider() {

			let timeout;

			const handler = (e) => {

				const priceInput = e.target.closest('.wc-block-product-filter-price-slider input');
				if (!priceInput) return;

				clearTimeout(timeout);

				timeout = setTimeout(() => {
					this.captureLastOpenDropdown();
					const url = this.buildUrlFromFilters();
					// sidebar=true: re-render panel so chips + filter variations refresh
					this.engine.fetchArchive(url, true, true, true);
				}, 250);

			};

			this._on(this.panel, 'change', handler);
		}
		
		clearFilterParams(url) {

			const paramsToRemove = [];

			url.searchParams.forEach((value, key) => {

				if (
					key.startsWith('filter_') ||
					key.startsWith('query_type_') ||
					key === 'rating_filter' ||
					key === 'categories' ||
					key === 'tags' ||
					key === 'brands' ||
					key === 'filter_stock_status' ||
					key === 'smttool_filters'
				) {
					paramsToRemove.push(key);
				}

			});

			paramsToRemove.forEach(key => {
				url.searchParams.delete(key);
			});
			url.pathname = url.pathname.replace(/\/page\/\d+\/?$/, '/');

			url.searchParams.delete('paged');
		}
		
		buildUrlFromFilters() {

			const url = new URL(window.location.href);
			this.clearFilterParams(url);

			const attributes = {};
			const taxonomies = {};
			const ratings = [];
			const stockStatuses = [];

			const inputs = this.panel.querySelectorAll('input[type="checkbox"]:checked');

			inputs.forEach(input => {

				const item = this.getFilterItemFromInput(input);
				if (!item) return;

				const type = item.type;
				const value = item.value;

				if (!type) return;

				// RATING
				if (type === 'rating') {
					ratings.push(value);
				}

				// STOCK
				else if (type === 'status') {
					stockStatuses.push(value);
				}

				// ATTRIBUTE
				else if (type.startsWith('attribute/')) {

					const attr = type.replace('attribute/', '');

					if (!attributes[attr]) {
						attributes[attr] = [];
					}

					attributes[attr].push(value);
				}

				// TAXONOMY (tag / category / etc.)
				else if (type.startsWith('taxonomy/')) {

					const tax = type.replace('taxonomy/', '');

					if (!taxonomies[tax]) {
						taxonomies[tax] = [];
					}

					taxonomies[tax].push(value);
				}

			});

			// --- APPLY ATTRIBUTES ---
			Object.keys(attributes).forEach(attr => {

				url.searchParams.set(
					`filter_${attr}`,
					attributes[attr].join(',')
				);

				url.searchParams.set(
					`query_type_${attr}`,
					'or'
				);
			});

			// --- APPLY TAXONOMIES ---
			Object.keys(taxonomies).forEach(tax => {

				// Woo uses specific names
				if (tax === 'product_tag') {
					url.searchParams.set('tags', taxonomies[tax].join(','));
				}

				else if (tax === 'product_cat') {
					url.searchParams.set('categories', taxonomies[tax].join(','));
				}

				else if (tax === 'product_brand') {
					url.searchParams.set('brands', taxonomies[tax].join(','));
				}

				else {
					url.searchParams.set(`filter_${tax}`, taxonomies[tax].join(','));
					url.searchParams.set(`query_type_${tax}`, 'or');
				}

			});

			// --- RATING ---
			if (ratings.length) {
				url.searchParams.set('rating_filter', ratings.join(','));
			}

			// --- STOCK ---
			if (stockStatuses.length) {
				url.searchParams.set('filter_stock_status', stockStatuses.join(','));
			}

			// --- PRICE ---
			this.appendPriceParams(url);

			return url.toString();
		}
		
		appendPriceParams(url) {

		  url.searchParams.delete('min_price');
		  url.searchParams.delete('max_price');

		  const slider = this.panel.querySelector('.wc-block-product-filter-price-slider__range');
		  if (!slider) return;

		  const minInput = slider.querySelector('input.min');
		  const maxInput = slider.querySelector('input.max');
		  if (!minInput || !maxInput) return;

		  const minRange = parseInt(minInput.min, 10);
		  const maxRange = parseInt(maxInput.max, 10);

		  const minValue = parseInt(minInput.value, 10);
		  const maxValue = parseInt(maxInput.value, 10);

		  if (minValue > minRange) {
			url.searchParams.set('min_price', minValue);
		  }

		  if (maxValue < maxRange) {
			url.searchParams.set('max_price', maxValue);
		  }
		}
		
		initClearButton() {

			if (!this.panel) return;

			const clearBtn = this.panel.querySelector(
				'.wc-block-product-filter-clear-button button'
			);

			if (!clearBtn) return;

			const handler = (e) => {
				e.preventDefault();

				const baseUrl = window.location.origin + window.location.pathname;

				this.lastUsedDropdownKey = null;
				sessionStorage.removeItem('smttool_last_dropdown_key');
				// sidebar=true: re-render panel so chips clear and filter variations refresh
				this.engine.fetchArchive(baseUrl, true, true, true);
			};

			this._on(clearBtn, 'click', handler);
		}
		
		initChipRemoval() {
			if (!this.panel) return;

			const handler = (e) => {
				const btn = e.target.closest('.wc-block-product-filter-removable-chips__remove');
				if (!btn || !this.panel.contains(btn)) return;

				e.preventDefault();

				const item = this.getFilterItemFromContextElement(btn);
				if (!item) return;

				const url = new URL(window.location.href);

				this.removeFilterFromUrl(url, item);

				this.captureLastOpenDropdown();
				// sidebar=true: re-render panel so chips + filter variations refresh
				this.engine.fetchArchive(url.toString(), true, true, true);
			};

			this._on(this.panel, 'click', handler);
		}
		
		removeFilterFromUrl(url, item) {

			const type = item.type;
			const value = item.value;

			// CATEGORY
			if (type === 'taxonomy/product_cat') {
				this.removeFromCommaParam(url, 'categories', value);
				return;
			}

			// TAG
			if (type === 'taxonomy/product_tag') {
				this.removeFromCommaParam(url, 'tags', value);
				return;
			}

			if (type.startsWith('taxonomy/')) {
				const tax = type.split('/')[1];
				this.removeFromCommaParam(url, this.getTaxonomyParamName(tax), value);
				return;
			}

			// ATTRIBUTE
			if (type.startsWith('attribute/')) {

				const attr = type.split('/')[1];
				const param = 'filter_' + attr;

				this.removeFromCommaParam(url, param, value);

				return;
			}

			// RATING
			if (type === 'rating') {
				this.removeFromCommaParam(url, 'rating_filter', value);
				return;
			}

			// STOCK
			if (type === 'status') {
				url.searchParams.delete('filter_stock_status');
				return;
			}
			
			// PRICE
			if (type === 'price') {
				url.searchParams.delete('min_price');
				url.searchParams.delete('max_price');
				return;
			}
			
			// smt
			if (type === 'smttool_filters') {
				url.searchParams.delete('smttool_filters');
				return;
			}

		}
		
		removeFromCommaParam(url, param, value) {

			if (!url.searchParams.has(param)) return;

			const values = url.searchParams
				.get(param)
				.split(',')
				.filter(v => v !== value);

			if (values.length === 0) {
				url.searchParams.delete(param);
			} else {
				url.searchParams.set(param, values.join(','));
			}

		}
		
	}
	
	// Init when the sidebar was loaded via AJAX (lazy first-open)
	document.addEventListener('smttool_sidebar_loaded', (e) => {
		if (window.SMTTOOL_Ajax_Experimental_Instance?.destroy) {
			window.SMTTOOL_Ajax_Experimental_Instance.destroy();
		}
		const url = e.detail?.url || window.location.href;
		window.SMTTOOL_Ajax_Experimental_Instance = new SmtAjaxExperimental(url);
	});

	// Init immediately only when the panel already has content at page load.
	// In ajaxify_blocks mode the panel starts empty - wait for smttool_sidebar_loaded instead.
	document.addEventListener('DOMContentLoaded', () => {
		const panel = document.getElementById('smt-filter-panel');
		if (panel && panel.children.length > 0 && window.SMTTOOL_Ajax_Archive_Instance) {
			window.SMTTOOL_Ajax_Experimental_Instance = new SmtAjaxExperimental(window.location.href);
		}
	});

})();
