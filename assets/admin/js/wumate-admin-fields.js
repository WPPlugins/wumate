/**
 * Wumate admin field helpers.
 *  - Product search (WooCommerce selectWoo) → hidden CSV input.
 *  - Sortable trust badge list → hidden JSON input.
 */
( function ( $ ) {
	'use strict';

	var i18n = window.WumateFields || {};

	/* Product search ------------------------------------------------------ */

	$( document ).on( 'change', '.wumate-product-search', function () {
		var target = $( this ).data( 'wumate-target' );
		var ids    = $( this ).val() || [];
		$( '#' + target ).val( [].concat( ids ).join( ',' ) ); // single selects return a string
	} );

	/* Trust badge list ------------------------------------------------------ */

	function syncList( $list ) {
		var items = [];
		$list.find( '.wumate-trust-item' ).each( function () {
			var $it  = $( this );
			var item = {
				id: String( $it.data( 'id' ) ),
				on: $it.find( '.wumate-trust-item__on' ).is( ':checked' ) ? 1 : 0,
				label: $.trim( $it.find( '.wumate-trust-item__label' ).val() || '' )
			};
			if ( ! $it.data( 'builtin' ) ) {
				item.icon = parseInt( $it.attr( 'data-icon' ), 10 ) || 0;
			}
			items.push( item );
		} );
		$( '#' + $list.data( 'target' ) ).val( JSON.stringify( items ) );
	}

	function initList( $list ) {
		$list.find( '.wumate-trust-list__items' ).sortable( {
			handle: '.wumate-trust-item__handle',
			axis: 'y',
			update: function () { syncList( $list ); }
		} );
	}

	$( function () {
		$( '.wumate-trust-list' ).each( function () { initList( $( this ) ); } );
	} );

	$( document ).on( 'input change', '.wumate-trust-list input', function () {
		syncList( $( this ).closest( '.wumate-trust-list' ) );
	} );

	$( document ).on( 'click', '.wumate-trust-add', function ( e ) {
		e.preventDefault();
		var $list = $( this ).closest( '.wumate-trust-list' );
		var html  = $list.find( '.wumate-trust-template' ).html() || '';
		var id    = 'custom-' + Date.now().toString( 36 );
		var $item = $( $.trim( html.replace( /__ID__/g, id ) ) );
		$item.find( '.wumate-trust-item__label' ).val( i18n.newLabel || 'Custom badge' );
		$list.find( '.wumate-trust-list__items' ).append( $item );
		syncList( $list );
		$item.find( '.wumate-trust-item__label' ).trigger( 'focus' ).select();
	} );

	$( document ).on( 'click', '.wumate-trust-item__remove', function ( e ) {
		e.preventDefault();
		var $list = $( this ).closest( '.wumate-trust-list' );
		$( this ).closest( '.wumate-trust-item' ).remove();
		syncList( $list );
	} );

	$( document ).on( 'click', '.wumate-trust-item__pick', function ( e ) {
		e.preventDefault();
		if ( ! window.wp || ! wp.media ) {
			return;
		}
		var $item = $( this ).closest( '.wumate-trust-item' );
		var $list = $item.closest( '.wumate-trust-list' );
		var frame = wp.media( {
			title: i18n.chooseIcon || 'Choose badge icon',
			button: { text: i18n.useIcon || 'Use this icon' },
			library: { type: 'image' },
			multiple: false
		} );
		frame.on( 'select', function () {
			var att = frame.state().get( 'selection' ).first().toJSON();
			var url = ( att.sizes && att.sizes.thumbnail ) ? att.sizes.thumbnail.url : att.url;
			$item.attr( 'data-icon', att.id );
			$item.find( '.wumate-trust-item__icon' ).empty().append( $( '<img alt="" />' ).attr( 'src', url ) );
			syncList( $list );
		} );
		frame.open();
	} );

	/* Image field ------------------------------------------------------------ */

	$( document ).on( 'click', '.wumate-image-field__pick', function ( e ) {
		e.preventDefault();
		if ( ! window.wp || ! wp.media ) {
			return;
		}
		var $f    = $( this ).closest( '.wumate-image-field' );
		var frame = wp.media( {
			title: i18n.chooseImage || 'Choose image',
			button: { text: i18n.useImage || 'Use this image' },
			library: { type: 'image' },
			multiple: false
		} );
		frame.on( 'select', function () {
			var att = frame.state().get( 'selection' ).first().toJSON();
			var url = ( att.sizes && att.sizes.thumbnail ) ? att.sizes.thumbnail.url : att.url;
			$( '#' + $f.data( 'target' ) ).val( att.id ).trigger( 'change' );
			$f.find( '.wumate-image-field__preview' ).empty().append( $( '<img alt="" />' ).attr( 'src', url ) );
			$f.find( '.wumate-image-field__remove' ).prop( 'hidden', false );
		} );
		frame.open();
	} );

	$( document ).on( 'click', '.wumate-image-field__remove', function ( e ) {
		e.preventDefault();
		var $f = $( this ).closest( '.wumate-image-field' );
		$( '#' + $f.data( 'target' ) ).val( '' ).trigger( 'change' );
		$f.find( '.wumate-image-field__preview' ).empty();
		$( this ).prop( 'hidden', true );
	} );
}( jQuery ) );
