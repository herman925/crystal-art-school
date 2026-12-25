<?php
/**
 * The two live-drawing carousels, each with its own upload and reorder list.
 *
 * WHY THIS EXISTS. The two strips on About used to share one set of photographs: the deck
 * was shuffled on every page load and the lower strip was the same deck rotated by half, so
 * a photograph added to the top strip appeared in the bottom one too, and any order she set
 * was overwritten on the next visit. They are separate sets now (see
 * inc/cas-about-photo-sets.php) and each gets a list here.
 *
 * THE TWO LISTS ARE ISOLATED BY CONSTRUCTION, not by care. Every read and every write on
 * this screen is scoped to one set key, and a save is refused unless the rows it submits are
 * exactly the records that set already holds (cas_about_photos_apply()). No code path here
 * can write a record belonging to the other strip, and no path deletes a record.
 *
 * A STRIP IS PREPARED BEFORE IT IS EDITABLE. A set that has never been saved has no records
 * yet it still renders a stand-in deck, and an ordinary Save on that screen would submit an
 * empty list — which used to blank the strip permanently while also refusing Prepare, so there
 * was no way back (independent review, finding B1). Two guards close it: the Save control is
 * disabled while the strip is unprepared, and apply() refuses an empty save whenever a stand-in
 * exists (cas_about_photos_has_stand_in()). Emptiness is therefore only reachable by removing
 * every row from an ALREADY PREPARED strip.
 *
 * AN EMPTIED LIST STAYS EMPTY. A successful save of a prepared strip marks it ready
 * (cas_about_photo_mark_ready()), which is what stops the stand-in pictures coming back on the
 * next page load. Without that flag, a deliberately empty strip and a strip that has never been
 * touched are identical in the database, and "delete them all" would look like "put the same
 * six pictures back". The flag is written only after apply() verifies its own read-back.
 *
 * Removing a photograph unpublishes its record. The upload and the record survive, so the
 * change can be undone from this same screen. Nothing here is irreversible.
 */

defined( 'ABSPATH' ) || exit;

const CAS_ABOUT_PHOTO_EDITOR_V2 = true;

/** The admin page slug for one managed strip. */
function cas_about_photos_page_slug( $set ) {
	return 'cas-content-about-photos-' . str_replace( '_', '-', $set );
}

/** The managed strip a page slug refers to, or ''. The slug is never trusted beyond this lookup. */
function cas_about_photos_page_set( $page ) {
	/*
	 * Guarded in its own right, not only at its callers (review #4, N3). Every caller happens to
	 * be guarded today, but this module and the sets module can ship apart during a partial
	 * deploy, and a helper that fatals when its dependency is missing is a trap for the next
	 * caller. Returning '' means "not one of our pages", which every caller already handles.
	 */
	if ( ! cas_about_photos_sets_loaded() ) {
		return '';
	}

	foreach ( cas_about_managed_strips() as $set ) {
		if ( cas_about_photos_page_slug( $set ) === $page ) {
			return $set;
		}
	}

	return '';
}

/**
 * Every record in one set, in display order, including drafts.
 *
 * The public renderer hides drafts; this screen does not, because a photograph she has
 * removed stays listed here so it can be put back.
 */
function cas_about_photos_records( $set ) {
	$posts = get_posts(
		array(
			'post_type'   => CAS_ABOUT_PHOTO_POST_TYPE,
			'post_status' => array( 'publish', 'private', 'draft', 'pending' ),
			'numberposts' => -1,
			'orderby'     => array( 'menu_order' => 'ASC', 'ID' => 'ASC' ),
			'meta_key'    => CAS_ABOUT_PHOTO_META_SET, // phpcs:ignore WordPress.DB.SlowDBQuery
			'meta_value'  => $set,                     // phpcs:ignore WordPress.DB.SlowDBQuery
		)
	);

	return is_array( $posts ) ? $posts : array();
}

function cas_about_photos_active_count( $records ) {
	$count = 0;
	foreach ( $records as $post ) {
		if ( 'publish' === $post->post_status && get_post_thumbnail_id( $post ) ) {
			$count++;
		}
	}
	return $count;
}

/** A hash of everything this screen can change, so a stale form cannot overwrite a newer save. */
function cas_about_photos_snapshot( $set ) {
	$rows = array();

	foreach ( cas_about_photos_records( $set ) as $post ) {
		$rows[] = array(
			(int) $post->ID,
			$post->post_status,
			(string) $post->post_title,
			(int) $post->menu_order,
			(int) get_post_thumbnail_id( $post ),
			(string) get_post_meta( $post->ID, CAS_ABOUT_PHOTO_FRAME, true ),
		);
	}

	return wp_hash( get_current_user_id() . '|' . $set . '|' . serialize( $rows ) );
}

/** An attachment that may be published on this page: a real image, and not a paid file. */
function cas_about_photos_attachment_ok( $attachment ) {
	return $attachment > 0
		&& 'attachment' === get_post_type( $attachment )
		&& wp_attachment_is_image( $attachment )
		&& ! in_array( get_post_status( $attachment ), array( 'trash', 'private' ), true )
		&& ! cas_private_is( $attachment );
}

/**
 * A comma-separated list of positive integers, in the order given, with duplicates dropped.
 *
 * Returns null — not an empty array — when the value is malformed, so "malformed" and
 * "deliberately empty" cannot be confused by a caller.
 */
function cas_about_photos_id_list( $raw ) {
	if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
		return array();
	}

	$ids = array();

	foreach ( explode( ',', $raw ) as $part ) {
		$part = trim( $part );

		if ( '' === $part || ! ctype_digit( $part ) || '0' === $part ) {
			return null;
		}

		$id = (int) $part;

		if ( ! in_array( $id, $ids, true ) ) {
			$ids[] = $id;
		}
	}

	return $ids;
}

/** True when both arrays hold the same integers, whatever their order. */
function cas_about_photos_same_set( $a, $b ) {
	$a = array_map( 'intval', $a );
	$b = array_map( 'intval', $b );
	sort( $a );
	sort( $b );

	return $a === $b;
}

function cas_about_photos_submitted_crops( $raw, $ids ) {
	$crops = array();
	if ( ! is_array( $raw ) ) {
		return false;
	}
	foreach ( $raw as $id => $value ) {
		$crop = cas_about_photo_crop( is_string( $value ) ? wp_unslash( $value ) : $value );
		if ( ! in_array( $id, $ids, true ) || false === $crop ) {
			return false;
		}
		$crops[ $id ] = $crop;
	}
	return $crops;
}

function cas_about_photos_store_crop( $id, $set, $attachment, $crop ) {
	if ( cas_about_photo_frame( $id, $set, $attachment ) !== $crop ) {
		update_post_meta( $id, CAS_ABOUT_PHOTO_FRAME, '' === $crop ? '' : $set . ':' . $attachment . ':' . $crop );
	}
	return cas_about_photo_frame( $id, $set, $attachment ) === $crop;
}

/**
 * Apply one save for one set.
 *
 * @param string $set   A key from cas_about_managed_strips().
 * @param mixed  $input Raw $_POST.
 *
 * @return string|WP_Error 'saved' or 'unchanged' on success.
 */
