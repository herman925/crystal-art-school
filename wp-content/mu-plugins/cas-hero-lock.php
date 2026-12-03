<?php
/**
 * Plugin Name: Crystal Art School — hero template lock
 * Description: Blocks editing of the layered hero template by anyone except the
 *              developer account. The hero uses hand-tuned absolute positions per
 *              breakpoint; swapping a layer image with a different aspect ratio
 *              displaces the composition. Self-service swapping is Phase 2 scope
 *              (see PRD line 67 and CLAUDE.md 2026-08-22), so the build has to
 *              reflect that boundary rather than rely on nobody trying.
 *
 * This is a practical lock, not a security boundary. An administrator with File
 * Manager access can remove this file. It exists to stop the accidental swap,
 * which is the actual failure mode.
 *
 * Locked post IDs live in the `cas_locked_template_ids` option so templates can be
 * added without editing code:
 *   wp option update cas_locked_template_ids '[123,456]' --format=json
 */

defined( 'ABSPATH' ) || exit;

const CAS_HERO_LOCK_ALLOWED_LOGINS = [ 'cas_dev' ];

function cas_hero_lock_locked_ids() {
	$ids = get_option( 'cas_locked_template_ids', [] );

	return is_array( $ids ) ? array_map( 'intval', $ids ) : [];
}

add_filter(
	'map_meta_cap',
	function ( $caps, $cap, $user_id, $args ) {
		if ( 'edit_post' !== $cap || empty( $args[0] ) ) {
			return $caps;
		}

		if ( ! in_array( (int) $args[0], cas_hero_lock_locked_ids(), true ) ) {
			return $caps;
		}

		$user = get_userdata( $user_id );

		if ( $user && in_array( $user->user_login, CAS_HERO_LOCK_ALLOWED_LOGINS, true ) ) {
			return $caps;
		}

		return [ 'do_not_allow' ];
	},
	10,
	4
);
