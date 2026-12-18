/* global SMTTOOL_NL, tinymce */
jQuery( function ( $ ) {

	if ( typeof SMTTOOL_NL === 'undefined' ) { return; }

	var ajaxurl  = SMTTOOL_NL.ajaxurl;
	var nonce    = SMTTOOL_NL.nonce;
	var editorId = SMTTOOL_NL.editor;
	var i18n     = SMTTOOL_NL.i18n;

	/* ================================================================
	   PLACEHOLDER INSERTION
	   ================================================================ */

	var $lastInput = null; // last focused text input (subject line)

	$( '#smttool_nl_subject' ).on( 'focus', function () {
		$lastInput = $( this );
	} );

	// Clicking a placeholder button should not reset focus tracking
	$( '.smt-nl-ph-btn' ).on( 'mousedown', function ( e ) {
		e.preventDefault(); // prevent blur on subject before click fires
	} );

	$( '.smt-nl-ph-btn' ).on( 'click', function () {
		var ph = $( this ).data( 'placeholder' );

		// If subject was last focused - insert there
		if ( $lastInput && $lastInput.is( '#smttool_nl_subject' ) ) {
			insertAtCursor( $lastInput[0], ph );
			return;
		}

		// Otherwise insert into TinyMCE body
		var editor = typeof tinymce !== 'undefined' && tinymce.get( editorId );
		if ( editor ) {
			editor.focus();
			editor.execCommand( 'mceInsertContent', false, ph );
		}
	} );

	$( document ).on( 'click', function ( e ) {
		if ( ! $( e.target ).closest( '#smttool_nl_subject' ).length ) {
			$lastInput = null;
		}
	} );

	function insertAtCursor( input, text ) {
		var start = input.selectionStart;
		var end   = input.selectionEnd;
		var val   = input.value;
		input.value = val.slice( 0, start ) + text + val.slice( end );
		input.selectionStart = input.selectionEnd = start + text.length;
		input.focus();
	}

	/* ================================================================
	   PRODUCT / CATEGORY SEARCH POPOVERS
	   ================================================================ */

	var searchTimers = {};

	$( '.smt-nl-insert-trigger' ).on( 'click', function ( e ) {
		e.stopPropagation();
		var $wrap    = $( this ).closest( '.smt-nl-search-wrap' );
		var $popover = $wrap.find( '.smt-nl-search-popover' );

		// Close any other open popovers
		$( '.smt-nl-search-popover' ).not( $popover ).hide();
		$popover.toggle();

		if ( $popover.is( ':visible' ) ) {
			$popover.find( '.smt-nl-search-input' ).focus();
		}
	} );

	// Close popovers when clicking outside
	$( document ).on( 'click', function ( e ) {
		if ( ! $( e.target ).closest( '.smt-nl-search-wrap' ).length ) {
			$( '.smt-nl-search-popover' ).hide();
		}
	} );

	// Search input - debounced
	$( document ).on( 'input', '.smt-nl-search-popover .smt-nl-search-input', function () {
		var $wrap    = $( this ).closest( '.smt-nl-search-wrap' );
		var type     = $wrap.data( 'type' );
		var q        = $( this ).val().trim();
		var $results = $wrap.find( '.smt-nl-search-results' );

		clearTimeout( searchTimers[ type ] );

		if ( q.length < 2 ) {
			$results.empty();
			return;
		}

		searchTimers[ type ] = setTimeout( function () {
			$results.html( '<li>' + i18n.searching + '</li>' );

			var action = ( type === 'product' )
				? 'smttool_newsletter_search_products'
				: 'smttool_newsletter_search_categories';

			$.post( ajaxurl, { action: action, nonce: nonce, q: q }, function ( res ) {
				$results.empty();
				if ( ! res.success || ! res.data.length ) {
					$results.html( '<li style="color:#888;padding:8px">' + i18n.no_results + '</li>' );
					return;
				}
				$.each( res.data, function ( i, item ) {
					var img = item.image
						? '<img src="' + item.image + '" alt="">'
						: '<span style="width:36px;height:36px;background:#f0f0f0;border-radius:4px;display:inline-block"></span>';

					var meta = item.price
						? item.price
						: ( item.count !== undefined ? item.count + ' ' + i18n.products : '' );

					var $li = $( '<li>' ).append(
						img,
						$( '<span class="smt-nl-result-info">' ).append(
							$( '<span class="smt-nl-result-title">' ).text( item.title ),
							$( '<span class="smt-nl-result-meta">' ).text( meta )
						),
						$( '<button class="button smt-nl-insert-btn">' ).text( i18n.insert )
					);

					$li.data( 'block', item.block );
					$results.append( $li );
				} );
			} ).fail( function () {
				$results.html( '<li style="color:#c62828;padding:8px">' + i18n.error + '</li>' );
			} );
		}, 350 );
	} );

	// Insert block into TinyMCE on click
	$( document ).on( 'click', '.smt-nl-search-results li', function () {
		var block  = $( this ).data( 'block' );
		if ( ! block ) return;

		var editor = typeof tinymce !== 'undefined' && tinymce.get( editorId );
		if ( editor ) {
			editor.focus();
			editor.execCommand( 'mceInsertContent', false, block );
		}

		$( this ).closest( '.smt-nl-search-popover' ).hide();
	} );

	/* ================================================================
	   USER SEARCH (individual recipients)
	   ================================================================ */

	var selectedUsers = {}; // { id: label }
	var userSearchTimer;

	$( 'input[name="smttool_nl_recipient_type"]' ).on( 'change', function () {
		if ( $( this ).val() === 'role' ) {
			$( '#smt-nl-by-role' ).show();
			$( '#smt-nl-individual' ).hide();
		} else {
			$( '#smt-nl-by-role' ).hide();
			$( '#smt-nl-individual' ).show();
		}
	} );

	$( '#smt-nl-user-search' ).on( 'input', function () {
		var q        = $( this ).val().trim();
		var $results = $( '#smt-nl-user-results' );

		clearTimeout( userSearchTimer );

		if ( q.length < 2 ) {
			$results.hide().empty();
			return;
		}

		userSearchTimer = setTimeout( function () {
			$.post( ajaxurl, { action: 'smttool_newsletter_search_users', nonce: nonce, q: q }, function ( res ) {
				$results.empty().show();
				if ( ! res.success || ! res.data.length ) {
					$results.html( '<li style="color:#888;padding:8px">' + i18n.no_results + '</li>' );
					return;
				}
				$.each( res.data, function ( i, u ) {
					if ( selectedUsers[ u.id ] ) return;
					$( '<li>' ).text( u.label ).data( 'user', u ).appendTo( $results );
				} );
			} ).fail( function () {
				$results.hide();
			} );
		}, 350 );
	} );

	$( document ).on( 'click', '#smt-nl-user-results li', function () {
		var u = $( this ).data( 'user' );
		selectedUsers[ u.id ] = u.label;
		renderSelectedUsers();
		$( '#smt-nl-user-results' ).hide().empty();
		$( '#smt-nl-user-search' ).val( '' );
	} );

	function renderSelectedUsers() {
		var $wrap = $( '#smt-nl-selected-users' ).empty();
		$.each( selectedUsers, function ( id, label ) {
			$( '<span class="smt-nl-user-tag">' )
				.append( $( '<span>' ).text( label ) )
				.append(
					$( '<button type="button">Remove</button>' ).on( 'click', function () {
						delete selectedUsers[ id ];
						renderSelectedUsers();
					} )
				)
				.appendTo( $wrap );
		} );
	}

	// Close user results when clicking outside
	$( document ).on( 'click', function ( e ) {
		if ( ! $( e.target ).closest( '#smt-nl-individual' ).length ) {
			$( '#smt-nl-user-results' ).hide();
		}
	} );

	/* ================================================================
	   SAVE SETTINGS
	   ================================================================ */

	$( '.smt-nl-save-settings' ).on( 'click', function () {
		var $btn      = $( this );
		var $feedback = $btn.siblings( '.smt-save-feedback' );

		$btn.prop( 'disabled', true );
		$feedback.text( i18n.saving ).css( 'color', '#555' );

		$.post( ajaxurl, {
			action:       'smttool_newsletter_save_settings',
			nonce:        nonce,
			logo_url:     $( '#smttool_nl_logo_url' ).val(),
			from_name:    $( '#smttool_nl_from_name' ).val(),
			from_address: $( '#smttool_nl_from_address' ).val(),
			footer:       $( '#smttool_nl_footer' ).val(),
			rate_limit:   $( '#smttool_nl_rate_limit' ).val(),
		}, function ( res ) {
			$feedback.text( res.success ? i18n.saved : i18n.error )
				.css( 'color', res.success ? '#1a7e38' : '#c62828' );
			setTimeout( function () { $feedback.text( '' ); }, 3000 );
		} ).fail( function () {
			$feedback.text( i18n.error ).css( 'color', '#c62828' );
		} ).always( function () {
			$btn.prop( 'disabled', false );
		} );
	} );

	/* ================================================================
	   SEND
	   ================================================================ */

	$( '#smt-nl-send' ).on( 'click', function () {
		var $btn    = $( this );
		var $status = $( '#smt-nl-send-status' ).removeClass( 'success error' );

		// Get body from TinyMCE or textarea fallback
		var body = '';
		var editor = typeof tinymce !== 'undefined' && tinymce.get( editorId );
		if ( editor ) {
			body = editor.getContent();
		} else {
			body = $( '#' + editorId ).val();
		}

		var subject = $( '#smttool_nl_subject' ).val().trim();

		if ( ! subject ) {
			$status.addClass( 'error' ).text( i18n.subject_required );
			return;
		}
		if ( ! body ) {
			$status.addClass( 'error' ).text( i18n.body_required );
			return;
		}

		// Build recipients config
		var type = $( 'input[name="smttool_nl_recipient_type"]:checked' ).val();
		var config = {
			type:            type,
			subscribed_only: $( '#smttool_nl_subscribed_only' ).is( ':checked' ) ? 1 : 0,
		};

		if ( type === 'role' ) {
			config.roles = [];
			$( 'input[name="smttool_nl_role[]"]:checked' ).each( function () {
				config.roles.push( $( this ).val() );
			} );
			if ( ! config.roles.length ) {
				$status.addClass( 'error' ).text( i18n.no_recipients );
				return;
			}
		} else {
			config.user_ids = Object.keys( selectedUsers ).map( Number );
			if ( ! config.user_ids.length ) {
				$status.addClass( 'error' ).text( i18n.no_recipients );
				return;
			}
		}

		$btn.prop( 'disabled', true );

		// Batched sending - respects rate_limit setting
		var totalSent   = 0;
		var totalFailed = 0;
		var queueId     = '';

		function sendBatch( offset ) {
			$status.removeClass( 'success error' ).text( i18n.sending + ( offset > 0 ? ' ' + offset + '...' : '' ) );

			var payload = {
				action:     'smttool_newsletter_send',
				nonce:      nonce,
				subject:    subject,
				body:       body,
				recipients: JSON.stringify( config ),
				offset:     offset,
			};

			if ( queueId ) {
				payload.queue_id = queueId;
			}

			$.post( ajaxurl, payload, function ( res ) {
				if ( ! res.success ) {
					$status.addClass( 'error' ).text( res.data.message || i18n.error );
					$btn.prop( 'disabled', false );
					return;
				}

				queueId = res.data.queue_id || queueId;
				totalSent   += res.data.sent;
				totalFailed += res.data.failed;
				if ( res.data.warning ) {
					$status.addClass( 'error' ).text( res.data.warning );
					$btn.prop( 'disabled', false );
					return;
				}

				var queued = parseInt( res.data.queued || 0, 10 );

				if ( res.data.done ) {
					// All batches complete
					var msg = i18n.sent.replace( '%d', totalSent );
					if ( totalFailed ) {
						msg += ' (' + i18n.failed.replace( '%d', totalFailed ) + ')';
					}
					$status.addClass( 'success' ).text( msg );
					$btn.prop( 'disabled', false );
				} else {
					var queuedMsg = i18n.sent.replace( '%d', totalSent );
					if ( queued ) {
						queuedMsg += ' (' + i18n.queued.replace( '%d', queued ) + ')';
					}
					if ( totalFailed ) {
						queuedMsg += ' (' + i18n.failed.replace( '%d', totalFailed ) + ')';
					}
					$status.addClass( 'success' ).text( queuedMsg );
					$btn.prop( 'disabled', false );
				}
			} ).fail( function () {
				$status.addClass( 'error' ).text( i18n.error );
				$btn.prop( 'disabled', false );
			} );
		}

		sendBatch( 0 );
	} );

} );
