(function () {

    /* =====================================================
     * Helpers
     * ===================================================== */

    function esc(str) {
        return String(str || '').replace(/[&<>"']/g, s => ({
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#039;'
        }[s]));
    }

    function notice(type, text) {
        const n = document.createElement('div');
        n.className = 'smt-notice smt-' + type;
        n.textContent = text;
        document.body.appendChild(n);
        setTimeout(() => n.remove(), 3000);
    }

    const i18n = (window.SMTTOOL_STORE_SETTINGS && window.SMTTOOL_STORE_SETTINGS.i18n) || {};

    /* =====================================================
     * Tabs logic
     * ===================================================== */

    const navLinks = document.querySelectorAll('.smt-settings-nav a');
    const tabs     = document.querySelectorAll('.smt-settings-tab');

    function activateTab(key) {
        navLinks.forEach(a => {
            a.classList.toggle('active', a.dataset.tab === key);
        });
        tabs.forEach(t => {
            t.classList.toggle('active', t.dataset.tab === key);
        });
        localStorage.setItem('smttool_active_tab', key);
    }

    navLinks.forEach(a => {
        a.addEventListener('click', e => {
            e.preventDefault();
            activateTab(a.dataset.tab);
        });
    });

    activateTab(localStorage.getItem('smttool_active_tab') || 'assets');

    /* =====================================================
     * Assets scanner
     * ===================================================== */

    const scanBtn    = document.getElementById('smt-assets-scan-btn');
    const stylesBox  = document.getElementById('smt-assets-styles-list');
    const scriptsBox = document.getElementById('smt-assets-scripts-list');

    function renderList(box, items) {
		box.innerHTML = '';

		if (!items.length) {
			box.innerHTML = '<p class="description">' + (i18n.no_assets || 'No assets detected.') + '</p>';
			return;
		}

		const targetName = box.dataset.target;
		const textarea = targetName ? document.getElementsByName(targetName)[0] : null;
		const selected = textarea
			? textarea.value.split(/\r?\n/).map(v => v.trim()).filter(Boolean)
			: [];

		items.forEach(item => {
			const label = document.createElement('label');
			label.className = 'smt-asset-row';

			const cb = document.createElement('input');
			cb.type = 'checkbox';
			cb.value = item.handle;

			if (item.type === 'inline') {
				cb.disabled = true;
			} else {
				cb.checked = selected.includes(item.handle);
			}

			const code = document.createElement('code');
			code.textContent = item.handle;

			const meta = document.createElement('span');
			meta.className = 'description';
			meta.textContent = [item.origin, item.in_footer ? 'footer' : ''].filter(Boolean).join(' - ');

			label.append(cb, ' ', code, ' ', meta);

			if (item.type === 'inline') {
				const note = document.createElement('em');
				note.className = 'description';
				note.textContent = i18n.inline_note || 'inline (cannot be dequeued)';
				label.append(' ', note);
			}

			box.append(label);
		});
	}

    if (scanBtn) {
        scanBtn.addEventListener('click', function () {

            stylesBox.innerHTML  = '<p class="description">Scanning...</p>';
            scriptsBox.innerHTML = '<p class="description">Scanning...</p>';

            const data = new FormData();
            data.append('action', 'smttool_store_settings_scan_assets');
            data.append('nonce', SMTTOOL_STORE_SETTINGS.ajax.nonce);

            window.SMTTOOLRequest(SMTTOOL_STORE_SETTINGS.ajax.url, {
                method: 'POST',
                credentials: 'same-origin',
                body: data
            })
            .then(r => r.json())
            .then(json => {

                if (!json.success) {
                    throw new Error('Scan failed');
                }

                renderList(stylesBox,  json.data.styles  || [], 'styles');
                renderList(scriptsBox, json.data.scripts || [], 'scripts');
            })
            .catch(err => {
                const scanFailedHtml = '<p class="error">' + (i18n.scan_failed || 'Scan failed.') + '</p>';
                stylesBox.innerHTML  = scanFailedHtml;
                scriptsBox.innerHTML = scanFailedHtml;
                console.error(err);
            });
        });
    }
	
	bindAssetBox(document.getElementById('smt-assets-styles-list'));
	bindAssetBox(document.getElementById('smt-assets-scripts-list'));
	
	function bindAssetBox(box) {

		const targetName = box.dataset.target;
		if (!targetName) return;

		const textarea = document.getElementsByName(targetName)[0];
		if (!textarea) return;

		box.addEventListener('change', function (e) {

			if (e.target.type !== 'checkbox') return;

			const handle = e.target.value;

			let lines = textarea.value
				.split(/\r?\n/)
				.map(l => l.trim())
				.filter(Boolean);

			if (e.target.checked) {
				if (!lines.includes(handle)) {
					lines.push(handle);
				}
			} else {
				lines = lines.filter(h => h !== handle);
			}

			textarea.value = lines.join("\n");
		});
	}

    /* =====================================================
     * Save ALL settings
     * ===================================================== */

    const saveBtn = document.getElementById('smt-store-settings-save-btn');

    if (!saveBtn) return;

    saveBtn.addEventListener('click', function (e) {

		e.preventDefault();

		const container = document.querySelector('.smt-settings-content');
		if (!container) return;

		saveBtn.disabled = true;
		saveBtn.classList.add('smt-loading');

		const data = new FormData();
		data.append('action', 'smttool_store_settings_save');
		data.append('nonce', SMTTOOL_STORE_SETTINGS.ajax.nonce);

		container.querySelectorAll('[name^="smttool_store_settings"]').forEach(el => {

			if (el.type === 'checkbox') {
				if (el.checked) {
					data.append(el.name, el.value);
				} else if (el.name.startsWith('smttool_store_settings[cleanup][')) {
					data.append(el.name, '0');
				}
			} else {
				data.append(el.name, el.value);
			}
		});

		window.SMTTOOLRequest(SMTTOOL_STORE_SETTINGS.ajax.url, {
			method: 'POST',
			credentials: 'same-origin',
			body: data
		})
		.then(r => r.json())
		.then(json => {

			if (!json.success) {
				throw new Error('Save failed');
			}

			notice('success', i18n.settings_saved || 'Settings saved.');
		})
		.catch(err => {
			console.error(err);
			notice('error', i18n.save_failed || 'Save failed.');
		})
		.finally(() => {
			saveBtn.disabled = false;
			saveBtn.classList.remove('smt-loading');
		});
	});
	
	/* =====================================================
     * Reset checkout fields
     * ===================================================== */
	
	const rollbackBtn = document.getElementById('smt-checkout-rollback-btn');

	if (rollbackBtn) {

		rollbackBtn.addEventListener('click', function () {

			const msg = rollbackBtn.dataset.confirm || 'Reset checkout settings?';

			if (!confirm(msg)) {
				return;
			}

			const data = new FormData();
			data.append('action', 'smttool_store_settings_reset_checkout');
			data.append('nonce', SMTTOOL_STORE_SETTINGS.ajax.nonce);

			window.SMTTOOLRequest(SMTTOOL_STORE_SETTINGS.ajax.url, {
				method: 'POST',
				credentials: 'same-origin',
				body: data
			})
			.then(r => r.json())
			.then(json => {

				if (!json.success) {
					throw new Error('Rollback failed');
				}

				location.reload();
			})
			.catch(err => {
				alert(i18n.checkout_reset_failed || 'Failed to reset checkout fields.');
				console.error(err);
			});
		});
	}

})();

