jQuery(function($){

    /* ============================================================
       NOTIFICATION POPUPS
    ============================================================ */

    function notify(message, type = "success") {
		const box = $('<div>', { class: `smt-notice smt-${type}` });
		box.append($('<p>').text(message));
		$('body').append(box);

		setTimeout(() => box.fadeOut(200, () => box.remove()), 2500);
	}

    /* ============================================================
       MODULE TOGGLE - Unified Version
       (WORKS ONLY ON MODULES TAB)
    ============================================================ */

    $(document).on("change", ".smt-module-toggle", function() {
		
		if (typeof SMTTOOL_Modules_Utils === "undefined") {
			return;
		}

        const checkbox = $(this);
        const card     = checkbox.closest(".smt-module-card");
        const slug     = card.data("id");
        const enable   = checkbox.is(":checked") ? 1 : 0;

        // Disable UI during request
        checkbox.prop("disabled", true);
        card.addClass("smt-loading");

        $.post(SMTTOOL_Modules_Utils.ajaxurl, {
            action: "smttool_toggle_module",
            module: slug,
            enable: enable,
            nonce: SMTTOOL_Modules_Utils.nonce
        })

        .done(function(resp) {

            if (!resp.success) {
                notify(SMTTOOL_Modules_Utils.labels.update_error, "error");
                checkbox.prop("checked", !enable);
                return;
            }

            const statusLabel = card.find(".smt-module-status");

            if (enable) {
                // Enable UI
                card.addClass("active");
                statusLabel
                    .text(SMTTOOL_Modules_Utils.labels.enabled)
                    .css("color", "#2a8a2a");

                notify(SMTTOOL_Modules_Utils.labels.enabled_notice);

                // Add Open button if missing
                const url = "admin.php?page=smt-toolkit-" + slug;
                if (card.attr("data-has-settings") !== "0" && !card.find(".smt-open-btn").length) {
                    const $link = $('<a>', {
						href: url,
						class: 'button smt-open-btn'
					}).text(SMTTOOL_Modules_Utils.labels.open);
					card.find('.smt-module-controls').append($link);
                }

            } else {
                // Disable UI
                card.removeClass("active");
                statusLabel
                    .text(SMTTOOL_Modules_Utils.labels.disabled)
                    .css("color", "#777");

                notify(SMTTOOL_Modules_Utils.labels.disabled_notice, "warning");

                // Remove button
                card.find(".smt-open-btn").remove();
            }

        })

        .fail(function() {
            notify(SMTTOOL_Modules_Utils.labels.network_error, "error");
            checkbox.prop("checked", !enable);
        })

        .always(function() {
            checkbox.prop("disabled", false);
            card.removeClass("smt-loading");
        });
    });

});
