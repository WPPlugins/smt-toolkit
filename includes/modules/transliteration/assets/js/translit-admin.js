jQuery( function ( $ ) {

	const ajaxUrl = smttool_translit_ajax.ajaxurl;
	const nonce   = smttool_translit_ajax.nonce;
	const i18n    = smttool_translit_ajax.i18n || {};

	/* ------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------ */

	/**
	 * Show inline feedback near the Save Settings button.
	 * Auto-clears after 4 s on success.
	 */
	function setSaveStatus( text, isError ) {
		const el = $( '#smt-translit-save-status' );
		el.text( text ).css( 'color', isError ? '#b32d2e' : '#008a20' );
		if ( ! isError ) {
			setTimeout( () => el.text( '' ), 4000 );
		}
	}

	/**
	 * Show status text in the bulk-conversion area.
	 */
	function setConvertStatus( html, isError ) {
		const el = $( '#smt-translit-convert-status' );
		if ( isError ) {
			el.text( html ).css( 'color', '#b32d2e' );
		} else {
			el.html( html ).css( 'color', '' );
		}
	}

	/* ------------------------------------------------------------------
	 * SAVE SETTINGS
	 * ------------------------------------------------------------------ */

	$( '#smt-translit-settings-form' ).on( 'submit', function ( e ) {
		e.preventDefault();

		const btn = $( this ).find( '[type="submit"]' ).prop( 'disabled', true );
		setSaveStatus( '...', false );

		$.post( ajaxUrl, {
			action:          'smttool_translit_save_settings',
			rules:           $( '#smt-translit-rules' ).val(),
			keep_underscore: $( '#smt-translit-keep-underscore' ).is( ':checked' ) ? 1 : 0,
			nonce:           nonce,
		} )
			.done( function ( res ) {
				if ( res.success ) {
					setSaveStatus( 'OK: ' + ( res.data.message || 'Saved' ), false );
				} else {
					setSaveStatus( res.data?.message || 'Error', true );
				}
			} )
			.fail( function () {
				setSaveStatus( i18n.request_failed || 'Request failed. Please try again.', true );
			} )
			.always( function () {
				btn.prop( 'disabled', false );
			} );
	} );

	/* ------------------------------------------------------------------
	 * PREVIEW / TEST
	 * ------------------------------------------------------------------ */

	$( '#smt-translit-test-btn' ).on( 'click', function ( e ) {
		e.preventDefault();

		const text = $( '#smt-translit-test-input' ).val().trim();
		if ( ! text ) {
			$( '#smt-translit-test-output' ).text( '-' );
			return;
		}

		$.post( ajaxUrl, {
			action: 'smttool_translit_preview',
			text:   text,
			nonce:  nonce,
		} ).done( function ( res ) {
			$( '#smt-translit-test-output' ).text( res.success ? res.data.slug : '-' );
		} );
	} );

	/* ------------------------------------------------------------------
	 * BULK CONVERSION
	 * ------------------------------------------------------------------ */

	$( '#smt-translit-convert-btn' ).on( 'click', function ( e ) {
		e.preventDefault();

		if ( ! confirm( i18n.confirm_convert || 'Run bulk slug & filename conversion? A database backup is recommended.' ) ) {
			return;
		}

		const btnConvert  = $( this ).prop( 'disabled', true );
		const btnRollback = $( '#smt-translit-rollback-btn' ).prop( 'disabled', true );

		setConvertStatus( 'Running...', false );

		$.post( ajaxUrl, {
			action: 'smttool_translit_convert',
			nonce:  nonce,
		} )
			.done( function ( res ) {
				if ( ! res.success ) {
					setConvertStatus( res.data?.message || 'Error', true );
					btnConvert.prop( 'disabled', false );
					return;
				}

				// Build status with optional download link.
				let html = 'OK: ' + ( res.data.message || 'Done.' );
				if ( res.data.file_url ) {
					html += '&nbsp; <a href="' + $( '<div>' ).text( res.data.file_url ).html() + '" target="_blank" rel="noopener noreferrer" download>Download CSV</a>';
				}
				setConvertStatus( html, false );

				// Activate rollback button - the server stores the file path.
				if ( res.data.has_rollback ) {
					btnRollback.prop( 'disabled', false );
				}
			} )
			.fail( function () {
				setConvertStatus( i18n.ajax_error || 'AJAX error. Please try again.', true );
			} )
			.always( function () {
				btnConvert.prop( 'disabled', false );
			} );
	} );

	/* ------------------------------------------------------------------
	 * ROLLBACK
	 * ------------------------------------------------------------------ */

	$( '#smt-translit-rollback-btn' ).on( 'click', function ( e ) {
		e.preventDefault();

		if ( ! confirm( i18n.confirm_rollback || 'Restore ALL slugs and filenames from the last CSV backup?' ) ) {
			return;
		}

		const btn = $( this ).prop( 'disabled', true );
		setConvertStatus( 'Rolling back...', false );

		$.post( ajaxUrl, {
			action: 'smttool_translit_rollback',
			nonce:  nonce,
		} )
			.done( function ( res ) {
				if ( res.success ) {
					setConvertStatus( 'OK: ' + res.data.message, false );
					// Rollback consumed the CSV - disable button and clear download link.
					btn.prop( 'disabled', true );
				} else {
					setConvertStatus( res.data?.message || 'Rollback error', true );
					btn.prop( 'disabled', false );
				}
			} )
			.fail( function () {
				setConvertStatus( i18n.ajax_error || 'AJAX error. Please try again.', true );
				btn.prop( 'disabled', false );
			} );
	} );

} );