function cas_about_photos_apply( $set, $input ) {
	if ( ! cas_about_photos_sets_loaded() || ! cas_about_photo_write_versions_match() ) {
		return new WP_Error( 'about_photos_frozen', 'The About photograph editor is being updated. Reload the list before trying again.' );
	}
	if ( ! in_array( $set, cas_about_managed_strips(), true ) ) {
		return new WP_Error( 'about_photos_set', 'That photograph strip is not editable here.' );
	}

	if ( ! is_array( $input ) ) {
		return new WP_Error( 'about_photos_input', 'The form arrived incomplete. Nothing has been saved.' );
	}

	$nonce = isset( $input['_wpnonce'] ) ? $input['_wpnonce'] : null;

	if ( ! is_string( $nonce ) || ! wp_verify_nonce( wp_unslash( $nonce ), 'cas_content_about_photos_' . $set ) ) {
		return new WP_Error( 'about_photos_denied', 'The security check expired. Reload the page and try again.' );
	}

	if ( ! cas_about_photo_write_lock() ) {
		return new WP_Error( 'about_photos_busy', 'An About photo list is being saved. Try again in a moment.' );
	}

	$pending = cas_about_photo_save_state( $set );
	if ( isset( $pending['plan'] ) ) {
		if ( ( $input['cas_photos_finish_save'] ?? '' ) !== $pending['id'] ) {
			return new WP_Error( 'about_photos_pending', 'This strip is still showing its previous photographs. Use Finish saving this strip to retry.' );
		}
		return cas_about_photos_write_plan( $set, $pending );
	}
	if ( isset( $input['cas_photos_finish_save'] ) ) {
		return new WP_Error( 'about_photos_stale', 'This save is already finished. Reload the strip.' );
	}

	$submitted = isset( $input['cas_photos_snapshot'] ) ? $input['cas_photos_snapshot'] : null;

	if ( ! is_string( $submitted ) || ! hash_equals( cas_about_photos_snapshot( $set ), $submitted ) ) {
		return new WP_Error( 'about_photos_stale', 'This strip changed after you opened the page. Nothing has been saved. Reload and compare before editing again.' );
	}

	$records  = cas_about_photos_records( $set );
	$existing = array_map( 'intval', wp_list_pluck( $records, 'ID' ) );

	/*
	 * B1, FIXED HERE. An unprepared strip renders its stand-in list plus the ordinary Save
	 * button, and that form submits an EMPTY order field. Without this guard the permutation
	 * check passes vacuously ([] is a permutation of []), the save writes the readiness flag,
	 * and the strip goes permanently empty — while the Prepare button is then refused, so there
	 * is no one-click way back. Emptying an unprepared strip is therefore never a legitimate
	 * save: it is the form arriving without rows.
	 *
	 * The only way a strip with no records becomes ready is the explicit Prepare action
	 * (cas_about_photos_commit_stand_in()), which copies the deck she is looking at.
	 *
	 * This is a guard against an ordinary click, not against a crafted request — both checks
	 * below already require a valid nonce and a current snapshot.
	 */
	/*
	 * PER-STRIP READINESS GATE (review #3, B1). An unsettled Prepare leaves rows in a state the
	 * operator cannot be asked to reason about — some published, some draft. An ordinary Save
	 * would finalise whatever half-state exists: the screen shows those drafts as "Removed", so
	 * submitting it as rendered would commit the truncation. Refuse the whole strip until the
	 * prepare is retried to completion.
	 */
	if ( cas_about_photo_preparing( $set ) ) {
		return new WP_Error( 'about_photos_preparing', 'This strip is part-way through being started. Finish starting it first — the button under the list — then reorder and save.' );
	}

	/*
	 * N1/N3: while initialization is incomplete the strips are still reading `live-drawing`
	 * live to hold the public page at its pre-deploy appearance, so no list may be edited —
	 * otherwise the edit would move the picture under that read. This sits ahead of the B1
	 * guard because it also covers a strip that has no stand-in at all.
	 */
	if ( cas_about_photos_strips_frozen() ) {
		return new WP_Error( 'about_photos_frozen', 'The About photograph strips are still being prepared by the site. Try again in a moment.' );
	}

	if ( ( ! $existing && cas_about_photos_has_stand_in( $set ) )
		|| ( ! cas_about_photos_active_count( $records ) && cas_about_photo_split_stand_in( $set ) ) ) {
		return new WP_Error( 'about_photos_unprepared', 'This strip has not been prepared yet. Use Start this strip from the pictures shown now, then reorder and save.' );
	}

	$order    = cas_about_photos_id_list( isset( $input['cas_photos_order'] ) ? $input['cas_photos_order'] : '' );

	if ( null === $order ) {
		return new WP_Error( 'about_photos_input', 'The row order could not be read. Nothing has been saved.' );
	}

	/*
	 * The order field must be a permutation of THIS set's records. A missing row (a truncated
	 * post, a crafted request) stops the save instead of quietly unpublishing a photograph
	 * nobody asked to remove. An emptied strip passes: every row is still listed, each marked
	 * removed below.
	 */
	if ( ! cas_about_photos_same_set( $order, $existing ) ) {
		return new WP_Error( 'about_photos_stale', 'This strip changed while you were editing. Nothing has been saved. Reload and compare before editing again.' );
	}

	$raw_remove = isset( $input['cas_photo_remove'] ) ? $input['cas_photo_remove'] : array();
	$raw_title  = isset( $input['cas_photo_title'] ) ? $input['cas_photo_title'] : array();

	$by_id = array();

	foreach ( $records as $post ) {
		// Verify every record before changing the strip, including cross-author rows.
		if ( ! current_user_can( 'edit_post', (int) $post->ID ) ) {
			return new WP_Error( 'about_photos_denied', 'You cannot change every photograph in this strip. Nothing has been saved.' );
		}

		$by_id[ (int) $post->ID ] = $post;
	}

	$add = cas_about_photos_id_list( isset( $input['cas_photo_add'] ) ? $input['cas_photo_add'] : '' );

	if ( null === $add ) {
		return new WP_Error( 'about_photos_input', 'The chosen photographs could not be read. Nothing has been saved.' );
	}

	$taken = array();

	foreach ( $records as $post ) {
		$attachment = (int) get_post_thumbnail_id( $post );

		if ( $attachment ) {
			$taken[] = $attachment;
		}
	}

	foreach ( $add as $attachment ) {
		if ( ! cas_about_photos_attachment_ok( $attachment ) ) {
			return new WP_Error( 'about_photos_input', 'One of the chosen files is not a public image. Nothing has been saved.' );
		}

		if ( in_array( $attachment, $taken, true ) ) {
			return new WP_Error( 'about_photos_input', 'One of those photographs is already in this strip. Reload and check the list.' );
		}

		$taken[] = $attachment;
	}

	$crops = cas_about_photos_submitted_crops( $input['cas_photo_crop'] ?? array(), $existing );
	$new_crops = cas_about_photos_submitted_crops( $input['cas_photo_add_crop'] ?? array(), $add );
	if ( false === $crops || false === $new_crops ) {
		return new WP_Error( 'about_photos_input', 'A photograph crop could not be read. Nothing has been saved.' );
	}

	$drop = array();
	$active = count( $add );
	foreach ( $order as $id ) {
		if ( is_array( $raw_remove ) && '1' === ( $raw_remove[ $id ] ?? '' ) ) {
			$drop[] = $id;
		} elseif ( get_post_thumbnail_id( $by_id[ $id ] ) ) {
			$active++;
		}
	}
	if ( $active > CAS_ABOUT_PHOTO_LIMIT ) {
		return new WP_Error( 'about_photos_limit', 'Keep at most six active photographs. Mark the photographs you want to take off this strip for removal, then save again.' );
	}

	foreach ( $crops as $id => $crop ) {
		if ( $crop && ! get_post_thumbnail_id( $by_id[ $id ] ) ) {
			return new WP_Error( 'about_photos_input', 'A photograph is missing its source image. Nothing has been saved.' );
		}
	}

	$titles = array();
	foreach ( $order as $id ) {
		if ( is_array( $raw_title ) && is_string( $raw_title[ $id ] ?? null ) ) {
			$titles[ $id ] = sanitize_text_field( wp_unslash( $raw_title[ $id ] ) );
		}
	}

	$state = array(
		'id' => wp_generate_uuid4(),
		'deck' => cas_about_photo_items( $set ),
		'plan' => array( $order, $drop, $titles, $crops, $add, $new_crops ),
	);
	if ( ! cas_about_photo_save_state_write( $set, $state ) ) {
		return new WP_Error( 'about_photos_write', 'The save could not start. This strip is still showing its previous photographs.' );
	}

	return cas_about_photos_write_plan( $set, $state, false );
}

