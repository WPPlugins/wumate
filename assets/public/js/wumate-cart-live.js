/**
 * Wumate — live cart blocks (free shipping bar, cart notices).
 * Re-fetches [data-wumate-live] blocks when the cart changes without a page
 * load: WooCommerce AJAX cart events, the mini-cart, Wumate's side panel and
 * the Cart block (wc/store/cart data store). Progress bars update in place,
 * so their width change animates with a CSS transition. No jQuery needed.
 */
( function () {
	'use strict';

	var cfg   = window.WumateCartLive || {};
	var timer = null;
	var busy  = false;
	var again = false;
	var last  = {}; // "key|context" → last inner HTML (to restore without a flash)

	function blocks() {
		return Array.prototype.slice.call( document.querySelectorAll( '[data-wumate-live]' ) );
	}

	function id( el ) {
		return el.getAttribute( 'data-wumate-live' ) + '|' + ( el.getAttribute( 'data-wumate-context' ) || '' );
	}

	// Update a progress bar in place (keeps the element, so width animates).
	function morphBar( el, html ) {
		var tpl = document.createElement( 'template' );
		tpl.innerHTML = html;
		var nextBar = tpl.content.querySelector( '.wumate-fsb' );
		var bar     = el.querySelector( '.wumate-fsb' );
		if ( ! nextBar || ! bar ) {
			return false;
		}
		bar.className = nextBar.className;
		var msg = bar.querySelector( '.wumate-fsb__message' );
		var nextMsg = nextBar.querySelector( '.wumate-fsb__message' );
		if ( msg && nextMsg ) {
			msg.innerHTML = nextMsg.innerHTML;
		}
		var fill = bar.querySelector( '.wumate-fsb__fill' );
		var nextFill = nextBar.querySelector( '.wumate-fsb__fill' );
		var track = bar.querySelector( '.wumate-fsb__track' );
		var nextTrack = nextBar.querySelector( '.wumate-fsb__track' );
		if ( fill && nextFill ) {
			fill.style.width = nextFill.style.width;
		}
		if ( track && nextTrack ) {
			track.setAttribute( 'aria-valuenow', nextTrack.getAttribute( 'aria-valuenow' ) || '0' );
		}
		return true;
	}

	function apply( data ) {
		blocks().forEach( function ( el ) {
			var key = id( el );
			if ( ! Object.prototype.hasOwnProperty.call( data, key ) ) {
				return;
			}
			var html = data[ key ] || '';
			last[ key ] = html;
			// Unchanged: leave it alone, so screen readers (aria-live) do not
			// announce the same text again on every cart update. Compared as
			// parsed by the browser (server markup serialises differently).
			if ( ! el.hidden && '' !== html ) {
				var parsed = document.createElement( 'template' );
				parsed.innerHTML = html;
				if ( parsed.innerHTML.trim() === el.innerHTML.trim() ) {
					return;
				}
			}
			if ( '' === html ) {
				el.hidden = true;
				el.innerHTML = '';
				return;
			}
			if ( el.hidden || ! morphBar( el, html ) ) {
				el.innerHTML = html;
			}
			el.hidden = false;
		} );
	}

	function refresh() {
		if ( ! cfg.url || ! window.fetch ) {
			return;
		}
		var list = blocks();
		if ( ! list.length ) {
			return;
		}
		if ( busy ) {
			again = true;
			return;
		}
		busy = true;

		var body = new URLSearchParams();
		var seen = {};
		list.forEach( function ( el ) {
			var key = id( el );
			if ( ! seen[ key ] ) {
				seen[ key ] = true;
				body.append( 'blocks[]', key );
			}
		} );

		fetch( cfg.url, { method: 'POST', body: body, credentials: 'same-origin' } )
			.then( function ( r ) { return r.ok ? r.json() : null; } )
			.then( function ( res ) {
				if ( res && res.success && res.data ) {
					apply( res.data );
				}
			} )
			.catch( function () {} )
			.then( function () {
				busy = false;
				if ( again ) {
					again = false;
					schedule();
				}
			} );
	}

	function schedule() {
		clearTimeout( timer );
		timer = setTimeout( refresh, 150 );
	}

	/*
	 * Mini-cart blocks. Many themes rebuild their header / side mini-cart in
	 * their own cart fragment without WooCommerce's woocommerce_before_mini_cart
	 * hook, so after an AJAX cart change the new mini-cart has no Wumate block.
	 * Put the block back above the mini-cart list (last known content first,
	 * then a refresh), wherever WooCommerce's mini-cart classes are used.
	 */
	var miniKeys = Array.isArray( cfg.minicart ) ? cfg.minicart : [];

	function restoreMiniCart() {
		if ( ! miniKeys.length ) {
			return false;
		}
		var added = false;
		var lists = document.querySelectorAll( '.woocommerce-mini-cart, .woocommerce-mini-cart__empty-message' );
		Array.prototype.forEach.call( lists, function ( list ) {
			var box = list.parentNode;
			if ( ! box || ! box.insertBefore || ( box.closest && box.closest( '[data-wumate-live]' ) ) ) {
				return;
			}
			miniKeys.forEach( function ( key ) {
				if ( box.querySelector( '[data-wumate-live="' + key + '"][data-wumate-context="minicart"]' ) ) {
					return;
				}
				var el = document.createElement( 'div' );
				el.className = 'wumate-live wumate-live--' + key;
				el.setAttribute( 'data-wumate-live', key );
				el.setAttribute( 'data-wumate-context', 'minicart' );
				var html = last[ key + '|minicart' ] || '';
				el.innerHTML = html;
				el.hidden = '' === html;
				box.insertBefore( el, list );
				added = true;
			} );
		} );
		return added;
	}

	function onCartChange() {
		restoreMiniCart();
		schedule();
	}

	// Remember what the page was rendered with.
	blocks().forEach( function ( el ) {
		if ( ! el.hidden && el.innerHTML ) {
			last[ id( el ) ] = el.innerHTML;
		}
	} );

	if ( miniKeys.length && window.MutationObserver ) {
		var pending = null;
		new MutationObserver( function () {
			if ( pending ) {
				return;
			}
			pending = setTimeout( function () {
				pending = null;
				if ( restoreMiniCart() ) {
					schedule();
				}
			}, 50 );
		} ).observe( document.body, { childList: true, subtree: true } );
	}

	// Classic WooCommerce cart events (jQuery-triggered).
	if ( window.jQuery ) {
		window.jQuery( document.body ).on(
			'added_to_cart removed_from_cart updated_wc_div updated_cart_totals wc_fragments_refreshed wc_cart_emptied',
			onCartChange
		);
	}

	// Product Button block / Mini-Cart block adds and removes.
	document.body.addEventListener( 'wc-blocks_added_to_cart', onCartChange );
	document.body.addEventListener( 'wc-blocks_removed_from_cart', onCartChange );

	// Cart block / Mini-Cart block: watch the Store API cart totals.
	function watchStore() {
		var data = window.wp && window.wp.data;
		if ( ! data || ! data.select || ! data.subscribe ) {
			return;
		}
		var last = null;
		data.subscribe( function () {
			var store;
			try {
				store = data.select( 'wc/store/cart' );
			} catch ( e ) {
				return;
			}
			if ( ! store || ! store.getCartTotals ) {
				return;
			}
			var t = store.getCartTotals();
			var sig = t ? [ t.total_items, t.total_discount, t.total_price ].join( '|' ) : '';
			if ( null !== last && sig !== last ) {
				schedule();
			}
			last = sig;
		} );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', watchStore );
	} else {
		watchStore();
	}
}() );
