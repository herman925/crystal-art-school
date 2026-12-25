( function ( $ ) {
	'use strict';

	var openFrames = [];

	$( document ).on( 'heartbeat-send', function ( event, data ) {
		if ( casHeroMedia.allowed && data && typeof data === 'object' ) {
			data.cas_hero_media_refresh = 1;
		}
	} );

	$( document ).on( 'heartbeat-tick', function ( event, data ) {
		if ( ! data || typeof data.cas_hero_media_nonce !== 'string' || ! data.cas_hero_media_nonce ) {
			return;
		}
		casHeroMedia.nonce = data.cas_hero_media_nonce;
		openFrames.forEach( function ( frame ) {
			var state = frame && frame.state && frame.state();
			var library = state && state.get && state.get( 'library' );
			if ( library && library.props && typeof library.props.set === 'function' ) {
				library.props.set( 'cas_hero_media', casHeroMedia.nonce );
			}
		} );
	} );

	$( document ).on( 'click', '.cas-hero-image-choose', function () {
		var slot = $( this ).closest( '.cas-hero-image-slot' );
		var frame = slot.data( 'casHeroFrame' );
		if ( ! casHeroMedia.allowed || ! window.wp || ! wp.media ) {
			return;
		}
		if ( ! frame ) {
			frame = wp.media( {
				title: 'Choose a public site image',
				library: { type: 'image', cas_hero_media: casHeroMedia.nonce },
				button: { text: 'Use this image' },
				multiple: false
			} );
			openFrames.push( frame );
			// The nonce-filtered native query does not observe uploads; recheck completed images on the server.
			if ( wp.Uploader && wp.Uploader.queue ) {
				wp.Uploader.queue.on( 'change:uploading', function ( attachment ) {
					if ( attachment.get( 'uploading' ) || attachment.get( 'type' ) !== 'image' || ! frame.$el.is( ':visible' ) ) {
						return;
					}
					var library = frame.state().get( 'library' );
					library.props.set( 'cas_hero_refresh', Date.now() );
					library.more().done( function () {
						if ( ! frame.$el.is( ':visible' ) ) { return; }
						var approved = library.get( attachment.id );
						frame.state().get( 'selection' ).reset( approved ? [ approved ] : [] );
						slot.find( '.cas-hero-media-error' ).prop( 'hidden', !! approved );
					} ).fail( function () {
						slot.find( '.cas-hero-media-error' ).prop( 'hidden', false );
					} );
				} );
			}
			frame.on( 'select', function () {
				var selected = frame.state().get( 'selection' ).first();
				var image = selected && selected.toJSON();
				var valid = image && image.type === 'image' && typeof image.url === 'string' && image.url.trim() !== '';
				if ( valid ) {
					try {
						var url = new URL( image.url, window.location.href );
						valid = ( url.protocol === 'https:' || url.protocol === 'http:' ) && ! url.searchParams.has( casHeroMedia.privateQuery );
					} catch ( error ) {
						valid = false;
					}
				}
				if ( ! valid ) {
					slot.find( '.cas-hero-media-error' ).prop( 'hidden', false );
					return;
				}
				slot.find( 'input[type=hidden]' ).val( image.url );
				slot.find( '.cas-hero-image-preview' ).empty().append(
					$( '<img>', { src: image.url, alt: '' } )
				);
				slot.find( '.cas-hero-image-choose' ).text( 'Replace Image' ).attr( 'aria-label', 'Replace Image for ' + slot.data( 'casLabel' ) );
				slot.find( '.cas-hero-media-error' ).prop( 'hidden', true );
				if ( window.casRefreshImageFrame ) { window.casRefreshImageFrame( slot[0] ); }
			} );
			slot.data( 'casHeroFrame', frame );
		}
		frame.open();
	} );

	$( document ).on( 'click', '.cas-hero-image-clear', function () {
		var slot = $( this ).closest( '.cas-hero-image-slot' );
		slot.find( 'input[type=hidden]' ).val( '' );
		var fallback = slot.data( 'casFallback' ) || '';
		slot.find( '.cas-hero-image-preview' ).empty();
		if ( fallback ) {
			slot.find( '.cas-hero-image-preview' ).append(
				$( '<img>', { src: fallback, alt: '' } )
			);
		}
		slot.find( '.cas-hero-image-choose' ).text( 'Choose Image' ).attr( 'aria-label', 'Choose Image for ' + slot.data( 'casLabel' ) );
		slot.find( '.cas-hero-media-error' ).prop( 'hidden', true );
		if ( window.casRefreshImageFrame ) { window.casRefreshImageFrame( slot[0] ); }
	} );
} )( jQuery );
