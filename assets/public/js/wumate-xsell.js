/**
 * Wumate — Cross-sell popup.
 * Opens the shared popup (WumatePopup) a few seconds after a product is
 * added to the cart, filled with server-rendered product cards.
 * With the side cart panel on the page, the suggestions are part of the
 * panel (server-rendered) and no popup opens — unless "Show suggestions in"
 * is Popup: then this popup is the only thing that opens after add to cart,
 * the side cart opens when there is nothing to suggest, and "View cart"
 * opens the side cart.
 */
( function () {
	'use strict';

	var cfg   = window.WumateXsell || {};
	var popup = document.getElementById( cfg.popup );
	var timer = null;

	if ( ! popup || ! window.WumatePopup || ! window.fetch ) {
		return;
	}

	// One surface after add to cart: the side cart panel shows the suggestions.
	if ( parseInt( cfg.inPanel, 10 ) && document.getElementById( 'wumate-cart-panel' ) ) {
		return;
	}

	// Popup mode with the side cart on the page: the side cart doesn't open by
	// itself after add to cart (wumate-atc.js), this script decides.
	var withPanel = !! document.getElementById( 'wumate-cart-panel' );
	if ( withPanel ) {
		window.WumateXsellPopupMode = true;
	}

	// Nothing to suggest: show the cart instead, so the add is confirmed.
	function fallback() {
		if ( withPanel && 'function' === typeof window.WumateCartPanelOpen && ! popup.classList.contains( 'is-open' ) ) {
			window.WumateCartPanelOpen();
		}
	}

	function dismissed() {
		return document.cookie.split( '; ' ).some( function ( c ) {
			return 0 === c.indexOf( cfg.cookie + '=' );
		} );
	}

	// "Don't show again": hidden for the chosen number of days (0 = for the
	// rest of the browser session).
	function remember() {
		var days = parseInt( cfg.dismissDays, 10 ) || 0;
		document.cookie = cfg.cookie + '=1;' + ( days > 0 ? ' max-age=' + ( days * 86400 ) + ';' : '' ) + ' path=/; SameSite=Lax';
	}

	function open( productId ) {
		if ( popup.classList.contains( 'is-open' ) ) {
			return;
		}
		if ( dismissed() ) {
			fallback();
			return;
		}
		var body = new URLSearchParams();
		body.append( 'product_id', String( productId || 0 ) );

		fetch( cfg.url, { method: 'POST', body: body, credentials: 'same-origin' } )
			.then( function ( r ) { return r.ok ? r.json() : null; } )
			.then( function ( res ) {
				if ( popup.classList.contains( 'is-open' ) ) {
					return;
				}
				if ( ! res || ! res.success || ! res.data || ! res.data.count ) {
					fallback();
					return;
				}
				popup.querySelector( '.wumate-xsell__grid' ).innerHTML = res.data.html; // built by this site
				// One overlay at a time: close Wumate's side cart panel first.
				var panel = document.getElementById( 'wumate-cart-panel' );
				if ( panel && panel.classList.contains( 'is-open' ) ) {
					window.WumatePopup.close( panel );
				}
				window.WumatePopup.open( popup );
			} )
			.catch( fallback );
	}

	function schedule( productId, source ) {
		// Adds made from inside the popup do not reopen it.
		if ( source && popup.contains( source ) ) {
			return;
		}
		clearTimeout( timer );
		timer = setTimeout( function () {
			open( productId );
		}, Math.max( 0, parseInt( cfg.delay, 10 ) || 0 ) * 1000 );
	}

	// Every add to cart opens the popup; only "Don't show again" hides it.
	popup.addEventListener( 'click', function ( e ) {
		if ( e.target.closest( '[data-wumate-xsell-hide]' ) ) {
			remember();
		}
		// "View cart" opens the side cart when it is on the page.
		if ( withPanel && e.target.closest( '.wumate-xsell__cart' ) && 'function' === typeof window.WumateCartPanelOpen ) {
			e.preventDefault();
			window.WumatePopup.close( popup );
			window.WumateCartPanelOpen();
		}
	} );

	// WooCommerce AJAX add to cart (shop / archive buttons).
	if ( window.jQuery ) {
		window.jQuery( document.body ).on( 'added_to_cart', function ( e, fragments, hash, $button ) {
			var btn = $button && $button[ 0 ];
			schedule( btn ? btn.getAttribute( 'data-product_id' ) : 0, btn );
		} );
		// Wumate's add-to-cart shortcode button.
		window.jQuery( document.body ).on( 'wumate_added_to_cart', function ( e, pid ) {
			schedule( pid );
		} );
	}

	// Product Button block / Mini-Cart block.
	document.body.addEventListener( 'wc-blocks_added_to_cart', function ( e ) {
		var d = e.detail || {};
		schedule( d.productId || d.product_id || 0 );
	} );

	// Normal (page reload) add to cart on the previous page.
	if ( parseInt( cfg.pending, 10 ) ) {
		schedule( cfg.pending );
	}
}() );
