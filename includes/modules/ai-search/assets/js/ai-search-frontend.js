(function ($) {
    'use strict';

    const CFG = window.SMTTOOL_AI_SEARCH || {};
    const I18N = CFG.i18n || {};

    // Per-widget state - isolates debounce, last query, and active request
    // when multiple search widgets exist on the same page.
    const widgetState = new WeakMap();

    function getState($widget) {
        const el = $widget[0];
        if (!widgetState.has(el)) {
            widgetState.set(el, { debounceTimer: null, lastQuery: '', activeRequest: null });
        }
        return widgetState.get(el);
    }

    $(document).on('input', '.smt-ais-input', function () {
        const $widget = $(this).closest('.smt-ais-widget');
        const rawQuery = $(this).val() || '';
        const query   = rawQuery.trim();
        const s       = getState($widget);

        clearTimeout(s.debounceTimer);

        if (query.length < 2) {
            clearResults($widget);
            return;
        }

        s.debounceTimer = setTimeout(() => doSearch(query, $widget), 600);
    });

    $(document).on('keydown', '.smt-ais-input', function (e) {
        if (e.key === 'Enter') {
            // The widget may be embedded inside a <form> (theme search modal,
            // sidebar) — without this, Enter submits the form and reloads.
            e.preventDefault();
            const $widget = $(this).closest('.smt-ais-widget');
            const query   = $(this).val().trim();
            if (query.length >= 2) {
                clearTimeout(getState($widget).debounceTimer);
                doSearch(query, $widget);
            }
        }
        if (e.key === 'Escape') {
            clearResults($(this).closest('.smt-ais-widget'));
        }
    });

    // Clarification answer click
    $(document).on('click', '.smt-ais-clarify-answer', function () {
        const $widget  = $(this).closest('.smt-ais-widget');
        const combined = $widget.find('.smt-ais-input').val().trim() + ' ' + $(this).text();
        $widget.find('.smt-ais-input').val(combined);
        $widget.find('.smt-ais-clarify').hide().empty();
        doSearch(combined, $widget);
    });

    /* ============================================================ */

    function doSearch(query, $widget, retry) {
        retry = retry || {};
        const s = getState($widget);
        if (!retry.force && query === s.lastQuery) return;
        s.lastQuery = query;

        if (s.activeRequest) s.activeRequest.abort();

        showLoading($widget);

        const request = $.ajax({
            url: CFG.rest_url,
            method: 'POST',
            contentType: 'application/json',
            beforeSend(xhr) {
                xhr.setRequestHeader('X-WP-Nonce', CFG.nonce);
            },
            data: JSON.stringify({ query }),
        });

        s.activeRequest = request;

        request
        .done(resp => {
            // The REST endpoint returns a plain payload object (no success
            // envelope); admin-AJAX wraps with `{success, data}`. Treat
            // either as a normal result if the payload has `intent` or
            // `products`. Only flag as error when there's a real error code.
            const isAjaxEnvelope = resp && typeof resp.success === 'boolean';
            if (isAjaxEnvelope && !resp.success && resp.data?.intent !== 'clarification') {
                showError($widget, (resp.data && resp.data.message) || resp.message || I18N.error);
                return;
            }
            const d = isAjaxEnvelope ? (resp.data || {}) : (resp || {});
            if (d.intent === 'clarification') {
                showClarification($widget, d.question);
            } else {
                renderResults($widget, d);
            }
        })
        .fail((xhr, status) => {
            if (status === 'abort') return;

            const code = xhr.responseJSON && xhr.responseJSON.code;

            // 403 = stale wp_rest nonce (page came from a full-page cache older
            // than the nonce lifetime). Fetch a fresh nonce once and retry.
            if (xhr.status === 403 && !retry.nonce && CFG.nonce_url) {
                $.ajax({ url: CFG.nonce_url, method: 'POST' })
                    .done(d => {
                        if (d && d.nonce) {
                            CFG.nonce = d.nonce;
                            doSearch(query, $widget, Object.assign({}, retry, { nonce: true, force: true }));
                        } else {
                            s.lastQuery = '';
                            showError($widget, I18N.error);
                        }
                    })
                    .fail(() => {
                        s.lastQuery = '';
                        showError($widget, I18N.error);
                    });
                return;
            }

            // Another identical query is being processed server-side — wait for
            // its result to land in the cache and retry once instead of showing
            // a generic failure.
            if (code === 'in_flight' && !retry.inflight) {
                setTimeout(() => {
                    doSearch(query, $widget, Object.assign({}, retry, { inflight: true, force: true }));
                }, 1500);
                return;
            }

            // Reset lastQuery so the user can retry the SAME query (Enter /
            // re-type) after a transient failure.
            s.lastQuery = '';
            showError($widget, (xhr.responseJSON && xhr.responseJSON.message) || I18N.error);
        })
        .always(() => {
            if (s.activeRequest === request) {
                s.activeRequest = null;
            }
        });
    }

    /* ============================================================ */

    function showLoading($widget) {
        $widget.find('.smt-ais-results').html(
            '<div class="smt-ais-loading"><span class="smt-ais-spinner"></span>' +
            esc(I18N.searching || 'Searching...') + '</div>'
        ).show();
        $widget.find('.smt-ais-chips').empty();
        $widget.find('.smt-ais-clarify').hide().empty();
    }

    function clearResults($widget) {
        getState($widget).lastQuery = '';
        $widget.find('.smt-ais-results').hide().empty();
        $widget.find('.smt-ais-chips').empty();
        $widget.find('.smt-ais-clarify').hide().empty();
    }

    function showError($widget, msg) {
        $widget.find('.smt-ais-results')
            .html('<div class="smt-ais-error">' + esc(msg) + '</div>')
            .show();
    }

    function showClarification($widget, question) {
        $widget.find('.smt-ais-results').hide().empty();
        const $c = $widget.find('.smt-ais-clarify');
        const $input = $widget.find('.smt-ais-input');
        const currentQuery = $input.val().trim();
        $c.html(
            '<span class="smt-ais-clarify-label">' + esc(I18N.clarify || 'Please clarify:') + '</span>' +
            '<span class="smt-ais-clarify-question">' + esc(question) + '</span>' +
            '<span class="smt-ais-clarify-hint">' + esc(I18N.clarify_hint || 'Enter your answer in the search field above.') + '</span>'
        ).show();

        if (currentQuery && ! currentQuery.endsWith(' - ')) {
            $input.val(currentQuery + ' - ');
        }
        $input.trigger('focus');
        if ($input[0] && typeof $input[0].setSelectionRange === 'function') {
            const end = $input.val().length;
            $input[0].setSelectionRange(end, end);
        }
    }

    function renderResults($widget, data) {
        const products = data.products || [];
        const filters  = data.filters  || {};

        // Render filter chips
        renderChips($widget, filters, data.filter_labels || []);

        const $results = $widget.find('.smt-ais-results').empty();

        if (!products.length) {
            $results.html('<div class="smt-ais-no-results">' + esc(I18N.no_results) + '</div>').show();
            return;
        }

        if (data.used_fallback) {
            // Icon is rendered via CSS (.smt-ais-fallback-note::before) so themes can swap it.
            $results.append('<div class="smt-ais-fallback-note">' + esc(I18N.fallback_note || 'Showing related products') + '</div>');
        }

        const $grid = $('<div class="smt-ais-grid">');
        products.forEach(p => $grid.append(buildCard(p)));
        $results.append($grid).show();
    }

    function renderChips($widget, filters, filterLabels) {
        const $chips = $widget.find('.smt-ais-chips').empty();
        const labels = {
            category:     '📂',
            problem:      '💡',
            product_type: '🏷',
            price_min:    '💰 ≥',
            price_max:    '💰 ≤',
        };

        Object.entries(filters).forEach(([key, val]) => {
            if (!val || key === 'keywords' || key === 'exclude' || key.startsWith('_')) return;
            if (key === 'attributes') {
                if (filterLabels.length) return;
                Object.values(val || {}).flat().forEach(attribute => {
                    if (!attribute) return;
                    const display = String(attribute).replace(/[-_]/g, ' ');
                    $chips.append('<span class="smt-ais-chip smt-ais-chip-attribute">' + esc(display) + '</span>');
                });
                return;
            }
            const prefix = labels[key] || '';
            const display = typeof val === 'object' ? JSON.stringify(val) : String(val);
            $chips.append(
                '<span class="smt-ais-chip">' + prefix + ' ' + esc(display.replace(/_/g, ' ')) + '</span>'
            );
        });

        filterLabels.forEach(label => {
            if (!label) return;
            $chips.append('<span class="smt-ais-chip smt-ais-chip-attribute">' + esc(String(label)) + '</span>');
        });

        if ((filters.keywords || []).length) {
            $chips.append('<span class="smt-ais-chip smt-ais-chip-kw">🔍 ' + esc(filters.keywords.join(', ')) + '</span>');
        }
    }

    function buildCard(p) {
        const stars = buildStars(p.rating);
        const stockClass = p.in_stock ? 'smt-ais-in-stock' : 'smt-ais-out-stock';
        const stockText  = p.in_stock ? '' : '<span class="smt-ais-stock-badge">' + esc(I18N.out_of_stock || 'Out of stock') + '</span>';

        return `
        <div class="smt-ais-card ${stockClass}">
            <a href="${esc(p.url)}" class="smt-ais-card-img-link">
                <img class="smt-ais-card-img" src="${esc(p.image)}" alt="${esc(p.name)}" loading="lazy">
                ${stockText}
            </a>
            <div class="smt-ais-card-body">
                ${p.brand ? `<span class="smt-ais-card-brand">${esc(p.brand)}</span>` : ''}
                <a href="${esc(p.url)}" class="smt-ais-card-name">${esc(p.name)}</a>
                ${p.rating_count > 0 ? `<div class="smt-ais-card-stars">${stars}<span class="smt-ais-rating-count">(${p.rating_count})</span></div>` : ''}
                <!-- price_html passes wp_kses_post() in SMTTOOL_AI_Search_Query::format(); DOMPurify is belt-and-suspenders when present. -->
                <div class="smt-ais-card-price">${(window.DOMPurify ? window.DOMPurify.sanitize(p.price_html || '') : (p.price_html || ''))}</div>
                <div class="smt-ais-card-actions">
                    ${p.in_stock
                        ? `<a href="${esc(p.url)}" class="smt-ais-atc-btn">${esc(I18N.add_to_cart || 'Add to cart')}</a>`
                        : `<a href="${esc(p.url)}" class="smt-ais-view-btn">${esc(I18N.view || 'View')}</a>`
                    }
                </div>
            </div>
        </div>`;
    }

    function buildStars(rating) {
        const full  = Math.floor(rating);
        const half  = rating - full >= 0.5 ? 1 : 0;
        const empty = 5 - full - half;
        return '★'.repeat(full) + (half ? '½' : '') + '☆'.repeat(empty);
    }

    function esc(str) {
        // Values are interpolated into ATTRIBUTES (src="...", alt="...") as
        // well as text nodes — jQuery's .text().html() escapes <>& but NOT
        // quotes, so a product name like «Шампунь "Pro"» would break out of
        // the attribute. Escape the full set manually.
        return String(str == null ? '' : str).replace(/[&<>"']/g, function (c) {
            return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c];
        });
    }

})(jQuery);
