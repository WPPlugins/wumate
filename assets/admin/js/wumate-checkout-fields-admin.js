/**
 * Wumate — Checkout Field Editor admin.
 * Sortable field tables (billing / shipping) with per-field controls and a
 * dropdown rule builder; everything is saved as JSON in a hidden input.
 */
( function ( $ ) {
	'use strict';

	var cfg  = window.WumateCFE || {};
	var t    = cfg.i18n || {};
	var types = t.types || {};

	function options( map, selected ) {
		return $.map( map, function ( label, value ) {
			return $( '<option></option>' ).val( value ).text( label ).prop( 'selected', String( value ) === String( selected ) );
		} );
	}

	function valueInput( type, value ) {
		var map = null;
		if ( 'shipping_country' === type || 'billing_country' === type ) {
			map = cfg.countries;
		} else if ( 'payment_method' === type ) {
			map = cfg.gateways;
		} else if ( 'user_role' === type ) {
			map = cfg.roles;
		}
		if ( map ) {
			var first = String( value || '' ).split( ',' )[ 0 ];
			return $( '<select class="wumate-cfe__rule-value"></select>' ).attr( 'aria-label', t.ruleValue || 'Value' ).append( options( map, first ) );
		}
		if ( 'cart_total' === type ) {
			return $( '<input type="number" step="0.01" min="0" class="small-text wumate-cfe__rule-value" />' ).attr( 'aria-label', t.ruleValue || 'Value' ).val( value || '' );
		}
		return $( '<input type="text" class="wumate-cfe__rule-value" />' ).attr( { placeholder: t.ids || '', 'aria-label': t.ruleValue || 'Value' } ).val( value || '' );
	}

	function opSelect( type, op ) {
		var map = 'cart_total' === type ? { gt: t.gt, lt: t.lt } : { is: t.is, is_not: t.isNot };
		return $( '<select class="wumate-cfe__rule-op"></select>' ).attr( 'aria-label', t.ruleOp || 'Comparison' ).append( options( map, op ) );
	}

	function ruleRow( rule ) {
		rule = rule || { type: 'shipping_country', op: 'is', value: '' };
		var $row = $( '<div class="wumate-cfe__rule"></div>' );
		$row.append( $( '<select class="wumate-cfe__rule-type"></select>' ).attr( 'aria-label', t.ruleType || 'Condition' ).append( options( types, rule.type ) ) );
		$row.append( opSelect( rule.type, rule.op ) );
		$row.append( valueInput( rule.type, rule.value ) );
		$row.append(
			$( '<button type="button" class="button-link wumate-cfe__rule-remove"></button>' )
				.attr( 'aria-label', t.remove || 'Remove' )
				.append( '<span class="dashicons dashicons-no-alt"></span>' )
		);
		return $row;
	}

	function rulesOf( $tr ) {
		try {
			return JSON.parse( $tr.attr( 'data-rules' ) || '[]' ) || [];
		} catch ( e ) {
			return [];
		}
	}

	function toggleLabel( $tr ) {
		var n = rulesOf( $tr ).length;
		$tr.find( '.wumate-cfe__cond-toggle' ).text( n ? ( 1 === n ? ( t.oneRule || '1 rule' ) : n + ' ' + ( t.rules || 'rules' ) ) : ( t.add || 'Add' ) ).attr( 'aria-expanded', $tr.next().hasClass( 'wumate-cfe__cond-row' ) ? 'true' : 'false' );
	}

	function openConditions( $tr ) {
		var $cols  = $tr.children().length;
		var $panel = $( '<div class="wumate-cfe__cond"></div>' );
		var $head  = $( '<p class="wumate-cfe__cond-head"></p>' )
			.append( $( '<select class="wumate-cfe__action"></select>' ).attr( 'aria-label', t.action || 'Show or hide' ).append( options( { show: t.show, hide: t.hide }, $tr.attr( 'data-action' ) ) ) )
			.append( ' ' + ( t.when || '' ) + ' ' )
			.append( $( '<select class="wumate-cfe__match"></select>' ).attr( 'aria-label', t.match || 'Which rules must match' ).append( options( { all: t.all, any: t.any }, $tr.attr( 'data-match' ) ) ) );
		var $rules = $( '<div class="wumate-cfe__rules"></div>' );
		rulesOf( $tr ).forEach( function ( r ) {
			$rules.append( ruleRow( r ) );
		} );
		$panel.append( $head, $rules, $( '<button type="button" class="button wumate-cfe__rule-add"></button>' ).text( t.addRule || 'Add rule' ) );
		$tr.after( $( '<tr class="wumate-cfe__cond-row"></tr>' ).append( $( '<td></td>' ).attr( 'colspan', $cols ).append( $panel ) ) );
		toggleLabel( $tr );
	}

	function closeConditions( $tr ) {
		$tr.next( '.wumate-cfe__cond-row' ).remove();
		toggleLabel( $tr );
	}

	// Write the open panel back to its row's data attributes.
	function readPanel( $condRow ) {
		var $tr   = $condRow.prev( '.wumate-cfe__row' );
		var rules = [];
		$condRow.find( '.wumate-cfe__rule' ).each( function () {
			rules.push( {
				type: $( this ).find( '.wumate-cfe__rule-type' ).val(),
				op: $( this ).find( '.wumate-cfe__rule-op' ).val(),
				value: String( $( this ).find( '.wumate-cfe__rule-value' ).val() || '' )
			} );
		} );
		$tr.attr( 'data-rules', JSON.stringify( rules ) );
		$tr.attr( 'data-action', $condRow.find( '.wumate-cfe__action' ).val() );
		$tr.attr( 'data-match', $condRow.find( '.wumate-cfe__match' ).val() );
	}

	function sync( $root ) {
		var data = {};
		$root.find( '.wumate-cfe__table' ).each( function () {
			var section = $( this ).attr( 'data-section' );
			data[ section ] = [];
			$( this ).find( 'tbody > tr.wumate-cfe__row' ).each( function () {
				var $tr = $( this );
				if ( $tr.next().hasClass( 'wumate-cfe__cond-row' ) ) {
					readPanel( $tr.next() );
				}
				data[ section ].push( {
					key: $tr.attr( 'data-key' ),
					on: $tr.find( '.wumate-cfe__on' ).is( ':checked' ) ? 1 : 0,
					label: $tr.find( '.wumate-cfe__label' ).val(),
					placeholder: $tr.find( '.wumate-cfe__placeholder' ).val(),
					required: $tr.find( '.wumate-cfe__required' ).val(),
					action: $tr.attr( 'data-action' ) || 'show',
					match: $tr.attr( 'data-match' ) || 'all',
					rules: rulesOf( $tr )
				} );
				toggleLabel( $tr );
			} );
		} );
		$( '#' + $root.attr( 'data-target' ) ).val( JSON.stringify( data ) );
	}

	$( function () {
		$( '.wumate-cfe' ).each( function () {
			var $root = $( this );
			$root.find( '.wumate-cfe__table tbody' ).sortable( {
				items: '> tr.wumate-cfe__row',
				handle: '.wumate-cfe__handle',
				axis: 'y',
				helper: function ( e, tr ) {
					// Keep cell widths while dragging.
					var $orig = tr.children();
					var $h = tr.clone();
					$h.children().each( function ( i ) {
						$( this ).width( $orig.eq( i ).width() );
					} );
					return $h;
				},
				start: function ( e, ui ) {
					closeConditions( ui.item );
				},
				update: function () {
					sync( $root );
				}
			} );
			$root.find( 'tr.wumate-cfe__row' ).each( function () {
				toggleLabel( $( this ) );
			} );
		} );
	} );

	$( document ).on( 'click', '.wumate-cfe__cond-toggle', function ( e ) {
		e.preventDefault();
		var $tr = $( this ).closest( 'tr' );
		if ( $tr.next().hasClass( 'wumate-cfe__cond-row' ) ) {
			readPanel( $tr.next() );
			closeConditions( $tr );
		} else {
			openConditions( $tr );
		}
		sync( $tr.closest( '.wumate-cfe' ) );
	} );

	$( document ).on( 'click', '.wumate-cfe__rule-add', function ( e ) {
		e.preventDefault();
		$( this ).siblings( '.wumate-cfe__rules' ).append( ruleRow() );
		sync( $( this ).closest( '.wumate-cfe' ) );
	} );

	$( document ).on( 'click', '.wumate-cfe__rule-remove', function ( e ) {
		e.preventDefault();
		var $root = $( this ).closest( '.wumate-cfe' );
		$( this ).closest( '.wumate-cfe__rule' ).remove();
		sync( $root );
	} );

	// Changing the rule type swaps the operator and value controls.
	$( document ).on( 'change', '.wumate-cfe__rule-type', function () {
		var $rule = $( this ).closest( '.wumate-cfe__rule' );
		var type  = $( this ).val();
		$rule.find( '.wumate-cfe__rule-op' ).replaceWith( opSelect( type ) );
		$rule.find( '.wumate-cfe__rule-value' ).replaceWith( valueInput( type, '' ) );
		sync( $( this ).closest( '.wumate-cfe' ) );
	} );

	$( document ).on( 'input change', '.wumate-cfe input, .wumate-cfe select', function () {
		sync( $( this ).closest( '.wumate-cfe' ) );
	} );

	// Final sync before the settings form is saved.
	document.addEventListener( 'submit', function () {
		$( '.wumate-cfe' ).each( function () {
			sync( $( this ) );
		} );
	}, true );
}( jQuery ) );