/* =====================================================
 * Attribute Badge - lazy-load value select via AJAX
 * Terms are fetched on demand (one request per attribute,
 * then cached in memory for the rest of the session).
 * ===================================================== */
(function () {

	var taxSelect = document.getElementById('smt-attr-badge-taxonomy');
	var valSelect = document.getElementById('smt-attr-badge-value');

	if (!taxSelect || !valSelect) return;

	var cfg   = window.SMTTOOL_STORE_SETTINGS || {};
	var cache = {}; // taxonomy slug -> [{slug, name}]

	taxSelect.addEventListener('change', function () {
		fetchTerms(this.value, '');
	});

	function fetchTerms(taxonomy, selected) {

		if (!taxonomy) {
			renderSelect([], selected);
			return;
		}

		// Cache hit - no network round-trip
		if (cache[taxonomy]) {
			renderSelect(cache[taxonomy], selected);
			return;
		}

		// Show a loading placeholder while the request is in flight
		valSelect.innerHTML = '';
		valSelect.disabled  = true;
		var loadingOpt = document.createElement('option');
		loadingOpt.textContent = '- Loading... -';
		valSelect.appendChild(loadingOpt);

		var body = new FormData();
		body.append('action',   'smttool_store_settings_get_attr_terms');
		body.append('nonce',    cfg.ajax ? cfg.ajax.nonce : '');
		body.append('taxonomy', taxonomy);

		window.SMTTOOLRequest(cfg.ajax ? cfg.ajax.url : '', {
			method:      'POST',
			credentials: 'same-origin',
			body:        body,
		})
		.then(function (r) { return r.json(); })
		.then(function (json) {
			var terms = (json.success && Array.isArray(json.data)) ? json.data : [];
			cache[taxonomy] = terms;
			renderSelect(terms, selected);
		})
		.catch(function () {
			renderSelect([], selected);
		});
	}

	function renderSelect(terms, selected) {
		valSelect.innerHTML = '';
		valSelect.disabled  = false;

		var placeholder = document.createElement('option');
		placeholder.value       = '';
		placeholder.textContent = (cfg.i18n && cfg.i18n.select_value) || '- Select value -';
		valSelect.appendChild(placeholder);

		terms.forEach(function (term) {
			var opt = document.createElement('option');
			opt.value       = term.slug;
			opt.textContent = term.name;
			if (term.slug === selected) opt.selected = true;
			valSelect.appendChild(opt);
		});
	}

})();

