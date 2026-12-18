/* global SMTTOOL_RP, jQuery */
(function ($) {
	'use strict';

	if ( typeof SMTTOOL_RP === 'undefined' ) { return; }
	const { ajaxurl, nonce, i18n } = SMTTOOL_RP;

	// ---------------------------------------------------------------
	// STATE
	// ---------------------------------------------------------------
	let configs = SMTTOOL_RP.configs || {};

	// ---------------------------------------------------------------
	// SELECTORS
	// ---------------------------------------------------------------
	const $list       = $('#smt-rp-role-list');
	const $editor     = $('#smt-rp-editor');
	const $emptyState = $('#smt-rp-empty-state');
	const $addBtn     = $('#smt-rp-add-btn');
	const $saveBtn    = $('#smt-rp-save-btn');
	const $deleteBtn  = $('#smt-rp-delete-btn');
	const $feedback   = $('#smt-rp-feedback');

	// Editor fields
	const $editingKey       = $('#smt-rp-editing-key');
	const $label            = $('#smt-rp-label');
	const $wpRole           = $('#smt-rp-wp-role');
	const $enabled          = $('#smt-rp-enabled');
	const $percentField     = $('#smt-rp-percent-field');
	const $percentSlider    = $('#smt-rp-percent-slider');
	const $percentInput     = $('#smt-rp-percent');
	const $priority         = $('#smt-rp-priority');
	const $disableCoupons   = $('#smt-rp-disable-coupons');

	// ---------------------------------------------------------------
	// RENDER ROLE LIST
	// ---------------------------------------------------------------
	function renderList() {
		$list.empty();

		const keys = Object.keys(configs);

		if (!keys.length) {
			$list.append(`<li class="smt-rp-empty">${i18n.no_roles}</li>`);
			return;
		}

		keys.forEach(key => {
			const cfg      = configs[key];
			const badgeCls = cfg.price_type === 'percent' ? 'smt-rp-badge-percent' : 'smt-rp-badge-fixed';
			const badgeTxt = cfg.price_type === 'percent'
				? `${cfg.percent_value}%`
				: i18n.fixed;

			const $li = $(`
				<li class="smt-rp-role-item" data-key="${escHtml(key)}">
					<span class="smt-rp-role-label">${escHtml(cfg.label || key)}</span>
					<span class="smt-rp-role-badge ${badgeCls}">${escHtml(badgeTxt)}</span>
				</li>
			`);

			$li.on('click', () => openEditor(key));
			$list.append($li);
		});
	}

	// ---------------------------------------------------------------
	// OPEN EDITOR
	// ---------------------------------------------------------------
	function openEditor(key) {

		// Highlight active
		$list.find('.smt-rp-role-item').removeClass('active');
		$list.find(`[data-key="${key}"]`).addClass('active');

		$emptyState.hide();
		$editor.show();

		const cfg = configs[key] || {};

		$editingKey.val(key);
		$('#smt-rp-editor-title').text(cfg.label || key);
		$label.val(cfg.label || '');
		$enabled.prop('checked', cfg.enabled !== false);
		$priority.val(cfg.priority || 'role');
		$disableCoupons.prop('checked', !!cfg.disable_coupons);

		// Role is locked when editing - show read-only display
		$('#smt-rp-wp-role-field-new').hide();
		$('#smt-rp-wp-role-field-edit').show();
		const lockedRole = cfg.wp_role || key;
		$('#smt-rp-wp-role-locked')
			.text(lockedRole + ' (' + key + ')')
			.data('wp-role', lockedRole);

		// Price type
		const type = cfg.price_type || 'percent';
		$(`input[name="smttool_rp_price_type"][value="${type}"]`).prop('checked', true);
		togglePercentField(type);

		const pct = parseFloat(cfg.percent_value) || 10;
		$percentSlider.val(pct);
		$percentInput.val(pct);

		clearFeedback();
	}

	function openNewEditor() {
		$list.find('.smt-rp-role-item').removeClass('active');
		$emptyState.hide();
		$editor.show();

		$('#smt-rp-editor-title').text(i18n.new_role);
		$editingKey.val('');
		$label.val('');

		// Show role selector for new profile
		$('#smt-rp-wp-role-field-new').show();
		$('#smt-rp-wp-role-field-edit').hide();
		$('#smt-rp-wp-role-locked').data('wp-role', '');
		$wpRole.val('');
		$enabled.prop('checked', true);
		$('input[name="smttool_rp_price_type"][value="percent"]').prop('checked', true);
		togglePercentField('percent');
		$percentSlider.val(10);
		$percentInput.val(10);
		$priority.val('role');
		$disableCoupons.prop('checked', false);

		clearFeedback();
	}

	// ---------------------------------------------------------------
	// PERCENT / FIXED TOGGLE
	// ---------------------------------------------------------------
	function togglePercentField(type) {
		if (type === 'percent') {
			$percentField.show();
		} else {
			$percentField.hide();
		}
	}

	$('input[name="smttool_rp_price_type"]').on('change', function () {
		togglePercentField($(this).val());
	});

	// Sync slider ↔ number input
	$percentSlider.on('input', function () {
		$percentInput.val($(this).val());
	});
	$percentInput.on('input', function () {
		const v = Math.min(99, Math.max(1, parseFloat($(this).val()) || 10));
		$percentSlider.val(v);
	});

	// ---------------------------------------------------------------
	// ADD BUTTON
	// ---------------------------------------------------------------
	$addBtn.on('click', openNewEditor);

	// ---------------------------------------------------------------
	// SAVE
	// ---------------------------------------------------------------
	$saveBtn.on('click', function () {

		const key        = $editingKey.val();
		const lockedRole = $('#smt-rp-wp-role-locked').data('wp-role');
		// When editing, role is locked - use editing_key as wp_role
		// When creating new, read from select
		const wp_role    = key ? lockedRole : $wpRole.val();
		const label    = $label.val().trim();
		const type     = $('input[name="smttool_rp_price_type"]:checked').val();
		const pct      = parseFloat($percentInput.val()) || 10;
		const priority = $priority.val();

		if (!wp_role) {
			showFeedback(i18n.select_role, 'error');
			return;
		}

		$saveBtn.prop('disabled', true);

		$.post(ajaxurl, {
			action:            'smttool_rp_save_role',
			nonce,
			editing_key:       key,
			wp_role,
			label,
			price_type:        type,
			percent_value:     pct,
			priority,
			enabled:           $enabled.is(':checked') ? 1 : 0,
			disable_coupons:   $disableCoupons.is(':checked') ? 1 : 0,
		})
		.done(res => {
			if (res.success) {
				configs = res.data.configs;
				renderList();
				openEditor(res.data.key);
				showFeedback(i18n.saved, 'success');
			} else {
				showFeedback(res.data?.message || i18n.error, 'error');
			}
		})
		.fail(() => showFeedback(i18n.error, 'error'))
		.always(() => $saveBtn.prop('disabled', false));
	});

	// ---------------------------------------------------------------
	// DELETE
	// ---------------------------------------------------------------
	$deleteBtn.on('click', function () {

		const key = $editingKey.val();
		if (!key) return;

		if (!confirm(i18n.delete_confirm)) return;

		$.post(ajaxurl, {
			action: 'smttool_rp_delete_role',
			nonce,
			key,
		})
		.done(res => {
			if (res.success) {
				configs = res.data.configs;
				renderList();
				$editor.hide();
				$emptyState.show();
			} else {
				showFeedback(res.data?.message || i18n.error, 'error');
			}
		})
		.fail(() => showFeedback(i18n.error, 'error'));
	});

	// ---------------------------------------------------------------
	// FEEDBACK
	// ---------------------------------------------------------------
	function showFeedback(msg, type) {
		$feedback
			.text(msg)
			.removeClass('success error')
			.addClass(type);

		setTimeout(clearFeedback, 3000);
	}

	function clearFeedback() {
		$feedback.text('').removeClass('success error');
	}

	// ---------------------------------------------------------------
	// CREATE WP ROLE
	// ---------------------------------------------------------------
	const $createRoleBtn    = $('#smt-rp-create-role-btn');
	const $newRoleName      = $('#smt-rp-new-role-label');
	const $newRoleSlug      = $('#smt-rp-new-role-slug');
	const $createFeedback   = $('#smt-rp-create-feedback');
	const $customRolesList  = $('#smt-rp-custom-roles-list');

	// Auto-generate slug from name
	$newRoleName.on('input', function () {
		const slug = $(this).val()
			.toLowerCase()
			.replace(/\s+/g, '_')
			.replace(/[^a-z0-9_]/g, '');
		$newRoleSlug.val(slug);
	});

	$createRoleBtn.on('click', function () {

		const name = $newRoleName.val().trim();
		const slug = $newRoleSlug.val().trim();

		if (!name || !slug) {
			showCreateFeedback(i18n.fill_required || 'Please fill in name and slug.', 'error');
			return;
		}

		$createRoleBtn.prop('disabled', true);

		$.post(ajaxurl, {
			action:    'smttool_rp_create_wp_role',
			nonce,
			role_name: name,
			role_slug: slug,
		})
		.done(res => {
			if (res.success) {
				// Add to WP role selector
				$wpRole.append(
					$('<option>', { value: res.data.slug, text: res.data.name + ' (' + res.data.slug + ')' })
				);

				// Add to custom roles list - always look up the container live (not from stale reference)
				let $container = $('#smt-rp-custom-roles-list');
				if ( !$container.length ) {
					// First custom role - create the container
					$newRoleName.closest('.smt-rp-create-role-form').append(`
						<div class="smt-rp-custom-roles-list" id="smt-rp-custom-roles-list">
							<h4>${escHtml(i18n.created_roles || 'Created Roles')}</h4>
							<ul></ul>
						</div>
					`);
					$container = $('#smt-rp-custom-roles-list');
				}
				$container.show();
				const $list = $container.find('ul');

				const $li = $(`
					<li data-slug="${escHtml(res.data.slug)}">
						<strong>${escHtml(res.data.name)}</strong>
						<code>${escHtml(res.data.slug)}</code>
						<button type="button" class="button-link smt-rp-remove-role-btn" data-slug="${escHtml(res.data.slug)}">${escHtml(i18n.remove || 'Remove')}</button>
					</li>
				`);
				$list.append($li);

				$newRoleName.val('');
				$newRoleSlug.val('');
				showCreateFeedback(i18n.role_created || 'Role created!', 'success');
			} else {
				showCreateFeedback(res.data?.message || i18n.error, 'error');
			}
		})
		.fail(() => showCreateFeedback(i18n.error, 'error'))
		.always(() => $createRoleBtn.prop('disabled', false));
	});

	// Remove custom role (delegated)
	$(document).on('click', '.smt-rp-remove-role-btn', function () {

		const slug = $(this).data('slug');
		if (!slug || !confirm(i18n.delete_confirm)) return;

		$.post(ajaxurl, {
			action: 'smttool_rp_remove_wp_role',
			nonce,
			slug,
		})
		.done(res => {
			if (res.success) {
				// Remove from selector
				$wpRole.find(`option[value="${slug}"]`).remove();
				// Remove from list (look up live - container may have been created dynamically)
				$(`#smt-rp-custom-roles-list li[data-slug="${slug}"]`).remove();
				// Update configs
				configs = res.data.configs;
				renderList();
				$editor.hide();
				$emptyState.show();
			} else {
				showCreateFeedback(res.data?.message || i18n.error, 'error');
			}
		})
		.fail(() => showCreateFeedback(i18n.error, 'error'));
	});

	function showCreateFeedback(msg, type) {
		$createFeedback
			.text(msg)
			.removeClass('success error')
			.addClass(type);
		setTimeout(() => $createFeedback.text('').removeClass('success error'), 3500);
	}

	// ---------------------------------------------------------------
	// HELPERS
	// ---------------------------------------------------------------
	function escHtml(str) {
		return String(str)
			.replace(/&/g, '&amp;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;');
	}

	// ---------------------------------------------------------------
	// INIT
	// ---------------------------------------------------------------
	renderList();

	// Open first role automatically
	const firstKey = Object.keys(configs)[0];
	if (firstKey) {
		openEditor(firstKey);
	}

}(jQuery));
