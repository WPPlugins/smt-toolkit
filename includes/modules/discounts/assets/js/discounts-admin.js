jQuery(function ($) {

    if ( typeof SMTTOOL_DISCOUNTS === 'undefined' ) { return; }

    /* ======================================================
       TAB SWITCHING + SESSION PERSISTENCE
    ====================================================== */

    // Restore tab after page reload
    const savedTab = sessionStorage.getItem('smtActiveTab');
    if (savedTab) {
        sessionStorage.removeItem('smtActiveTab');
        const $restoredTab = $('.smt-tabs-wrap .smt-tab[data-tab="' + savedTab + '"]');
        if ($restoredTab.length) {
            $('.smt-tabs-wrap .smt-tab').removeClass('active');
            $restoredTab.addClass('active');
            $('.smt-tab-panel').hide();
            $('#smt-tab-' + savedTab).show();
        }
    }

    $(document).on('click', '.smt-tabs-wrap .smt-tab', function () {
        const tab = $(this).data('tab');
        $('.smt-tabs-wrap .smt-tab').removeClass('active');
        $(this).addClass('active');
        $('.smt-tab-panel').hide();
        $('#smt-tab-' + tab).show();
    });

    $(document).on('change', '.smt-discounts-table [data-profile-kind]', function () {
        const input = this;
        const enabled = input.checked;
        input.disabled = true;
        function rollback(response) {
            input.checked = !enabled;
            alert(response?.data?.message || SMTTOOL_DISCOUNTS.i18n.save_error);
        }
        $.post(SMTTOOL_DISCOUNTS.ajax_url, {
            action: 'smttool_toggle_profile',
            nonce: SMTTOOL_DISCOUNTS.nonce,
            id: $(input).closest('tr').data('id'),
            kind: input.dataset.profileKind,
            enabled: enabled ? 1 : 0
        }).done(function (response) {
            if (!response?.success) return rollback(response);
            input.checked = Boolean(response.data.enabled);
        }).fail(xhr => rollback(xhr.responseJSON))
          .always(() => { input.disabled = false; });
    });

    function currentTabId() {
        return $('.smt-tabs-wrap .smt-tab.active').data('tab') || 'general';
    }

    function reloadOnTab() {
        sessionStorage.setItem('smtActiveTab', currentTabId());
        location.reload();
    }

    /* ======================================================
       DISCOUNT RULE ROWS
    ====================================================== */

	const operatorsByType = {
		all:       [],
		category:  ['in','not_in'],
		attribute: ['in','not_in'],
		product:   ['in','not_in'],
		price:     ['min','max'],
		in_stock:  ['in','not_in']
	};

	function updateOperators($row) {
		const type    = $row.find('[name="rules[][condition_type]"]').val();
		const $op     = $row.find('[name="rules[][operator]"]');
		const allowed = operatorsByType[type] || [];
		if (!allowed.length) { $op.hide(); return; }
		$op.show();
		$op.find('option').hide();
		allowed.forEach(v => $op.find(`option[value="${v}"]`).show());
		if (!$op.find(`option[value="${$op.val()}"]:visible`).length) $op.val(allowed[0]);
	}

	function addRuleRow() {
		const tpl  = document.getElementById('smt-rule-template');
		const node = tpl.content.cloneNode(true);
		const $row = jQuery(node).find('.smt-discount-rule-row');
		$('.smt-discount-rule-row').last().find('.smt-rule-logic').show();
		$('#smt-discounts-rules').append($row);
		return $row;
	}

	function enablePriceInput($input) {
		if (!$input.parent().hasClass('smt-price-wrap')) {
			$input.wrap('<span class="smt-price-wrap"></span>');
			$input.after('<span class="smt-price-currency"></span>');
		}
		$input.attr('type', 'number').attr('step', '0.01').attr('placeholder', SMTTOOL_DISCOUNTS.i18n.price);
		$input.next('.smt-price-currency').text(SMTTOOL_DISCOUNTS.currency || '');
	}

	function disablePriceInput($input) {
		if ($input.parent().hasClass('smt-price-wrap')) {
			$input.next('.smt-price-currency').remove();
			$input.unwrap();
		}
		$input.attr('type', 'text').removeAttr('step').attr('placeholder', SMTTOOL_DISCOUNTS.i18n.search);
		$input.val('');
	}

	function initRuleAutocomplete($row) {
		if (!$.fn.autocomplete) return;
		const type    = $row.find('[name="rules[][condition_type]"]').val();
		const $input  = $row.find('.smt-rule-autocomplete');
		const $values = $row.find('.smt-rule-values');
		const $tags   = $row.find('.smt-rule-tags');
		const prevType = $input.data('ac-type');
		$input.off('.price');
		$input.data('ac-type', type);
		if (prevType === type && $input.data('ui-autocomplete')) return;

		if (type === 'all' || type === 'in_stock') {
			disablePriceInput($input);
			$input.hide(); $tags.hide();
			$values.val('[]'); $tags.empty(); $input.val('');
			if ($input.data('ui-autocomplete')) $input.autocomplete('destroy');
			return;
		} else if (type === 'price') {
			enablePriceInput($input);
			$tags.hide(); $tags.empty(); $values.val('[]'); $input.show();
			$input.off('.price').on('input.price', function () {
				const v = $(this).val();
				$values.val(JSON.stringify(v ? [parseFloat(v)] : []));
			});
			if ($input.data('ui-autocomplete')) $input.autocomplete('destroy');
			return;
		} else {
			disablePriceInput($input); $input.show(); $tags.show();
		}

		let action = null;
		if (type === 'category')  action = 'smttool_ac_categories';
		if (type === 'attribute') action = 'smttool_ac_attributes';
		if (type === 'product')   action = 'smttool_ac_products';
		if (!action) return;
		if ($input.data('ui-autocomplete')) $input.autocomplete('destroy');

		$input.autocomplete({
			minLength: 1,
			source(request, response) {
				if (type !== 'product' && request.term.length < 2) return response([]);
				$.get(SMTTOOL_DISCOUNTS.ajax_url, { action, nonce: SMTTOOL_DISCOUNTS.nonce, term: request.term }, response);
			},
			select(e, ui) { addTag(ui.item, $tags, $values); $input.val(''); return false; }
		});
	}

    /* ======================================================
       TAGS (shared)
    ====================================================== */
	function esc(str) { return $('<div>').text(str).html(); }

	function addTag(item, $tags, $values) {
		let values = JSON.parse($values.val() || '[]');
		if (values.find(v => String(v.id) === String(item.id) && v.type === item.type)) return;
		values.push(item);
		$values.val(JSON.stringify(values));
		const $tag = $('<span>', { class: 'smt-tag' })
			.data({ id: item.id, type: item.type })
			.text(item.label)
			.append($('<b>').text('×'));
		$tags.append($tag);
	}

	$(document).on('click', '.smt-tag b', function () {
		const $tag    = $(this).parent();
		const id      = $tag.data('id');
		const type    = $tag.data('type');
		const $ctx    = $tag.closest('.smt-discount-rule-row, .smt-promo-condition-row, .smt-promo-reward-row');
		const $values = $ctx.find('.smt-rule-values, .smt-promo-values').first();
		let values = JSON.parse($values.val() || '[]');
		values = values.filter(v => !(String(v.id) === String(id) && v.type === type));
		$values.val(JSON.stringify(values));
		$tag.remove();
	});

	$(document).on('change', '[name="rules[][condition_type]"]', function () {
		const $row    = $(this).closest('.smt-discount-rule-row');
		const $input  = $row.find('.smt-rule-autocomplete');
		const $tags   = $row.find('.smt-rule-tags');
		const $values = $row.find('.smt-rule-values');
		$tags.empty(); $values.val('[]'); $input.val(''); $input.removeData('ac-type');
		$input.prop('disabled', false);
		updateOperators($row);
		initRuleAutocomplete($row);
	});

    /* ======================================================
       ADD / REMOVE DISCOUNT RULE
    ====================================================== */
	$(document).on('click', '#smt-discounts-add-profile', function () {
		const modal = $('#smt-discounts-modal');
		modal.find('form')[0].reset();
		$('#smt-discounts-rules').empty();
		$('#smt-badge-preview').empty();
		modal.fadeIn(150);
	});

    $(document).on('click', '#smt-discounts-add-rule', function () {
		const $row = addRuleRow();
		updateOperators($row);
		initRuleAutocomplete($row);
    });

    $(document).on('click', '.smt-discounts-remove-rule', function () {
		const row    = $(this).closest('.smt-discount-rule-row');
		const isLast = row.is(':last-child');
		row.remove();
		if (isLast) $('.smt-discount-rule-row').last().find('.smt-rule-logic').hide();
    });

    /* ======================================================
       BADGE PREVIEW (discount profiles)
    ====================================================== */
	function updateBadgePreview() {
		const text   = $('[name="badge_text"]').val();
		const color  = $('[name="badge_text_color"]').val();
		const bg     = $('[name="badge_bg_color"]').val();
		const useSvg = $('[name="use_svg_css"]').is(':checked');
		let out = text || '';
		if (!out && useSvg) out = 'SVG';
		$('#smt-badge-preview').empty().text(out).css({ color: color || '', backgroundColor: bg || '' });
	}

	$(document).on('input change', 'input[name="badge_text"], input[name="badge_text_color"], input[name="badge_bg_color"], input[name="use_svg_css"]', updateBadgePreview);

    /* ======================================================
       OPEN EDIT MODAL (discount profile)
    ====================================================== */
    $(document).on('click', '.smt-discounts-edit', function (e) {
        e.preventDefault();
        const id    = $(this).closest('tr').data('id');
        const modal = $('#smt-discounts-modal');
        const form  = modal.find('form');
        form[0].reset();
        $('#smt-discounts-rules').empty();

        $.get(SMTTOOL_DISCOUNTS.ajax_url, { action: 'smttool_discounts_get_profile', nonce: SMTTOOL_DISCOUNTS.nonce, id }, function (resp) {
            if (!resp.success) { alert(resp.data?.message || 'Error'); return; }

            const d = resp.data;
            form.find('[name=id]').val(d.id);
            form.find('[name=title]').val(d.title);
            form.find('[name=date_start]').val(d.date_start);
            form.find('[name=date_end]').val(d.date_end);
            form.find('[name=time_start]').val(d.time_start);
            form.find('[name=time_end]').val(d.time_end);
            form.find('[name=discount_type]').val(d.discount_type);
            form.find('[name=discount_value]').val(d.discount_value);
            form.find('[name=priority]').val(d.priority);
            form.find('[name=badge_text]').val(d.badge_text);
            form.find('[name=badge_text_color]').val(d.badge_text_color);
            form.find('[name=badge_bg_color]').val(d.badge_bg_color);
            form.find('[name="use_svg_css"]').prop('checked', !!d.use_svg_css);
            form.find('[name=enabled]').prop('checked', d.enabled == 1);
            $('#smt-badge-preview').text(d.badge_text || '');
            updateBadgePreview();

            if (Array.isArray(d.rules)) {
                d.rules.forEach(r => {
                    const $row = addRuleRow();
                    $row.find('[name="rules[][condition_type]"]').val(r.condition_type);
                    updateOperators($row);
                    $row.find('[name="rules[][operator]"]').val(r.operator);
                    $row.find('[name="rules[][logic_op]"]').val(r.logic_op || 'and');
                    initRuleAutocomplete($row);
                    if (r.condition_type === 'price' && Array.isArray(r.values)) {
                        if (r.values[0] !== undefined) {
                            $row.find('.smt-rule-autocomplete').val(r.values[0]);
                            $row.find('.smt-rule-values').val(JSON.stringify([r.values[0]]));
                        }
                    } else if (Array.isArray(r.values)) {
                        const $tags = $row.find('.smt-rule-tags');
                        $row.find('.smt-rule-values').val(JSON.stringify(r.values));
                        r.values.forEach(item => {
                            $tags.append(`<span class="smt-tag" data-id="${item.id}" data-type="${item.type}">${esc(item.label)}<b>×</b></span>`);
                        });
                    }
                });
            }
            modal.fadeIn(150);
        }).fail( function () { alert( SMTTOOL_DISCOUNTS.i18n.save_error || 'Error.' ); } );
    });

	$(document).on('click', '#smt-discounts-cancel', function () {
		$('#smt-discounts-rules .smt-rule-autocomplete').each(function () {
			if ($(this).data('ui-autocomplete')) $(this).autocomplete('destroy');
		});
		const modal = $('#smt-discounts-modal');
		modal.find('form')[0].reset();
		modal.find('[name=id]').val('');
		$('#smt-discounts-rules').empty();
		modal.fadeOut(150);
	});

    /* ======================================================
       DELETE (discount profile)
    ====================================================== */
    $(document).on('click', '.smt-discounts-delete:not(.smt-promo-delete)', function (e) {
        e.preventDefault();
        if (!confirm( SMTTOOL_DISCOUNTS.i18n.delete_confirm || 'Delete this profile?' )) return;
        const id = $(this).closest('tr').data('id');
        $.post(SMTTOOL_DISCOUNTS.ajax_url, { action: 'smttool_discounts_delete_profile', nonce: SMTTOOL_DISCOUNTS.nonce, id }, function (resp) {
            if (resp.success) reloadOnTab();
            else alert(resp.data?.message || 'Error');
        }).fail( function () { alert( SMTTOOL_DISCOUNTS.i18n.save_error || 'Error.' ); } );
    });

    /* ======================================================
       SAVE (discount profile)
    ====================================================== */
    $(document).on('submit', '#smt-discounts-form', function (e) {
        e.preventDefault();
		const $modal = $('#smt-discounts-modal');
		const $btn   = $('#smt-discounts-save');
		$modal.addClass('loading');
		$btn.prop('disabled', true).find('.smt-save-spinner').show();

        const rules = [];
        $('#smt-discounts-rules .smt-discount-rule-row').each(function () {
            const row = $(this);
            let values = [];
            try { values = JSON.parse(row.find('[name="rules[][values]"]').val() || '[]'); } catch(e) { values = []; }
            rules.push({
                condition_type: row.find('[name="rules[][condition_type]"]').val(),
                operator:       row.find('[name="rules[][operator]"]').val(),
                logic_op:       row.find('[name="rules[][logic_op]"]').val(),
                values
            });
        });

        const data = $(this).serializeArray().filter(i => !i.name.startsWith('rules['));
        data.push({ name: 'action', value: 'smttool_discounts_save_profile' });
        data.push({ name: 'nonce',  value: SMTTOOL_DISCOUNTS.nonce });
        data.push({ name: 'rules',  value: JSON.stringify(rules) });

        $.post(SMTTOOL_DISCOUNTS.ajax_url, data)
		.done(resp => { if (resp.success) reloadOnTab(); else alert(resp.data?.message || 'Error'); })
		.fail(() => { alert( SMTTOOL_DISCOUNTS.i18n.save_error || 'Error.' ); })
		.always(() => { $modal.removeClass('loading'); $btn.prop('disabled', false).find('.smt-save-spinner').hide(); });
    });

	$('#smt-disable-coupons, #smt-show-savings, #smt-no-frontend-css').on('change', function () {
		$.post(SMTTOOL_DISCOUNTS.ajax_url, {
			action:          'smttool_save_discount_globals',
			nonce:           SMTTOOL_DISCOUNTS.nonce,
			disable_coupons: $('#smt-disable-coupons').is(':checked')    ? 1 : 0,
			show_savings:    $('#smt-show-savings').is(':checked')        ? 1 : 0,
			no_frontend_css: $('#smt-no-frontend-css').is(':checked')    ? 1 : 0
		}).fail(() => alert('Failed to save discount settings'));
	});

    /* ======================================================
       USER LEVEL DISCOUNTS
    ====================================================== */

    $('#smt-ul-enabled').on('change', function () {
        $('.smt-ul-admin-body').toggle(this.checked);
    });

    function buildRoleOptions(selectedVal) {
        const roles = SMTTOOL_DISCOUNTS.roles || {};
        const anyLabel = SMTTOOL_DISCOUNTS.i18n.any_role || 'Any role';
        let opts = `<option value=""${!selectedVal ? ' selected' : ''}>${esc(anyLabel)}</option>`;
        Object.entries(roles).forEach(([val, label]) => {
            const sel = selectedVal === val ? ' selected' : '';
            opts += `<option value="${esc(val)}"${sel}>${esc(label)}</option>`;
        });
        return opts;
    }

    $(document).on('click', '#smt-ul-add-level', function () {
        const row = `<div class="smt-ul-level-row-admin">
            <input type="text"   class="smt-ul-level-name"      placeholder="${esc(SMTTOOL_DISCOUNTS.i18n.level_name || 'e.g. Silver')}">
            <select class="smt-ul-level-role">${buildRoleOptions('')}</select>
            <input type="number" class="smt-ul-level-threshold" placeholder="0" value="0" min="0" step="0.01">
            <input type="number" class="smt-ul-level-discount"  placeholder="0" value="0" min="0" max="100" step="0.1">
            <input type="number" class="smt-ul-level-bonus"     placeholder="0" value="0" min="0" max="100" step="0.1">
            <button type="button" class="button smt-ul-remove-level">Remove</button>
        </div>`;
        $('#smt-ul-levels-rows').append(row);
    });

    $(document).on('click', '.smt-ul-remove-level', function () {
        $(this).closest('.smt-ul-level-row-admin').remove();
    });

    $(document).on('click', '#smt-ul-save', function () {
        const $btn = $(this);
        $btn.prop('disabled', true).find('.smt-save-spinner').show();

        const levels = [];
        $('#smt-ul-levels-rows .smt-ul-level-row-admin').each(function () {
            levels.push({
                name:             $(this).find('.smt-ul-level-name').val(),
                role:             $(this).find('.smt-ul-level-role').val(),
                threshold:        parseFloat($(this).find('.smt-ul-level-threshold').val()) || 0,
                discount_percent: parseFloat($(this).find('.smt-ul-level-discount').val())  || 0,
                bonus_percent:    parseFloat($(this).find('.smt-ul-level-bonus').val())      || 0,
            });
        });

        $.post(SMTTOOL_DISCOUNTS.ajax_url, {
            action:      'smttool_save_user_levels',
            nonce:       SMTTOOL_DISCOUNTS.nonce,
            enabled:     $('#smt-ul-enabled').is(':checked') ? 1 : 0,
            period_days: $('#smt-ul-period-days').val(),
            levels:      JSON.stringify(levels),
        })
        .done(resp => {
            if (resp.success) {
                const $text = $btn.find('.smt-save-text');
                $text.text(SMTTOOL_DISCOUNTS.i18n.saved || 'Saved!');
                setTimeout(() => $text.text(SMTTOOL_DISCOUNTS.i18n.save_levels || 'Save Levels'), 2000);
            } else {
                alert(resp.data?.message || 'Error');
            }
        })
        .fail(() => { alert( SMTTOOL_DISCOUNTS.i18n.save_error || 'Error.' ); })
        .always(() => { $btn.prop('disabled', false).find('.smt-save-spinner').hide(); });
    });

    /* ======================================================
       PROMO BADGE
    ====================================================== */

    function updatePromoBadgePreview() {
        const useSvg = $('#smt-promo-badge-use-svg').is(':checked');
        const text   = $('#smt-promo-badge-text').val();
        const color  = $('#smt-promo-badge-text-color').val();
        const bg     = $('#smt-promo-badge-bg-color').val();
        const $prev  = $('#smt-promo-badge-preview');

        if (useSvg) {
            $prev.text(text || 'SVG').css({ color: '', backgroundColor: '' });
            $('.smt-promo-badge-color-field').hide();
        } else {
            $prev.text(text || 'Promo').css({ color: color || '', backgroundColor: bg || '' });
            $('.smt-promo-badge-color-field').show();
        }
    }

    $(document).on('input change', '#smt-promo-badge-text, #smt-promo-badge-text-color, #smt-promo-badge-bg-color, #smt-promo-badge-use-svg', updatePromoBadgePreview);
    updatePromoBadgePreview();

    $(document).on('click', '#smt-promo-save-badge', function () {
        const $btn = $(this).prop('disabled', true);
        $.post(SMTTOOL_DISCOUNTS.ajax_url, {
            action:     'smttool_save_promo_badge',
            nonce:      SMTTOOL_DISCOUNTS.nonce,
            text:       $('#smt-promo-badge-text').val(),
            text_color: $('#smt-promo-badge-text-color').val(),
            bg_color:   $('#smt-promo-badge-bg-color').val(),
            use_svg:    $('#smt-promo-badge-use-svg').is(':checked') ? 1 : 0,
        })
        .done(resp => { if (!resp.success) alert(resp.data?.message || 'Error'); })
        .fail(() => { alert( SMTTOOL_DISCOUNTS.i18n.save_error || 'Error.' ); })
        .always(() => $btn.prop('disabled', false));
    });

    /* ======================================================
       PROMO PROFILE - OPEN / CLOSE MODAL
    ====================================================== */

    $(document).on('click', '#smt-promo-add-profile', function () {
        const modal = $('#smt-promo-modal');
        modal.find('form')[0].reset();
        modal.find('[name=id]').val('');
        $('#smt-promo-conditions').empty();
        $('#smt-promo-rewards').empty();
        modal.fadeIn(150);
    });

    $(document).on('click', '#smt-promo-cancel', function () {
        destroyPromoAutocompletes();
        $('#smt-promo-modal').fadeOut(150);
    });

    function destroyPromoAutocompletes() {
        $('#smt-promo-conditions .smt-promo-autocomplete, #smt-promo-rewards .smt-promo-autocomplete').each(function () {
            if ($(this).data('ui-autocomplete')) $(this).autocomplete('destroy');
        });
    }

    /* ======================================================
       PROMO CONDITIONS
    ====================================================== */

    function addPromoConditionRow(data) {
        const tpl  = document.getElementById('smt-promo-condition-template');
        const node = tpl.content.cloneNode(true);
        const $row = $(node).find('.smt-promo-condition-row');
        if (data) {
            $row.find('.smt-promo-cond-type').val(data.condition_type || 'product');
            $row.find('.smt-promo-match-type').val(data.match_type    || 'any');
        }
        $('#smt-promo-conditions').append($row);
        initPromoAutocomplete($row.find('.smt-promo-autocomplete'), $row.find('.smt-promo-cond-type').val(), $row);
        if (data && Array.isArray(data.values) && data.values.length) {
            $row.find('.smt-promo-values').val(JSON.stringify(data.values));
            const $tags = $row.find('.smt-promo-tags');
            data.values.forEach(item => {
                $tags.append(`<span class="smt-tag" data-id="${esc(String(item.id))}" data-type="${esc(item.type)}">${esc(item.label)}<b>×</b></span>`);
            });
        }
        return $row;
    }

    $(document).on('click', '#smt-promo-add-condition', function () {
        addPromoConditionRow(null);
    });

    $(document).on('change', '.smt-promo-cond-type', function () {
        const $row    = $(this).closest('.smt-promo-condition-row');
        const $input  = $row.find('.smt-promo-autocomplete');
        const $tags   = $row.find('.smt-promo-tags');
        const $values = $row.find('.smt-promo-values');
        $tags.empty(); $values.val('[]'); $input.val(''); $input.removeData('ac-ctype');
        if ($input.data('ui-autocomplete')) $input.autocomplete('destroy');
        initPromoAutocomplete($input, $(this).val(), $row);
    });

    /* ======================================================
       PROMO REWARDS
    ====================================================== */

    function rewardTypeToAcType(rtype) {
        if (rtype === 'category_discount')  return 'category';
        if (rtype === 'attribute_discount') return 'attribute';
        return 'product';
    }

    function addPromoRewardRow(data) {
        const tpl  = document.getElementById('smt-promo-reward-template');
        const node = tpl.content.cloneNode(true);
        const $row = $(node).find('.smt-promo-reward-row');
        if (data) {
            $row.find('.smt-promo-reward-type').val(data.reward_type || 'product');
            $row.find('.smt-promo-discount-pct').val(data.discount_percent ?? 100);
        }
        $('#smt-promo-rewards').append($row);
        const rtype = $row.find('.smt-promo-reward-type').val();
        initPromoAutocomplete($row.find('.smt-promo-autocomplete'), rewardTypeToAcType(rtype), $row);
        if (data && Array.isArray(data.values) && data.values.length) {
            $row.find('.smt-promo-values').val(JSON.stringify(data.values));
            const $tags = $row.find('.smt-promo-tags');
            data.values.forEach(item => {
                $tags.append(`<span class="smt-tag" data-id="${esc(String(item.id))}" data-type="${esc(item.type)}">${esc(item.label)}<b>×</b></span>`);
            });
        }
        return $row;
    }

    $(document).on('click', '#smt-promo-add-reward-row', function () {
        addPromoRewardRow(null);
    });

    $(document).on('change', '.smt-promo-reward-type', function () {
        const $row    = $(this).closest('.smt-promo-reward-row');
        const $input  = $row.find('.smt-promo-autocomplete');
        const $tags   = $row.find('.smt-promo-tags');
        const $values = $row.find('.smt-promo-values');
        $tags.empty(); $values.val('[]'); $input.val(''); $input.removeData('ac-ctype');
        if ($input.data('ui-autocomplete')) $input.autocomplete('destroy');
        initPromoAutocomplete($input, rewardTypeToAcType($(this).val()), $row);
    });

    $(document).on('click', '.smt-promo-remove-row', function () {
        const $row = $(this).closest('.smt-promo-condition-row, .smt-promo-reward-row');
        const $ac  = $row.find('.smt-promo-autocomplete');
        if ($ac.data('ui-autocomplete')) $ac.autocomplete('destroy');
        $row.remove();
    });

    /* ======================================================
       PROMO AUTOCOMPLETE
    ====================================================== */
    function initPromoAutocomplete($input, type, $row) {
        if (!$.fn.autocomplete) return;
        $input.data('ac-ctype', type);

        let action = null;
        if (type === 'product')   action = 'smttool_ac_products';
        if (type === 'category')  action = 'smttool_ac_categories';
        if (type === 'attribute') action = 'smttool_ac_attributes';
        if (!action) return;

        $input.autocomplete({
            minLength: 1,
            source(request, response) {
                if (type !== 'product' && request.term.length < 2) return response([]);
                $.get(SMTTOOL_DISCOUNTS.ajax_url, { action, nonce: SMTTOOL_DISCOUNTS.nonce, term: request.term }, response);
            },
            select(e, ui) {
                const $values = $row.find('.smt-promo-values');
                const $tags   = $row.find('.smt-promo-tags');
                addTag(ui.item, $tags, $values);
                $input.val('');
                return false;
            }
        });
    }

    /* ======================================================
       OPEN EDIT MODAL (promo profile)
    ====================================================== */
    $(document).on('click', '.smt-promo-edit', function (e) {
        e.preventDefault();
        e.stopImmediatePropagation();
        const id    = $(this).closest('tr').data('id');
        const modal = $('#smt-promo-modal');
        modal.find('form')[0].reset();
        modal.find('[name=id]').val('');
        $('#smt-promo-conditions').empty();
        $('#smt-promo-rewards').empty();

        $.get(SMTTOOL_DISCOUNTS.ajax_url, { action: 'smttool_get_promo_profile', nonce: SMTTOOL_DISCOUNTS.nonce, id }, function (resp) {
            if (!resp.success) { alert(resp.data?.message || 'Error'); return; }
            const d = resp.data;
            modal.find('[name=id]').val(d.id);
            modal.find('[name=title]').val(d.title);
            modal.find('[name=priority]').val(d.priority);
            modal.find('[name=enabled]').prop('checked', d.enabled == 1);
            modal.find('[name=date_start]').val(d.date_start || '');
            modal.find('[name=date_end]').val(d.date_end || '');
            modal.find('[name=condition_value_type]').val(d.condition_value_type || 'qty');
            modal.find('[name=condition_threshold]').val(d.condition_threshold || 1);
            modal.find('[name=reward_logic]').val(d.reward_logic || 'and');
            (d.conditions || []).forEach(c => addPromoConditionRow(c));
            (d.rewards    || []).forEach(r => addPromoRewardRow(r));
            modal.fadeIn(150);
        }).fail( function () { alert( SMTTOOL_DISCOUNTS.i18n.save_error || 'Error.' ); } );
    });

    /* ======================================================
       SAVE (promo profile)
    ====================================================== */
    $(document).on('submit', '#smt-promo-form', function (e) {
        e.preventDefault();
        const $modal = $('#smt-promo-modal');
        const $btn   = $('#smt-promo-save');
        $modal.addClass('loading');
        $btn.prop('disabled', true).find('.smt-save-spinner').show();

        const conditions = [];
        $('#smt-promo-conditions .smt-promo-condition-row').each(function () {
            conditions.push({
                condition_type: $(this).find('.smt-promo-cond-type').val(),
                match_type:     $(this).find('.smt-promo-match-type').val(),
                values:         JSON.parse($(this).find('.smt-promo-values').val() || '[]'),
            });
        });

        const rewards = [];
        $('#smt-promo-rewards .smt-promo-reward-row').each(function () {
            rewards.push({
                reward_type:      $(this).find('.smt-promo-reward-type').val(),
                discount_percent: parseFloat($(this).find('.smt-promo-discount-pct').val()) || 100,
                values:           JSON.parse($(this).find('.smt-promo-values').val() || '[]'),
            });
        });

        const formData = $(this).serializeArray();
        formData.push({ name: 'action',     value: 'smttool_save_promo_profile' });
        formData.push({ name: 'nonce',      value: SMTTOOL_DISCOUNTS.nonce });
        formData.push({ name: 'conditions', value: JSON.stringify(conditions) });
        formData.push({ name: 'rewards',    value: JSON.stringify(rewards) });

        $.post(SMTTOOL_DISCOUNTS.ajax_url, formData)
        .done(resp => { if (resp.success) reloadOnTab(); else alert(resp.data?.message || 'Error'); })
        .fail(() => { alert( SMTTOOL_DISCOUNTS.i18n.save_error || 'Error.' ); })
        .always(() => { $modal.removeClass('loading'); $btn.prop('disabled', false).find('.smt-save-spinner').hide(); });
    });

    /* ======================================================
       DELETE (promo profile)
    ====================================================== */
    $(document).on('click', '.smt-promo-delete', function (e) {
        e.preventDefault();
        e.stopImmediatePropagation();
        if (!confirm( SMTTOOL_DISCOUNTS.i18n.confirm_delete_promo || 'Delete this promo profile?' )) return;
        const id = $(this).closest('tr').data('id');
        $.post(SMTTOOL_DISCOUNTS.ajax_url, { action: 'smttool_delete_promo_profile', nonce: SMTTOOL_DISCOUNTS.nonce, id }, function (resp) {
            if (resp.success) reloadOnTab();
            else alert(resp.data?.message || 'Error');
        }).fail( function () { alert( SMTTOOL_DISCOUNTS.i18n.save_error || 'Error.' ); } );
    });

});
