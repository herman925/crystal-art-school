/* Moving rows and collecting picks for the two About photograph strips.
   No framework: the reorder is a swap of two list items plus a rebuild of the hidden order
   field, and the picker is wp.media. Everything degrades to "reload and the saved order
   applies" if the script does not run. */
( function () {
	'use strict';

	var list = document.querySelector( '.cas-photo-list' );
	var order = document.querySelector( 'input[name="cas_photos_order"]' );
	var form = document.querySelector( '.cas-photos-form' );
	var capacity = form && form.querySelector( '[data-cas-active-limit]' );
	var cropDialog = document.querySelector( '.cas-about-crop' );
	var defaultCrop = [50, 75, 1];

	function syncCapacity() {
		if ( ! capacity ) { return true; }
		var active = chosen.length;
		form.querySelectorAll( '[data-cas-photo]' ).forEach( function ( row ) {
			if ( Number( row.dataset.attachment ) && ! row.querySelector( '.cas-photo-remove input' ).checked ) { active++; }
		} );
		var limit = Number( capacity.dataset.casActiveLimit );
		var message = active + ' of ' + limit + ' active photographs after saving.';
		if ( active > limit ) { message += ' Mark a photograph for removal or remove a new selection before saving.'; }
		if ( capacity.textContent !== message ) { capacity.textContent = message; }
		return active <= limit;
	}

	function syncOrder() {
		if ( ! list || ! order ) { return; }
		var ids = [];
		Array.prototype.forEach.call( list.querySelectorAll( '[data-cas-photo]' ), function ( row ) {
			ids.push( row.getAttribute( 'data-cas-photo' ) );
		} );
		order.value = ids.join( ',' );
		syncButtons();
	}

	/* First row cannot go up, last cannot go down, and that has to stay true after a move. */
	function syncButtons() {
		if ( ! list ) { return; }
		var rows = list.querySelectorAll( '[data-cas-photo]' );
		Array.prototype.forEach.call( rows, function ( row, index ) {
			var up = row.querySelector( '.cas-photo-up' );
			var down = row.querySelector( '.cas-photo-down' );
			if ( up ) { up.disabled = index === 0; }
			if ( down ) { down.disabled = index === rows.length - 1; }
		} );
	}

	function move( row, direction ) {
		if ( ! list || ! row ) { return; }
		var sibling = direction < 0 ? row.previousElementSibling : row.nextElementSibling;
		if ( ! sibling || ! sibling.hasAttribute( 'data-cas-photo' ) ) { return; }
		if ( direction < 0 ) {
			list.insertBefore( row, sibling );
		} else {
			list.insertBefore( sibling, row );
		}
		syncOrder();
		var button = row.querySelector( direction < 0 ? '.cas-photo-up' : '.cas-photo-down' );
		if ( button && ! button.disabled ) { button.focus(); }
	}

	if ( list ) {
		list.addEventListener( 'click', function ( event ) {
			var button = event.target.closest( '.cas-photo-up, .cas-photo-down' );
			if ( ! button ) { return; }
			event.preventDefault();
			move( button.closest( '[data-cas-photo]' ), button.classList.contains( 'cas-photo-up' ) ? -1 : 1 );
		} );
	}

	/* A row marked Remove is still in the list and still in the order field; the server
	   decides what that means. This only reflects the choice back to the reader. */
	document.addEventListener( 'change', function ( event ) {
		var box = event.target;
		if ( ! box.matches || ! box.matches( '.cas-photo-remove input[type=checkbox]' ) ) { return; }
		var row = box.closest( '[data-cas-photo]' );
		var state = row && row.querySelector( '.cas-photo-state' );
		if ( ! row || ! state ) { return; }
		row.setAttribute( 'data-cas-removed', box.checked ? '1' : '0' );
		if ( Number( row.dataset.attachment ) ) {
			state.textContent = box.checked
				? ( window.casAboutPhotos && casAboutPhotos.removedText ) || 'Removed — not shown on About'
				: ( window.casAboutPhotos && casAboutPhotos.shownText ) || 'Shown on About';
		}
		syncCapacity();
	} );

	/* ---- the picker ------------------------------------------------------- */
	var addField = document.getElementById( 'cas-photo-add' );
	var picks = document.getElementById( 'cas-photo-picks' );
	var choose = document.querySelector( '.cas-photo-choose' );
	var clearAdd = document.querySelector( '.cas-photo-clear-add' );
	var pickerNote = document.querySelector( '[data-cas-photo-picker-note]' );
	var frame = null;
	var chosen = [];

	function paintCrop( image, crop ) {
		var [x, y, zoom] = crop;
		var position = x + '% ' + y + '%';
		image.style.objectPosition = position;
		image.style.transformOrigin = position;
		image.style.scale = zoom;
	}

	function readCrop( value ) {
		return value ? value.split( ',' ).map( Number ) : defaultCrop.slice();
	}

	if ( cropDialog && typeof cropDialog.showModal === 'function' ) {
		var preview = cropDialog.querySelector( '.cas-crop-viewport' );
		var image = preview.querySelector( 'img' );
		var device = cropDialog.querySelector( 'select' );
		var axes = Array.from( cropDialog.querySelectorAll( '[data-crop-axis]' ) );
		var use = cropDialog.querySelector( '[data-crop-use]' );
		var status = cropDialog.querySelector( '[data-crop-status]' );
		var editRow, crop, drag;

		function draw() {
			paintCrop( image, crop );
			axes.forEach( function ( control, index ) {
				control.value = crop[index];
				var display = index === 2 ? crop[index].toFixed( 2 ) + '×' : Math.round( crop[index] ) + '%';
				control.nextElementSibling.textContent = display;
				control.setAttribute( 'aria-valuetext', display );
			} );
		}

		function imageReady( error ) {
			use.disabled = error;
			status.hidden = ! error;
			status.textContent = error ? 'The image could not be loaded. Cancel and choose another image.' : '';
			if ( ! error ) { image.hidden = false; }
		}

		form.querySelectorAll( '.cas-photo-reposition' ).forEach( function ( button ) { button.hidden = false; } );
		form.addEventListener( 'click', function ( event ) {
			var button = event.target.closest( '.cas-photo-reposition' );
			if ( ! button ) { return; }
			editRow = button.closest( 'li' );
			crop = readCrop( editRow.querySelector( '[data-cas-crop-value]' ).value );
			use.disabled = true;
			status.hidden = true;
			image.hidden = true;
			image.src = button.dataset.cropSource;
			preview.dataset.device = device.value;
			draw();
			cropDialog.showModal();
			if ( image.complete ) { imageReady( ! image.naturalWidth ); }
		} );
		image.addEventListener( 'load', function () { imageReady( false ); } );
		image.addEventListener( 'error', function () { imageReady( true ); } );
		device.addEventListener( 'change', function () { preview.dataset.device = device.value; } );
		axes.forEach( function ( control, index ) {
			control.addEventListener( 'input', function () {
				crop[index] = Number( control.value );
				draw();
			} );
		} );
		cropDialog.querySelector( '[data-crop-default]' ).addEventListener( 'click', function () {
			crop = defaultCrop.slice();
			draw();
		} );

		preview.addEventListener( 'pointerdown', function ( event ) {
			if ( use.disabled || event.button !== 0 || ! event.isPrimary ) { return; }
			var width = preview.clientWidth;
			var height = preview.clientHeight;
			var cover = Math.max( width / image.naturalWidth, height / image.naturalHeight ) * crop[2];
			drag = {
				id: event.pointerId, x: event.clientX, y: event.clientY, crop: crop.slice(),
				overflowX: image.naturalWidth * cover - width,
				overflowY: image.naturalHeight * cover - height
			};
			preview.setPointerCapture( drag.id );
		} );
		preview.addEventListener( 'pointermove', function ( event ) {
			if ( ! drag || drag.id !== event.pointerId ) { return; }
			[drag.overflowX, drag.overflowY].forEach( function ( overflow, index ) {
				if ( overflow < 0.01 ) { return; }
				var movement = index === 0 ? event.clientX - drag.x : event.clientY - drag.y;
				crop[index] = Math.max( 0, Math.min( 100, drag.crop[index] - movement / overflow * 100 ) );
			} );
			draw();
		} );
		['pointerup', 'pointercancel', 'lostpointercapture'].forEach( function ( type ) {
			preview.addEventListener( type, function ( event ) {
				if ( drag && drag.id === event.pointerId ) { drag = null; }
			} );
		} );
		cropDialog.addEventListener( 'close', function () { drag = null; } );
		use.addEventListener( 'click', function () {
			if ( use.disabled ) { return; }
			var rounded = crop.map( function ( value ) { return Number( value.toFixed( 2 ) ); } );
			var value = rounded.every( function ( number, index ) { return number === defaultCrop[index]; } ) ? '' : rounded.join( ',' );
			editRow.querySelector( '[data-cas-crop-value]' ).value = value;
			paintCrop( editRow.querySelector( 'img' ), rounded );
			var pick = chosen.find( function ( item ) { return item.id === Number( editRow.dataset.pickAttachment ); } );
			if ( pick ) { pick.crop = value; }
			cropDialog.close();
		} );
	}

	function renderPicks() {
		if ( ! picks || ! addField ) { return; }
		picks.innerHTML = '';
		chosen.forEach( function ( item ) {
			var li = document.createElement( 'li' );
			li.dataset.pickAttachment = item.id;
			var thumb = document.createElement( 'span' );
			thumb.className = 'cas-photo-pick-thumb';
			var img = document.createElement( 'img' );
			img.src = item.thumb;
			img.alt = '';
			img.loading = 'lazy';
			paintCrop( img, readCrop( item.crop ) );
			thumb.appendChild( img );
			var text = document.createElement( 'span' );
			text.textContent = item.title || ( 'Photograph ' + item.id );
			var drop = document.createElement( 'button' );
			drop.type = 'button';
			drop.className = 'button-link cas-photo-unpick';
			drop.textContent = 'Remove from this batch';
			drop.addEventListener( 'click', function () {
				chosen = chosen.filter( function ( other ) { return other.id !== item.id; } );
				renderPicks();
			} );
			li.appendChild( thumb );
			li.appendChild( text );
			if ( cropDialog && typeof cropDialog.showModal === 'function' ) {
				var hidden = document.createElement( 'input' );
				hidden.type = 'hidden';
				hidden.name = 'cas_photo_add_crop[' + item.id + ']';
				hidden.value = item.crop;
				hidden.dataset.casCropValue = '';
				var reposition = document.createElement( 'button' );
				reposition.type = 'button';
				reposition.className = 'button cas-photo-reposition';
				reposition.textContent = 'Reposition';
				reposition.setAttribute( 'aria-label', 'Reposition ' + text.textContent );
				reposition.dataset.cropSource = item.source;
				li.appendChild( hidden );
				li.appendChild( reposition );
			}
			li.appendChild( drop );
			picks.appendChild( li );
		} );
		addField.value = chosen.map( function ( item ) { return item.id; } ).join( ',' );
		if ( clearAdd ) { clearAdd.hidden = chosen.length === 0; }
		syncCapacity();
	}

	if ( choose && addField && picks && window.wp && wp.media ) {
		if ( window.jQuery ) {
			window.jQuery( document ).on( 'heartbeat-send', function ( event, data ) {
				if ( window.casAboutPhotos && casAboutPhotos.mediaNonce && data && typeof data === 'object' ) {
					data.cas_hero_media_refresh = 1;
				}
			} );
			window.jQuery( document ).on( 'heartbeat-tick', function ( event, data ) {
				if ( ! data || typeof data.cas_hero_media_nonce !== 'string' || ! data.cas_hero_media_nonce ) {
					return;
				}
				if ( window.casAboutPhotos ) {
					casAboutPhotos.mediaNonce = data.cas_hero_media_nonce;
				}
				var state = frame && frame.state && frame.state();
				var lib = state && state.get && state.get( 'library' );
				if ( lib && lib.props && typeof lib.props.set === 'function' ) {
					lib.props.set( 'cas_hero_media', data.cas_hero_media_nonce );
				}
			} );
		}
		choose.addEventListener( 'click', function () {
			if ( ! frame ) {
				var library = { type: 'image' };
				if ( window.casAboutPhotos && casAboutPhotos.mediaNonce ) {
					library.cas_hero_media = casAboutPhotos.mediaNonce;
				}
				frame = wp.media( {
					title: 'Choose photographs for this strip',
					library: library,
					button: { text: 'Add these photographs' },
					multiple: 'add'
				} );
				frame.on( 'select', function () {
					var selection = frame.state().get( 'selection' );
					var alreadyListed = false;
					var privateQuery = ( window.casAboutPhotos && casAboutPhotos.privateQuery ) || 'cas_private_file';
					selection.each( function ( attachment ) {
						var data = attachment.toJSON();
						if ( ! data || data.type !== 'image' || typeof data.url !== 'string' || ! data.url ) { return; }
						try {
							var parsed = new URL( data.url, window.location.href );
							if ( parsed.searchParams.has( privateQuery ) ) { return; }
						} catch ( error ) {
							return;
						}
						var id = Number( data.id );
						if ( ! Number.isSafeInteger( id ) || id < 1 ) { return; }
						if ( form.querySelector( '[data-attachment="' + id + '"]' ) ) { alreadyListed = true; return; }
						if ( chosen.some( function ( item ) { return item.id === id; } ) ) { return; }
						var sizes = data.sizes || {};
						var thumb = ( sizes.thumbnail && sizes.thumbnail.url ) || ( sizes.medium && sizes.medium.url ) || data.url;
						var source = ( sizes.large && sizes.large.url ) || data.url;
						chosen.push( { id: id, thumb: thumb, source: source, title: data.title || '', crop: '' } );
					} );
					if ( pickerNote ) {
						pickerNote.hidden = ! alreadyListed;
						pickerNote.textContent = alreadyListed ? 'A selected photograph is already listed. Untick Remove on its row to bring it back.' : '';
					}
					renderPicks();
				} );
			}
			frame.open();
		} );
	} else if ( choose ) {
		choose.disabled = true;
		choose.textContent = 'Choosing photographs is unavailable for this account';
	}

	if ( clearAdd ) {
		clearAdd.addEventListener( 'click', function () {
			chosen = [];
			renderPicks();
		} );
	}

	if ( capacity ) {
		form.addEventListener( 'submit', function ( event ) {
			if ( syncCapacity() ) { return; }
			event.preventDefault();
			capacity.focus();
		} );
	}

	syncButtons();
	syncOrder();
	syncCapacity();
} )();
