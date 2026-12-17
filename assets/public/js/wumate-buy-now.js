/**
 * Wumate — Buy Now button.
 * AJAX add-to-cart → redirect to checkout. Falls back to a normal form
 * submit (handled by WooCommerce, then redirected to checkout) on any
 * transport problem. Vanilla JS, no jQuery.
 */
( function () {
	'use strict';

	var cfg  = window.WumateBuyNow || {};
	var i18n = cfg.i18n || {};

	function notice( btn, text ) {
		var box = btn.nextElementSibling;
		if ( ! box || ! box.classList.contains( 'wumate-buy-now-notice' ) ) {
			return;
		}
		box.textContent = text || '';
		box.hidden = ! text;
	}

	// Native submit that skips submit-event listeners (theme AJAX add-to-cart
	// handlers would otherwise swallow the redirect).
	function nativeSubmit( form, btn ) {
		var flag = document.createElement( 'input' );
		flag.type  = 'hidden';
		flag.name  = 'add-to-cart';
		flag.value = btn.getAttribute( 'data-product-id' );
		form.appendChild( flag );
		form.setAttribute( 'action', btn.getAttribute( 'formaction' ) );
		HTMLFormElement.prototype.submit.call( form );
	}

	function variationMissing( form ) {
		if ( ! form.classList.contains( 'variations_form' ) ) {
			return false;
		}
		var input = form.querySelector( 'input[name="variation_id"]' );
		return ! input || ! parseInt( input.value, 10 );
	}

	document.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest ? e.target.closest( '.wumate-buy-now' ) : null;
		if ( ! btn ) {
			return;
		}
		var form = btn.closest( 'form' );
		if ( ! form || ! window.fetch || ! window.FormData || ! cfg.ajax_url ) {
			return; // let the browser submit the form normally
		}

		e.preventDefault();
		e.stopPropagation();
		notice( btn, '' );

		if ( btn.classList.contains( 'is-loading' ) ) {
			return;
		}

		if ( variationMissing( form ) ) {
			var params = window.wc_add_to_cart_variation_params;
			notice( btn, ( params && params.i18n_make_a_selection_text ) || i18n.choose );
			var sel = form.querySelector( '.variations select' );
			if ( sel ) {
				sel.focus();
			}
			return;
		}

		if ( form.reportValidity && ! form.reportValidity() ) {
			return; // e.g. invalid quantity
		}

		// Send the product as product_id, never add-to-cart: WooCommerce's
		// own handler reads add-to-cart on every request (admin-ajax too)
		// and would add the product a second time.
		var data = new FormData( form );
		data.delete( 'add-to-cart' );
		data.set( 'product_id', btn.getAttribute( 'data-product-id' ) );
		data.set( 'action', 'wumate_buy_now' );
		data.set( 'nonce', cfg.nonce || '' );

		btn.classList.add( 'is-loading' );
		btn.setAttribute( 'aria-busy', 'true' );

		function reset() {
			btn.classList.remove( 'is-loading' );
			btn.removeAttribute( 'aria-busy' );
		}

		fetch( cfg.ajax_url, { method: 'POST', body: data, credentials: 'same-origin' } )
			.then( function ( r ) {
				return r.json().catch( function () { return null; } );
			} )
			.then( function ( res ) {
				if ( res && res.success && res.data && res.data.redirect ) {
					window.location.href = res.data.redirect;
					return;
				}
				reset();
				if ( res && res.data && res.data.message && ! res.data.fallback ) {
					notice( btn, res.data.message );
					return;
				}
				nativeSubmit( form, btn );
			} )
			.catch( function () {
				reset();
				nativeSubmit( form, btn );
			} );
	}, true );

	/*
	 * Same size as the theme's Add to cart button when they sit side by side.
	 * Themes style .single_add_to_cart_button and .button differently (padding,
	 * margins, line height), which left Buy Now taller or offset. Colors stay
	 * the Buy Now style's own.
	 */
	var COPY = [ 'paddingTop', 'paddingBottom', 'paddingLeft', 'paddingRight', 'fontSize', 'fontWeight', 'lineHeight', 'letterSpacing', 'textTransform', 'borderRadius', 'marginTop', 'marginBottom' ];

	function matchSize() {
		var list = document.querySelectorAll( 'form.cart .wumate-buy-now--pos-after, form.cart .wumate-buy-now--pos-before' );
		Array.prototype.forEach.call( list, function ( bn ) {
			var atc = bn.parentNode && bn.parentNode.querySelector( '.single_add_to_cart_button' );
			if ( ! atc || ! atc.offsetHeight ) {
				return;
			}
			var c = window.getComputedStyle( atc );
			COPY.forEach( function ( p ) {
				bn.style[ p ] = c[ p ];
			} );
			bn.style.boxSizing = 'border-box';
			bn.style.minHeight = atc.offsetHeight + 'px';

			// Keep a gap between the two buttons (theme margin rules can reset it).
			var side = bn.classList.contains( 'wumate-buy-now--pos-before' ) ? 'margin-right' : 'margin-left';
			var gap  = function ( v ) {
				bn.style.setProperty( side, v, 'important' );
			};
			var wrapped = function () {
				return Math.abs( bn.getBoundingClientRect().top - atc.getBoundingClientRect().top ) > 2;
			};
			gap( '.5em' );
			if ( wrapped() ) {
				gap( '0' );
				if ( ! wrapped() ) {
					// Fits only without the gap: make room by trimming the side padding.
					var trim = parseFloat( window.getComputedStyle( bn ).fontSize ) * 0.25 + 1;
					bn.style.paddingLeft  = Math.max( 8, parseFloat( c.paddingLeft ) - trim ) + 'px';
					bn.style.paddingRight = Math.max( 8, parseFloat( c.paddingRight ) - trim ) + 'px';
					gap( '.5em' );
					if ( wrapped() ) {
						gap( '0' );
					}
				}
				// Otherwise it is on its own line (narrow column): no side gap.
			}
		} );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', matchSize );
	} else {
		matchSize();
	}
	window.addEventListener( 'load', matchSize ); // web fonts
	if ( window.jQuery ) {
		window.jQuery( document.body ).on( 'show_variation found_variation', function () {
			setTimeout( matchSize, 0 );
		} );
	}
}() );
