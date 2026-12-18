jQuery(function($){

	if ( typeof smttool_gdi_ajax === 'undefined' ) { return; }

	/* ============================================================
	   TEXT LABELS (i18n)
	============================================================ */
	const t = smttool_gdi_ajax.i18n;
	
	function processedText(done, total) {
		return t.processed
			.replace('%1$d', done)
			.replace('%2$d', total);
	}

	let logInterval = null;


	/* ============================================================
	   PROGRESS BAR AND BUTTONS
	============================================================ */
	function showProgressBar() {
		$("#gdi-progress-container").fadeIn(150);
		updateProgressBar(0, t.starting);
	}

	function hideProgressBar() {
		$("#gdi-progress-container").fadeOut(200);
	}

	function updateProgressBar(percent, label) {
		percent = Math.min(100, Math.max(0, percent));
		$("#gdi-progress-bar").css("width", percent + "%").text(percent + "%");
		$("#gdi-progress-label").text(label);
	}
	
	function restoreButton(btn) {
		btn.text(t.run).prop("disabled", false);
		$(".gdi-edit-btn, .gdi-delete-btn").show();
		isRunning = false;
	}


	/* ============================================================
	   LOAD PROFILES / LOG
	============================================================ */
	loadProfiles();
	loadLog();

	function loadProfiles() {
		$.post(smttool_gdi_ajax.ajaxurl, { action: 'smttool_gdi_get_profiles_table', _ajax_nonce: smttool_gdi_ajax.nonce_run }, function(res){
			if (res.success) {
				$("#gdi-profiles-table").html(res.data.html);
			} else {
				$("#gdi-profiles-table").html(
					`<tr><td colspan="9">${t.profile_error}</td></tr>`
				);
			}
		});
	}

	function loadLog() {
		$.post(smttool_gdi_ajax.ajaxurl, { action: 'smttool_gdi_get_log', _ajax_nonce: smttool_gdi_ajax.nonce_run }, function(res){
			if (res.success) {
				$("#gdi-log-box").text(res.data.content);
			} else {
				$("#gdi-log-box").text(t.loading_log);
			}
		});
	}

	$("#gdi-refresh-log").on("click", loadLog);


	/* ============================================================
	   NEW PROFILE
	============================================================ */
	$("#gdi-add-profile").on("click", function() {
		$("#gdi-modal-title").text(t.new_profile);
		$("#gdi-profile-form")[0].reset();

		$('input[name="fields[]"]').prop('checked', false);

		$("#gdi-id").val("");
		$("#gdi-modal").fadeIn(150);

		$("#gdi-publish").prop("checked", true);
		$("#gdi-draft, #gdi-skip-new").prop("checked", false);
	});


	/* ============================================================
	   EDIT PROFILE
	============================================================ */
	$(document).on("click", ".gdi-edit-btn", function(){
		
		const id = $(this).data("id");

		$.post(smttool_gdi_ajax.ajaxurl, { action: "smttool_gdi_get_profile", id: id, _ajax_nonce: smttool_gdi_ajax.nonce_run }, function(res){

			if (!res.success) {
				alert(res.data.message || t.profile_error);
				return;
			}

			const p = res.data;

			$("#gdi-id").val(id);
			$("#gdi-name").val(p.name);
			$("#gdi-api").val(p.google_api);
			$("#gdi-folder").val(p.folder_url);
			$("#gdi-csv").val(p.csv_file);
			$("#gdi-delimiter").val(p.csv_delimiter);
			$("#gdi-images").val(p.image_folder);
			$("#gdi-interval").val(p.interval);
			$("#gdi-priority").val(p.priority);
			$("#gdi-meta").val(p.meta_fields);

			$("input[name='new_behavior']").prop("checked", false);
			$("input[name='new_behavior'][value='" + (p.new_behavior || "publish") + "']").prop("checked", true);

			$('input[name="fields[]"]').prop('checked', false);
			if (Array.isArray(p.fields)) {
				p.fields.forEach(key => {
					$(`input[name="fields[]"][value="${key}"]`).prop("checked", true);
				});
			}

			$("#gdi-modal-title").text(t.edit_profile);
			$("#gdi-modal").fadeIn(150);
		});
	});


	/* ============================================================
	   CLOSE MODAL
	============================================================ */
	$("#gdi-cancel").on("click", function(){
		$("#gdi-modal").fadeOut(150);
	});


	/* ============================================================
	   SAVE PROFILE
	============================================================ */
	$("#gdi-profile-form").on("submit", function(e){
		e.preventDefault();

		const data = $(this).serialize() +
			"&action=smttool_gdi_save_profile" +
			"&_ajax_nonce=" + smttool_gdi_ajax.nonce_save;

		$.post(smttool_gdi_ajax.ajaxurl, data, function(res){
			if (res.success) {
				alert(res.data.message);
				$("#gdi-modal").fadeOut(150);
				loadProfiles();
			} else {
				alert(res.data.message || t.save_error);
			}
		});
	});


	/* ============================================================
	   DELETE PROFILE
	============================================================ */
	$(document).on("click", ".gdi-delete-btn", function(){
		if (!confirm(t.delete_confirm)) return;

		const id = $(this).data("id");

		$.post(smttool_gdi_ajax.ajaxurl, {
			action: "smttool_gdi_delete_profile",
			id: id,
			_ajax_nonce: smttool_gdi_ajax.nonce_run
		}, function(res){
			if (res.success) {
				loadProfiles();
			} else {
				alert(res.data.message || t.delete_error);
			}
		});
	});


	/* ============================================================
	   START IMPORT
	============================================================ */
	let isRunning = false;
	
	$(document).on("click", ".gdi-run-btn", function(){
		
		if (isRunning) return;
		isRunning = true;

		const btn = $(this);
		const profile_id = btn.data("id");

		btn.text(" " + t.running).prop("disabled", true);
		$(".gdi-edit-btn, .gdi-delete-btn").hide();

		showProgressBar();
		updateProgressBar(0, t.starting);

		$.post(smttool_gdi_ajax.ajaxurl, {
			action: "smttool_gdi_start_import",
			profile_id: profile_id,
			_ajax_nonce: smttool_gdi_ajax.nonce_run
		}).done(function(res){

			if (!res.success) {
				alert(res.data.message || t.start_error);
				restoreButton(btn);
				hideProgressBar();
				loadLog();
				return;
			}

			runBatch(profile_id, btn);
		}).fail(function(){
			alert(t.start_error);
			restoreButton(btn);
			hideProgressBar();
		});
	});

	/* ============================================================
	   BATCH PROCESS
	============================================================ */
	function runBatch(profile_id, btn) {

		$.post(smttool_gdi_ajax.ajaxurl, {
			action: "smttool_gdi_import_batch",
			profile_id: profile_id,
			limit: 50,
			_ajax_nonce: smttool_gdi_ajax.nonce_run
		}).done(function(res){

			if (!res.success) {
				updateProgressBar(0, t.import_error);
				restoreButton(btn);
				return;
			}

			const { status, done = 0, total = 0 } = res.data;
			const percent = total > 0 ? Math.floor((done / total) * 100) : 0;

			updateProgressBar(percent, processedText(done, total));
			loadLog();

			if (status === "continue") {
				runBatch(profile_id, btn);
			}
			else if (status === "finished" || status === "finished_with_errors") {
				const message = status === "finished" ? t.import_finished : t.import_warnings;
				const counts = [res.data.successful, res.data.skipped, res.data.failed].map(n => Number(n) || 0);
				const summary = t.import_counts.replace(/%([123])\$d/g, (_, i) => counts[Number(i) - 1]);
				updateProgressBar(100, message);
				setTimeout(hideProgressBar, 1500);
				restoreButton(btn);
				alert(message + "\n" + summary);
				loadProfiles();
			}
			else {
				updateProgressBar(0, t.import_error);
				restoreButton(btn);
			}
		}).fail(function(){
			updateProgressBar(0, t.import_error);
			restoreButton(btn);
			hideProgressBar();
		});
	}

});
