/**
 * Wumate — rules engine (browser side of WUMATE_Rules_Engine).
 * window.WumateRules.evaluate( rules, context, match ) → boolean.
 */
( function () {
	'use strict';

	function list( v ) {
		return String( v || '' ).split( ',' ).map( function ( s ) {
			return s.trim().toLowerCase();
		} ).filter( Boolean );
	}

	function ruleMatches( rule, ctx ) {
		if ( 'cart_total' === rule.type ) {
			var total = parseFloat( ctx.cart_total ) || 0;
			var value = parseFloat( rule.value ) || 0;
			switch ( rule.op ) {
				case 'gte': return total >= value;
				case 'lt': return total < value;
				case 'lte': return total <= value;
				case 'eq': return Math.abs( total - value ) < 0.00001;
				default: return total > value;
			}
		}
		var have = [].concat( ctx[ rule.type ] || [] ).map( function ( s ) {
			return String( s ).toLowerCase();
		} );
		var hit = list( rule.value ).some( function ( w ) {
			return have.indexOf( w ) !== -1;
		} );
		return 'is_not' === rule.op ? ! hit : hit;
	}

	function evaluate( rules, ctx, match ) {
		if ( ! rules || ! rules.length ) {
			return true;
		}
		if ( 'any' === match ) {
			return rules.some( function ( r ) { return ruleMatches( r, ctx ); } );
		}
		return rules.every( function ( r ) { return ruleMatches( r, ctx ); } );
	}

	window.WumateRules = { evaluate: evaluate };
}() );