/** Every step is repeatable. The old rendered deck remains public until the final option write. */
function cas_about_photos_write_plan( $set, $state, $resuming = true ) {
	return cas_about_photo_writing_plan( $set, static function () use ( $set, $state, $resuming ) {
		$result = cas_about_photos_store_plan( $set, $state );
		if ( is_wp_error( $result ) ) {
			return new WP_Error( $result->get_error_code(), $result->get_error_message() . ' The previous photographs are still showing. Use Finish saving this strip to retry.' );
		}
		unset( $state['plan'] );
		if ( ! cas_about_photo_save_state_write( $set, $state ) ) {
			return new WP_Error( 'about_photos_write', 'The save could not be confirmed. Reload the list and use Finish saving this strip if it is still offered.' );
		}
		return $resuming ? 'saved' : $result;
	} );
}

function cas_about_photos_store_plan( $set, $state ) {
	list( $order, $drop, $titles, $crops, $add, $new_crops ) = $state['plan'];
	$by_id = array();
	foreach ( cas_about_photos_records( $set ) as $post ) {
		$by_id[ (int) $post->ID ] = $post;
	}
	foreach ( $order as $id ) {
		if ( ! isset( $by_id[ $id ] ) || ! current_user_can( 'edit_post', $id ) ) {
			return new WP_Error( 'about_photos_denied', 'One of the original placements can no longer be edited.' );
		}
	}
	foreach ( $add as $attachment ) {
		if ( ! cas_about_photos_attachment_ok( $attachment ) ) {
			return new WP_Error( 'about_photos_input', 'A selected photograph is no longer a public image.' );
		}
	}

	$position = 0;
	$kept     = array();
	$changed  = false;
	$created_rows = array();

	// Stage replacements before withdrawing any of the photographs they will replace.
	foreach ( $add as $attachment ) {
		$created = cas_about_photos_stage_pick( $set, $state['id'], $attachment, $new_crops[ $attachment ] ?? '' );
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		$created_rows[] = (int) $created;
	}

	foreach ( $crops as $id => $crop ) {
		$attachment = (int) get_post_thumbnail_id( $by_id[ $id ] );
		if ( cas_about_photo_frame( $id, $set, $attachment ) !== $crop ) {
			if ( ! cas_about_photos_store_crop( $id, $set, $attachment, $crop ) ) {
				return new WP_Error( 'about_photos_write', 'A photograph crop could not be confirmed.' );
			}
			$changed = true;
		}
	}

	// Free space before restoring or publishing an image, even when it appears earlier in the order.
	foreach ( $drop as $id ) {
		if ( 'draft' !== $by_id[ $id ]->post_status ) {
			$result = wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ), true );
			if ( is_wp_error( $result ) || 'draft' !== get_post_status( $id ) ) {
				return new WP_Error( 'about_photos_write', 'A photograph could not be removed.' );
			}
			$changed = true;
		}
	}

	foreach ( array_diff( $order, $drop ) as $id ) {
		$post = $by_id[ $id ];

		$update = array( 'ID' => $id );

		/*
		 * Publish is the only status the About page renders (cas_about_photo_items() asks for
		 * 'publish'), so a private record is invisible there and must be published to be shown.
		 */
		if ( 'publish' !== $post->post_status ) {
			$update['post_status'] = 'publish';
		}

		if ( (int) $post->menu_order !== $position ) {
			$update['menu_order'] = $position;
		}

		if ( isset( $titles[ $id ] ) && $titles[ $id ] !== (string) $post->post_title ) {
			$update['post_title'] = $titles[ $id ];
		}

		if ( count( $update ) > 1 ) {
			$result = isset( $update['post_status'] ) ? cas_about_photo_managed_publish( $id, $update ) : wp_update_post( $update, true );

			if ( is_wp_error( $result ) || ! $result ) {
				return new WP_Error( 'about_photos_write', 'A photograph could not be saved.' );
			}

			$changed = true;
		}

		$kept[] = $id;
		$position++;
	}

	foreach ( $created_rows as $created ) {
		$post = get_post( $created );
		$result = 'publish' === $post->post_status && $position === (int) $post->menu_order
			? $created
			: cas_about_photo_managed_publish( $created, array( 'menu_order' => $position ) );

		if ( is_wp_error( $result ) || ! $result ) {
			return new WP_Error( 'about_photos_write', 'A new photograph could not be shown.' );
		}

		$kept[] = (int) $created;
		$changed = true;
		$position++;
	}

	$after = array();

	foreach ( cas_about_photos_records( $set ) as $post ) {
		if ( 'publish' === $post->post_status ) {
			if ( (int) $post->menu_order !== count( $after ) ) {
				return new WP_Error( 'about_photos_write', 'The saved order could not be confirmed.' );
			}
			$after[] = (int) $post->ID;
		}
	}

	if ( $after !== array_map( 'intval', $kept ) ) {
		return new WP_Error( 'about_photos_write', 'The saved order could not be confirmed.' );
	}
	$expected_crops = $crops;
	foreach ( $created_rows as $index => $id ) {
		$expected_crops[ $id ] = $new_crops[ $add[ $index ] ] ?? '';
		if ( (int) get_post_thumbnail_id( $id ) !== $add[ $index ] ) {
			return new WP_Error( 'about_photos_write', 'The saved photograph could not be confirmed.' );
		}
	}
	foreach ( $expected_crops as $id => $crop ) {
		if ( cas_about_photo_frame( $id, $set, (int) get_post_thumbnail_id( $id ) ) !== $crop ) {
			return new WP_Error( 'about_photos_write', 'The saved crop could not be confirmed.' );
		}
	}

	/*
	 * Written only AFTER the read-back above, and only for a managed strip: a save that fails
	 * verification must not leave the readiness flag behind. Every successful save of a strip
	 * that has records writes it, including one that removes the last of them — that is what
	 * makes "remove every photograph" mean empty rather than "put them all back".
	 */
	if ( ! cas_about_photo_mark_ready( $set ) ) {
		return new WP_Error( 'about_photos_write', 'The strip could not be marked as saved.' );
	}

	return $changed || $add ? 'saved' : 'unchanged';
}

