/**
 * Wumate — "X people are viewing this right now".
 *
 * NOT real visitor data: a random number between data-min and data-max.
 * It is seeded by the product and a 10-minute time slot, so it does not jump
 * on every reload, and drifts by ±1 every 20–40 seconds while the page is open.
 */
( function () {
	'use strict';

	function seeded( seed ) {
		// Small deterministic PRNG (mulberry32).
		return function () {
			seed |= 0; seed = seed + 0x6D2B79F5 | 0;
			var t = Math.imul( seed ^ seed >>> 15, 1 | seed );
			t = t + Math.imul( t ^ t >>> 7, 61 | t ) ^ t;
			return ( ( t ^ t >>> 14 ) >>> 0 ) / 4294967296;
		};
	}

	Array.prototype.forEach.call( document.querySelectorAll( '.wumate-viewers' ), function ( el ) {
		var min  = parseInt( el.getAttribute( 'data-min' ), 10 ) || 1;
		var max  = Math.max( min, parseInt( el.getAttribute( 'data-max' ), 10 ) || min );
		var tpl  = el.getAttribute( 'data-template' ) || '{count}';
		var text = el.querySelector( '.wumate-viewers__text' );
		var rnd  = seeded( ( parseInt( el.getAttribute( 'data-product' ), 10 ) || 1 ) * 7919 + Math.floor( Date.now() / 600000 ) );
		var n    = min + Math.floor( rnd() * ( max - min + 1 ) );

		function show() {
			text.textContent = tpl.replace( /\{count\}/g, String( n ) );
		}

		show();
		el.hidden = false;

		( function drift() {
			setTimeout( function () {
				n = Math.max( min, Math.min( max, n + ( Math.random() < 0.5 ? -1 : 1 ) ) );
				show();
				drift();
			}, 20000 + Math.random() * 20000 );
		}() );
	} );
}() );
