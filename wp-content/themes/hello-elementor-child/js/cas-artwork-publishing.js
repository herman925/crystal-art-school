/**
 * Artwork publishing: no "Schedule" button that publishes, and an explicit Publish now.
 *
 * With Scheduled removed from the Status menu, the only route left to status "future" on
 * a draft artwork is the editor's own derivation: when the edited date is in the future,
 * the button reads "Schedule" and the pre-publish panel promises "Your work will be
 * published at the specified date and time." That promise cannot be kept for artwork —
 * scheduling is not available — so the button must not quietly publish instead.
 *
 * This script does not try to relabel core's button, and does not convert its request.
 * WordPress exposes no supported way to rename that button for one post type, and
 * rewriting core's DOM text would be a fragile unsupported patch; converting the request
 * would make a button labelled Schedule quietly publish, which is exactly the complaint.
 * It uses two documented extension points instead:
 *
 *  - `PluginPostStatusInfo` — a permanent inline notice in the Status panel saying that
 *    scheduling is unavailable and that Publish now is the way to publish.
 *  - `PluginPrePublishPanel` — a genuinely explicit "Publish now" button. It sets the
 *    status to publish and saves; the server pins the date to the current time. This is
 *    the only artwork action that publishes a future-dated draft, and it is labelled as
 *    such.
 *
 * Pressing "Schedule" therefore sends status=future, which the server refuses with a
 * clear message; the draft and its edits stay in the editor and can still be saved with
 * Save Draft. Nothing is silently published and nothing is silently unscheduled.
 *
 * Neither slot is a security boundary. The server guards in inc/cas-artwork-publishing.php
 * hold whatever this script does, dispatch, or fail to load.
 */
( function ( hooks, editor, element, i18n ) {
	'use strict';

	if ( ! hooks || ! editor || ! element ) {
		return;
	}

	var POST_TYPE = 'cas_artwork';
	var __ = i18n && i18n.__ ? i18n.__ : function ( text ) { return text; };
	var el = element.createElement;

	function isArtwork() {
		var select = wp.data && wp.data.select ? wp.data.select( 'core/editor' ) : null;
		return !! ( select && select.getCurrentPostType && select.getCurrentPostType() === POST_TYPE );
	}

	/** A draft the editor would otherwise schedule, judged the way core judges it. */
	function isFutureDatedDraft( select ) {
		if ( ! select || ! select.getEditedPostAttribute ) {
			return false;
		}
		var status = select.getEditedPostAttribute( 'status' );
		var date = select.getEditedPostAttribute( 'date' );
		if ( ! date || ( status !== 'draft' && status !== 'auto-draft' ) ) {
			return false;
		}
		// Core derives "Scheduled" with one minute of clock skew; match it exactly.
		return new Date( date ).getTime() - new Date().getTime() > 60000;
	}

	function publishNow() {
		// Check sale details before changing draft status, which would hide this action.
		var error = hooks.applyFilters( 'cas.artworkPublishNowError', '' );
		if ( error ) {
			wp.data.dispatch( 'core/notices' ).createErrorNotice( error, { id: 'cas-artwork-publish-now' } );
			return;
		}
		var dispatch = wp.data.dispatch( 'core/editor' );
		// The future date stays in the payload; the server pins it to now when the
		// requested status is publish. That keeps the conversion in one tested place.
		dispatch.editPost( { status: 'publish' } );
		dispatch.savePost();
	}

	function Notice() {
		var futureDated;
		try {
			futureDated = isArtwork() && isFutureDatedDraft( wp.data.select( 'core/editor' ) );
		} catch ( error ) {
			return null;
		}
		if ( ! futureDated ) {
			return null;
		}
		return el(
			editor.PluginPostStatusInfo,
			{ className: 'cas-artwork-publish-notice' },
			el(
				'span',
				{ role: 'status' },
				__( 'Scheduling is not available for artwork. Use Publish now, or Save Draft to keep working.' )
			)
		);
	}

	function PublishNowPanel() {
		var futureDated;
		try {
			futureDated = isArtwork() && isFutureDatedDraft( wp.data.select( 'core/editor' ) );
		} catch ( error ) {
			return null;
		}
		if ( ! futureDated ) {
			return null;
		}
		return el(
			editor.PluginPrePublishPanel,
			{ title: __( 'Publish now' ), initialOpen: true },
			el( 'p', null, __( 'This artwork will be published immediately. The chosen date is not used.' ) ),
			el(
				'button',
				{
					type: 'button',
					className: 'components-button is-primary',
					onClick: publishNow
				},
				__( 'Publish now' )
			)
		);
	}

	function register() {
		wp.plugins.registerPlugin( 'cas-artwork-publishing', { render: function () {
			return el( element.Fragment, null, el( Notice ), el( PublishNowPanel ) );
		} } );
	}

	if ( wp.plugins && wp.plugins.registerPlugin ) {
		register();
	}
} )( window.wp && window.wp.hooks, window.wp && window.wp.editor, window.wp && window.wp.element, window.wp && window.wp.i18n );