/** The key is created with the post, so a retry can find it even if attaching the image failed. */
function cas_about_photos_stage_pick( $set, $save_id, $attachment, $crop ) {
	$name = 'cas-strip-' . $save_id . '-' . $attachment;
	$found = get_posts( array(
		'post_type' => CAS_ABOUT_PHOTO_POST_TYPE,
		'name' => $name,
		'post_status' => array( 'draft', 'publish' ),
		'numberposts' => 2,
	) );
	$id = $found ? (int) $found[0]->ID : 0;
	if ( $id ) {
		$stored_set = get_post_meta( $id, CAS_ABOUT_PHOTO_META_SET, true );
		if ( count( $found ) !== 1 || ( $stored_set && $stored_set !== $set ) || ! current_user_can( 'edit_post', $id ) ) {
			return new WP_Error( 'about_photos_denied', 'A staged photograph can no longer be edited.' );
		}
	} else {
		$id = wp_insert_post( array(
			'post_type' => CAS_ABOUT_PHOTO_POST_TYPE,
			'post_status' => 'draft',
			'post_title' => '',
			'post_name' => $name,
		), true );
		if ( is_wp_error( $id ) || ! $id ) {
			return new WP_Error( 'about_photos_write', 'A new photograph record could not be created.' );
		}
	}
	if ( $set !== get_post_meta( $id, CAS_ABOUT_PHOTO_META_SET, true ) ) {
		update_post_meta( $id, CAS_ABOUT_PHOTO_META_SET, $set );
	}
	if ( $attachment !== (int) get_post_thumbnail_id( $id ) ) {
		set_post_thumbnail( $id, $attachment );
	}
	if ( $set !== get_post_meta( $id, CAS_ABOUT_PHOTO_META_SET, true ) || $attachment !== (int) get_post_thumbnail_id( $id )
		|| ! cas_about_photos_store_crop( $id, $set, $attachment, $crop ) ) {
		return new WP_Error( 'about_photos_write', 'A new photograph could not be prepared.' );
	}
	return (int) $id;
}

/**
 * True when a strip with no records still has something to show, so an empty save would blank it.
 *
 * Unprepared is a distinct state from empty, and the two must not be confused: an empty strip
 * that has been saved deliberately is a legitimate outcome, while an empty save on a strip that
 * has never been prepared is the form arriving without its rows.
 */
function cas_about_photos_has_stand_in( $set ) {
	if ( ! in_array( $set, cas_about_managed_strips(), true ) || cas_about_photo_ready( $set ) ) {
		return false;
	}

	if ( null !== cas_about_photo_split_stand_in( $set ) ) {
		return true;
	}

	$sets = cas_about_photo_sets();

	return isset( $sets[ $set ] ) && ! empty( $sets[ $set ]['files'] );
}

/**
 * Turn the pictures a strip is currently showing into that strip's own editable records.
 *
 * This is the explicit first step for a strip that has never been saved. It is a separate action
 * rather than something a save does silently, because a save on an unprepared strip would
 * otherwise be indistinguishable from "remove every photograph".
 *
 * PARTIAL PREPARE IS EXPECTED TO BE SAFE (review #2, N4). The first version inserted records one
 * at a time and, on a failure partway through, left three of seven published and then REFUSED
 * the retry with "this strip already has its own list". The strip on the live page showed three
 * frames and the only way back was manual. Two changes fix that:
 *
 *   1. **Records created by a prepare are drafts until the end.** They are invisible to the
 *      public renderer (`cas_about_photo_items()` reads `publish` only), so a partial run leaves
 *      the page showing the complete prior deck rather than a truncated one.
 *   2. **The strip is not marked ready until every record exists.** So a partial run leaves the
 *      strip unprepared and the prepare action open again.
 *
 * On retry, rows this function already created are REUSED rather than inserted again, matched on
 * the attachment they carry. That is what makes retry safe: no duplicate rows, no lost photos,
 * and the order is whatever the prepared deck says, not whatever survived the last attempt.
 *
 * @return int|WP_Error Number of records created (0 when the strip was already complete).
 */
