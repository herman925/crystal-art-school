/* The five picture slots on the course screen.
   One wp.media frame per slot, kept between openings so it reopens on the
   library the person was last looking at rather than back at Upload. */
( function ( $ ) {
	'use strict';

	var openFrames = [];

	$( document ).on( 'heartbeat-send', function ( event, data ) {
		if ( window.casCoursePhotosAdmin && casCoursePhotosAdmin.mediaNonce && data && typeof data === 'object' ) {
			data.cas_hero_media_refresh = 1;
		}
	} );

	$( document ).on( 'heartbeat-tick', function ( event, data ) {
		if ( ! data || typeof data.cas_hero_media_nonce !== 'string' || ! data.cas_hero_media_nonce ) {
			return;
		}
		if ( window.casCoursePhotosAdmin ) {
			casCoursePhotosAdmin.mediaNonce = data.cas_hero_media_nonce;
		}
		openFrames.forEach( function ( frame ) {
			var state = frame && frame.state && frame.state();
			var library = state && state.get && state.get( 'library' );
			if ( library && library.props && typeof library.props.set === 'function' ) {
				library.props.set( 'cas_hero_media', data.cas_hero_media_nonce );
			}
		} );
	} );

	$( document ).on( 'click', '.cas-photo-choose', function () {
		var slot = $( this ).closest( '.cas-photo-slot' );
		var frame = slot.data( 'casFrame' );

		if ( ! frame ) {
			var library = { type: 'image' };
			if ( window.casCoursePhotosAdmin && casCoursePhotosAdmin.mediaNonce ) {
				library.cas_hero_media = casCoursePhotosAdmin.mediaNonce;
			}
			frame = wp.media( {
				title: 'Choose ' + slot.find( 'strong' ).text().toLowerCase(),
				library: library,
				button: { text: 'Use this picture' },
				multiple: false,
			} );
			openFrames.push( frame );

			frame.on( 'select', function () {
				var att = frame.state().get( 'selection' ).first().toJSON();
				var privateQuery = ( window.casCoursePhotosAdmin && casCoursePhotosAdmin.privateQuery ) || 'cas_private_file';
				if ( ! att || att.type !== 'image' || typeof att.url !== 'string' || ! att.url ) {
					return;
				}
				try {
					var parsed = new URL( att.url, window.location.href );
					if ( parsed.searchParams.has( privateQuery ) ) {
						return;
					}
				} catch ( error ) {
					return;
				}
				/* The medium size is what the preview box is drawn at; a library item
				   small enough never to have been resized only has the original. */
				var src = ( att.sizes && att.sizes.medium ) ? att.sizes.medium.url : att.url;

				slot.find( 'input[type=hidden]' ).val( att.id );
				slot.find( '.cas-photo-preview' ).html(
					$( '<img>', { src: src, alt: '' } ).css( {
						maxWidth: '100%',
						height: 'auto',
						display: 'block',
						borderRadius: '4px',
					} )
				);
				slot.find( '.cas-photo-choose' ).text( 'Replace' );
				slot.find( '.cas-photo-clear' ).show();
			} );

			slot.data( 'casFrame', frame );
		}

		frame.open();
	} );

	$( document ).on( 'click', '.cas-photo-clear', function () {
		var slot = $( this ).closest( '.cas-photo-slot' );

		slot.find( 'input[type=hidden]' ).val( '' );
		slot.find( '.cas-photo-preview' ).empty();
		slot.find( '.cas-photo-choose' ).text( 'Choose picture' );
		$( this ).hide();
	} );
} )( jQuery );
