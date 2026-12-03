/* Block-editor meta boxes are sent as FormData, so native form validation does not run. */
(function ( hooks ) {
	'use strict';

	var decimal = /^[0-9]{1,6}(?:\.[0-9]{1,2})?$/;
	var errorId = 'cas-artwork-sale-error';
	var regularId = 'cas-artwork-price';
	var saleId = 'cas-artwork-sale-price';

	function setError( field, help, invalid ) {
		field.setAttribute( 'aria-describedby', help + ( invalid ? ' ' + errorId : '' ) );
		if ( invalid ) { field.setAttribute( 'aria-invalid', 'true' ); }
		else { field.removeAttribute( 'aria-invalid' ); }
	}

	// Match cas_clean_artwork_price(): ignore ASCII space and U+0009–U+000D only.
	function trimPrice( value ) {
		return value.replace( /^[\x09-\x0D ]+|[\x09-\x0D ]+$/g, '' );
	}

	function validate() {
		var regular = document.getElementById( regularId );
		var sale = document.getElementById( saleId );
		var toggle = document.getElementById( 'cas-artwork-on-sale' );
		var feedback = document.getElementById( errorId );
		if ( ! regular || ! sale || ! toggle || ! feedback ) { return ''; }

		var amount = trimPrice( sale.value );
		var regularAmount = trimPrice( regular.value );
		var regularInvalid = regular.validity.badInput || ( regularAmount !== '' && ! decimal.test( regularAmount ) && ( toggle.checked || regular.value !== regular.defaultValue ) );
		var positive = decimal.test( amount ) && Number( amount ) > 0;
		var saleInvalid = ! regularInvalid && ( toggle.checked ? ! positive || Number( amount ) >= Number( regularAmount ) : amount !== '' && ! positive );
		var field = regularInvalid ? regular : saleInvalid ? sale : null;
		var error = regularInvalid ? feedback.dataset.regularError : saleInvalid ? feedback.dataset.error : '';
		setError( regular, 'cas-artwork-regular-help', regularInvalid );
		setError( sale, 'cas-artwork-sale-help', saleInvalid );
		feedback.textContent = error;
		if ( field && field.getClientRects().length ) { field.focus(); }
		return error;
	}

	hooks.addFilter( 'cas.artworkPublishNowError', 'cas/artwork-sale', function ( error ) {
		var result = error || validate();
		if ( ! result ) { wp.data.dispatch( 'core/notices' ).removeNotice( 'cas-artwork-publish-now' ); }
		return result;
	} );

	hooks.addFilter( 'editor.preSavePost', 'cas/artwork-sale', function ( edits, options ) {
		if ( options && options.isAutosave ) { return edits; }
		var error = validate();
		if ( error ) { throw new Error( error ); }
		return edits;
	} );

	document.addEventListener( 'input', function ( event ) {
		if ( ! [ regularId, saleId, 'cas-artwork-on-sale' ].includes( event.target.id ) ) { return; }
		var regular = document.getElementById( regularId );
		var sale = document.getElementById( saleId );
		var feedback = document.getElementById( errorId );
		if ( regular && sale && feedback ) {
			setError( regular, 'cas-artwork-regular-help', false );
			setError( sale, 'cas-artwork-sale-help', false );
			feedback.textContent = '';
		}
	} );
}( wp.hooks ));
