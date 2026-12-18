(function () {
    'use strict';

    class SmtAjaxArchive {

        constructor(config) {
            this.config = config;
            this.currentRequest = null;

            this.wrapper = this.resolveWrapper(document);
            if (!this.wrapper) return;

            this.button = document.querySelector('.smt-floating-filter-button');
            this.panel  = document.getElementById('smt-filter-panel');

            // In ajaxify_blocks mode the panel is always rendered server-side but starts
            // empty - content is fetched lazily on first button click.
            // In non-ajaxify mode the panel already contains sidebar widgets at page load.
            this.sidebarLoaded = !!this.panel && !this.config.ajaxifyBlocks;

            this.init();
            this.applyInitialClasses();
        }

        init() {
            this.bindButton();
            this.bindPagination();
            this.bindSorting();
			this.bindHistory();
            this.ensureInitialHistoryState();
            this.updateFilterCounterFromUrl(window.location.href);
        }

        applyInitialClasses() {

            if (this.panel && window.innerWidth <= 992) {
                this.panel.classList.add('smt-offcanvas');
            }
        }

        resolveWrapper(doc) {
            let selector = this.config.wrapperSelector || '.smt-archive-content';

            try {
                const el = doc.querySelector(selector);
                return el || null;
            } catch (e) {
                return doc.querySelector('.smt-archive-content');
            }
        }
		
		bindHistory() {

			window.addEventListener('popstate', (event) => {
				this.fetchArchive(window.location.href, false, true, true);
			});
		}

        ensureInitialHistoryState() {
            if (!history.state || !history.state.smt) {
                history.replaceState({ smt: true }, '', window.location.href);
            }
        }

        bindButton() {
            // Panel must exist; button may live inside .smt-archive-content and gets
            // replaced on each AJAX update - use document-level delegation so the handler
            // survives innerHTML swaps without rebinding.
            if (!this.panel) return;

            document.addEventListener('click', (e) => {
                // Re-acquire button reference on every click so the badge update in
                // updateFilterCounterFromUrl() always targets the live DOM element.
                const btn = e.target.closest('.smt-floating-filter-button');
                if (!btn) return;

                this.button = btn; // keep reference current

                const isOpening = this.panel.hasAttribute('hidden');

                // Lazy-load sidebar content on first open (ajaxify_blocks mode only)
                if (isOpening && !this.sidebarLoaded) {
                    this.fetchArchive(window.location.href, false, true, false);
                }

                // Toggle visibility
                if (isOpening) {
                    this.panel.removeAttribute('hidden');
                } else {
                    this.panel.setAttribute('hidden', '');
                }

                // Mobile body lock
                if (window.innerWidth <= 992) {
                    document.body.classList.toggle('smt-panel-open', isOpening);
                }

				document.dispatchEvent(new CustomEvent('smttool_filter_panel_toggled', {
					detail: {
						open: isOpening,
						panel: this.panel
					}
				}));
            });
        }

        bindPagination() {
            if (!this.config.ajaxPagination) return;

            document.addEventListener('click', (e) => {
                const link = e.target.closest('.woocommerce-pagination a');
                if (!link) return;

                e.preventDefault();
                this.fetchArchive(link.href, true, false);
            });
        }
		
		bindSorting() {
			if (!this.config.ajaxSorting) return;

			document.addEventListener('change', (e) => {

				const select = e.target.closest('.woocommerce-ordering select');
				if (!select) return;

				e.preventDefault();
				e.stopImmediatePropagation();

				const form = select.closest('form');
				if (!form) return;

				const url = new URL(window.location.href);
				url.pathname = url.pathname.replace(/\/page\/\d+\/?$/, '/');
				url.searchParams.delete('paged');
				url.searchParams.set('orderby', select.value);

				this.fetchArchive(url.toString(), true, false);

			}, true);
		}
		
		getArchiveContext() {
            return this.config.archiveContext || { type: 'shop', slug: null };
		}
		
		/**
		 * Fetch a fresh wp_rest nonce — the one baked into the page goes stale
		 * when the page is served from a full-page cache older than the nonce
		 * lifetime. Resolves to '' on failure.
		 */
		refreshNonce() {
			if (!this.config.nonceUrl || typeof window.fetch !== 'function') {
				return Promise.resolve('');
			}
			return window.SMTTOOLRequest(this.config.nonceUrl, { method: 'POST', credentials: 'same-origin' })
				.then(r => (r.ok ? r.json() : null))
				.then(d => (d && d.nonce) || '')
				.catch(() => '');
		}

		fetchArchive(url, push = true, sidebar = true, page = true, retried = false) {

			if (!this.wrapper) return;

			if (this.currentRequest) {
				this.currentRequest.abort();
			}

			const controller = new AbortController();
			this.currentRequest = controller;

			this.wrapper.classList.add('smt-loading');

			// Second argument keeps relative pagination hrefs from throwing.
			const u = new URL(url, window.location.href);
			const search = u.search;
			const path = u.pathname;

			return window.SMTTOOLRequest(this.config.restUrl + 'archive/filter', {
				method: 'POST',
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce': this.config.nonce
				},
				credentials: 'same-origin',
				signal: controller.signal,
				body: JSON.stringify({
					search: search,
					path: path,
					archive: this.getArchiveContext(),
					sidebar: sidebar,
					page: page
				})
			})
			.then(res => {
				// 403 = stale page-cached nonce → refresh it and retry once.
				if (res.status === 403 && !retried) {
					return this.refreshNonce().then(fresh => {
						if (!fresh) {
							throw new Error('nonce refresh failed');
						}
						this.config.nonce = fresh;
						return this.fetchArchive(url, push, sidebar, page, true)
							.then(() => null); // retry owns the rest of the flow
					});
				}
				return res.json();
			})
			.then(response => {

				if (response === null) {
					return; // handled by the nonce retry above
				}

				if (!response.success) {
					throw new Error(response.message || 'REST error');
				}
				
				if (page && push && window.location.href !== url) {
					history.pushState({ smt: true }, '', url);
				}

				if (page && response.data.archive_html != null) {
					this.wrapper.innerHTML = this.cleanArchiveHtml(response.data.archive_html);
					this.updateArchiveFragments(response.data);
					const freshButton = document.querySelector('.smt-floating-filter-button');
					if (freshButton) this.button = freshButton;

					// Trigger fresh-in fade animation on the new grid. Remove first
					// so the class re-triggers on every swap.
					this.wrapper.classList.remove('smt-fresh-in');
					void this.wrapper.offsetWidth;
					this.wrapper.classList.add('smt-fresh-in');
					clearTimeout(this._freshInTimer);
					this._freshInTimer = setTimeout(() => {
						this.wrapper.classList.remove('smt-fresh-in');
					}, 500);
				}

				if (sidebar && this.config.ajaxifyBlocks && this.panel && response.data.sidebar_html != null) {
					this.panel.innerHTML = response.data.sidebar_html;
					this.sidebarLoaded = true;
					document.dispatchEvent(new CustomEvent('smttool_sidebar_loaded', {
						detail: { url: url }
					}));
				}

				if (page) {
					this.scrollToWrapper();
					this.updateFilterCounterFromUrl(url);
					document.dispatchEvent(new Event('smttool_archive_updated'));
				}
			})
			.catch(err => {
				if (err.name === 'AbortError') {
					return;
				}
				console.error('REST Archive error:', err);
				// Graceful degradation: the target URL is a real catalog URL,
				// so when AJAX fails for ANY reason the classic full-page
				// navigation always gets the visitor where they clicked —
				// never a silent dead spinner.
				window.location.assign(url);
			})
			.finally(() => {
				this.wrapper.classList.remove('smt-loading');
				if (this.currentRequest === controller) {
					this.currentRequest = null;
				}
			});
		}

		cleanArchiveHtml(html) {
			const template = document.createElement('template');
			template.innerHTML = html || '';
			template.content
				.querySelectorAll('.woocommerce-result-count, .woocommerce-ordering')
				.forEach((node) => node.remove());
			return template.innerHTML;
		}

		replaceFragment(selector, html) {
			if (html == null) return;

			const current = document.querySelector(selector);
			if (!current) return;

			const template = document.createElement('template');
			template.innerHTML = html;
			const fresh = template.content.querySelector(selector);

			if (fresh) {
				current.replaceWith(fresh);
				return;
			}

			current.innerHTML = html;
		}

		updateArchiveFragments(data) {
			this.replaceFragment('.woocommerce-result-count', data.result_count_html);
			this.replaceFragment('.woocommerce-ordering', data.ordering_html);
		}

        scrollToWrapper() {
            if (!this.wrapper) return;

            const header = document.querySelector('[data-truffle-header], .truffle-site-header');
            const adminBar = document.getElementById('wpadminbar');
            const headerOffset = header ? header.getBoundingClientRect().height : 0;
            const adminOffset = adminBar ? adminBar.getBoundingClientRect().height : 0;
            const offset = headerOffset + adminOffset + 52;
            const targetTop = this.wrapper.getBoundingClientRect().top + window.pageYOffset - offset;

            window.scrollTo({
                top: Math.max(0, targetTop),
                behavior: 'smooth'
            });
        }

        updateFilterCounterFromUrl(url) {
            if (!this.button) return;

            const params = new URL(url).searchParams;
            let count = 0;
			let hasPrice = false;

            params.forEach((value, key) => {
				if (key === 'min_price' || key === 'max_price') { hasPrice = true; return; }
				if (key.startsWith('filter_') || key === 'rating_filter' || key === 'categories' || key === 'tags' || key === 'brands') {
					count += value ? value.split(',').filter(Boolean).length : 0;
				}
            });
			
			if (hasPrice) count += 1;

            document.querySelectorAll('.smt-floating-filter-button .smt-filter-count').forEach((badge) => {
                badge.textContent = count > 0 ? `(${count})` : '';
            });
        }
    }

    document.addEventListener('DOMContentLoaded', function () {
        if (typeof SMTTOOL_AJAX_ARCHIVE !== 'undefined') {
			window.SMTTOOL_Ajax_Archive_Instance = new SmtAjaxArchive(SMTTOOL_AJAX_ARCHIVE);
        }
    });

})();
