/**
 * Wumate — Sticky Add To Cart Bar.
 * Vanilla JS + IntersectionObserver; no jQuery dependency.
 */
( function () {
	'use strict';

	// Whether an element sits inside a fixed/sticky container (e.g. a theme's
	// own floating cart bar), which is always "in view".
	function inFixedContainer( el ) {
		for ( var n = el; n && n !== document.body; n = n.parentElement ) {
			var pos = window.getComputedStyle( n ).position;
			if ( 'fixed' === pos || 'sticky' === pos ) {
				return true;
			}
		}
		return false;
	}

	// The main product's add-to-cart form. Themes (OceanWP, Flatsome, …) may
	// print extra form.cart elements, e.g. in their own floating bars or quick
	// views, so match the product ID and skip hidden/fixed copies.
	function findMainForm( bar ) {
		var pid   = bar.getAttribute( 'data-product-id' );
		var forms = Array.prototype.filter.call( document.querySelectorAll( 'form.cart' ), function ( f ) {
			return ! bar.contains( f ) && f.getClientRects().length > 0 && ! inFixedContainer( f );
		} );

		var byId = forms.filter( function ( f ) {
			return f.getAttribute( 'data-product_id' ) === pid ||
				f.querySelector( '[name="add-to-cart"][value="' + pid + '"], [name="product_id"][value="' + pid + '"]' );
		} );

		return byId[ 0 ] || forms[ 0 ] || null;
	}

	function init() {
		var bar = document.querySelector( '.wumate-sticky-atc' );
		if ( ! bar || ! ( 'IntersectionObserver' in window ) ) {
			return;
		}

		var form   = findMainForm( bar );
		var native = form ? form.querySelector( '.single_add_to_cart_button' ) : null;
		var target = native || form;
		if ( ! target ) {
			return;
		}

		var button        = bar.querySelector( '.wumate-sticky-atc__button' );
		var priceEl       = bar.querySelector( '.wumate-sticky-atc__price' );
		var type          = bar.getAttribute( 'data-product-type' );
		var originalPrice = priceEl ? priceEl.innerHTML : '';
		var originalLabel = button ? button.textContent.trim() : '';
		var reduceMotion  = window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;

		function setVisible( visible ) {
			bar.classList.toggle( 'is-visible', visible );
			bar.setAttribute( 'aria-hidden', visible ? 'false' : 'true' );
			if ( visible ) {
				bar.removeAttribute( 'inert' );
			} else {
				if ( bar.contains( document.activeElement ) ) {
					document.activeElement.blur();
				}
				bar.setAttribute( 'inert', '' );
			}
		}

		// Show once the native button has scrolled out of view (past it).
		new IntersectionObserver( function ( entries ) {
			var entry = entries[ entries.length - 1 ];
			setVisible( ! entry.isIntersecting && entry.boundingClientRect.top < 0 );
		}, { threshold: 0 } ).observe( target );

		function scrollToForm() {
			form.scrollIntoView( { behavior: reduceMotion ? 'auto' : 'smooth', block: 'center' } );
			var field = form.querySelector( 'select, input:not([type="hidden"])' );
			if ( field ) {
				field.focus( { preventScroll: true } );
			}
		}

		function nativeReady() {
			return native && ! native.classList.contains( 'disabled' ) && ! native.disabled;
		}

		if ( button ) {
			button.addEventListener( 'click', function () {
				// Variable (no variation chosen) and grouped products need input first.
				if ( 'grouped' === type || ! nativeReady() ) {
					scrollToForm();
					return;
				}
				native.click();
			} );
		}

		// Variable products: mirror the selected variation's price and the
		// native button label (WooCommerce updates them via jQuery, so watch the DOM).
		if ( 'variable' === type && window.MutationObserver ) {
			var wrap = form.querySelector( '.single_variation' );

			var sync = function () {
				if ( priceEl ) {
					var vp = wrap ? wrap.querySelector( '.woocommerce-variation-price .price' ) : null;
					priceEl.innerHTML = vp && vp.textContent.trim() ? vp.innerHTML : originalPrice;
				}
				if ( button ) {
					button.textContent = nativeReady() ? native.textContent.trim() : originalLabel;
				}
			};

			if ( wrap ) {
				new MutationObserver( sync ).observe( wrap, { childList: true, subtree: true, characterData: true } );
			}
			if ( native ) {
				new MutationObserver( sync ).observe( native, { attributes: true, attributeFilter: [ 'class', 'disabled' ] } );
			}
		}
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
