/**
 * Media picker for the erf-seo settings page. Each .erf-seo-media group holds a
 * preview, Choose/Remove buttons, and a hidden input that stores the chosen
 * attachment ID. Loaded only on the settings screen.
 */
( function ( $ ) {
	'use strict';

	$( function () {
		$( '.erf-seo-media' ).each( function () {
			var $group   = $( this );
			var $input   = $group.find( 'input[type=hidden]' );
			var $preview = $group.find( '.erf-seo-media-preview' );
			var $clear   = $group.find( '.erf-seo-media-clear' );
			var frame;

			$group.on( 'click', '.erf-seo-media-pick', function ( e ) {
				e.preventDefault();
				if ( frame ) { frame.open(); return; }
				frame = wp.media( { library: { type: 'image' }, multiple: false } );
				frame.on( 'select', function () {
					var att = frame.state().get( 'selection' ).first().toJSON();
					var url = ( att.sizes && att.sizes.medium ) ? att.sizes.medium.url : att.url;
					$input.val( att.id );
					$preview.html( '<img alt="" style="width:100%;height:100%;object-fit:cover">' );
					$preview.find( 'img' ).attr( 'src', url );
					$clear.show();
				} );
				frame.open();
			} );

			$group.on( 'click', '.erf-seo-media-clear', function ( e ) {
				e.preventDefault();
				$input.val( '' );
				$preview.empty();
				$clear.hide();
			} );
		} );
	} );

}( jQuery ) );