function cas_about_photos_commit_stand_in( $set ) {
	if ( ! cas_about_photos_sets_loaded() || ! cas_about_photo_write_versions_match() ) {
		return new WP_Error( 'about_photos_frozen', 'The About photograph editor is being updated. Reload the list before trying again.' );
	}
	if ( ! in_array( $set, cas_about_managed_strips(), true ) ) {
		return new WP_Error( 'about_photos_set', 'That photograph strip is not editable here.' );
	}
	if ( ! cas_about_photo_write_lock() ) {
		return new WP_Error( 'about_photos_busy', 'An About photo list is being saved. Try again in a moment.' );
	}
	if ( isset( cas_about_photo_save_state( $set )['plan'] ) ) {
		return new WP_Error( 'about_photos_pending', 'Finish saving this strip before starting it again.' );
	}

	if ( cas_about_photos_strips_frozen() ) {
		return new WP_Error( 'about_photos_frozen', 'The About photograph strips are still being prepared by the site. Try again in a moment.' );
	}

	$preparing = cas_about_photo_preparing( $set );

	// Already prepared by a finished run. A partial run never reaches this state.
	if ( ! $preparing && ( cas_about_photo_ready( $set ) || cas_about_photos_active_count( cas_about_photos_records( $set ) ) ) ) {
		return 0;
	}

	$items = $preparing ? cas_about_photo_pre_edit_deck( $set ) : cas_about_photo_split_stand_in( $set );

	if ( null === $items ) {
		return new WP_Error( 'about_photos_commit', 'The pictures this strip is showing are built into the site, so there is no list to copy. Use the picker to add your own photographs instead.' );
	}

	/*
	 * PER-STRIP READINESS GATE (review #3, B1). Enter the preparing state and capture what the
	 * strip was showing BEFORE anything is written. From here until this function verifies a
	 * complete deck, the public renderer shows that captured deck instead of the rows, so no
	 * partial state — from the insert half OR the publish half — can reach the live page.
	 *
	 * The capture is derived from previously-published rows (or the lower strip's stand-in), so
	 * drafts this run creates cannot be mistaken for it. It is stored on first ask.
	 */
	if ( ! $preparing ) {
		cas_about_photo_pre_edit_deck( $set );
	}
	if ( ! is_array( get_option( cas_about_photo_pre_edit_option( $set ), null ) ) || ! cas_about_photo_mark_preparing( $set ) ) {
		return new WP_Error( 'about_photos_commit_partial', 'This strip could not start. Its previous pictures are still showing. Try again.' );
	}

	/*
	 * Rows already present for this strip, keyed by attachment. On a first attempt this is empty;
	 * on a retry after a partial run it holds whatever that run managed to create — HOWEVER it
	 * was created. That is what keeps a retry from duplicating a row the failed run left behind,
	 * whether that run died during inserting or during publishing.
	 */
	$have = array();

	foreach ( cas_about_photos_records( $set ) as $post ) {
		$attachment = (int) get_post_thumbnail_id( $post );

		if ( $attachment && ! isset( $have[ $attachment ] ) ) {
			$have[ $attachment ] = (int) $post->ID;
		}
	}

	$entitled = array();
	$created  = 0;

	foreach ( $items as $index => $item ) {
		$attachment = (int) $item['id'];

		if ( ! $attachment || in_array( $attachment, $entitled, true ) ) {
			continue;
		}

		// Skip attachments that have already been permanently deleted so one missing ID cannot block preparing the strip.
		if ( 'attachment' !== get_post_type( $attachment ) ) {
			continue;
		}

		/*
		 * Validated BEFORE inserting, so a bad attachment cannot leave a half-made row behind and
		 * nothing has to be deleted. This is the same test apply() uses for a picked photograph.
		 */
		if ( ! cas_about_photos_attachment_ok( $attachment ) ) {
			return new WP_Error( 'about_photos_commit_partial', 'One of the pictures in this strip is not a public image, so the strip could not be prepared. It is still showing its previous pictures.' );
		}

		$entitled[] = $attachment;

		if ( isset( $have[ $attachment ] ) ) {
			// Created by an earlier, interrupted attempt. Reuse it; do not insert a second row.
			$existing = get_post( $have[ $attachment ] );

			if ( $existing && (int) $existing->menu_order !== (int) $index ) {
				$result = wp_update_post( array( 'ID' => (int) $existing->ID, 'menu_order' => (int) $index ), true );
				if ( is_wp_error( $result ) || ! $result ) {
					return new WP_Error( 'about_photos_commit_partial', 'The photograph order could not be saved. The previous pictures are still showing. Try again.' );
				}
			}

			continue;
		}

		$copy = wp_insert_post(
			array(
				'post_type'   => CAS_ABOUT_PHOTO_POST_TYPE,
				// Draft until the whole deck exists; invisible to the public renderer.
				'post_status' => 'draft',
				'post_title'  => (string) $item['alt'],
				'menu_order'  => (int) $index,
			),
			true
		);

		if ( is_wp_error( $copy ) || ! $copy ) {
			return new WP_Error( 'about_photos_commit_partial', 'This strip could not be prepared completely. It is still showing its previous pictures and you can try again.' );
		}

		update_post_meta( $copy, CAS_ABOUT_PHOTO_META_SET, $set );

		if ( ! set_post_thumbnail( $copy, $attachment ) ) {
			/*
			 * The attachment passed the check above, so this is a write failure. The row stays a
			 * DRAFT, which the public renderer never reads, so the page is still showing its
			 * previous deck. Nothing is deleted: a retry finds this row by its attachment via the
			 * `$have` map only if it carries one, so an unattached row is simply left behind as a
			 * draft for the operator to bin. That is the deliberate trade — a stray draft is
			 * recoverable, a lost photograph is not.
			 */
			return new WP_Error( 'about_photos_commit_partial', 'A photograph could not be attached while preparing this strip. It is still showing its previous pictures and you can try again.' );
		}

		$created++;
	}

	/*
	 * Resolve every entitled attachment to a row BEFORE any of them are published. Resolving is
	 * a read, so it cannot itself create a partial state, and it means the publish loop below
	 * has nothing left to discover.
	 */
	$rows = array();

	foreach ( $entitled as $attachment ) {
		$id = $have[ $attachment ] ?? 0;

		if ( ! $id ) {
			foreach ( cas_about_photos_records( $set ) as $post ) {
				if ( (int) get_post_thumbnail_id( $post ) === $attachment ) {
					$id = (int) $post->ID;
					break;
				}
			}
		}

		if ( ! $id ) {
			return new WP_Error( 'about_photos_commit_partial', 'This strip could not be prepared completely. It is still showing its previous pictures and you can try again.' );
		}

		$rows[ $attachment ] = $id;
	}

	/*
	 * COMMIT POINT — PUBLISH ATOMICALLY (review #3, B1). The first version published row by row
	 * and returned on the first failure, leaving everything published before it live and the rest
	 * draft: a truncated deck on the public page, which an ordinary Save could then make
	 * permanent. Neither failure mode is acceptable, so neither is left possible:
	 *
	 *   1. Any failure in this loop demotes every row this attempt published back to draft, so
	 *      the deck is all-draft again and the public page keeps showing its prior deck.
	 *   2. The gate stays closed until the whole deck verifies, so even if the demotion itself
	 *      failed, the renderer would still show the prior deck rather than a partial one.
	 *
	 * Demotion is the tidy-up; the gate is the guarantee. Neither depends on the other.
	 */
	$published = array();

	foreach ( $rows as $attachment => $id ) {
		if ( 'publish' === get_post_status( $id ) ) {
			continue;
		}

		// A captured seventh photo is already visible and remains part of this full deck.
		$result = cas_about_photo_managed_publish( $id, array() );

		if ( is_wp_error( $result ) || ! $result ) {
			cas_about_photo_demote( $published );

			return new WP_Error( 'about_photos_commit_partial', 'This strip could not be completed. It is still showing its previous pictures, and you can try again.' );
		}

		$published[] = $id;
	}

	/*
	 * Verify the deck is COMPLETE before the gate opens. Reading every entitled attachment back
	 * as published is the only evidence that the strip can be shown as one whole deck; a row
	 * silently left draft would otherwise surface here as a missing frame.
	 */
	$live = array();

	foreach ( cas_about_photos_records( $set ) as $post ) {
		$attachment = (int) get_post_thumbnail_id( $post );
		if ( 'publish' === $post->post_status && $attachment ) {
			$live[] = $attachment;
		}
	}

	if ( $live !== $entitled ) {
		cas_about_photo_demote( $published );

		return new WP_Error( 'about_photos_commit_partial', 'This strip could not be completed. It is still showing its previous pictures, and you can try again.' );
	}

	if ( ! cas_about_photo_mark_ready( $set ) || ! cas_about_photo_clear_preparing( $set ) ) {
		return new WP_Error( 'about_photos_commit_partial', 'This strip could not finish starting. Its previous pictures are still showing. Try again.' );
	}
	cas_about_photo_clear_pre_edit_deck( $set );

	return $created;
}

/**
 * Return the rows this attempt published to draft.
 *
 * Called on every failed commit. It is deliberately best-effort: the readiness gate, not this,
 * is what guarantees the public page never shows a partial deck, so a demotion that itself
 * fails cannot expose one. It exists so a failed run leaves tidy drafts rather than a mix.
 *
 * @param int[] $ids Rows published during the failed attempt.
 */
function cas_about_photo_demote( $ids ) {
	foreach ( (array) $ids as $id ) {
		$id = (int) $id;

		if ( $id > 0 && 'publish' === get_post_status( $id ) ) {
			wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ) );
		}
	}
}

/** One row of the editing table. */
function cas_about_photos_row( $post, $index, $total, $set, $editable ) {
	$id         = (int) $post->ID;
	$attachment = (int) get_post_thumbnail_id( $post );
	$removed    = 'publish' !== $post->post_status;
	$label      = '' !== trim( (string) $post->post_title ) ? $post->post_title : 'Photograph ' . ( $index + 1 );
	$source     = $editable && $attachment ? wp_get_attachment_image_url( $attachment, 'large' ) : '';
	$crop       = $source ? cas_about_photo_frame( $id, $set, $attachment ) : '';

	/*
	 * A DRAFT IS NOT ALWAYS "REMOVED" (review #3, M3). A prepare that failed part-way leaves
	 * unpublished rows behind; labelling those "Removed — not shown on About" would tell the
	 * operator they had deleted a photograph they never touched. While the strip is preparing,
	 * an unpublished row is "still being added", not removed.
	 */
	$pending = $removed && cas_about_photo_preparing( $set );

	echo '<li class="cas-photo-row" data-cas-photo="' . esc_attr( $id ) . '" data-attachment="' . esc_attr( $attachment ) . '"' . ( $removed ? ' data-cas-removed="1"' : '' ) . '>';
	echo '<span class="cas-photo-handle" aria-hidden="true">&#9776;</span>';
	echo '<span class="cas-photo-thumb">';

	if ( $attachment ) {
		$attrs = array( 'alt' => '', 'loading' => 'lazy' );
		if ( $crop ) {
			$attrs['style'] = cas_image_frame_style( '#cas-crop=' . $crop );
		}
		echo wp_get_attachment_image( $attachment, array( 120, 120 ), false, $attrs );
	} else {
		echo '<span class="cas-photo-missing">No picture</span>';
	}

	echo '</span><span class="cas-photo-fields">';
	echo '<label class="cas-photo-title"><span>Description for screen readers</span><input type="text" name="cas_photo_title[' . esc_attr( $id ) . ']" value="' . esc_attr( (string) $post->post_title ) . '" maxlength="200"></label>';
	if ( ! $attachment ) {
		$state = 'No photograph assigned';
	} elseif ( ! $removed ) {
		$state = 'Shown on About';
	} elseif ( $pending ) {
		$state = 'Not shown yet — this strip is still being started';
	} else {
		$state = 'Removed — not shown on About';
	}

	echo '<span class="cas-photo-state">' . esc_html( $state ) . '</span>';
	if ( $source ) {
		echo '<input type="hidden" name="cas_photo_crop[' . esc_attr( $id ) . ']" value="' . esc_attr( $crop ) . '" data-cas-crop-value>';
		echo '<button type="button" class="button cas-photo-reposition" aria-label="' . esc_attr( 'Reposition ' . $label ) . '" data-crop-source="' . esc_url( $source ) . '" hidden>Reposition</button>';
	}
	echo '</span><span class="cas-photo-actions">';
	echo '<button type="button" class="button cas-photo-up" aria-label="' . esc_attr( 'Move ' . $label . ' up' ) . '"' . ( 0 === $index ? ' disabled' : '' ) . '>Up</button>';
	echo '<button type="button" class="button cas-photo-down" aria-label="' . esc_attr( 'Move ' . $label . ' down' ) . '"' . ( $index === $total - 1 ? ' disabled' : '' ) . '>Down</button>';
	echo '<label class="cas-photo-remove"><input type="checkbox" name="cas_photo_remove[' . esc_attr( $id ) . ']" value="1"' . ( $removed ? ' checked' : '' ) . '> Remove</label>';
	echo '</span></li>';
}

