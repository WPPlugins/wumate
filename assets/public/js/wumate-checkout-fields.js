/**
 * Wumate — Checkout Field Editor (classic checkout).
 * Re-applies labels / placeholders / required / order after WooCommerce's
 * address script resets them on country change (billing and shipping are
 * handled separately), and shows / hides conditional fields live.
 */
jQuery( function ( $ ) {
	'use strict';

	var cfg    = window.WumateCheckoutFields || {};
	var fields = cfg.fields || {};
	var ctx    = $.extend( {}, cfg.context || {} );

	if ( ! $( 'form.checkout' ).length ) {
		return;
	}

	function setRequired( $row, required ) {
		var $label = $row.find( 'label' ).first();
		if ( required ) {
			$label.find( '.optional' ).remove();
			$row.addClass( 'validate-required' );
			if ( ! $label.find( '.required' ).length ) {
				$label.append( '&nbsp;<span class="required" aria-hidden="true">*</span>' );
			}
		} else {
			$label.find( '.required' ).remove();
			$row.removeClass( 'validate-required woocommerce-invalid woocommerce-invalid-required-field' );
			if ( ! $label.find( '.optional' ).length ) {
				$label.append( '&nbsp;<span class="optional">(' + ( cfg.optional || 'optional' ) + ')</span>' );
			}
		}
	}

	function setLabel( $row, text ) {
		var $label  = $row.find( 'label' ).first();
		var markers = $label.children( '.required, .optional, abbr' ).detach();
		$label.text( text ).append( markers.length ? '&nbsp;' : '' ).append( markers );
	}

	function context() {
		var billing = $( '#billing_country' ).val() || '';
		var shipTo  = $( '#ship-to-different-address-checkbox' ).is( ':checked' );
		return $.extend( {}, ctx, {
			billing_country: billing,
			shipping_country: shipTo ? ( $( '#shipping_country' ).val() || billing ) : billing,
			payment_method: $( 'input[name="payment_method"]:checked' ).val() || ''
		} );
	}

	function visible( f, c ) {
		if ( ! f.rules || ! f.rules.length || ! window.WumateRules ) {
			return true;
		}
		var m = window.WumateRules.evaluate( f.rules, c, f.match );
		return 'hide' === f.action ? ! m : m;
	}

	function apply() {
		var c      = context();
		var resort = {};

		$.each( fields, function ( key, f ) {
			var $row = $( '#' + key + '_field' );
			if ( ! $row.length ) {
				return;
			}
			if ( f.label ) {
				setLabel( $row, f.label );
			}
			if ( f.placeholder ) {
				$row.find( ':input' ).attr( 'placeholder', f.placeholder );
			}

			var show     = visible( f, c );
			var required = 'yes' === f.required ? true : ( 'no' === f.required ? false : null );

			if ( f.rules && f.rules.length ) {
				$row.toggle( show ).toggleClass( 'wumate-conditional-hidden', ! show );
			}
			if ( ! show ) {
				setRequired( $row, false );
			} else if ( null !== required ) {
				setRequired( $row, required );
			} else if ( f.rules && f.rules.length ) {
				setRequired( $row, !! f.defaultReq );
			}

			if ( f.priority ) {
				$row.data( 'priority', f.priority );
				resort[ f.section ] = $row.parent();
			}
		} );

		// Reorder rows by priority (WooCommerce's own sort uses the locale).
		$.each( resort, function ( section, $wrap ) {
			var rows = $wrap.children( '.form-row' ).get();
			rows.sort( function ( a, b ) {
				return ( parseInt( $( a ).data( 'priority' ), 10 ) || 0 ) - ( parseInt( $( b ).data( 'priority' ), 10 ) || 0 );
			} );
			$wrap.append( rows );
		} );
	}

	function applySoon() {
		setTimeout( apply, 0 ); // after WooCommerce's own handlers
	}

	$( document.body ).on( 'country_to_state_changing country_to_state_changed payment_method_selected', applySoon );
	$( document.body ).on( 'updated_checkout', function () {
		var el = document.getElementById( 'wumate-checkout-context' );
		if ( el ) {
			try {
				$.extend( ctx, JSON.parse( el.textContent || '{}' ) );
			} catch ( e ) {}
		}
		applySoon();
	} );
	$( document ).on( 'change', '#billing_country, #shipping_country, #ship-to-different-address-checkbox, input[name="payment_method"]', applySoon );

	apply();
} );
