/**
 * SMT Toolkit - Social module admin JS.
 */
jQuery( function ( $ ) {

	/* =================================================================
	 * 1. Tab switching  (mirrors store-settings-admin.js pattern)
	 * ================================================================= */

	var navLinks = document.querySelectorAll( '.smt-settings-nav a[data-tab]' );
	var tabPanels = document.querySelectorAll( '.smt-settings-tab[data-tab]' );
	var STORAGE_KEY = 'smttool_social_active_tab';

	function activateTab( key ) {
		navLinks.forEach( function ( a ) {
			a.classList.toggle( 'active', a.dataset.tab === key );
		} );
		tabPanels.forEach( function ( t ) {
			t.classList.toggle( 'active', t.dataset.tab === key );
		} );
		try { localStorage.setItem( STORAGE_KEY, key ); } catch ( e ) {}
	}

	navLinks.forEach( function ( a ) {
		a.addEventListener( 'click', function ( e ) {
			e.preventDefault();
			activateTab( a.dataset.tab );
		} );
	} );

	var savedTab = '';
	try { savedTab = localStorage.getItem( STORAGE_KEY ) || ''; } catch ( e ) {}
	activateTab( savedTab || 'post_share' );

	/* =================================================================
	 * 2. Post Share credential panel toggling
	 * ================================================================= */

	$( document ).on( 'change', '.smt-ps-toggle', function () {
		var provider = $( this ).data( 'provider' );
		var $creds   = $( '.smt-social-credentials[data-creds="' + provider + '"]' );

		if ( $( this ).is( ':checked' ) ) {
			$creds.addClass( 'smt-visible' );
		} else {
			$creds.removeClass( 'smt-visible' );
		}
	} );

	/* =================================================================
	 * 3. Social Login credential panel toggling
	 * ================================================================= */

	$( document ).on( 'change', '.smt-sl-toggle', function () {
		var provider = $( this ).data( 'provider' );
		var $creds   = $( '.smt-social-credentials[data-creds="' + provider + '_login"]' );

		if ( $( this ).is( ':checked' ) ) {
			$creds.addClass( 'smt-visible' );
		} else {
			$creds.removeClass( 'smt-visible' );
		}
	} );

	/* =================================================================
	 * 4. CTA channel builder
	 * ================================================================= */

	$( '#smt-cta-add-channel' ).on( 'click', function () {
		var tpl = $( '#smt-cta-channel-tpl' ).html();
		$( '#smt-cta-channels' ).append( tpl );
	} );

	$( document ).on( 'click', '.smt-cta-remove', function () {
		$( this ).closest( '.smt-cta-channel' ).remove();
	} );

	/* =================================================================
	 * 5. Save buttons
	 * ================================================================= */

	$( document ).on( 'click', '.smt-social-save', function () {
		var $btn      = $( this );
		var tab       = $btn.data( 'tab' );
		var $feedback = $btn.siblings( '.smt-save-feedback' );
		var data      = {};

		/* ---- Collect data per tab ---- */

		if ( tab === 'post_share' ) {

			data.enabled = {};

			$( '.smt-ps-toggle' ).each( function () {
				var provider             = $( this ).data( 'provider' );
				data.enabled[ provider ] = $( this ).is( ':checked' ) ? 1 : 0;
			} );

			$( '[data-ps-field]' ).each( function () {
				var parts    = $( this ).data( 'ps-field' ).split( '.' );
				var provider = parts[ 0 ];
				var field    = parts[ 1 ];

				if ( ! data[ provider ] ) {
					data[ provider ] = {};
				}
				data[ provider ][ field ] = $( this ).val();
			} );

		} else if ( tab === 'social_share' ) {

			data.enabled = {};

			$( '[data-ss-provider]' ).each( function () {
				var provider             = $( this ).data( 'ss-provider' );
				data.enabled[ provider ] = $( this ).is( ':checked' ) ? 1 : 0;
			} );

		} else if ( tab === 'social_login' ) {

			data.enabled = {};

			$( '.smt-sl-toggle' ).each( function () {
				var provider             = $( this ).data( 'provider' );
				data.enabled[ provider ] = $( this ).is( ':checked' ) ? 1 : 0;
			} );

			$( '[data-sl-field]' ).each( function () {
				var parts    = $( this ).data( 'sl-field' ).split( '.' );
				var provider = parts[ 0 ];
				var field    = parts[ 1 ];

				if ( ! data[ provider ] ) {
					data[ provider ] = {};
				}
				data[ provider ][ field ] = $( this ).val();
			} );

		} else if ( tab === 'instagram' ) {

			data.user_id      = $( '#smttool_ig_user_id' ).val();
			data.count        = parseInt( $( '#smttool_ig_count' ).val(), 10 ) || 6;
			data.show_text    = $( '#smttool_ig_show_text' ).is( ':checked' ) ? 1 : 0;

		} else if ( tab === 'cta' ) {

			data.whatsapp_facebook = $( '#smttool_cta_wp_facebook' ).is( ':checked' ) ? 1 : 0;
			data.channels          = [];

			$( '#smt-cta-channels .smt-cta-channel' ).each( function () {
				data.channels.push( {
					type:  $( this ).find( '.smt-cta-type' ).val(),
					label: $( this ).find( '.smt-cta-label' ).val(),
					value: $( this ).find( '.smt-cta-value' ).val(),
				} );
			} );
		}

		/* ---- POST ---- */

		$btn.prop( 'disabled', true );
		$feedback.text( SMTTOOL_Social.i18n.saving ).css( 'color', '#555' );

		$.post(
			SMTTOOL_Social.ajaxurl,
			{
				action: 'smttool_social_save',
				nonce:  SMTTOOL_Social.nonce,
				tab:    tab,
				data:   JSON.stringify( data ),
			},
			function ( response ) {
				$btn.prop( 'disabled', false );

				if ( response.success ) {
					$feedback.text( SMTTOOL_Social.i18n.saved ).css( 'color', '#46b450' );
				} else {
					$feedback.text( SMTTOOL_Social.i18n.error ).css( 'color', '#dc3232' );
				}

				setTimeout( function () { $feedback.text( '' ); }, 3000 );
			}
		).fail( function () {
			$btn.prop( 'disabled', false );
			$feedback.text( SMTTOOL_Social.i18n.error ).css( 'color', '#dc3232' );
			setTimeout( function () { $feedback.text( '' ); }, 3000 );
		} );
	} );

} );