/** One temporary crop for the currently opened row or new Media Library pick. */
function cas_about_photos_crop_dialog() {
	?>
	<dialog class="cas-crop-dialog cas-about-crop" aria-labelledby="cas-about-crop-title" aria-describedby="cas-about-crop-help">
		<form method="dialog">
			<h2 id="cas-about-crop-title">Reposition Image</h2>
			<p id="cas-about-crop-help">Drag the image or use the controls. This crop takes effect when you save this strip.</p>
			<p><label for="cas-about-crop-device">Preview at</label>
			<select id="cas-about-crop-device" autofocus>
				<option value="desktop">Desktop (1440 px)</option>
				<option value="phone">Phone (390 px)</option>
			</select></p>
			<div class="cas-crop-mat">
				<div class="cas-crop-viewport"><img alt="" draggable="false"></div>
			</div>
			<div class="cas-crop-controls">
				<label for="cas-about-crop-x">Horizontal</label>
				<input id="cas-about-crop-x" type="range" min="0" max="100" step="0.1" data-crop-axis="x">
				<output for="cas-about-crop-x" aria-hidden="true"></output>
				<label for="cas-about-crop-y">Vertical</label>
				<input id="cas-about-crop-y" type="range" min="0" max="100" step="0.1" data-crop-axis="y">
				<output for="cas-about-crop-y" aria-hidden="true"></output>
				<label for="cas-about-crop-zoom">Zoom</label>
				<input id="cas-about-crop-zoom" type="range" min="1" max="3" step="0.01" data-crop-axis="zoom">
				<output for="cas-about-crop-zoom" aria-hidden="true"></output>
			</div>
			<p role="status" data-crop-status hidden></p>
			<div class="cas-crop-footer">
				<button type="button" class="button" data-crop-default>Use default framing</button>
				<button type="submit" class="button" value="cancel">Cancel</button>
				<button type="button" class="button button-primary" data-crop-use>Use This Crop</button>
			</div>
		</form>
	</dialog>

	<?php
}

/**
 * The Finish/Start control, shared by both branches of the strip screen.
 *
 * ONE RENDERING PATH, TWO PLACES IT IS NEEDED (review #4, D1). The strip lists rows once a
 * prepare has created any, so the control cannot live only beside the read-only stand-in deck —
 * that is precisely the state a failed publish leaves behind. Rendering it from one function
 * means the two branches cannot drift apart again.
 *
 * @param bool $finishing True when a prepare is part-way through, so the label says Finish.
 */
function cas_about_photos_commit_button( $finishing ) {
	$label = $finishing
		? __( 'Finish starting this strip', 'hello-elementor-child' )
		: __( 'Start this strip from the pictures shown now', 'hello-elementor-child' );

	echo '<p><button type="submit" class="button button-primary" name="cas_photos_commit" value="1">' . esc_html( $label ) . '</button></p>';

	$note = $finishing
		? __( 'The About page is still showing this strip\'s previous pictures. Finishing keeps them exactly as they are until you reorder or replace something.', 'hello-elementor-child' )
		: __( 'This copies the list above into this strip so you can reorder and replace it. The About page keeps showing exactly these pictures, in this order, until you change them here. Nothing is deleted.', 'hello-elementor-child' );

	echo '<p class="description">' . esc_html( $note ) . '</p>';
}

