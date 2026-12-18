jQuery(function ($) {

    const AJAX = window.SMTTOOL_AIS_ADMIN || {};

    /* ====================================================
       TAB SWITCHING
    ==================================================== */
    $('.smt-settings-nav a').on('click', function (e) {
        e.preventDefault();
        var tab = $(this).data('tab');
        $(this).closest('.smt-settings-nav').find('a').removeClass('active');
        $(this).addClass('active');
        $('.smt-settings-tab').removeClass('active');
        $('.smt-settings-tab[data-tab="' + tab + '"]').addClass('active');
    });

    /* ====================================================
       REVEAL API KEY
    ==================================================== */
    $('#smt-ais-reveal-key').on('click', function () {
        const $input = $('#smt-ais-api-key');
        $input.attr('type', $input.attr('type') === 'password' ? 'text' : 'password');
    });

    /* ====================================================
       HELPERS
    ==================================================== */
    function spinBtn($btn, state) {
        $btn.prop('disabled', state);
        $btn.find('.smt-save-spinner').toggle(state);
    }

    function showMsg($el, msg, isError) {
        $el.text(msg)
           .css('color', isError ? '#c0392b' : '#1e9f4d')
           .show();
        setTimeout(() => $el.fadeOut(), 3500);
    }

    function esc(str) {
        return $('<div>').text(str || '').html();
    }

    function collectConfig() {
        return {
            openai_api_key:          $('#smt-ais-api-key').val(),
            search_enabled:          $('#smt-ais-enabled').is(':checked') ? 1 : 0,
            fallback_enabled:        $('#smt-ais-fallback').is(':checked') ? 1 : 0,
            disable_frontend_styles: $('#smt-ais-disable-styles').is(':checked') ? 1 : 0,
            embeddings_enabled:      $('#smt-ais-embeddings').is(':checked') ? 1 : 0,
            results_limit:           parseInt($('#smt-ais-limit').val())        || 20,
            cache_ttl:               parseInt($('#smt-ais-cache-ttl').val())    || 604800,
            global_hourly_limit:     parseInt($('#smt-ais-global-limit').val()) || 0,
        };
    }

    /* ====================================================
       SAVE SETTINGS (General tab)
    ==================================================== */
    $('#smt-ais-save').on('click', function () {
        const $btn = $(this);
        const $msg = $('.smt-ais-save-msg').first();
        spinBtn($btn, true);

        $.post(AJAX.ajax_url, {
            action: 'smttool_ai_search_save',
            nonce:  AJAX.nonce,
            ...collectConfig(),
        })
        .done(resp => {
            showMsg($msg, resp.success ? (resp.data?.message || 'Saved!') : (resp.data?.message || 'Error'), !resp.success);
        })
        .fail(() => showMsg($msg, 'Request failed.', true))
        .always(() => spinBtn($btn, false));
    });

    /* ====================================================
       MAPPING TAB - Area 2: Attribute alias editor
    ==================================================== */
    const $attrSelect   = $('#smt-ais-attr-select');
    const $attrEditor   = $('#smt-ais-attr-editor');
    const $attrLoading  = $('#smt-ais-attr-loading');
    const $attrTable    = $('.smt-ais-alias-table');
    const $attrTbody    = $('#smt-ais-attr-tbody');

    $attrSelect.on('change', function () {
        const attr = $(this).val();
        if (!attr) {
            $attrEditor.hide();
            return;
        }

        $attrEditor.show();
        $attrLoading.show();
        $attrTable.hide();
        $attrTbody.empty();

        $.post(AJAX.ajax_url, {
            action: 'smttool_ai_search_get_attr_terms',
            nonce:  AJAX.nonce,
            attr:   attr,
        })
        .done(resp => {
            if (!resp.success) {
                $attrLoading.text(resp.data?.message || 'Error loading terms.').css('color', '#c0392b');
                return;
            }

            const terms = resp.data || [];
            $attrTbody.empty();

            if (!terms.length) {
                $attrTbody.append('<tr><td colspan="2" style="color:#888;">No terms found for this attribute.</td></tr>');
            } else {
                terms.forEach(term => {
                    const aliasVal = (term.aliases || []).join(', ');
                    $attrTbody.append(
                        `<tr>
                            <td style="vertical-align:middle;font-weight:500;">${esc(term.name)}</td>
                            <td>
                                <input type="text"
                                       class="widefat smt-ais-alias-input"
                                       data-term="${esc(term.name)}"
                                       value="${esc(aliasVal)}"
                                       placeholder="alias1, alias2, ...">
                            </td>
                        </tr>`
                    );
                });
            }

            $attrLoading.hide();
            $attrTable.show();
        })
        .fail(() => {
            $attrLoading.text('Request failed.').css('color', '#c0392b');
        });
    });

    /* Save attribute aliases */
    $('#smt-ais-save-attr').on('click', function () {
        const $btn  = $(this);
        const $msg  = $('.smt-ais-save-msg-attr');
        const attr  = $attrSelect.val();

        if (!attr) {
            showMsg($msg, 'Please select an attribute first.', true);
            return;
        }

        // Collect rows: [{name, aliases}]
        const termsData = [];
        $attrTbody.find('.smt-ais-alias-input').each(function () {
            termsData.push({
                name:    $(this).data('term'),
                aliases: $(this).val().trim(),
            });
        });

        spinBtn($btn, true);

        $.post(AJAX.ajax_url, {
            action: 'smttool_ai_search_save_attr',
            nonce:  AJAX.nonce,
            attr:   attr,
            terms:  JSON.stringify(termsData),
        })
        .done(resp => {
            if (resp.success) {
                showMsg($msg, resp.data?.message || 'Saved!', false);
                if (resp.data?.mapping_json) {
                    $('#smt-ais-mapping-readonly').val(resp.data.mapping_json);
                }
            } else {
                showMsg($msg, resp.data?.message || 'Error', true);
            }
        })
        .fail(() => showMsg($msg, 'Request failed.', true))
        .always(() => spinBtn($btn, false));
    });

    /* ====================================================
       MAPPING TAB - Area 3: Synonyms
    ==================================================== */
    $('#smt-ais-save-synonyms').on('click', function () {
        const $btn = $(this);
        const $msg = $('.smt-ais-save-msg-syn');
        const text = $('#smt-ais-synonyms').val();

        spinBtn($btn, true);

        $.post(AJAX.ajax_url, {
            action:   'smttool_ai_search_save_synonyms',
            nonce:    AJAX.nonce,
            synonyms: text,
        })
        .done(resp => {
            if (resp.success) {
                showMsg($msg, resp.data?.message || 'Saved!', false);
                if (resp.data?.mapping_json) {
                    $('#smt-ais-mapping-readonly').val(resp.data.mapping_json);
                }
            } else {
                showMsg($msg, resp.data?.message || 'Error', true);
            }
        })
        .fail(() => showMsg($msg, 'Request failed.', true))
        .always(() => spinBtn($btn, false));
    });

    $('#smt-ais-save-stop-words').on('click', function () {
        const $btn = $(this);
        const $msg = $('.smt-ais-save-msg-stop');
        const text = $('#smt-ais-stop-words').val();

        spinBtn($btn, true);

        $.post(AJAX.ajax_url, {
            action:     'smttool_ai_search_save_stop_words',
            nonce:      AJAX.nonce,
            stop_words: text,
        })
        .done(resp => {
            if (resp.success) {
                showMsg($msg, resp.data?.message || 'Saved!', false);
                if (resp.data?.mapping_json) {
                    $('#smt-ais-mapping-readonly').val(resp.data.mapping_json);
                }
            } else {
                showMsg($msg, resp.data?.message || 'Error', true);
            }
        })
        .fail(() => showMsg($msg, 'Request failed.', true))
        .always(() => spinBtn($btn, false));
    });

    $('#smt-ais-save-segments').on('click', function () {
        const $btn = $(this);
        const $msg = $('.smt-ais-save-msg-segments');
        const text = $('#smt-ais-segment-exclusions').val();
        const implicitSegments = [];
        $('#smt-ais-implicit-tbody tr').each(function () {
            const attribute = $(this).find('.smt-ais-implicit-attribute').val();
            const term      = $(this).find('.smt-ais-implicit-term').val().trim();
            const markers   = $(this).find('.smt-ais-implicit-markers').val().trim();
            if (attribute || term || markers) {
                implicitSegments.push({ attribute, term, markers });
            }
        });

        spinBtn($btn, true);

        $.post(AJAX.ajax_url, {
            action:             'smttool_ai_search_save_segments',
            nonce:              AJAX.nonce,
            segment_exclusions: text,
            implicit_segments:  JSON.stringify(implicitSegments),
        })
        .done(resp => {
            if (resp.success) {
                showMsg($msg, resp.data?.message || 'Saved!', false);
                if (resp.data?.mapping_json) {
                    $('#smt-ais-mapping-readonly').val(resp.data.mapping_json);
                }
            } else {
                showMsg($msg, resp.data?.message || 'Error', true);
            }
        })
        .fail(() => showMsg($msg, 'Request failed.', true))
        .always(() => spinBtn($btn, false));
    });

    $('#smt-ais-add-implicit').on('click', function () {
        const $tbody = $('#smt-ais-implicit-tbody');
        const $row   = $tbody.find('tr').first().clone();
        $row.find('select').val('');
        $row.find('input').val('');
        $tbody.append($row);
    });

    $(document).on('click', '.smt-ais-remove-implicit', function () {
        const $tbody = $('#smt-ais-implicit-tbody');
        if ($tbody.find('tr').length > 1) {
            $(this).closest('tr').remove();
        } else {
            $(this).closest('tr').find('select, input').val('');
        }
    });

    /* ====================================================
       RE-INDEX
    ==================================================== */
    $('#smt-ais-reindex').on('click', function () {
        if (!confirm(AJAX.i18n?.reindex_confirm || 'Clear and re-index all products? This may take a while.')) return;
        const $btn = $(this);
        const $msg = $('.smt-ais-reindex-msg').first();
        spinBtn($btn, true);

        $.post(AJAX.ajax_url, {
            action: 'smttool_ai_search_reindex',
            nonce:  AJAX.nonce,
        })
        .done(resp => {
            showMsg($msg, resp.success ? (resp.data?.message || 'Started!') : (resp.data?.message || 'Error'), !resp.success);
        })
        .fail(() => showMsg($msg, 'Request failed.', true))
        .always(() => spinBtn($btn, false));
    });

    /* ====================================================
       QUERY TESTER
    ==================================================== */
    $('#smt-ais-test-btn').on('click', runTest);
    $('#smt-ais-test-input').on('keydown', function (e) {
        if (e.key === 'Enter') runTest();
    });

    function runTest() {
        const query = $('#smt-ais-test-input').val().trim();
        if (!query) return;

        const $btn      = $('#smt-ais-test-btn');
        const $result   = $('#smt-ais-test-result');
        const $errBox   = $('#smt-ais-test-error');
        const $normBox  = $('#smt-ais-test-normalized');

        spinBtn($btn, true);
        $result.hide();
        $errBox.hide();
        $normBox.empty();

        $.post(AJAX.ajax_url, {
            action: 'smttool_ai_search_test',
            nonce:  AJAX.nonce,
            query:  query,
        })
        .done(resp => {
            if (!resp.success) {
                $errBox.text(resp.data?.message || 'Error').show();
                return;
            }
            const d = resp.data;

            // Show normalized query if it differs from original
            if (d.normalized_query && d.normalized_query !== query) {
                $normBox.html(
                    '<span style="color:#888;font-size:13px;">' +
                    '<strong>Normalized:</strong> ' + esc(d.normalized_query) +
                    '</span>'
                );
            }

            $('#smt-ais-test-json').text(JSON.stringify(d.parsed, null, 2));
            $('#smt-ais-test-product-count').text(d.product_count);

            const $list = $('#smt-ais-test-products').empty();
            (d.products || []).forEach(p => {
                $list.append(`
                    <div class="smt-ais-test-product-card">
                        <img src="${esc(p.image)}" alt="">
                        <div class="smt-ais-test-product-info">
                            <a href="${esc(p.url)}" target="_blank">${esc(p.name)}</a>
                            <span>${p.price_html || ''}</span>
                        </div>
                    </div>
                `);
            });

            $result.show();
        })
        .fail(() => $errBox.text('Request failed.').show())
        .always(() => spinBtn($btn, false));
    }
});
