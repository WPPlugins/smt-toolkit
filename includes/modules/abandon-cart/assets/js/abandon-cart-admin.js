/* global SMTTOOL_AC, tinymce, jQuery */
(function ($) {
	'use strict';

	var cfg     = SMTTOOL_AC || {};
	var ajaxurl = cfg.ajaxurl;
	var nonce   = cfg.nonce;
	var i18n    = cfg.i18n     || {};
	var tmceCfg = cfg.tinymce_conf || {};

	var editorsInited = false;  // Lazy-init TinyMCE on first Reminders tab open
	var editorSeq     = 0;      // Counter for dynamic editor IDs

	/* ----------------------------------------------------------------
	 * Feedback helper
	 * -------------------------------------------------------------- */

	function showFeedback( $el, msg, isError ) {
		$el.removeClass( 'success error' )
		   .addClass( isError ? 'error' : 'success' )
		   .text( msg );
		if ( ! isError ) {
			setTimeout( function () { $el.text( '' ); }, 3000 );
		}
	}

	/* ----------------------------------------------------------------
	 * Unit <-> minutes conversion
	 * -------------------------------------------------------------- */

	function toMinutes( value, unit ) {
		value = parseInt( value, 10 ) || 1;
		if ( unit === 'hours' ) return value * 60;
		if ( unit === 'days'  ) return value * 60 * 24;
		return value;
	}

	/* ----------------------------------------------------------------
	 * TinyMCE
	 * -------------------------------------------------------------- */

	function initEditor( id ) {
		if ( ! window.tinymce ) return;
		if ( tinymce.get( id ) )  return; // already inited

		var conf = $.extend( {}, tmceCfg, {
			selector : '#' + id,
			height   : 260,
		} );
		tinymce.init( conf );
	}

	function getEditorContent( id ) {
		var ed = window.tinymce && tinymce.get( id );
		return ed ? ed.getContent() : ( $( '#' + id ).val() || '' );
	}

	function removeEditor( id ) {
		if ( window.tinymce && tinymce.get( id ) ) {
			tinymce.get( id ).remove();
		}
	}

	function initAllReminderEditors() {
		if ( editorsInited ) return;
		$( '.smt-ac-editor' ).each( function () {
			initEditor( $( this ).attr( 'id' ) );
		} );
		editorsInited = true;
	}

	/* ----------------------------------------------------------------
	 * Tab switching (JS-driven, no page reload)
	 * -------------------------------------------------------------- */

	$( document ).on( 'click', '.smt-ac-nav .smt-tab', function ( e ) {
		e.preventDefault();

		var tab = $( this ).data( 'tab' );

		// Update nav active state.
		$( '.smt-ac-nav .smt-tab' ).removeClass( 'active' );
		$( this ).addClass( 'active' );

		// Show the matching panel.
		$( '.smt-ac-panel' ).hide();
		$( '#smt-ac-panel-' + tab ).show();

		// Lazy-init TinyMCE editors on first Reminders open.
		if ( tab === 'reminders' ) {
			setTimeout( initAllReminderEditors, 150 );
		}

		// Load carts table when Carts tab is opened.
		if ( tab === 'carts' ) {
			loadCarts( 1 );
		}
	} );

	/* ----------------------------------------------------------------
	 * Settings - Save
	 * -------------------------------------------------------------- */

	$( document ).on( 'click', '.smt-ac-save-settings', function () {
		var $btn      = $( this );
		var $feedback = $( '#smt-ac-settings-feedback' );

		var roles = [];
		$( 'input[name="smttool_ac_track_role[]"]:checked' ).each( function () {
			roles.push( $( this ).val() );
		} );

		var abandonMins = toMinutes(
			$( '#smttool_ac_abandon_value' ).val(),
			$( '#smttool_ac_abandon_unit' ).val()
		);

		$btn.prop( 'disabled', true );
		showFeedback( $feedback, i18n.saving, false );

		$.post( ajaxurl, {
			action          : 'smttool_ac_save_settings',
			nonce           : nonce,
			track_roles     : roles,
			abandon_minutes : abandonMins,
			rate_limit      : $( '#smttool_ac_rate_limit' ).val(),
			from_name       : $( '#smttool_ac_from_name' ).val(),
			from_address    : $( '#smttool_ac_from_address' ).val(),
			logo_url        : $( '#smttool_ac_logo_url' ).val(),
			footer          : $( '#smttool_ac_footer' ).val(),
		}, function ( res ) {
			$btn.prop( 'disabled', false );
			showFeedback( $feedback, res.success ? i18n.saved : i18n.save_error, ! res.success );
		} ).fail( function () {
			$btn.prop( 'disabled', false );
			showFeedback( $feedback, i18n.save_error, true );
		} );
	} );

	/* ----------------------------------------------------------------
	 * Reminders - Placeholder insertion
	 * -------------------------------------------------------------- */

	var $activeSubject = null;

	$( document ).on( 'focus', '.smt-ac-subject', function () {
		$activeSubject = $( this );
	} );

	$( document ).on( 'click', '.smt-ac-ph-btn', function () {
		var ph = $( this ).data( 'placeholder' );

		if ( $activeSubject && $activeSubject.length ) {
			var input = $activeSubject[0];
			var s = input.selectionStart, e = input.selectionEnd;
			input.value = input.value.slice( 0, s ) + ph + input.value.slice( e );
			input.selectionStart = input.selectionEnd = s + ph.length;
			input.focus();
		} else if ( window.tinymce && tinymce.activeEditor ) {
			tinymce.activeEditor.insertContent( ph );
		}
	} );

	/* ----------------------------------------------------------------
	 * Reminders - Add new reminder
	 * -------------------------------------------------------------- */

	$( '#smt-ac-add-reminder' ).on( 'click', function () {
		var count = $( '.smt-ac-reminder' ).length;
		var uid   = 'smttool_ac_body_dyn_' + ( ++editorSeq );
		var num   = count + 1;

		var html = '<div class="smt-ac-reminder" data-editor-id="' + uid + '">'
			+ '<div class="smt-ac-reminder-header">'
			+ '  <span class="smt-ac-reminder-num">' + i18n.reminder_label + ' #' + num + '</span>'
			+ '  <div class="smt-ac-delay-wrap">'
			+ '    <span>' + i18n.after_label + '</span>'
			+ '    <input type="number" class="smt-ac-delay-value small-text" min="1" max="9999" value="1">'
			+ '    <select class="smt-ac-delay-unit">'
			+ '      <option value="hours">'   + i18n.hours   + '</option>'
			+ '      <option value="days">'    + i18n.days    + '</option>'
			+ '      <option value="minutes">' + i18n.minutes + '</option>'
			+ '    </select>'
			+ '    <span>' + i18n.abandon_label + '</span>'
			+ '  </div>'
			+ '  <button type="button" class="button smt-danger-btn smt-ac-remove-reminder">' + i18n.remove_label + '</button>'
			+ '</div>'
			+ '<div class="smt-ac-reminder-body">'
			+ '  <div class="smt-ac-field">'
			+ '    <label>' + ( i18n.subject_label || 'Subject' ) + '</label>'
			+ '    <input type="text" class="smt-ac-subject large-text" placeholder="' + i18n.subject_ph + '">'
			+ '  </div>'
			+ '  <div class="smt-ac-editor-wrap">'
			+ '    <textarea id="' + uid + '" class="smt-ac-editor" style="width:100%"></textarea>'
			+ '  </div>'
			+ '</div>'
			+ '</div>';

		$( '#smt-ac-reminders' ).append( html );
		renumberReminders();

		// Init TinyMCE on the new textarea after a short DOM-ready delay.
		setTimeout( function () { initEditor( uid ); }, 200 );
	} );

	/* ----------------------------------------------------------------
	 * Reminders - Remove
	 * -------------------------------------------------------------- */

	$( document ).on( 'click', '.smt-ac-remove-reminder', function () {
		if ( ! window.confirm( i18n.confirm_remove ) ) return;

		var $block = $( this ).closest( '.smt-ac-reminder' );
		var eid    = $block.data( 'editor-id' ) || $block.find( 'textarea' ).attr( 'id' );
		removeEditor( eid );
		$block.remove();
		renumberReminders();
	} );

	function renumberReminders() {
		$( '.smt-ac-reminder' ).each( function ( i ) {
			$( this ).find( '.smt-ac-reminder-num' ).text( i18n.reminder_label + ' #' + ( i + 1 ) );
		} );
		// Update tab badge
		$( '.smt-ac-tab-count' ).text( $( '.smt-ac-reminder' ).length );
	}

	/* ----------------------------------------------------------------
	 * Reminders - Save
	 * -------------------------------------------------------------- */

	$( document ).on( 'click', '.smt-ac-save-reminders', function () {
		var $btn      = $( this );
		var $feedback = $( '#smt-ac-reminders-feedback' );

		if ( window.tinymce ) {
			tinymce.triggerSave();
		}

		var reminders = [];
		$( '.smt-ac-reminder' ).each( function () {
			var $block = $( this );
			var eid    = $block.data( 'editor-id' ) || $block.find( 'textarea' ).attr( 'id' );
			reminders.push( {
				delay_minutes : toMinutes( $block.find( '.smt-ac-delay-value' ).val(), $block.find( '.smt-ac-delay-unit' ).val() ),
				subject       : $block.find( '.smt-ac-subject' ).val(),
				body          : getEditorContent( eid ),
			} );
		} );

		$btn.prop( 'disabled', true );
		showFeedback( $feedback, i18n.saving, false );

		$.post( ajaxurl, {
			action    : 'smttool_ac_save_reminders',
			nonce     : nonce,
			reminders : JSON.stringify( reminders ),
		}, function ( res ) {
			$btn.prop( 'disabled', false );
			showFeedback( $feedback, res.success ? i18n.saved : i18n.save_error, ! res.success );
		} ).fail( function () {
			$btn.prop( 'disabled', false );
			showFeedback( $feedback, i18n.save_error, true );
		} );
	} );

	/* ----------------------------------------------------------------
	 * Carts tab - Load / Render
	 * -------------------------------------------------------------- */

	var currentPage = 1;

	function loadCarts( page ) {
		currentPage = page || 1;
		var status  = $( '#smt-ac-status-filter' ).val() || 'all';

		$( '#smt-ac-carts-body' ).html(
			'<tr><td colspan="8" class="smt-ac-loading">' + ( i18n.loading || 'Loading...' ) + '</td></tr>'
		);
		$( '#smt-ac-pagination' ).empty();

		$.post( ajaxurl, {
			action : 'smttool_ac_get_carts',
			nonce  : nonce,
			status : status,
			page   : currentPage,
		}, function ( res ) {
			if ( res.success ) renderCarts( res.data );
		} ).fail( function () {
			$( '#smt-ac-carts-body' ).html(
				'<tr><td colspan="8" class="smt-ac-loading">' + ( i18n.save_error || 'Error.' ) + '</td></tr>'
			);
		} );
	}

	function renderCarts( data ) {
		var rows  = data.rows || [];
		var $body = $( '#smt-ac-carts-body' );
		$body.empty();

		if ( ! rows.length ) {
			$body.html( '<tr><td colspan="8" class="smt-ac-loading">' + ( i18n.no_carts || 'No carts found.' ) + '</td></tr>' );
			return;
		}

		$.each( rows, function ( i, row ) {
			var statusClass = 'smt-ac-status-' + row.status;
			$body.append(
				'<tr data-id="' + row.id + '">'
				+ '<td>' + esc( row.user_display ) + '</td>'
				+ '<td>' + esc( row.user_email ) + '</td>'
				+ '<td>' + esc( row.cart_total ) + '</td>'
				+ '<td>' + row.item_count + '</td>'
				+ '<td>' + esc( row.last_activity ) + '</td>'
				+ '<td><span class="smt-ac-status-badge ' + statusClass + '">' + esc( row.status ) + '</span></td>'
				+ '<td>' + row.reminders_sent + '</td>'
				+ '<td><button type="button" class="button smt-danger-btn smt-ac-delete-btn" data-id="' + row.id + '">' + ( i18n.delete_label || 'Delete' ) + '</button></td>'
				+ '</tr>'
			);
		} );

		// Pagination
		if ( data.total_pages > 1 ) {
			var $pg = $( '#smt-ac-pagination' );
			$pg.append(
				$( '<button class="smt-ac-page-btn"></button>' )
					.text( i18n.prev || '<< Prev' )
					.prop( 'disabled', data.page <= 1 )
					.on( 'click', function () { loadCarts( currentPage - 1 ); } )
			);
			$pg.append( '<span>' + ( i18n.page || 'Page' ) + ' ' + data.page + ' / ' + data.total_pages + '</span>' );
			$pg.append(
				$( '<button class="smt-ac-page-btn"></button>' )
					.text( i18n.next || 'Next >>' )
					.prop( 'disabled', data.page >= data.total_pages )
					.on( 'click', function () { loadCarts( currentPage + 1 ); } )
			);
		}
	}

	$( document ).on( 'click', '.smt-ac-delete-btn', function () {
		var id  = $( this ).data( 'id' );
		var $tr = $( this ).closest( 'tr' );
		if ( ! window.confirm( i18n.confirm_delete || 'Delete this cart record?' ) ) return;
		$.post( ajaxurl, { action: 'smttool_ac_delete_cart', nonce: nonce, cart_id: id }, function ( res ) {
			if ( res.success ) $tr.fadeOut( 300, function () { $tr.remove(); } );
		} ).fail( function () {
			window.alert( i18n.save_error || 'Error.' );
		} );
	} );

	$( '#smt-ac-refresh' ).on( 'click', function () { loadCarts( 1 ); } );
	$( document ).on( 'change', '#smt-ac-status-filter', function () { loadCarts( 1 ); } );

	/* ----------------------------------------------------------------
	 * Utility
	 * -------------------------------------------------------------- */

	function esc( s ) {
		return String( s )
			.replace( /&/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' )
			.replace( /"/g, '&quot;' );
	}

}( jQuery ));
