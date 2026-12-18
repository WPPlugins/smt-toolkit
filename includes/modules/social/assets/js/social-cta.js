/**
 * SMT Toolkit - Social CTA floating widget.
 * Vanilla JS, no dependencies.
 */
( function () {
	'use strict';

	document.addEventListener( 'DOMContentLoaded', function () {

		var toggle = document.getElementById( 'smt-cta-toggle' );
		var list   = document.getElementById( 'smt-cta-list' );

		if ( ! toggle || ! list ) {
			return;
		}

		var cta = document.getElementById( 'smt-cta' );
		var updateCtaVisibility = function () {
			var hasVisibleChannel = Array.prototype.some.call(
				list.querySelectorAll( '.smt-cta-item' ),
				function ( item ) {
					return window.getComputedStyle( item ).display !== 'none';
				}
			);
			if ( cta ) {
				cta.hidden = ! hasVisibleChannel;
			}
		};
		updateCtaVisibility();
		window.addEventListener( 'resize', updateCtaVisibility, { passive: true } );

		var closeTimer = null;
		var closeList = function () {
			window.clearTimeout( closeTimer );
			list.classList.remove( 'is-open' );
			list.classList.add( 'is-closing' );
			toggle.setAttribute( 'aria-expanded', 'false' );
			closeTimer = window.setTimeout( function () {
				list.hidden = true;
				list.classList.remove( 'is-closing' );
			}, 220 );
		};
		var openList = function () {
			window.clearTimeout( closeTimer );
			list.hidden = false;
			list.classList.remove( 'is-closing' );
			window.requestAnimationFrame( function () {
				list.classList.add( 'is-open' );
			} );
			toggle.setAttribute( 'aria-expanded', 'true' );
		};

		toggle.addEventListener( 'click', function () {
			var expanded = this.getAttribute( 'aria-expanded' ) === 'true';
			if ( expanded ) {
				closeList();
			} else {
				openList();
			}
		} );

		document.addEventListener( 'click', function ( e ) {
			if ( ! cta ) {
				return;
			}
			if ( ! cta.contains( e.target ) ) {
				closeList();
			}
		} );

	} );

}() );