/* =====================================================
 * Custom Fields
 * ===================================================== */
(function () {

	if (!document.getElementById('smt-cf-add-btn')) return;

	var cfg      = window.SMTTOOL_STORE_SETTINGS || {};
	var ajaxurl  = cfg.ajax ? cfg.ajax.url  : '';
	var nonce    = cfg.ajax ? cfg.ajax.nonce : '';
	var i18n     = window.SMTTOOL_CF_I18N || {};

	// In-memory state - mirrors smttool_custom_fields option
	var fields = Array.from(document.querySelectorAll('#smt-cf-list .smt-cf-row')).map(function(row) {
		var editBtn = row.querySelector('.smt-cf-edit-btn');
		return {
			key:      row.dataset.key,
			label:    editBtn ? editBtn.dataset.label : row.dataset.key,
			priority: 10,
		};
	});

	var $list       = document.getElementById('smt-cf-list');
	var $form       = document.getElementById('smt-cf-form');
	var $addBtn     = document.getElementById('smt-cf-add-btn');
	var $cancelBtn  = document.getElementById('smt-cf-cancel-btn');
	var $saveBtn    = document.getElementById('smt-cf-save-btn');
	var $labelInput = document.getElementById('smt-cf-label');
	var $keyInput   = document.getElementById('smt-cf-key');
	var $keyRow     = document.getElementById('smt-cf-key-row');
	var $editingKey = document.getElementById('smt-cf-editing-key');
	var $feedback   = document.getElementById('smt-cf-feedback');

	function esc(str) {
		return String(str || '').replace(/[&<>"']/g, function(s) {
			return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[s];
		});
	}

	function showFeedback(msg, ok) {
		$feedback.textContent = msg;
		$feedback.style.color = ok ? '#2e7d32' : '#c62828';
		setTimeout(function() { $feedback.textContent = ''; }, 3500);
	}

	function openForm(editingKey, editingLabel) {
		$editingKey.value     = editingKey || '';
		$labelInput.value     = editingLabel || '';
		$keyInput.value       = editingKey || '';
		$keyRow.style.display = editingKey ? 'none' : '';
		$keyInput.readOnly    = !!editingKey;
		$form.style.display   = 'block';
		$labelInput.focus();
	}

	function closeForm() {
		$form.style.display = 'none';
		$labelInput.value   = '';
		$keyInput.value     = '';
		$editingKey.value   = '';
	}

	// Auto-generate key from label (new fields only)
	$labelInput.addEventListener('input', function() {
		if ($editingKey.value) return;
		$keyInput.value = this.value.toLowerCase()
			.replace(/\s+/g, '_')
			.replace(/[^a-z0-9_]/g, '')
			.substring(0, 40);
	});

	$addBtn.addEventListener('click', function() { openForm(); });
	$cancelBtn.addEventListener('click', closeForm);

	// Edit / Delete via delegation
	$list.addEventListener('click', function(e) {
		var editBtn   = e.target.closest('.smt-cf-edit-btn');
		var deleteBtn = e.target.closest('.smt-cf-delete-btn');

		if (editBtn) {
			openForm(editBtn.dataset.key, editBtn.dataset.label);
		}

		if (deleteBtn) {
			var key = deleteBtn.dataset.key;
			if (!key || !confirm(i18n.delete_confirm || 'Delete this field?')) return;

			var data = new URLSearchParams({action: 'smttool_cf_delete', nonce: nonce, key: key});
			window.SMTTOOLRequest(ajaxurl, {method: 'POST', credentials: 'same-origin', body: data})
				.then(function(r) { return r.json(); })
				.then(function(json) {
					if (json.success) {
						fields = json.data.fields || [];
						renderList();
					} else {
						showFeedback((json.data && json.data.message) || (i18n.error || 'Error'), false);
					}
				})
				.catch(function() { showFeedback(i18n.error || 'Error', false); });
		}
	});

	// Save via existing smttool_store_settings_save action
	$saveBtn.addEventListener('click', function() {
		var label      = $labelInput.value.trim();
		var key        = $keyInput.value.trim();
		var editingKey = $editingKey.value.trim();

		if (!label) { showFeedback(i18n.label_required || 'Label is required.', false); return; }
		if (!editingKey && !key) { showFeedback(i18n.key_required || 'Key is required.', false); return; }

		// Check key uniqueness client-side (new fields only)
		if (!editingKey && fields.some(function(f) { return f.key === key; })) {
			showFeedback(i18n.key_exists || 'A field with this key already exists.', false);
			return;
		}

		// Apply change to in-memory fields array
		if (!editingKey) {
			fields.push({key: key, label: label, priority: fields.length * 10 + 10});
		} else {
			fields = fields.map(function(f) {
				return f.key === editingKey ? Object.assign({}, f, {label: label}) : f;
			});
		}

		// Send via existing save action - passes custom_fields as part of settings payload
		var payload = {
			action: 'smttool_store_settings_save',
			nonce: nonce,
		};
		// Build smttool_store_settings[custom_fields][N][key/label/priority]
		fields.forEach(function(f, i) {
			payload['smttool_store_settings[custom_fields][' + i + '][key]']      = f.key;
			payload['smttool_store_settings[custom_fields][' + i + '][label]']    = f.label;
			payload['smttool_store_settings[custom_fields][' + i + '][priority]'] = f.priority;
		});

		var data = new URLSearchParams(payload);
		window.SMTTOOLRequest(ajaxurl, {method: 'POST', credentials: 'same-origin', body: data})
			.then(function(r) { return r.json(); })
			.then(function(json) {
				if (json.success) {
					closeForm();
					renderList();
					showFeedback(i18n.saved || 'Saved!', true);
				} else {
					showFeedback((json.data && json.data.message) || (i18n.error || 'Error'), false);
				}
			})
			.catch(function() { showFeedback(i18n.error || 'Error', false); });
	});

	function renderList() {
		$list.innerHTML = '';
		if (!fields.length) {
			$list.innerHTML = '<p class="description">' + esc(i18n.no_fields || 'No custom fields defined yet.') + '</p>';
			return;
		}
		fields.forEach(function(f) {
			var key   = esc(f.key   || '');
			var label = esc(f.label || f.key);
			var meta  = esc('_smttool_cf_' + f.key);
			var row = document.createElement('div');
			row.className   = 'smt-cf-row';
			row.dataset.key = key;
			row.innerHTML   =
				'<div class="smt-cf-row-info">' +
					'<strong>' + label + '</strong>' +
					'<code>' + key + '</code>' +
					'<small style="color:#aaa;">' + meta + '</small>' +
				'</div>' +
				'<div class="smt-cf-row-actions">' +
					'<button type="button" class="button smt-cf-edit-btn" data-key="' + key + '" data-label="' + label + '">' + esc(i18n.edit || 'Edit label') + '</button>' +
					'<button type="button" class="button smt-cf-delete-btn" data-key="' + key + '">' + esc(i18n.delete_btn || 'Delete') + '</button>' +
				'</div>';
			$list.appendChild(row);
		});
	}

})();
