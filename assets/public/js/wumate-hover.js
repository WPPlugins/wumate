/**
 * Wumate — Product Image Hover Effects: card hover.
 *
 * The CSS reacts to hovering li.product / .wc-block-product cards or the image
 * itself. Themes with other card markup, or a full-card link laid over the
 * image (e.g. The Sunnah Store's a.item-link), never hover the image, so this
 * marks the effect of the card under the pointer with .is-hover: the nearest
 * ancestor of the hovered element (a few levels up) holding exactly one effect.
 */
( function () {
	'use strict';

	if ( ! window.matchMedia || ! window.matchMedia( '(hover: hover)' ).matches ) {
		return;
	}

	var MAX_DEPTH = 6;
	var current   = null;

	function set( wrap ) {
		if ( wrap === current ) {
			return;
		}
		if ( current ) {
			current.classList.remove( 'is-hover' );
		}
		if ( wrap ) {
			wrap.classList.add( 'is-hover' );
		}
		current = wrap;
	}

	// Product images outside an effect (cards without a gallery image, placeholders).
	var PLAIN = 'img.wp-post-image, img.woocommerce-placeholder, img[class*="attachment-"]';

	function plainImages( el ) {
		var n = 0;
		var imgs = el.querySelectorAll( PLAIN );
		for ( var i = 0; i < imgs.length; i++ ) {
			if ( ! imgs[ i ].closest( '.wumate-hover' ) ) {
				n++;
			}
		}
		return n;
	}

	function find( el ) {
		for ( var i = 0; el && el !== document.body && i <= MAX_DEPTH; i++, el = el.parentElement ) {
			if ( el.classList.contains( 'wumate-hover' ) ) {
				return el;
			}
			var list  = el.querySelectorAll( '.wumate-hover' );
			var total = list.length + plainImages( el );
			if ( total > 1 ) {
				return null; // reached a list of cards
			}
			if ( list.length ) {
				return list[ 0 ];
			}
		}
		return null;
	}

	document.addEventListener( 'pointerover', function ( e ) {
		if ( 'mouse' !== e.pointerType && 'pen' !== e.pointerType ) {
			return;
		}
		set( e.target instanceof Element ? find( e.target ) : null );
	}, { passive: true } );

	document.documentElement.addEventListener( 'pointerleave', function () {
		set( null );
	}, { passive: true } );
}() );