/** The editing screen for one managed strip. */
function cas_about_photos_page( $set ) {
	if ( ! in_array( $set, cas_about_managed_strips(), true ) || ! current_user_can( CAS_CONTENT_CAP ) ) {
		wp_die( esc_html__( 'You cannot edit these photographs.', 'hello-elementor-child' ), '', array( 'response' => 403 ) );
	}

	$sets   = cas_about_photo_sets();
	$label  = $sets[ $set ]['label'];
	$slug   = cas_about_photos_page_slug( $set );
	$url    = admin_url( 'admin.php?page=' . $slug );
	$result = null;

	if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && isset( $_POST['cas_photos_commit'] ) ) {
		if ( ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['_wpnonce'] ?? '' ) ), 'cas_content_about_photos_' . $set ) ) {
			$result = new WP_Error( 'about_photos_denied', 'The security check expired. Reload the page and try again.' );
		} else {
			$result = cas_about_photos_commit_stand_in( $set );

			if ( ! is_wp_error( $result ) ) {
				wp_safe_redirect( add_query_arg( 'cas_saved', 'prepared', $url ) );
				exit;
			}
		}
	} elseif ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
		$result = cas_about_photos_apply( $set, $_POST );

		if ( ! is_wp_error( $result ) ) {
			// Redirect after write, so a refresh does not resubmit.
			wp_safe_redirect( add_query_arg( 'cas_saved', 'saved' === $result ? '1' : '0', $url ) );
			exit;
		}
	}

	$records = cas_about_photos_records( $set );

	$preparing = cas_about_photo_preparing( $set );
	$active = cas_about_photos_active_count( $records );
	$frozen = cas_about_photos_strips_frozen();
	$stand_in = array();
	$split    = cas_about_photo_split_stand_in( $set );

	if ( $preparing ) {
		$stand_in = cas_about_photo_pre_edit_deck( $set ) ?? array();
	} elseif ( null !== $split ) {
		$stand_in = $split;
	} elseif ( ! cas_about_photo_ready( $set ) ) {
		foreach ( $sets[ $set ]['files'] as $file ) {
			$stand_in[] = array( 'id' => 0, 'file' => $file, 'alt' => $sets[ $set ]['alt'] );
		}
	}

	/*
	 * When the strip is PREPARING, the Prepare button must stay on screen even though rows now
	 * exist — those rows are the unfinished attempt, and a retry is the only way forward. Without
	 * this, a gate-closed strip whose rows survived a failure would show neither a working
	 * Prepare nor a working Save: a dead end created by the very gate meant to protect it.
	 */
	$commits = ( $stand_in && ! $records ) || ( $split && ! $active ) || $preparing;
	$show_stand_in = $stand_in && ( ! $records || ( $split && ! $active && ! $preparing ) );
	$editable = ! $commits && ! $frozen;

	echo '<div class="wrap cas-about-photos"><header class="cas-about-photos-header"><h1>' . esc_html( $label ) . '</h1>';
	echo '<p>' . esc_html__( 'Upload photographs and set the order they appear on the About page. This strip is separate from the other one: changing this list never changes the other.', 'hello-elementor-child' ) . '</p></header>';
	echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=' . CAS_CONTENT_HUB_SLUG ) ) . '">Back to Content Hub</a></p>';

	if ( isset( $_GET['cas_saved'] ) ) {
		$saved = (string) $_GET['cas_saved'];
		$message = 'prepared' === $saved
			? 'This strip now has its own list, copied from the pictures it was showing. The About page has not changed; reorder or replace these and save again.'
			: ( '1' === $saved ? 'Saved. Open the About page to see the strip.' : 'No changes were needed.' );

		echo '<div class="notice notice-success" role="status"><p>' . esc_html( $message ) . '</p></div>';
	}

	if ( is_wp_error( $result ) ) {
		echo '<div class="notice notice-error" role="alert"><p>' . esc_html( $result->get_error_message() ) . '</p></div>';
	}

	if ( $frozen ) {
		echo '<div class="notice notice-warning"><p>' . esc_html__( 'The About photograph strips are still being prepared by the site, so this list cannot be changed yet. Nothing has been lost. Reload in a moment; if this message stays, tell the site administrator.', 'hello-elementor-child' ) . '</p></div>';
	}

	$pending = cas_about_photo_save_state( $set );
	if ( isset( $pending['plan'] ) ) {
		echo '<div class="notice notice-warning"><p>The previous photographs are still showing on About. Finish saving to apply your submitted changes.</p></div>';
		if ( ! $frozen ) {
			echo '<form method="post" action="' . esc_url( $url ) . '">';
			wp_nonce_field( 'cas_content_about_photos_' . $set );
			echo '<button type="submit" class="button button-primary" name="cas_photos_finish_save" value="' . esc_attr( $pending['id'] ) . '">Finish saving this strip</button>';
			echo '</form>';
		}
		echo '</div>';
		return;
	}

	if ( $commits ) {
		echo '<div class="notice notice-info"><p>' . esc_html(
			sprintf(
				'This strip is showing %d pictures that are not yet a list you can edit. The button under the list turns them into this strip\'s own list, in the order shown, so you can reorder and replace them. Nothing is deleted.',
				count( $stand_in )
			)
		) . '</p></div>';
	}

	$visible = $commits ? count( $stand_in ) : $active;
	if ( $visible > CAS_ABOUT_PHOTO_LIMIT ) {
		$instruction = $commits ? 'Start or finish the list, then choose which photographs to remove and save.' : 'Choose which photographs to remove, then save with six or fewer.';
		echo '<div class="notice notice-warning"><p>' . esc_html( sprintf( 'All %d existing photographs stay on About until you save a shorter list. %s', $visible, $instruction ) ) . '</p></div>';
	}

	if ( ! $records && ! $stand_in ) {
		echo '<div class="notice notice-info"><p>' . esc_html__( 'This strip is empty and stays empty on the About page until you add a photograph here.', 'hello-elementor-child' ) . '</p></div>';
	}

	echo '<form method="post" action="' . esc_url( $url ) . '" class="cas-photos-form" aria-labelledby="cas-about-photos-list-title">';
	wp_nonce_field( 'cas_content_about_photos_' . $set );
	echo '<input type="hidden" name="cas_photos_snapshot" value="' . esc_attr( cas_about_photos_snapshot( $set ) ) . '">';

	echo '<h2 id="cas-about-photos-list-title">' . esc_html__( 'Photographs in this strip', 'hello-elementor-child' ) . '</h2>';
	echo '<p>' . esc_html__( 'Each strip can have up to six active photographs. To replace one at the limit, mark it for removal and choose a new one before saving.', 'hello-elementor-child' ) . '</p>';
	if ( $editable ) {
		echo '<p role="status" tabindex="-1" data-cas-active-limit="' . esc_attr( CAS_ABOUT_PHOTO_LIMIT ) . '">' . esc_html( sprintf( '%d of %d active photographs.', $active, CAS_ABOUT_PHOTO_LIMIT ) ) . '</p>';
	}
	echo '<p>' . esc_html__( 'Use Up and Down to set the order; the first one is the one the strip opens on. Removing a photograph: it stops appearing on About and stays in this list so you can put it back.', 'hello-elementor-child' ) . '</p>';

	if ( $records && ! $show_stand_in ) {
		echo '<ol class="cas-photo-list">';

		foreach ( $records as $index => $post ) {
			cas_about_photos_row( $post, (int) $index, count( $records ), $set, $editable );
		}

		echo '</ol>';
		echo '<input type="hidden" name="cas_photos_order" value="' . esc_attr( implode( ',', wp_list_pluck( $records, 'ID' ) ) ) . '">';

		/*
		 * D1 (review #4). A prepare that failed AFTER creating rows leaves the gate closed with
		 * rows present — the publish-half case the gate exists for. This branch used to render
		 * the rows and stop, so the Finish button lived only in the stand-in branch below and
		 * was unreachable exactly when it was needed. The operator saw "finish starting it with
		 * the button above" and there was no button. Rendering it here closes that dead end.
		 */
		if ( $commits ) {
			cas_about_photos_commit_button( $preparing );
		}
	} elseif ( $show_stand_in ) {
		/* Nothing here is orderable yet because there are no records to order. Show what the
		   page is displaying, and make turning it into an editable list a deliberate click
		   rather than something that happens on the next save. */
		echo '<ol class="cas-photo-list cas-photo-list--stand-in" aria-label="' . esc_attr__( 'Pictures shown now', 'hello-elementor-child' ) . '">';

		foreach ( $stand_in as $index => $item ) {
			echo '<li class="cas-photo-row"><span class="cas-photo-handle" aria-hidden="true"></span><span class="cas-photo-thumb">';

			if ( $item['id'] ) {
				echo wp_get_attachment_image( $item['id'], array( 120, 120 ), false, array( 'alt' => '', 'loading' => 'lazy' ) );
			} else {
				echo '<span class="cas-photo-missing">On the site</span>';
			}

			echo '</span><span class="cas-photo-fields"><span class="cas-photo-state">Shown now, position ' . ( (int) $index + 1 ) . '</span></span><span class="cas-photo-actions"></span></li>';
		}

		echo '</ol>';
		cas_about_photos_commit_button( $preparing );
		echo '<input type="hidden" name="cas_photos_order" value="">';
	} else {
		echo '<input type="hidden" name="cas_photos_order" value="">';
		echo '<p class="description">' . esc_html__( 'No photographs yet.', 'hello-elementor-child' ) . '</p>';
	}

	/*
	 * N3: the picker is NOT rendered while the strip is unprepared. It used to be, on a screen
	 * where every add was refused — a control that always errors. Preparing the strip first is
	 * the only route in, so say that instead of offering a button that cannot work.
	 */
	if ( ! $editable ) {
		echo '<h2>' . esc_html__( 'Add photographs', 'hello-elementor-child' ) . '</h2>';
		echo '<p>' . esc_html__( 'You can add photographs once the strip is ready to edit.', 'hello-elementor-child' ) . '</p>';
	} else {
		echo '<h2>' . esc_html__( 'Add photographs', 'hello-elementor-child' ) . '</h2>';
		echo '<p>' . esc_html__( 'New photographs are added at the end. Use Reposition to preview a crop before saving.', 'hello-elementor-child' ) . '</p>';
		echo '<input type="hidden" name="cas_photo_add" id="cas-photo-add" value="">';
		echo '<p><button type="button" class="button cas-photo-choose">' . esc_html__( 'Choose photographs', 'hello-elementor-child' ) . '</button> <button type="button" class="button cas-photo-clear-add" hidden>' . esc_html__( 'Clear selection', 'hello-elementor-child' ) . '</button> ' . ( function_exists( 'cas_image_help_markup' ) ? cas_image_help_markup( $label, cas_image_help_text( 'live-drawing' ) ) : '' ) . '</p>';
		echo '<p class="description" data-cas-photo-picker-note role="status" hidden></p>';
		echo '<ul class="cas-photo-picks" id="cas-photo-picks" aria-live="polite"></ul>';
	}

	/*
	 * The save action changes meaning with the strip's state, and it must be visibly different
	 * in each. On an unprepared strip there is nothing to save: the list on screen is not hers
	 * yet. Presenting a normal primary Save there was B1 — the one click that blanked the strip.
	 * The server now refuses that save outright (see cas_about_photos_apply), and the button
	 * here is disabled as well, so neither a click nor a refresh can reach it.
	 */
	echo '<div class="cas-editor-actions">';

	if ( $preparing ) {
		echo '<p>' . esc_html__( 'This strip is part-way through being started. Finish starting it with the button above; reordering and saving stay closed until then.', 'hello-elementor-child' ) . '</p>';
		submit_button( 'Save ' . $label, 'primary', 'submit', false, array( 'disabled' => 'disabled' ) );
	} elseif ( $commits ) {
		echo '<p>' . esc_html__( 'Nothing to save yet. Use Start this strip from the pictures shown now, above.', 'hello-elementor-child' ) . '</p>';
		submit_button( 'Save ' . $label, 'primary', 'submit', false, array( 'disabled' => 'disabled' ) );
	} elseif ( $frozen ) {
		submit_button( 'Save ' . $label, 'primary', 'submit', false, array( 'disabled' => 'disabled' ) );
	} else {
		echo '<p>' . esc_html__( 'Save applies the whole list for this strip. The other strip is not affected.', 'hello-elementor-child' ) . '</p>';
		submit_button( 'Save ' . $label, 'primary', 'submit', false );
	}

	echo '</div>';
	echo '</form>';

	if ( $editable ) {
		cas_about_photos_crop_dialog();
	}

	echo '<h2>' . esc_html__( 'Nothing to do here?', 'hello-elementor-child' ) . '</h2>';
	echo '<p>' . esc_html__( 'Certificates, the honours wording and the highlighted scan are edited under Certificates. The About writing itself is edited under About.', 'hello-elementor-child' ) . '</p>';
	echo '</div>';
}

