/**
 * Wumate — Countdown Timer (vanilla JS, no library).
 * Ticks every .wumate-countdown once a second. Fixed / sale timers are
 * removed when they reach zero; daily timers roll over to the next day.
 * The daily end is recalculated in the browser from the site's UTC offset,
 * so cached pages stay correct.
 */
( function () {
	'use strict';

	var cfg   = window.WumateCountdown || {};
	var DAY   = 86400;
	var pad   = function ( n ) { return ( n < 10 ? '0' : '' ) + n; };

	function dailyEnd( time, nowSec ) {
		var p      = String( time ).split( ':' );
		var offset = parseInt( cfg.offset, 10 ) || 0;
		var local  = nowSec + offset;                                  // site-local "UTC" seconds
		var mid    = local - ( ( ( local % DAY ) + DAY ) % DAY );       // site-local midnight
		var end    = mid + ( parseInt( p[ 0 ], 10 ) || 0 ) * 3600 + ( parseInt( p[ 1 ], 10 ) || 0 ) * 60 - offset;
		return end <= nowSec ? end + DAY : end;
	}

	function tick() {
		var now   = Math.floor( Date.now() / 1000 );
		var nodes = document.querySelectorAll( '.wumate-countdown' );

		Array.prototype.forEach.call( nodes, function ( el ) {
			var end   = parseInt( el.getAttribute( 'data-end' ), 10 ) || 0;
			var start = parseInt( el.getAttribute( 'data-start' ), 10 ) || 0;
			var daily = el.getAttribute( 'data-daily' );

			if ( daily ) {
				end   = dailyEnd( daily, now );
				start = end - DAY;
			}

			var left = end - now;
			if ( left <= 0 ) {
				el.parentNode && el.parentNode.removeChild( el ); // offer ended
				return;
			}

			var d = Math.floor( left / DAY );
			var h = Math.floor( ( left % DAY ) / 3600 );
			var m = Math.floor( ( left % 3600 ) / 60 );
			var s = left % 60;

			var units = el.querySelectorAll( '.wumate-countdown__unit' );
			if ( units.length ) {
				var vals = { d: d, h: h, m: m, s: s };
				Array.prototype.forEach.call( units, function ( u ) {
					var num = u.querySelector( '.wumate-countdown__num' );
					var v   = pad( vals[ u.getAttribute( 'data-unit' ) ] || 0 );
					if ( num && num.textContent !== v ) {
						num.textContent = v;
					}
				} );
			}

			var text = el.querySelector( '.wumate-countdown__text' );
			if ( text ) {
				text.textContent = ( d ? d + ( cfg.dShort || 'd' ) + ' ' : '' ) + pad( h ) + ':' + pad( m ) + ':' + pad( s );
			}
			var fill = el.querySelector( '.wumate-countdown__fill' );
			if ( fill && end > start ) {
				fill.style.width = Math.max( 0, Math.min( 100, 100 * left / ( end - start ) ) ) + '%';
			}
		} );
	}

	tick();
	setInterval( tick, 1000 );
}() );
