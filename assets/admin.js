/**
 * Erf SEO admin box: media picker, character counters, and a live snippet
 * preview that falls back to the current post title / excerpt when the SEO
 * fields are empty. Vanilla jQuery, loaded only on the edit screen.
 */
( function ( $ ) {
	'use strict';

	var cfg = window.ErfSeo || { siteName: '', titleFormat: '%title% · %sitename%', chooseTitle: '', chooseButton: '' };

	$( function () {
		var $box = $( '.erf-seo-box' );
		if ( ! $box.length ) { return; }

		var $title = $( '#erf_seo_title' );
		var $desc  = $( '#erf_seo_desc' );

		var $pTitle = $box.find( '.erf-seo-preview-title' );
		var $pDesc  = $box.find( '.erf-seo-preview-desc' );

		/* ---- live post title, from either editor ------------------------ */
		function currentPostTitle() {
			// Classic editor
			var classic = document.getElementById( 'title' );
			if ( classic && classic.value ) { return classic.value; }
			// Block editor
			if ( window.wp && wp.data && wp.data.select( 'core/editor' ) ) {
				var t = wp.data.select( 'core/editor' ).getEditedPostAttribute( 'title' );
				if ( t ) { return t; }
			}
			return '';
		}

		function formattedFallbackTitle() {
			var t = currentPostTitle() || '';
			return cfg.titleFormat
				.replace( '%title%', t )
				.replace( '%sitename%', cfg.siteName )
				.trim();
		}

		/* ---- snippet preview -------------------------------------------- */
		function renderPreview() {
			var titleVal = ( $title.val() || '' ).trim();
			var descVal  = ( $desc.val() || '' ).trim();

			var shownTitle = titleVal || formattedFallbackTitle();
			$pTitle.text( shownTitle || $pTitle.attr( 'data-empty' ) );
			$pTitle.toggleClass( 'is-empty', ! shownTitle );

			$pDesc.text( descVal || $pDesc.attr( 'data-empty' ) );
			$pDesc.toggleClass( 'is-empty', ! descVal );
		}

		/* ---- character counters ----------------------------------------- */
		function count( $field ) {
			var $c = $box.find( '.erf-seo-count[data-for="' + $field.attr( 'id' ) + '"]' );
			if ( ! $c.length ) { return; }
			var len   = ( $field.val() || '' ).length;
			var ideal = parseInt( $c.attr( 'data-ideal' ), 10 ) || 0;
			$c.text( len + ( ideal ? ' / ' + ideal : '' ) );
			$c.toggleClass( 'over', ideal && len > ideal );
		}

		function refresh() {
			renderPreview();
			count( $title );
			count( $desc );
		}

		$title.on( 'input', refresh );
		$desc.on( 'input', refresh );

		// keep the preview honest as the post title changes in either editor
		$( document ).on( 'input', '#title', refresh );
		if ( window.wp && wp.data && wp.data.subscribe ) {
			var last = '';
			wp.data.subscribe( function () {
				var t = currentPostTitle();
				if ( t !== last ) { last = t; refresh(); }
			} );
		}

		/* ---- media picker ----------------------------------------------- */
		var frame;
		var $input   = $( '#erf_seo_og_image' );
		var $preview = $box.find( '.erf-seo-media-preview' );
		var $clear   = $box.find( '.erf-seo-media-clear' );

		$box.on( 'click', '.erf-seo-media-pick', function ( e ) {
			e.preventDefault();
			if ( frame ) { frame.open(); return; }
			frame = wp.media( {
				title: cfg.chooseTitle,
				button: { text: cfg.chooseButton },
				library: { type: 'image' },
				multiple: false
			} );
			frame.on( 'select', function () {
				var att = frame.state().get( 'selection' ).first().toJSON();
				$input.val( att.id );
				var url = ( att.sizes && att.sizes.medium ) ? att.sizes.medium.url : att.url;
				$preview.addClass( 'has-image' ).html( '<img src="" alt="">' );
				$preview.find( 'img' ).attr( 'src', url );
				$clear.show();
			} );
			frame.open();
		} );

		$box.on( 'click', '.erf-seo-media-clear', function ( e ) {
			e.preventDefault();
			$input.val( '' );
			$preview.removeClass( 'has-image' ).empty();
			$clear.hide();
		} );

		refresh();
	} );

}( jQuery ) );
