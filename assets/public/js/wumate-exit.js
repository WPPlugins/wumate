/**
 * Wumate — Exit intent popup (vanilla JS; uses the shared WumatePopup).
 *  - Desktop: the mouse leaves the window through the top edge (toward the
 *    browser's tabs / address bar).
 *  - Touch screens: a fast scroll back up (>= 120px within 400ms) after the
 *    visitor has scrolled at least 300px down.
 * Opens once; a cookie keeps it hidden for the chosen number of days.
 */
( function () {
	'use strict';

	var cfg   = window.WumateExit || {};
	var popup = document.getElementById( cfg.popup );
	if ( ! popup || ! window.WumatePopup ) {
		return;
	}

	var armed = false;
	var done  = false;

	function seen() {
		return document.cookie.split( '; ' ).some( function ( c ) {
			return 0 === c.indexOf( cfg.cookie + '=' );
		} );
	}

	function remember() {
		var days = parseInt( cfg.days, 10 ) || 0;
		document.cookie = cfg.cookie + '=1;' + ( days > 0 ? ' max-age=' + ( days * 86400 ) + ';' : '' ) + ' path=/; SameSite=Lax';
	}

	function trigger() {
		if ( ! armed || done || seen() ) {
			return;
		}
		// Never on top of another Wumate popup / the side cart.
		if ( document.querySelector( '.wumate-popup.is-open, [data-wumate-popup].is-open' ) ) {
			return;
		}
		done = true;
		remember();
		window.WumatePopup.open( popup );
	}

	setTimeout( function () { armed = true; }, Math.max( 0, parseInt( cfg.delay, 10 ) || 0 ) * 1000 );

	// Desktop: leaving through the top of the window.
	document.addEventListener( 'mouseout', function ( e ) {
		if ( ! e.relatedTarget && ! e.toElement && e.clientY <= 0 ) {
			trigger();
		}
	} );

	// Touch screens: fast scroll up.
	var touch = ( 'ontouchstart' in window ) || ( window.matchMedia && window.matchMedia( '(pointer: coarse)' ).matches );
	if ( touch && parseInt( cfg.mobile, 10 ) ) {
		var maxY    = 0;
		var samples = [];
		window.addEventListener( 'scroll', function () {
			var y   = window.pageYOffset || document.documentElement.scrollTop || 0;
			var now = Date.now();
			maxY    = Math.max( maxY, y );
			samples.push( [ now, y ] );
			while ( samples.length && now - samples[ 0 ][ 0 ] > 400 ) {
				samples.shift();
			}
			var peak = samples.reduce( function ( m, s ) { return Math.max( m, s[ 1 ] ); }, y );
			if ( maxY >= 300 && peak - y >= 120 ) {
				trigger();
			}
		}, { passive: true } );
	}

	// Copy the coupon code.
	popup.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest( '.wumate-exit__copy' );
		if ( ! btn ) {
			return;
		}
		var code  = btn.getAttribute( 'data-code' ) || '';
		var label = btn.textContent;
		var ok    = function () {
			btn.textContent = cfg.copied || 'Copied!';
			setTimeout( function () { btn.textContent = label; }, 2000 );
		};
		if ( navigator.clipboard && window.isSecureContext ) {
			navigator.clipboard.writeText( code ).then( ok, function () {} );
		} else {
			var ta = document.createElement( 'textarea' );
			ta.value = code;
			ta.setAttribute( 'readonly', '' );
			ta.style.position = 'fixed';
			ta.style.opacity  = '0';
			document.body.appendChild( ta );
			ta.select();
			try { document.execCommand( 'copy' ); ok(); } catch ( err ) {}
			document.body.removeChild( ta );
		}
	} );
}() );
