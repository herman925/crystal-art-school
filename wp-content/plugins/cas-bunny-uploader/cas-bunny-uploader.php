<?php
/**
 * Plugin Name: Crystal Lesson Video Uploads
 * Description: Owned lesson uploads directly to Bunny Stream, with server-only credentials.
 * Version: 1.1.2
 * Requires PHP: 8.0
 */
defined( 'ABSPATH' ) || exit;
require_once __DIR__ . '/includes.php';
CAS_Bunny_Uploader::boot();
if ( is_readable( __DIR__ . '/inventory.php' ) ) {
	require_once __DIR__ . '/inventory.php';
	CAS_Bunny_Inventory::boot();
}
if ( is_readable( __DIR__ . '/dashboard.php' ) ) {
	require_once __DIR__ . '/dashboard.php';
	CAS_Bunny_Dashboard::boot();
}
