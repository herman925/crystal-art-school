/* Gutenberg collects the meta-box FormData without native form validation.
   Report invalid Size edits without interfering with the rest of the post save. */
wp.domReady( function () {
	'use strict';

	const group = document.getElementById( 'cas-artwork-size-fields' );
	if ( ! group ) { return; }

	const width = group.querySelector( '#cas-artwork-width' );
	const height = group.querySelector( '#cas-artwork-height' );
	const clear = group.querySelector( '[name="cas_artwork_size_clear"]' );
	const error = group.querySelector( '#cas-artwork-size-error' );
	const fields = [ width, height ];
	let edited = false;

	function validate( saving ) {
		const empty = fields.map( ( field ) => field.value === '' && ! field.validity.badInput );
		const invalid = fields.map( ( field, i ) => ! empty[i] && (
			field.validity.badInput || ! /^(?:[0-9]+(?:\.[0-9]+)?|\.[0-9]+)$/.test( field.value ) ||
			! Number.isFinite( field.valueAsNumber ) || field.valueAsNumber <= 0
		) );
		let message = '';

		if ( invalid.some( Boolean ) ) {
			const dimension = invalid.every( Boolean ) ? 'width and height' : invalid[0] ? 'width' : 'height';
			message = `For ${dimension}, enter a number greater than zero (for example, 30.5).`;
		} else if ( empty[0] !== empty[1] ) {
			invalid[0] = empty[0];
			invalid[1] = empty[1];
			message = 'Enter both width and height, or leave both empty.';
		}

		fields.forEach( ( field, i ) => {
			if ( invalid[i] ) { field.setAttribute( 'aria-invalid', 'true' ); }
			else { field.removeAttribute( 'aria-invalid' ); }
			field.setAttribute( 'aria-describedby', 'cas-artwork-size-help' + ( invalid[i] ? ' cas-artwork-size-error' : '' ) );
		} );
		error.textContent = message && saving ? `Size was not saved. ${message}` : message;
		clear.value = edited && empty.every( Boolean ) ? '1' : '';
		return ! message;
	}

	fields.forEach( ( field ) => {
		field.addEventListener( 'input', () => {
			edited = true;
			if ( error.textContent ) {
				error.textContent = '';
				fields.forEach( ( input ) => {
					input.removeAttribute( 'aria-invalid' );
					input.setAttribute( 'aria-describedby', 'cas-artwork-size-help' );
				} );
			}
		} );
		field.addEventListener( 'invalid', () => validate( true ) );
	} );
	group.addEventListener( 'focusout', ( event ) => {
		if ( edited && ! group.contains( event.relatedTarget ) ) { validate( false ); }
	} );
	// The form may move when the editor opens the sidebar, but FormData bubbles.
	document.addEventListener( 'formdata', ( event ) => {
		if ( event.target !== width.form ) { return; }
		if ( edited && validate( true ) ) {
			event.formData.set( clear.name, clear.value );
		} else {
			[ width, height, clear ].forEach( ( field ) => event.formData.delete( field.name ) );
		}
	} );
} );
