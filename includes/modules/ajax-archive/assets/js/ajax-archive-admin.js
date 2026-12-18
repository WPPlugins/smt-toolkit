(function () {
    'use strict';
	
	const customSidebarToggle = document.getElementById('smttool_custom_sidebar');
	const lazyToggle = document.getElementById('smttool_ajaxify_blocks');
	const floatingToggle = document.getElementById('smttool_floating');

	function syncSidebarDependencies() {

		const enabled = customSidebarToggle?.checked;

		if (lazyToggle) {
			lazyToggle.disabled = !enabled;
			if (!enabled) lazyToggle.checked = false;
		}

		if (floatingToggle) {
			floatingToggle.disabled = !enabled;
			if (!enabled) floatingToggle.checked = false;
		}

	}

	if (customSidebarToggle) {
		customSidebarToggle.addEventListener('change', syncSidebarDependencies);
		syncSidebarDependencies();
	}

    document.addEventListener('DOMContentLoaded', function () {

        const saveButton = document.getElementById('smttool_ajax_save');
        if (!saveButton) return;

        const savedNotice = document.getElementById('smttool_ajax_saved');

        saveButton.addEventListener('click', function (e) {
            e.preventDefault();

            saveButton.disabled = true;

            const data = {
                ajax_pagination:    document.getElementById('smttool_ajax_pagination')?.checked    ? 1 : 0,
                ajax_sorting:       document.getElementById('smttool_ajax_sorting')?.checked        ? 1 : 0,
				wrapper_selector:   document.getElementById('smttool_ajax_wrapper')?.value.trim()  || '',
				custom_sidebar:     document.getElementById('smttool_custom_sidebar')?.checked      ? 1 : 0,
				floating:           document.getElementById('smttool_floating')?.checked            ? 1 : 0,
				ajaxify_blocks:     document.getElementById('smttool_ajaxify_blocks')?.checked      ? 1 : 0,
				ajaxify_my_account: document.getElementById('smttool_ajaxify_my_account')?.checked  ? 1 : 0,
				ajax_single_cart:   document.getElementById('smttool_ajax_single_cart')?.checked    ? 1 : 0,
				quick_view:         document.getElementById('smttool_quick_view')?.checked          ? 1 : 0,
				quick_view_no_css:  document.getElementById('smttool_quick_view_no_css')?.checked  ? 1 : 0,
            };

            window.SMTTOOLRequest(SMTTOOL_AJAX_ARCHIVE.ajax.url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
                },
                body: new URLSearchParams({
                    action: 'smttool_save_ajax_archive',
                    nonce: SMTTOOL_AJAX_ARCHIVE.ajax.nonce,
                    data: JSON.stringify(data)
                })
            })
            .then(response => response.json())
            .then(result => {

                saveButton.disabled = false;

                if (result.success) {
                    if (savedNotice) {
                        savedNotice.style.display = 'inline';
                        setTimeout(() => {
                            savedNotice.style.display = 'none';
                        }, 2000);
                    }
                } else {
                    alert(result.data?.message || 'Error saving settings.');
                }

            })
            .catch(error => {
                saveButton.disabled = false;
                console.error('Ajax Archive Save Error:', error);
                alert(SMTTOOL_AJAX_ARCHIVE.i18n?.save_error || 'Error. Please try again.');
            });

        });

    });

})();