/**
 * Is the sets module (inc/cas-about-photo-sets.php) loaded?
 *
 * EVERY HOOK IN THIS FILE IS GUARDED ON IT (review #2, R1). This module and the sets module ship
 * together, and cas-about.php requires the sets module. But a deploy or a rollback moves files
 * one at a time, so there is always a window where this file exists and the sets module does
 * not — or the reverse. Without the guard, the `admin_menu` and `cas_content_allowed_pages`
 * hooks below reach cas_about_managed_strips() on that window and fatal, which breaks wp-admin
 * for every user while the window is open. A missing function must degrade to "these two screens
 * are not registered", not to a white screen.
 *
 * cas-content-ui.php and the About meta box already use this same guard; this module did not.
 */
function cas_about_photos_sets_loaded() {
	return function_exists( 'cas_about_managed_strips' )
		&& function_exists( 'cas_about_photo_sets' )
		&& function_exists( 'cas_about_photo_write_versions_match' );
}

/**
 * Open the two strip screens to the restricted content role.
 *
 * Added through the role module's own named extension point rather than by editing its
 * allowlist, so the role's frozen page set in cas-content-role.php stays exactly as its
 * contract test asserts.
 */
add_filter( 'cas_content_allowed_pages', function ( $pages ) {
	if ( ! is_array( $pages ) || ! cas_about_photos_sets_loaded() ) {
		return $pages;
	}

	foreach ( cas_about_managed_strips() as $set ) {
		$pages[] = cas_about_photos_page_slug( $set );
	}

	return $pages;
} );

/** One submenu entry per managed strip, under the Content Hub. */
function cas_about_photos_menu() {
	if ( ! cas_about_photos_sets_loaded() ) {
		return;
	}

	$sets = cas_about_photo_sets();

	foreach ( cas_about_managed_strips() as $set ) {
		add_submenu_page(
			CAS_CONTENT_HUB_SLUG,
			cas_admin_title( $sets[ $set ]['label'] ),
			cas_admin_title( $sets[ $set ]['label'] ),
			CAS_CONTENT_CAP,
			cas_about_photos_page_slug( $set ),
			static function () use ( $set ) {
				cas_about_photos_page( $set );
			}
		);
	}
}
add_action( 'admin_menu', 'cas_about_photos_menu', 21 );

/** The stylesheet and picker, only on these two screens. */
add_action( 'admin_enqueue_scripts', function () {
	if ( ! cas_about_photos_sets_loaded() ) {
		return;
	}

	$set = cas_about_photos_page_set( isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '' );

	if ( '' === $set || ! current_user_can( CAS_CONTENT_CAP ) ) {
		return;
	}

	$css = get_stylesheet_directory() . '/css/cas-about-photos.css';
	$js  = get_stylesheet_directory() . '/js/cas-about-photos.js';

	// The same nav/shell sheet every inner editor page gets.
	wp_enqueue_style( 'cas-content-editor-nav', cas_content_ui_stylesheet( 'cas-content-editor-nav' ), array(), null );

	if ( is_readable( $css ) ) {
		wp_enqueue_style( 'cas-about-crop-controls', cas_content_ui_stylesheet( 'cas-content-images' ), array(), null );
		wp_enqueue_style( 'cas-about-photos', cas_content_ui_stylesheet( 'cas-about-photos' ), array( 'cas-content-editor-nav', 'cas-about-crop-controls' ), null );
	}

	if ( current_user_can( 'upload_files' ) ) {
		if ( function_exists( 'cas_image_help_assets' ) ) { cas_image_help_assets(); }
		wp_enqueue_media();
	}

	if ( ! is_readable( $js ) ) {
		return;
	}

	wp_enqueue_script( 'cas-about-photos', get_stylesheet_directory_uri() . '/js/cas-about-photos.js', array( 'jquery' ), filemtime( $js ), true );
	wp_localize_script(
		'cas-about-photos',
		'casAboutPhotos',
		array(
			'choose'       => __( 'Choose photographs', 'hello-elementor-child' ),
			'removedText'  => __( 'Removed — not shown on About', 'hello-elementor-child' ),
			'shownText'    => __( 'Shown on About', 'hello-elementor-child' ),
			'mediaNonce'   => current_user_can( 'upload_files' ) ? wp_create_nonce( 'cas_hero_media' ) : '',
			'privateQuery' => defined( 'CAS_PRIVATE_QUERY_VAR' ) ? CAS_PRIVATE_QUERY_VAR : 'cas_private_file',
		)
	);
} );
