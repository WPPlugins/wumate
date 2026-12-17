/**
 * Wumate — Import / Export tab.
 */
( function ( $ ) {
	'use strict';

	var cfg  = window.WumateTools || {};
	var t    = cfg.i18n || {};
	var file = null; // { name, text }

	function status( which, text, isError ) {
		$( '.wumate-tools__status--' + which ).prop( 'hidden', ! text ).toggleClass( 'is-error', !! isError ).text( text || '' );
	}

	/* Export ------------------------------------------------------------- */

	$( document ).on( 'click', '.wumate-tools__export', function () {
		var $btn = $( this ).prop( 'disabled', true );
		status( 'export', t.exporting );
		$.post( cfg.ajaxUrl, { action: 'wumate_export_settings', nonce: cfg.nonce } )
			.done( function ( resp ) {
				if ( ! resp || ! resp.success ) {
					status( 'export', ( resp && resp.data && resp.data.message ) || t.failed, true );
					return;
				}
				var blob = new Blob( [ JSON.stringify( resp.data.data, null, 2 ) ], { type: 'application/json' } );
				var url  = URL.createObjectURL( blob );
				var a    = document.createElement( 'a' );
				a.href     = url;
				a.download = resp.data.filename || 'wumate-settings.json';
				document.body.appendChild( a );
				a.click();
				a.remove();
				setTimeout( function () { URL.revokeObjectURL( url ); }, 1000 );
				status( 'export', t.exported );
			} )
			.fail( function () { status( 'export', t.failed, true ); } )
			.always( function () { $btn.prop( 'disabled', false ); } );
	} );

	/* Import ------------------------------------------------------------- */

	$( document ).on( 'change', '.wumate-tools__file', function () {
		file = null;
		status( 'import', '' );
		$( '.wumate-tools__import' ).prop( 'disabled', true );
		var f = this.files && this.files[ 0 ];
		if ( ! f ) {
			return;
		}
		var reader = new FileReader();
		reader.onload = function () {
			var text = String( reader.result || '' );
			var data;
			try {
				data = JSON.parse( text );
			} catch ( e ) {
				data = null;
			}
			if ( ! data || 'wumate' !== data.plugin || ! data.settings || 'object' !== typeof data.settings ) {
				status( 'import', t.badFile, true );
				return;
			}
			file = { name: f.name, text: text };
			$( '.wumate-tools__import' ).prop( 'disabled', false );
		};
		reader.readAsText( f );
	} );

	var $modal = function () { return $( '#wumate-import-modal' ); };

	function closeModal() {
		$modal().removeClass( 'is-open' ).attr( 'aria-hidden', 'true' ).hide();
	}

	$( document ).on( 'click', '.wumate-tools__import', function () {
		if ( ! file ) {
			return;
		}
		$modal().find( '.wumate-import-file' ).text( file.name );
		$modal().addClass( 'is-open' ).attr( 'aria-hidden', 'false' ).show();
		$modal().find( '[data-wumate-import-confirm]' ).trigger( 'focus' );
	} );

	$( document ).on( 'click', '[data-wumate-import-cancel]', closeModal );
	$( document ).on( 'keyup', function ( e ) {
		if ( 'Escape' === e.key ) {
			closeModal();
		}
	} );

	$( document ).on( 'click', '[data-wumate-import-confirm]', function () {
		if ( ! file ) {
			return;
		}
		closeModal();
		var $btn = $( '.wumate-tools__import' ).prop( 'disabled', true );
		status( 'import', t.importing );
		$.post( cfg.ajaxUrl, { action: 'wumate_import_settings', nonce: cfg.nonce, file: file.text } )
			.done( function ( resp ) {
				var msg = ( resp && resp.data && resp.data.message ) || t.failed;
				if ( ! resp || ! resp.success ) {
					status( 'import', msg, true );
					$btn.prop( 'disabled', false );
					return;
				}
				status( 'import', msg + ' ' + t.reloading );
				setTimeout( function () { window.location.reload(); }, 1200 );
			} )
			.fail( function () {
				status( 'import', t.failed, true );
				$btn.prop( 'disabled', false );
			} );
	} );
}( jQuery ) );

/* Recommended settings --------------------------------------------------- */
( function ( $ ) {
	'use strict';

	var cfg   = window.WumateTools || {};
	var rec   = window.WumateRecommended || {};
	var modal = function () { return $( '#wumate-recommended-modal' ); };

	function close() {
		modal().removeClass( 'is-open' ).attr( 'aria-hidden', 'true' ).hide();
	}

	function status( text, isError ) {
		$( '.wumate-tools__status--recommended' ).prop( 'hidden', ! text ).toggleClass( 'is-error', !! isError ).text( text || '' );
	}

	$( document ).on( 'click', '.wumate-recommended__apply', function () {
		modal().addClass( 'is-open' ).attr( 'aria-hidden', 'false' ).show();
		modal().find( '[data-wumate-recommended-confirm]' ).trigger( 'focus' );
	} );
	$( document ).on( 'click', '[data-wumate-recommended-cancel]', close );
	$( document ).on( 'keyup', function ( e ) {
		if ( 'Escape' === e.key ) {
			close();
		}
	} );

	$( document ).on( 'click', '[data-wumate-recommended-confirm]', function () {
		close();
		var $btn = $( '.wumate-recommended__apply' ).prop( 'disabled', true );
		status( rec.applying );
		$.post( cfg.ajaxUrl, { action: 'wumate_apply_recommended', nonce: rec.nonce } )
			.done( function ( resp ) {
				if ( resp && resp.success ) {
					status( resp.data.message );
					setTimeout( function () { window.location.reload(); }, 900 );
					return;
				}
				status( ( resp && resp.data && resp.data.message ) || rec.failed, true );
				$btn.prop( 'disabled', false );
			} )
			.fail( function () {
				status( rec.failed, true );
				$btn.prop( 'disabled', false );
			} );
	} );
}( jQuery ) );
