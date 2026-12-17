/**
 * Wumate admin builders.
 *  - Repeater lists (.wumate-repeater): sortable items with their own fields,
 *    rich text via the WordPress editor; saved as JSON in a hidden input.
 *  - Table builder (.wumate-table-builder): editable header + rows; saved as
 *    JSON { head: [], rows: [[]] } in a hidden input.
 * Item inputs have no name attribute, so only the hidden JSON is submitted.
 */
( function ( $ ) {
	'use strict';

	var t = window.WumateBuilders || {};

	/* Rich text ------------------------------------------------------------ */

	function hasEditor() {
		return !! ( window.wp && wp.editor && wp.editor.initialize );
	}

	function initRich( $item ) {
		if ( ! hasEditor() ) {
			return;
		}
		$item.find( 'textarea.wumate-repeater__rich' ).each( function () {
			var id = this.id;
			if ( ! id || $( this ).data( 'wumate-editor' ) ) {
				return;
			}
			$( this ).data( 'wumate-editor', true );
			wp.editor.initialize( id, {
				tinymce: {
					wpautop: true,
					plugins: 'charmap colorpicker hr lists paste tabfocus textcolor wordpress wpautoresize wpeditimage wpemoji wplink wptextpattern',
					toolbar1: 'formatselect,bold,italic,underline,bullist,numlist,blockquote,alignleft,aligncenter,alignright,link,unlink,undo,redo',
					setup: function ( ed ) {
						ed.on( 'change keyup', function () {
							ed.save();
							syncRepeater( $item.closest( '.wumate-repeater' ) );
						} );
					}
				},
				quicktags: true,
				mediaButtons: true
			} );
		} );
	}

	function removeRich( $item ) {
		$item.find( 'textarea.wumate-repeater__rich' ).each( function () {
			if ( $( this ).data( 'wumate-editor' ) && hasEditor() ) {
				saveEditor( this.id );
				wp.editor.remove( this.id );
				$( this ).removeData( 'wumate-editor' );
			}
		} );
	}

	function saveEditor( id ) {
		var ed = window.tinymce && window.tinymce.get( id );
		if ( ed && ! ed.isHidden() ) {
			ed.save();
		}
	}

	/* Repeater ------------------------------------------------------------- */

	function syncRepeater( $rep ) {
		var items = [];
		$rep.find( '> .wumate-repeater__items > .wumate-repeater__item' ).each( function () {
			var $it  = $( this );
			var item = { id: String( $it.attr( 'data-id' ) ) };
			$it.find( '[data-key]' ).each( function () {
				var key = $( this ).attr( 'data-key' );
				if ( 'checkbox' === this.type ) {
					item[ key ] = this.checked ? 1 : 0;
				} else if ( 'select-multiple' === this.type ) {
					item[ key ] = ( $( this ).val() || [] ).join( ',' );
				} else if ( 'number' === this.type ) {
					item[ key ] = parseInt( this.value, 10 ) || 0;
				} else {
					if ( $( this ).hasClass( 'wumate-repeater__rich' ) ) {
						saveEditor( this.id );
					}
					item[ key ] = this.value;
				}
			} );
			items.push( item );
		} );
		$( '#' + $rep.attr( 'data-target' ) ).val( JSON.stringify( items ) ).trigger( 'change' );
	}

	function setOpen( $item, open ) {
		$item.toggleClass( 'is-open', open );
		$item.find( '> .wumate-repeater__body' ).prop( 'hidden', ! open );
		$item.find( '> .wumate-repeater__head .wumate-repeater__toggle' )
			.attr( 'aria-expanded', open ? 'true' : 'false' )
			.text( open ? ( t.close || 'Close' ) : ( t.edit || 'Edit' ) );
		if ( open ) {
			initRich( $item );
		}
	}

	function initRepeater( $rep ) {
		$rep.find( '> .wumate-repeater__items' ).sortable( {
			handle: '.wumate-repeater__handle',
			axis: 'y',
			// Editors (iframes) cannot be moved in the DOM: remove, then restore.
			start: function ( e, ui ) { removeRich( ui.item ); },
			stop: function ( e, ui ) {
				if ( ui.item.hasClass( 'is-open' ) ) {
					initRich( ui.item );
				}
			},
			update: function () { syncRepeater( $rep ); }
		} );
		$rep.find( '> .wumate-repeater__items > .wumate-repeater__item.is-open' ).each( function () {
			initRich( $( this ) );
		} );
	}

	$( document ).on( 'click', '.wumate-repeater__toggle', function ( e ) {
		e.preventDefault();
		var $item = $( this ).closest( '.wumate-repeater__item' );
		setOpen( $item, ! $item.hasClass( 'is-open' ) );
	} );

	$( document ).on( 'click', '.wumate-repeater__add', function ( e ) {
		e.preventDefault();
		var $rep  = $( this ).closest( '.wumate-repeater' );
		var html  = $rep.find( '> .wumate-repeater__template' ).html() || '';
		var id    = ( $rep.attr( 'data-prefix' ) || 'item' ) + '-' + Date.now().toString( 36 );
		var $item = $( $.trim( html.replace( /__ID__/g, id ) ) );
		$rep.find( '> .wumate-repeater__items' ).append( $item );
		setOpen( $item, true );
		// WooCommerce enhanced selects (product search, multi-selects).
		$( document.body ).trigger( 'wc-enhanced-select-init' );
		syncRepeater( $rep );
		$item.find( '[data-title]' ).first().trigger( 'focus' );
	} );

	$( document ).on( 'click', '.wumate-repeater__remove', function ( e ) {
		e.preventDefault();
		if ( t.confirm && ! window.confirm( t.confirm ) ) {
			return;
		}
		var $rep  = $( this ).closest( '.wumate-repeater' );
		var $item = $( this ).closest( '.wumate-repeater__item' );
		removeRich( $item );
		$item.remove();
		syncRepeater( $rep );
	} );

	$( document ).on( 'input change', '.wumate-repeater [data-key]', function () {
		var $item = $( this ).closest( '.wumate-repeater__item' );
		if ( $( this ).is( '[data-title]' ) ) {
			$item.find( '> .wumate-repeater__head .wumate-repeater__title' ).text( $.trim( this.value ) || t.untitled || '(untitled)' );
		}
		syncRepeater( $( this ).closest( '.wumate-repeater' ) );
	} );

	/* Table builder ---------------------------------------------------------- */

	function readTable( $tb ) {
		var data;
		try {
			data = JSON.parse( $( '#' + $tb.attr( 'data-target' ) ).val() || '{}' );
		} catch ( err ) {
			data = {};
		}
		var head = $.isArray( data.head ) && data.head.length ? data.head : [ 'Size', '' ];
		var rows = $.isArray( data.rows ) ? data.rows : [];
		if ( ! rows.length ) {
			rows.push( head.map( function () { return ''; } ) );
		}
		return { head: head, rows: rows };
	}

	// silent: store the value without a change event (page load is not an edit,
	// so it must not mark the settings page as having unsaved changes).
	function writeTable( $tb, data, silent ) {
		var $input = $( '#' + $tb.attr( 'data-target' ) ).val( JSON.stringify( data ) );
		if ( ! silent ) {
			$input.trigger( 'change' );
		}
	}

	function collect( $tb ) {
		var data = { head: [], rows: [] };
		$tb.find( 'thead input' ).each( function () { data.head.push( this.value ); } );
		$tb.find( 'tbody tr' ).each( function () {
			var row = [];
			$( this ).find( 'input' ).each( function () { row.push( this.value ); } );
			data.rows.push( row );
		} );
		return data;
	}

	function iconButton( cls, icon, label ) {
		return $( '<button type="button" class="button-link"></button>' )
			.addClass( cls )
			.attr( 'aria-label', label )
			.attr( 'title', label )
			.append( $( '<span class="dashicons"></span>' ).addClass( icon ) );
	}

	function drawTable( $tb, data ) {
		var cols   = data.head.length;
		var $table = $( '<table class="wumate-table-builder__table"></table>' );
		var $hr    = $( '<tr></tr>' );

		data.head.forEach( function ( cell, c ) {
			var $th = $( '<th></th>' ).toggleClass( 'is-label', 0 === c ).append(
				$( '<input type="text" />' )
					.val( cell )
					.attr( 'placeholder', 0 === c ? ( t.labelHead || 'Size' ) : ( t.colHead || 'Column name' ) )
					.attr( 'aria-label', ( t.header || 'Header' ) + ' ' + ( c + 1 ) )
			);
			if ( cols > 1 ) {
				$th.append( iconButton( 'wumate-tb-remove-col', 'dashicons-no-alt', t.removeCol || 'Remove column' ).attr( 'data-col', c ) );
			}
			$hr.append( $th );
		} );
		$hr.append( '<th class="wumate-table-builder__ctl"></th>' );
		$table.append( $( '<thead></thead>' ).append( $hr ) );

		var $body = $( '<tbody></tbody>' );
		data.rows.forEach( function ( row, r ) {
			var $tr = $( '<tr></tr>' );
			for ( var c = 0; c < cols; c++ ) {
				$tr.append(
					$( '<td></td>' ).toggleClass( 'is-label', 0 === c ).append(
						$( '<input type="text" />' )
							.val( row[ c ] || '' )
							.attr( 'placeholder', 0 === c ? ( t.labelCell || 'e.g. M' ) : '' )
							.attr( 'aria-label', ( data.head[ c ] || ( t.header || 'Column' ) + ' ' + ( c + 1 ) ) + ', ' + ( t.row || 'row' ) + ' ' + ( r + 1 ) )
					)
				);
			}
			$tr.append( $( '<td class="wumate-table-builder__ctl"></td>' ).append(
				iconButton( 'wumate-tb-remove-row', 'dashicons-trash', t.removeRow || 'Remove row' ).attr( 'data-row', r )
			) );
			$body.append( $tr );
		} );
		$table.append( $body );

		var $grid = $tb.find( '.wumate-table-builder__grid' ).empty();
		$grid.append( $( '<div class="wumate-table-builder__scroll"></div>' ).append( $table ) );
		$grid.append(
			$( '<div class="wumate-table-builder__actions"></div>' )
				.append(
					$( '<button type="button" class="button wumate-tb-add-row"></button>' )
						.append( '<span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>' )
						.append( document.createTextNode( t.addRow || 'Add row' ) )
				)
				.append(
					$( '<button type="button" class="button wumate-tb-add-col"></button>' )
						.append( '<span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>' )
						.append( document.createTextNode( t.addCol || 'Add column' ) )
				)
				.append(
					$( '<span class="wumate-table-builder__count"></span>' ).text(
						data.rows.length + ' ' + ( 1 === data.rows.length ? ( t.rowOne || 'row' ) : ( t.rowMany || 'rows' ) ) +
						' \u00b7 ' + cols + ' ' + ( 1 === cols ? ( t.colOne || 'column' ) : ( t.colMany || 'columns' ) )
					)
				)
		);
	}

	function initTable( $tb ) {
		var data = readTable( $tb );
		drawTable( $tb, data );
		writeTable( $tb, data, true );
	}

	$( document ).on( 'input', '.wumate-table-builder input[type="text"]', function () {
		var $tb = $( this ).closest( '.wumate-table-builder' );
		writeTable( $tb, collect( $tb ) );
	} );

	// "Start from the global chart" (product panel): copy a table into this builder.
	$( document ).on( 'click', '.wumate-tb-load', function ( e ) {
		e.preventDefault();
		var $tb = $( '#' + $( this ).attr( 'data-builder' ) ).closest( '.wumate-table-builder' );
		var data;
		try {
			data = JSON.parse( $( this ).attr( 'data-table' ) || '{}' );
		} catch ( err ) {
			return;
		}
		if ( ! $tb.length || ! $.isArray( data.head ) || ! data.head.length ) {
			return;
		}
		var current = collect( $tb );
		var filled  = current.rows.some( function ( row ) { return row.join( '' ).trim(); } );
		if ( filled && ! window.confirm( t.replaceTable || 'Replace this product\'s table?' ) ) {
			return;
		}
		data = { head: data.head, rows: $.isArray( data.rows ) && data.rows.length ? data.rows : [ data.head.map( function () { return ''; } ) ] };
		drawTable( $tb, data );
		writeTable( $tb, data );
	} );

	// Show / hide parts of a panel by a select's value: data-wumate-show-when="select_id=value" (or "=a,b").
	function showWhen() {
		$( '[data-wumate-show-when]' ).each( function () {
			var rule = String( $( this ).attr( 'data-wumate-show-when' ) ).split( '=' );
			$( this ).toggle( -1 !== String( rule[ 1 ] ).split( ',' ).indexOf( String( $( '#' + rule[ 0 ] ).val() ) ) );
		} );
	}
	$( document ).on( 'change', 'select', function () {
		if ( $( '[data-wumate-show-when^="' + this.id + '="]' ).length ) {
			showWhen();
		}
	} );
	$( showWhen );

	$( document ).on( 'click', '.wumate-tb-add-row', function ( e ) {
		e.preventDefault();
		var $tb  = $( this ).closest( '.wumate-table-builder' );
		var data = collect( $tb );
		data.rows.push( data.head.map( function () { return ''; } ) );
		drawTable( $tb, data );
		writeTable( $tb, data );
		$tb.find( 'tbody tr:last input' ).first().trigger( 'focus' );
	} );

	$( document ).on( 'click', '.wumate-tb-add-col', function ( e ) {
		e.preventDefault();
		var $tb  = $( this ).closest( '.wumate-table-builder' );
		var data = collect( $tb );
		if ( data.head.length >= 20 ) {
			return;
		}
		data.head.push( '' );
		data.rows.forEach( function ( row ) { row.push( '' ); } );
		drawTable( $tb, data );
		writeTable( $tb, data );
		$tb.find( 'thead input' ).last().trigger( 'focus' );
	} );

	$( document ).on( 'click', '.wumate-tb-remove-row', function ( e ) {
		e.preventDefault();
		var $tb  = $( this ).closest( '.wumate-table-builder' );
		var data = collect( $tb );
		data.rows.splice( parseInt( $( this ).attr( 'data-row' ), 10 ), 1 );
		drawTable( $tb, data );
		writeTable( $tb, data );
	} );

	$( document ).on( 'click', '.wumate-tb-remove-col', function ( e ) {
		e.preventDefault();
		var $tb  = $( this ).closest( '.wumate-table-builder' );
		var data = collect( $tb );
		var c    = parseInt( $( this ).attr( 'data-col' ), 10 );
		data.head.splice( c, 1 );
		data.rows.forEach( function ( row ) { row.splice( c, 1 ); } );
		drawTable( $tb, data );
		writeTable( $tb, data );
	} );

	/* Repeater fields shown for one select value ("show_for") -------------- */

	function applyShowFor( $item ) {
		$item.find( '.wumate-repeater__field[data-show-for]' ).each( function () {
			var rule   = String( $( this ).attr( 'data-show-for' ) ).split( '=' );
			var values = ( rule[ 1 ] || '' ).split( ',' );
			var $sel   = $item.find( '[data-key="' + rule[ 0 ] + '"]' ).first();
			$( this ).toggle( values.indexOf( String( $sel.val() ) ) !== -1 );
		} );
	}

	$( document ).on( 'change', '.wumate-repeater__item select[data-key]', function () {
		applyShowFor( $( this ).closest( '.wumate-repeater__item' ) );
	} );

	/* Condition builder (Smart Rules) -------------------------------------- */

	var rt = t.rules || {};

	function kindOf( type ) {
		return ( rt.types && rt.types[ type ] ) ? rt.types[ type ][ 1 ] : 'text';
	}

	function opsFor( kind ) {
		if ( 'number' === kind ) {
			return [ 'gte', 'gt', 'lte', 'lt', 'eq' ];
		}
		return [ 'is', 'is_not' ];
	}

	function opLabel( op, kind ) {
		var ops = rt.ops || {};
		if ( 'daterange' === kind || 'timerange' === kind ) {
			return 'is_not' === op ? ops.not_in : ops.in;
		}
		return ops[ op ] || op;
	}

	function optionsHtml( map, chosen ) {
		var html = '';
		$.each( map || {}, function ( value, label ) {
			var sel = chosen.indexOf( String( value ) ) !== -1 ? ' selected="selected"' : '';
			html += '<option value="' + $( '<i>' ).text( value ).html() + '"' + sel + '>' + $( '<i>' ).text( label ).html() + '</option>';
		} );
		return html;
	}

	function valueControl( kind, value, labels ) {
		var $wrap = $( '<span class="wumate-cond__value"></span>' );
		var list  = String( value || '' ).split( ',' ).filter( Boolean );
		var parts = String( value || '' ).split( '|' );
		switch ( kind ) {
			case 'number':
				$wrap.append( $( '<input type="number" step="any" min="0" class="small-text wumate-cond__num" />' ).val( value || '' ) );
				break;
			case 'products':
				var $p = $( '<select class="wc-product-search wumate-cond__multi" multiple="multiple" data-action="woocommerce_json_search_products_and_variations"></select>' )
					.attr( 'data-placeholder', rt.product || '' );
				list.forEach( function ( id ) {
					$p.append( $( '<option selected="selected"></option>' ).val( id ).text( ( labels && labels[ id ] ) || ( '#' + id ) ) );
				} );
				$wrap.append( $p );
				break;
			case 'cats':
			case 'roles':
				$wrap.append(
					$( '<select class="wc-enhanced-select wumate-cond__multi" multiple="multiple"></select>' )
						.attr( 'data-placeholder', rt.choose || '' )
						.html( optionsHtml( 'cats' === kind ? rt.cats : rt.roles, list ) )
				);
				break;
			case 'daterange':
			case 'timerange':
				var type = 'daterange' === kind ? 'datetime-local' : 'time';
				$wrap.append( $( '<span class="wumate-cond__range-label"></span>' ).text( rt.from || 'from' ) )
					.append( $( '<input class="wumate-cond__from" />' ).attr( 'type', type ).val( parts[ 0 ] || '' ) )
					.append( $( '<span class="wumate-cond__range-label"></span>' ).text( rt.to || 'to' ) )
					.append( $( '<input class="wumate-cond__to" />' ).attr( 'type', type ).val( parts[ 1 ] || '' ) );
				break;
			default:
				$wrap.append( $( '<input type="text" class="regular-text wumate-cond__text" />' ).val( value || '' ) );
		}
		return $wrap;
	}

	function condRow( rule, labels ) {
		rule = rule || { type: 'cart_total', op: 'gte', value: '' };
		var kind = kindOf( rule.type );
		var $row = $( '<div class="wumate-cond"></div>' );
		var $type = $( '<select class="wumate-cond__type"></select>' );
		$.each( rt.types || {}, function ( key, def ) {
			$type.append( $( '<option></option>' ).val( key ).text( def[ 0 ] ) );
		} );
		$type.val( rule.type );
		var $op = $( '<select class="wumate-cond__op"></select>' );
		opsFor( kind ).forEach( function ( op ) {
			$op.append( $( '<option></option>' ).val( op ).text( opLabel( op, kind ) ) );
		} );
		$op.val( opsFor( kind ).indexOf( rule.op ) !== -1 ? rule.op : opsFor( kind )[ 0 ] );
		$row.append( $type, $op, valueControl( kind, rule.value, labels ) );
		$row.append(
			$( '<button type="button" class="button-link wumate-cond__remove"></button>' )
				.attr( 'aria-label', rt.remove || 'Remove' )
				.attr( 'title', rt.remove || 'Remove' )
				.append( '<span class="dashicons dashicons-no-alt"></span>' )
		);
		return $row;
	}

	function readConds( $box ) {
		var rules = [];
		$box.find( '> .wumate-conds__list > .wumate-cond' ).each( function () {
			var $r   = $( this );
			var type = $r.find( '.wumate-cond__type' ).val();
			var kind = kindOf( type );
			var value;
			if ( 'daterange' === kind || 'timerange' === kind ) {
				value = ( $r.find( '.wumate-cond__from' ).val() || '' ) + '|' + ( $r.find( '.wumate-cond__to' ).val() || '' );
			} else if ( $r.find( '.wumate-cond__multi' ).length ) {
				value = ( $r.find( '.wumate-cond__multi' ).val() || [] ).join( ',' );
			} else {
				value = String( $r.find( '.wumate-cond__value input' ).val() || '' );
			}
			rules.push( { type: type, op: $r.find( '.wumate-cond__op' ).val(), value: value } );
		} );
		return rules;
	}

	function writeConds( $box ) {
		$box.prev( 'input[type="hidden"][data-key]' ).val( JSON.stringify( readConds( $box ) ) ).trigger( 'change' );
		$box.find( '.wumate-conds__empty' ).toggle( ! $box.find( '.wumate-cond' ).length );
	}

	function initConds( $scope ) {
		$scope.find( '.wumate-conds' ).each( function () {
			var $box = $( this );
			if ( $box.data( 'wumate-init' ) ) {
				return;
			}
			$box.data( 'wumate-init', true );
			var rules = [];
			try {
				rules = JSON.parse( $box.prev( 'input[type="hidden"][data-key]' ).val() || '[]' ) || [];
			} catch ( e ) {
				rules = [];
			}
			var labels = {};
			try {
				labels = JSON.parse( $box.attr( 'data-labels' ) || '{}' ) || {};
			} catch ( e ) {
				labels = {};
			}
			var $list = $( '<div class="wumate-conds__list"></div>' );
			rules.forEach( function ( r ) { $list.append( condRow( r, labels ) ); } );
			$box.append(
				$( '<p class="wumate-conds__empty"></p>' ).text( rt.none || '' ).toggle( ! rules.length ),
				$list,
				$( '<button type="button" class="button wumate-conds__add"></button>' ).append( '<span class="dashicons dashicons-plus-alt2"></span> ' ).append( document.createTextNode( rt.add || 'Add condition' ) )
			);
		} );
		$( document.body ).trigger( 'wc-enhanced-select-init' );
	}

	$( document ).on( 'click', '.wumate-conds__add', function ( e ) {
		e.preventDefault();
		var $box = $( this ).closest( '.wumate-conds' );
		$box.find( '> .wumate-conds__list' ).append( condRow() );
		$( document.body ).trigger( 'wc-enhanced-select-init' );
		writeConds( $box );
	} );

	$( document ).on( 'click', '.wumate-cond__remove', function ( e ) {
		e.preventDefault();
		var $box = $( this ).closest( '.wumate-conds' );
		$( this ).closest( '.wumate-cond' ).remove();
		writeConds( $box );
	} );

	$( document ).on( 'change', '.wumate-cond__type', function () {
		var $row  = $( this ).closest( '.wumate-cond' );
		var $fresh = condRow( { type: this.value, op: '', value: '' } );
		$row.replaceWith( $fresh );
		$( document.body ).trigger( 'wc-enhanced-select-init' );
		writeConds( $fresh.closest( '.wumate-conds' ) );
	} );

	$( document ).on( 'change input', '.wumate-cond__op, .wumate-cond__value input, .wumate-cond__value select', function ( e ) {
		e.stopPropagation(); // the hidden JSON input is what the repeater saves
		writeConds( $( this ).closest( '.wumate-conds' ) );
	} );

	// New repeater items: draw their condition builders and apply show_for.
	$( document ).on( 'click', '.wumate-repeater__add', function () {
		var $item = $( this ).closest( '.wumate-repeater' ).find( '> .wumate-repeater__items > .wumate-repeater__item' ).last();
		initConds( $item );
		applyShowFor( $item );
	} );

	/* Boot + final sync before any save ------------------------------------ */

	$( function () {
		$( '.wumate-repeater' ).each( function () { initRepeater( $( this ) ); } );
		$( '.wumate-table-builder' ).each( function () { initTable( $( this ) ); } );
		$( '.wumate-repeater__item' ).each( function () { applyShowFor( $( this ) ); } );
		initConds( $( document ) );
	} );

	// Capture phase: runs before the settings page's own (bubbling) AJAX save
	// handler and before the product form posts.
	document.addEventListener( 'submit', function () {
		$( '.wumate-repeater' ).each( function () { syncRepeater( $( this ) ); } );
	}, true );
}( jQuery ) );
