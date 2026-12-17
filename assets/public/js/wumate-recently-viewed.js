/**
 * Wumate — Recently Viewed Products.
 * Product IDs live in localStorage only (no cookies, no server writes).
 * Cards are rendered by the site (wc-ajax=wumate_rv_cards). Vanilla JS, no jQuery.
 */
( function () {
	'use strict';

	var cfg  = window.WumateRecentlyViewed || {};
	var KEY  = 'wumate_recently_viewed';
	var i18n = cfg.i18n || {};

	function storage() {
		try {
			var s = window.localStorage;
			var t = '__wumate_rv__';
			s.setItem( t, t );
			s.removeItem( t );
			return s;
		} catch ( e ) {
			return null; // disabled, private mode, quota…
		}
	}

	function readIds( s ) {
		try {
			var list = JSON.parse( s.getItem( KEY ) || '[]' );
			return Array.isArray( list ) ? list.map( Number ).filter( function ( n ) { return n > 0; } ) : [];
		} catch ( e ) {
			return [];
		}
	}

	function remember( s, id ) {
		var keep = parseInt( cfg.keep, 10 ) || 20;
		var ids  = readIds( s ).filter( function ( n ) { return n !== id; } );
		ids.unshift( id );
		try {
			s.setItem( KEY, JSON.stringify( ids.slice( 0, keep ) ) );
		} catch ( e ) {}
	}

	function card( html ) {
		var tpl = document.createElement( 'template' );
		tpl.innerHTML = html; // built by this site (wc-ajax=wumate_rv_cards)
		return tpl.content.firstElementChild;
	}

	function navButton( dir, label ) {
		var b = document.createElement( 'button' );
		b.type = 'button';
		b.className = 'wumate-rv__nav wumate-rv__nav--' + dir;
		b.setAttribute( 'aria-label', label );
		b.innerHTML = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="' + ( 'prev' === dir ? 'M15 5l-7 7 7 7' : 'M9 5l7 7-7 7' ) + '"/></svg>';
		return b;
	}

	function setupNav( section ) {
		var viewport = section.querySelector( '.wumate-rv__viewport' );
		var prev = navButton( 'prev', i18n.prev || 'Previous' );
		var next = navButton( 'next', i18n.next || 'Next' );
		section.appendChild( prev );
		section.appendChild( next );

		function update() {
			var max = viewport.scrollWidth - viewport.clientWidth;
			var x   = Math.abs( viewport.scrollLeft ); // RTL scrolls negative
			section.classList.toggle( 'is-scrollable', max > 2 );
			prev.disabled = x <= 2;
			next.disabled = x >= max - 2;
		}
		function go( dir ) {
			var rtl = 'rtl' === getComputedStyle( viewport ).direction;
			viewport.scrollBy( { left: dir * ( rtl ? -1 : 1 ) * viewport.clientWidth * 0.9, behavior: 'smooth' } );
		}
		prev.addEventListener( 'click', function () { go( -1 ); } );
		next.addEventListener( 'click', function () { go( 1 ); } );
		viewport.addEventListener( 'scroll', update, { passive: true } );
		window.addEventListener( 'resize', update );
		update();
	}

	function fill( section, ids ) {
		var max     = parseInt( section.getAttribute( 'data-max' ), 10 ) || 8;
		var current = parseInt( cfg.current, 10 ) || 0;
		ids = ids.filter( function ( n ) { return n !== current; } );
		if ( current && '1' !== section.getAttribute( 'data-exclude' ) ) {
			ids.unshift( current ); // the product being viewed counts as most recent
		}
		ids = ids.slice( 0, max );
		if ( ! ids.length || ! cfg.api || ! window.fetch ) {
			return; // stays hidden
		}

		var url = cfg.api + ( cfg.api.indexOf( '?' ) === -1 ? '?' : '&' ) + 'ids=' + ids.join( ',' );

		fetch( url, { credentials: 'same-origin' } )
			.then( function ( r ) { return r.ok ? r.json() : null; } )
			.then( function ( res ) {
				var cards = res && res.success && res.data && Array.isArray( res.data.cards ) ? res.data.cards : [];
				var track = section.querySelector( '.wumate-rv__track' );
				cards.forEach( function ( c ) {
					var el = card( c.html );
					if ( el ) {
						track.appendChild( el );
					}
				} );
				if ( track.children.length ) {
					section.hidden = false;
					setupNav( section );
				}
			} )
			.catch( function () {} );
	}

	function init() {
		var s = storage();
		if ( ! s ) {
			return; // no storage: widgets stay hidden
		}
		var ids = readIds( s );
		Array.prototype.forEach.call( document.querySelectorAll( '[data-wumate-rv]' ), function ( section ) {
			fill( section, ids.slice() );
		} );
		var current = parseInt( cfg.current, 10 ) || 0;
		if ( current ) {
			remember( s, current );
		}
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
