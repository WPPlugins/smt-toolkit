/**
 * SMT Toolkit — Checkout helpers
 *   1. Phone-mask: normalizes any [type="tel"] on checkout to "+38 050 123 45 67".
 *      00 prefix → +, 10-digit 0XX → +38 prefix. Length ≠ 13 highlighted.
 *   2. Nova Poshta picker: city autocomplete + warehouse dropdown bound to a
 *      configured target field. Empty city → "НП: " prefix + hint.
 */
(function () {
    'use strict';

    if (typeof SMTTOOL_CHECKOUT === 'undefined') return;

    var cfg = SMTTOOL_CHECKOUT;
    var i18n = cfg.i18n || {};

    document.addEventListener('DOMContentLoaded', function () {
        if (cfg.phone_mask) initPhoneMask();
        if (cfg.np && cfg.np.enabled) initNovaPoshta();
    });

    // Re-apply after Woo redraws checkout (e.g. shipping method change).
    if (typeof jQuery !== 'undefined') {
        jQuery(document.body).on('updated_checkout', function () {
            if (cfg.phone_mask) initPhoneMask();
            if (cfg.np && cfg.np.enabled) initNovaPoshta();
        });
    }

    /* ==================================================
       1. PHONE MASK
    ================================================== */

    function initPhoneMask() {
        var inputs = document.querySelectorAll(
            'form.woocommerce-checkout input[type="tel"], form.checkout input[type="tel"]'
        );

        inputs.forEach(function (input) {
            if (input.dataset.smtPhoneMask === '1') return;
            input.dataset.smtPhoneMask = '1';

            // Format on input + on initial mount (autofilled values).
            var handler = function () {
                var formatted = formatPhone(input.value);
                if (formatted !== input.value) {
                    var caret  = input.selectionStart;
                    var oldLen = input.value.length;
                    input.value = formatted;
                    // Try to keep the caret near its original position. Delta
                    // must use the PRE-assignment length, otherwise it's 0.
                    if (caret !== null) {
                        var pos = caret + (formatted.length - oldLen);
                        pos = Math.max(0, Math.min(formatted.length, pos));
                        try { input.setSelectionRange(pos, pos); } catch (e) {}
                    }
                }
                // Accept 10–16 digit international numbers (UA + foreign).
                var digitCount = (input.value.match(/\d/g) || []).length;
                input.classList.toggle(
                    'smt-phone-invalid',
                    input.value.length > 0 && (digitCount < 10 || digitCount > 16)
                );
            };

            input.addEventListener('input', handler);
            input.addEventListener('blur',  handler);

            if (input.value) handler();
        });
    }

    function formatPhone(raw) {
        if (!raw) return '';

        // Keep digits and one leading +.
        var hasPlus = raw.trim().charAt(0) === '+';
        var digits  = raw.replace(/\D/g, '');

        // "00..." prefix → treat as international "+...".
        if (digits.indexOf('00') === 0) {
            digits = digits.substring(2);
            hasPlus = true;
        }

        // Local Ukrainian short form "0XX..." (10 digits, starts with 0) → "+38" + rest.
        if (!hasPlus && digits.length === 10 && digits.charAt(0) === '0') {
            digits = '38' + digits;
            hasPlus = true;
        }

        // If no + and no triggering pattern — assume it's still being typed locally.
        // Final canonical for UA: +38 0XX XXX XX XX (13 chars including +).
        if (!hasPlus) {
            // Try to prefix 38 for any 9–12 digit number starting with 0.
            if (digits.length >= 10 && digits.charAt(0) === '0') {
                digits = '38' + digits;
                hasPlus = true;
            }
        }

        if (digits.length === 0) return hasPlus ? '+' : '';

        // Build "+CC AAA BBB CC DD" for 12-digit international numbers; for shorter,
        // we group in 3s from the country code outwards.
        var prefix  = hasPlus ? '+' : '';
        var groups;
        if (digits.length === 12 && digits.indexOf('38') === 0) {
            // Ukraine canonical
            groups = [digits.slice(0,2), digits.slice(2,5), digits.slice(5,8), digits.slice(8,10), digits.slice(10,12)];
        } else if (digits.length >= 10) {
            // Generic: CC(1-3) + 3-3-2-2
            var cc = digits.length > 11 ? digits.slice(0,3) : digits.slice(0,2);
            var rest = digits.slice(cc.length);
            groups = [cc];
            for (var i = 0; i < rest.length; i += 3) {
                groups.push(rest.slice(i, i + 3));
            }
        } else {
            // Short — keep as-is, no grouping yet.
            groups = [digits];
        }
        return prefix + groups.filter(Boolean).join(' ').trim();
    }

    /* ==================================================
       2. NOVA POSHTA
    ================================================== */

    var npState = {
        cityRef:        '',
        cityLabel:      '',
        cityArea:       '',
        warehouseRef:   '',
        warehouseLabel: '',
        cityInput:      null,
        targetInput:    null,
        warehouseList:  null,
        filter:         'all', // 'all' | 'branch' | 'locker'
        cityDebounce:   null,
        warehouseCache: null,
        selectingCity:  false,
        cityCandidates: [],
        warehouseRequestId: 0,
    };

    function initNovaPoshta() {
        var citySel   = '#' + cfg.np.city_field;
        var targetSel = '#' + cfg.np.target_field;

        var city   = document.querySelector(citySel);
        var target = document.querySelector(targetSel);

        if (!target) return;

        // Idempotency.
        if (target.dataset.smtNpInit === '1') {
            // Already set up — re-bind value listeners only.
            return;
        }
        target.dataset.smtNpInit = '1';

        npState.cityInput   = city;
        npState.targetInput = target;

        // Hidden inputs for the order meta. We only persist NP refs — the
        // human-readable label is written into the standard billing_address_2
        // field which WooCommerce already saves and displays in admin.
        ensureHidden(target.form || target.closest('form'), 'smttool_np_warehouse_ref', '');
        ensureHidden(target.form || target.closest('form'), 'smttool_np_city_ref',      '');
        ensureHidden(target.form || target.closest('form'), 'smttool_np_city_area',     '');

        // Build dropdown container next to target input.
        var dropdown = buildDropdownShell(target);
        npState.warehouseList = dropdown;

        // Target field interactions.
        target.setAttribute('autocomplete', 'off');
        target.addEventListener('focus', function () {
            openDropdown(dropdown);
            refreshWarehouseDropdown();
        });
        target.addEventListener('input', function () {
            if (!getCityValue()) {
                ensureNpPrefix(target);
            }
            // Live-filter existing dropdown items by typed text.
            filterDropdownByText(dropdown, target.value);
        });
        target.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') closeDropdown(dropdown);
        });
        document.addEventListener('click', function (e) {
            if (!dropdown.contains(e.target) && e.target !== target) closeDropdown(dropdown);
        });

        // City field interactions — autocomplete (if present).
        if (city) {
            attachCityAutocomplete(city);
            // When user picks a new city, invalidate warehouse cache.
            city.addEventListener('change', function () {
                if (npState.selectingCity) {
                    return;
                }

                if (getCityValue() !== getSelectedCityDisplay()) {
                    clearSelectedCity();
                }
            });
        }
    }

    function getCityValue() {
        return (npState.cityInput && npState.cityInput.value || '').trim();
    }

    function ensureNpPrefix(input) {
        var prefix = (i18n.np_prefix || 'НП:') + ' ';
        if (input.value.indexOf(prefix) !== 0) {
            input.value = prefix + input.value.replace(/^НП:\s*/i, '');
        }
    }

    /* ---------- Dropdown UI ---------- */

    function buildDropdownShell(target) {
        var existing = target.parentNode.querySelector('.smt-np-dropdown');
        if (existing) return existing;

        var wrap = document.createElement('div');
        wrap.className = 'smt-np-dropdown';
        wrap.setAttribute('role', 'listbox');
        wrap.hidden = true;

        var head = document.createElement('div');
        head.className = 'smt-np-dropdown-head';
        head.innerHTML =
            '<div class="smt-np-filters">' +
                '<label><input type="radio" name="smt-np-filter" value="all" checked> ' + esc(i18n.np_filter_all || 'All') + '</label>' +
                '<label><input type="radio" name="smt-np-filter" value="branch"> ' + esc(i18n.np_filter_branch || 'Відділення') + '</label>' +
                '<label><input type="radio" name="smt-np-filter" value="locker"> ' + esc(i18n.np_filter_locker || 'Поштомати') + '</label>' +
            '</div>';
        wrap.appendChild(head);

        var body = document.createElement('div');
        body.className = 'smt-np-dropdown-body';
        wrap.appendChild(body);

        head.querySelectorAll('input[name="smt-np-filter"]').forEach(function (rb) {
            rb.addEventListener('change', function () {
                npState.filter = rb.value;
                renderWarehouseRows();
            });
        });

        // Position relative to input.
        var holder = target.parentNode;
        if (window.getComputedStyle(holder).position === 'static') {
            holder.style.position = 'relative';
        }
        holder.appendChild(wrap);

        return wrap;
    }

    function openDropdown(dropdown) { dropdown.hidden = false; }
    function closeDropdown(dropdown){ dropdown.hidden = true; }

    function filterDropdownByText(dropdown, text) {
        var needle = text.replace(/^НП:\s*/i, '').toLowerCase().trim();
        dropdown.querySelectorAll('.smt-np-row').forEach(function (row) {
            if (!needle) { row.style.display = ''; return; }
            row.style.display = (row.dataset.search || '').indexOf(needle) !== -1 ? '' : 'none';
        });
    }

    /* ---------- Warehouse fetch + render ---------- */

    function refreshWarehouseDropdown() {
        var body = npState.warehouseList.querySelector('.smt-np-dropdown-body');
        body.innerHTML = '';

        if (!getCityValue()) {
            body.innerHTML = '<div class="smt-np-hint">' + esc(i18n.np_fill_city || 'Fill city first') + '</div>';
            return;
        }

        // Have we already loaded for this city?
        if (npState.warehouseCache && npState.warehouseCache.city === getCityValue() && npState.warehouseCache.cityRef === npState.cityRef) {
            renderWarehouseRows();
            return;
        }

        // Need city_ref. If we don't have one yet (user typed city manually,
        // didn't pick from autocomplete), try a quick resolve.
        if (!npState.cityRef) {
            body.innerHTML = '<div class="smt-np-hint">' + esc(i18n.np_loading || 'Loading…') + '</div>';
            resolveCityRefThen(getCityValue(), function (ok) {
                if (!ok) {
                    body.innerHTML = '<div class="smt-np-hint">' + esc(i18n.np_choose_city || i18n.np_no_results || 'Оберіть місто зі списку разом з областю') + '</div>';
                    return;
                }
                fetchWarehousesAndRender();
            });
            return;
        }

        fetchWarehousesAndRender();
    }

    function fetchWarehousesAndRender() {
        var body = npState.warehouseList.querySelector('.smt-np-dropdown-body');
        body.innerHTML = '<div class="smt-np-hint">' + esc(i18n.np_loading || 'Loading…') + '</div>';

        var candidates = npState.cityCandidates.length
            ? npState.cityCandidates.slice()
            : [{ ref: npState.cityRef, label: npState.cityLabel, area: npState.cityArea }];
        var currentIndex = candidates.findIndex(function (city) {
            return city.ref === npState.cityRef;
        });

        if (currentIndex > 0) {
            candidates = candidates.slice(currentIndex).concat(candidates.slice(0, currentIndex));
        }

        var requestId = ++npState.warehouseRequestId;
        fetchWarehousesForCandidate(candidates, 0, requestId, body);
    }

    function fetchWarehousesForCandidate(candidates, index, requestId, body) {
        if (requestId !== npState.warehouseRequestId || !candidates[index]) {
            return;
        }

        var candidate = candidates[index];
        applyCityCandidate(candidate);

        npFetch('np/warehouses', { city_ref: candidate.ref, lang: cfg.np.lang || 'ua' })
            .then(function (data) {
                if (requestId !== npState.warehouseRequestId) {
                    return;
                }

                if (!data || data.fallback || !data.warehouses) {
                    body.innerHTML = '<div class="smt-np-hint">' + esc(i18n.np_error || 'Could not reach Nova Poshta') + '</div>';
                    return;
                }

                if (!data.warehouses.length && candidates[index + 1]) {
                    fetchWarehousesForCandidate(candidates, index + 1, requestId, body);
                    return;
                }

                npState.warehouseCache = { city: getCityValue(), cityRef: candidate.ref, list: data.warehouses };
                renderWarehouseRows();
            })
            .catch(function () {
                if (requestId !== npState.warehouseRequestId) {
                    return;
                }
                body.innerHTML = '<div class="smt-np-hint">' + esc(i18n.np_error || 'Could not reach Nova Poshta') + '</div>';
            });
    }

    function renderWarehouseRows() {
        var body = npState.warehouseList.querySelector('.smt-np-dropdown-body');
        body.innerHTML = '';

        var rows = (npState.warehouseCache && npState.warehouseCache.list) || [];
        if (!rows.length) {
            body.innerHTML = '<div class="smt-np-hint">' + esc(i18n.np_no_warehouses || 'У цьому місті відділень не знайдено') + '</div>';
            return;
        }

        rows.forEach(function (w) {
            if (npState.filter !== 'all' && w.type !== npState.filter) return;

            var row = document.createElement('div');
            row.className = 'smt-np-row smt-np-row--' + w.type;
            row.dataset.ref   = w.ref;
            row.dataset.label = w.label;
            row.dataset.search = ((w.number || '') + ' ' + (w.short || '') + ' ' + (w.label || '')).toLowerCase();

            row.innerHTML =
                '<span class="smt-np-num">№' + esc(w.number || '') + '</span>' +
                '<span class="smt-np-label">' + esc(w.short || w.label) + '</span>' +
                (w.schedule ? '<span class="smt-np-schedule">' + esc(w.schedule) + '</span>' : '') +
                (w.max_weight ? '<span class="smt-np-weight">' + esc((i18n.np_weight_label || 'до') + ' ' + w.max_weight + ' ' + (i18n.np_kg || 'кг')) + '</span>' : '');

            row.addEventListener('click', function () {
                selectWarehouse(w);
            });
            body.appendChild(row);
        });

        // Apply any text the user has already typed.
        if (npState.targetInput) {
            filterDropdownByText(npState.warehouseList, npState.targetInput.value);
        }
    }

    function selectWarehouse(w) {
        npState.warehouseRef = w.ref;
        if (npState.targetInput) {
            npState.targetInput.value = w.label;
            // Notify Woo about the value change so it persists and updates fragments.
            npState.targetInput.dispatchEvent(new Event('change', { bubbles: true }));
        }
        setHidden('smttool_np_warehouse_ref', w.ref);
        closeDropdown(npState.warehouseList);
    }

    /* ---------- City autocomplete ---------- */

    function attachCityAutocomplete(input) {
        if (input.dataset.smtNpCityAc === '1') return;
        input.dataset.smtNpCityAc = '1';
        input.setAttribute('autocomplete', 'off');

        var holder = input.parentNode;
        if (window.getComputedStyle(holder).position === 'static') {
            holder.style.position = 'relative';
        }
        var box = document.createElement('div');
        box.className = 'smt-np-city-ac';
        box.hidden = true;
        holder.appendChild(box);

        input.addEventListener('input', function () {
            clearTimeout(npState.cityDebounce);
            var q = input.value.trim();
            if (q !== getSelectedCityDisplay()) {
                clearSelectedCity();
            }
            if (q.length < 2) { box.hidden = true; return; }
            npState.cityDebounce = setTimeout(function () {
                box.innerHTML = '<div class="smt-np-hint">' + esc(i18n.np_searching || 'Пошук...') + '</div>';
                box.hidden = false;
                npFetch('np/cities', { q: q, lang: cfg.np.lang || 'ua' }).then(function (data) {
                    if (!data || !data.cities || !data.cities.length) {
                        box.innerHTML = '<div class="smt-np-hint">' + esc(i18n.np_no_results || 'Нічого не знайдено') + '</div>';
                        return;
                    }
                    box.innerHTML = '';
                    data.cities.forEach(function (c) {
                        var row = document.createElement('div');
                        row.className = 'smt-np-city-row';
                        row.innerHTML = '<span class="smt-np-city-name">' + esc(c.label) + '</span>' +
                                        (c.area ? '<span class="smt-np-city-area">' + esc(c.area) + '</span>' : '');
                        row.addEventListener('click', function () {
                            selectCity(c, getEquivalentCities(data.cities, c));
                            // Trigger change so other listeners (Woo) update.
                            npState.selectingCity = true;
                            input.dispatchEvent(new Event('change', { bubbles: true }));
                            npState.selectingCity = false;
                            box.hidden = true;
                        });
                        box.appendChild(row);
                    });
                }).catch(function () {
                    box.innerHTML = '<div class="smt-np-hint">' + esc(i18n.np_error || 'Помилка') + '</div>';
                });
            }, 280);
        });

        document.addEventListener('click', function (e) {
            if (e.target !== input && !box.contains(e.target)) box.hidden = true;
        });
    }

    function resolveCityRefThen(value, done) {
        var parsed = parseCityInput(value);
        if (parsed.city.length < 2) { done(false); return; }
        npFetch('np/cities', { q: parsed.city, lang: cfg.np.lang || 'ua' }).then(function (data) {
            if (data && data.cities && data.cities.length === 1) {
                selectCity(data.cities[0], data.cities);
                done(true);
            } else if (data && data.cities && data.cities.length) {
                var exact = data.cities.filter(function (city) {
                    if ((city.label || '').toLowerCase() !== parsed.city.toLowerCase()) {
                        return false;
                    }

                    if (!parsed.area) {
                        return true;
                    }

                    return (city.area || '').toLowerCase() === parsed.area.toLowerCase();
                });

                var exactAreas = exact.map(function (city) {
                    return normalizeCityPart(city.area);
                }).filter(function (area, index, areas) {
                    return areas.indexOf(area) === index;
                });

                if (exact.length && (parsed.area || exactAreas.length === 1)) {
                    selectCity(exact[0], exact);
                    done(true);
                    return;
                }

                done(false);
            } else {
                done(false);
            }
        }).catch(function () { done(false); });
    }

    function selectCity(city, candidates) {
        npState.cityCandidates = getEquivalentCities(candidates || [city], city);
        npState.warehouseRequestId++;
        applyCityCandidate(city);
    }

    function applyCityCandidate(city) {
        npState.cityRef = city.ref || '';
        npState.cityLabel = city.label || '';
        npState.cityArea = city.area || '';
        npState.warehouseCache = null;

        if (npState.cityInput) {
            npState.cityInput.value = getSelectedCityDisplay();
        }

        setHidden('smttool_np_city_ref', npState.cityRef);
        setHidden('smttool_np_city_area', npState.cityArea);
    }

    function getEquivalentCities(cities, selected) {
        var selectedLabel = normalizeCityPart(selected && selected.label);
        var selectedArea = normalizeCityPart(selected && selected.area);
        var seen = {};
        var matches = (cities || []).filter(function (city) {
            var ref = city && city.ref || '';
            if (!ref || seen[ref] || normalizeCityPart(city.label) !== selectedLabel || normalizeCityPart(city.area) !== selectedArea) {
                return false;
            }
            seen[ref] = true;
            return true;
        });
        var selectedIndex = matches.findIndex(function (city) {
            return city.ref === (selected && selected.ref || '');
        });

        if (selectedIndex > 0) {
            matches = matches.slice(selectedIndex).concat(matches.slice(0, selectedIndex));
        }

        return matches.length ? matches : [selected];
    }

    function normalizeCityPart(value) {
        return String(value || '').trim().toLowerCase();
    }

    function clearSelectedCity() {
        npState.warehouseRequestId++;
        npState.cityRef = '';
        npState.cityLabel = '';
        npState.cityArea = '';
        npState.cityCandidates = [];
        npState.warehouseCache = null;
        setHidden('smttool_np_city_ref', '');
        setHidden('smttool_np_city_area', '');
    }

    function getSelectedCityDisplay() {
        return npState.cityLabel + (npState.cityArea ? ', ' + npState.cityArea : '');
    }

    function parseCityInput(value) {
        var normalized = String(value || '').replace(/^НП:\s*/i, '').trim();
        var parts = normalized.split(',').map(function (part) {
            return part.trim();
        }).filter(Boolean);

        return {
            city: parts[0] || normalized,
            area: parts[1] || '',
        };
    }

    /* ---------- Helpers ---------- */

    function npFetch(path, params) {
        var url = cfg.rest_url + path + '?' + Object.keys(params)
            .map(function (k) { return encodeURIComponent(k) + '=' + encodeURIComponent(params[k]); })
            .join('&');
        return window.SMTTOOLRequest(url, {
            credentials: 'same-origin',
            headers: { 'X-WP-Nonce': cfg.nonce, 'Accept': 'application/json' }
        }).then(function (r) { return r.json(); }).then(function (resp) {
            // SMTTOOL_Router wraps responses; tolerate both shapes.
            return resp && resp.data ? resp.data : resp;
        });
    }

    function ensureHidden(form, name, value) {
        if (!form) return;
        if (form.querySelector('input[name="' + name + '"]')) return;
        var h = document.createElement('input');
        h.type = 'hidden';
        h.name = name;
        h.value = value;
        form.appendChild(h);
    }

    function setHidden(name, value) {
        var nodes = document.querySelectorAll('input[name="' + name + '"]');
        nodes.forEach(function (n) { n.value = value; });
    }

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;' }[c];
        });
    }
})();
