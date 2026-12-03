<?php
/**
 * Mixed-version load fault test for the About carousel split (review #2, R1).
 *
 * WHY THIS EXISTS. Both ships move four files at once, and a deploy or a rollback moves them one
 * at a time, so there is always a window where the new module is present and the sets module is
 * not — or the reverse. Review #2 reproduced a PHP fatal in that window: the new
 * `cas-content-about-photos.php` called `cas_about_managed_strips()` from `admin_menu`, so an
 * old `cas-about.php` plus the new module broke wp-admin for every user. The same window
 * reverses on rollback.
 *
 * This test does not trust `php -l` to catch that: a missing function is a RUNTIME fatal, not a
 * parse error, and only fires when the hook runs. It loads the real files in a controlled order
 * with the real hook names, then INVOKES the hooks the way WordPress would, in both mixed states,
 * and requires that nothing fatals and that only the expected screens are missing.
 *
 * Run: php tests/fixtures/about_strips_mixed_load.php [directory containing the pinned deployed inc files]
 *
 * STUBS, DECLARED HONESTLY. There is no WordPress here. The stubs model: hook registration and
 * invocation, options, the post store, and the few WP functions both modules call at load time.
 * What this CANNOT prove is real WordPress init/post-type ordering — in particular whether
 * `init` priority 1 runs before `cas_register_about_photo_post_type()` at priority 10, and
 * whether WP_Query returns rows for a post type that is not yet registered. Those are called out
 * in the report as source-readings, not measurements.
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

$root = dirname( __DIR__, 2 ) . '/wp-content/themes/hello-elementor-child/inc/';

/* ---------------------------------------------------------------- a very small WordPress */

define( 'ABSPATH', __DIR__ . '/' );
define( 'CAS_CONTENT_CAP', 'manage_cas_content' );
define( 'CAS_CONTENT_HUB_SLUG', 'cas-content-hub' );
define( 'DB_NAME', 'about_strips_mixed_fixture' );

$GLOBALS['wpdb'] = new class {
	public $options = 'fixture_options';
	public function prepare( $query, $name ) { return str_replace( '%s', $name, $query ); }
	public function get_var( $sql ) {
		if ( preg_match( '/WHERE option_name = (.+)$/', $sql, $matches ) ) {
			$option = get_option( $matches[1], null );
			return null === $option ? null : serialize( $option );
		}
		return 1;
	}
};

$GLOBALS['hook']      = array();
$GLOBALS['options']   = array();
$GLOBALS['posts']     = array();
$GLOBALS['meta']      = array();
$GLOBALS['thumbs']    = array();
$GLOBALS['next_id']   = 5000;
$GLOBALS['fatal']     = array();

class WP_Error {
	public $code;
	public $message;
	public function __construct( $code = '', $message = '' ) {
		$this->code    = $code;
		$this->message = $message;
	}
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
}
class MixedRedirect extends RuntimeException {}

function is_wp_error( $v ) { return $v instanceof WP_Error; }
function add_action( $h, $c, $p = 10, $n = 1 ) { $GLOBALS['hook'][ $h ][ $p ][] = $c; }
function add_filter( $h, $c, $p = 10, $n = 1 ) { $GLOBALS['hook'][ $h ][ $p ][] = $c; }
function apply_filters( $h, $value, ...$args ) {
	$priorities = $GLOBALS['hook'][ $h ] ?? array();
	ksort( $priorities );
	foreach ( $priorities as $callbacks ) {
		foreach ( $callbacks as $cb ) {
			$value = call_user_func( $cb, $value, ...$args );
		}
	}
	return $value;
}
function do_action( $h, ...$args ) {
	if ( empty( $GLOBALS['hook'][ $h ] ) ) {
		return;
	}
	$priorities = $GLOBALS['hook'][ $h ];
	ksort( $priorities );
	foreach ( $priorities as $callbacks ) {
		foreach ( $callbacks as $cb ) {
			call_user_func_array( $cb, $args );
		}
	}
}

function __( $t, $d = '' ) { return $t; }
function esc_html__( $t, $d = '' ) { return $t; }
function esc_attr__( $t, $d = '' ) { return $t; }
function esc_html( $t ) { return $t; }
function esc_attr( $t ) { return $t; }
function esc_url( $t ) { return $t; }
function esc_textarea( $t ) { return $t; }
function esc_url_raw( $t ) { return $t; }
function admin_url( $p = '' ) { return 'https://example.invalid/wp-admin/' . ltrim( $p, '/' ); }
function current_user_can( $c, $o = null ) { return true; }
function get_option( $n, $d = false ) { return $GLOBALS['options'][ $n ] ?? $d; }
function update_option( $n, $v, $a = null ) { $GLOBALS['options'][ $n ] = $v; return true; }
function delete_option( $n ) { unset( $GLOBALS['options'][ $n ] ); return true; }
function maybe_unserialize( $v ) { return is_string( $v ) ? unserialize( $v ) : $v; }
function wp_generate_uuid4() { return 'mixed-fixture-save'; }
function wp_verify_nonce( $n, $a ) { return $n === $a; }
function wp_unslash( $v ) { return $v; }
function sanitize_key( $v ) { return strtolower( preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $v ) ); }
function sanitize_text_field( $v ) { return trim( (string) $v ); }
function wp_hash( $v ) { return hash_hmac( 'sha256', $v, 'fixture' ); }
function wp_json_encode( $v ) { return json_encode( $v ); }
function wp_list_pluck( $l, $f ) {
	$o = array();
	foreach ( $l as $i ) {
		$o[] = is_object( $i ) ? $i->$f : $i[ $f ];
	}
	return $o;
}
function absint( $v ) { return abs( (int) $v ); }
function get_current_user_id() { return 1; }
function get_stylesheet_directory() { return dirname( __DIR__, 2 ) . '/wp-content/themes/hello-elementor-child'; }
function get_stylesheet_directory_uri() { return 'https://example.invalid/theme'; }
function filemtime_safe( $p ) { return is_readable( $p ) ? (int) filemtime( $p ) : 0; }
function add_submenu_page( ...$a ) { $GLOBALS['submenus'][] = $a; }
function wp_enqueue_style( ...$a ) {}
function wp_enqueue_script( ...$a ) {}
function wp_enqueue_media() {}
function wp_localize_script( ...$a ) {}
function wp_die( $m = '' ) { throw new RuntimeException( 'wp_die: ' . $m ); }
function submit_button( ...$a ) {}
function wp_nonce_field( ...$a ) {}
function add_query_arg( $key, $value, $url ) { return $url . '&' . $key . '=' . $value; }
function wp_safe_redirect( $u ) { throw new MixedRedirect( $u ); }
function add_meta_box( ...$a ) {}
function add_shortcode( ...$a ) {}
function selected( $a, $b = true, $echo = true ) { return ''; }
function checked( $a, $b = true, $echo = true ) { return ''; }
function wp_kses_post( $v ) { return $v; }
function esc_js( $v ) { return $v; }
function wp_parse_url( $u, $p = -1 ) { return parse_url( $u, $p ); }
function untrailingslashit( $v ) { return rtrim( (string) $v, '/\\' ); }
function get_the_ID() { return 0; }
function shortcode_atts( $d, $a, $s = '' ) { return array_merge( (array) $d, (array) $a ); }
function has_shortcode( $c, $t ) { return false; }
function sanitize_textarea_field( $v ) { return trim( (string) $v ); }
function wp_editor( ...$a ) {}
function get_post( $id ) { $id = (int) ( is_object( $id ) ? $id->ID : $id ); return $GLOBALS['posts'][ $id ] ?? null; }
function get_post_type( $id ) { $p = get_post( $id ); return $p ? $p->post_type : ( $id >= 900 && $id <= 906 ? 'attachment' : false ); }
function get_post_status( $id ) {
	$id = (int) ( is_object( $id ) ? $id->ID : $id );
	return $GLOBALS['posts'][ $id ]->post_status ?? false;
}
function get_post_meta( $id, $k, $s = false ) { $id = (int) ( is_object( $id ) ? $id->ID : $id ); return $GLOBALS['meta'][ $id ][ $k ] ?? ''; }
function update_post_meta( $id, $k, $v ) {
	apply_filters( 'update_post_metadata', null, $id, $k, $v );
	$GLOBALS['meta'][ (int) $id ][ $k ] = $v;
	return true;
}
function get_post_thumbnail_id( $id ) { $id = (int) ( is_object( $id ) ? $id->ID : $id ); return (int) ( $GLOBALS['thumbs'][ $id ] ?? 0 ); }
function set_post_thumbnail( $id, $a ) {
	apply_filters( 'update_post_metadata', null, $id, '_thumbnail_id', $a );
	$GLOBALS['thumbs'][ (int) $id ] = (int) $a;
	return true;
}
function get_the_title( $p ) { $id = is_object( $p ) ? (int) $p->ID : (int) $p; return (string) ( $GLOBALS['posts'][ $id ]->post_title ?? '' ); }
function wp_attachment_is_image( $id ) { return true; }
function cas_private_is( $id ) { return false; }
function wp_get_attachment_image( $id, $s = '', $i = false, $a = array() ) { return '<img data-id="' . (int) $id . '">'; }
function wp_get_attachment_image_url( $id, $size = '' ) { return 'https://example.invalid/photo-' . (int) $id . '.jpg'; }
function register_post_type( ...$a ) {}
function register_post_meta( ...$a ) {}
function cas_admin_title( $t ) { return $t; }
function cas_content_ui_stylesheet( $n ) { return $n; }

function wp_insert_post( $args, $wp_error = false ) {
	$id = $GLOBALS['next_id']++;
	$GLOBALS['posts'][ $id ] = (object) array(
		'ID'          => $id,
		'post_type'   => $args['post_type'],
		'post_status' => $args['post_status'] ?? 'draft',
		'post_title'  => $args['post_title'] ?? '',
		'menu_order'  => (int) ( $args['menu_order'] ?? 0 ),
	);
	return $id;
}

function wp_update_post( $args, $wp_error = false ) {
	$id = (int) ( $args['ID'] ?? 0 );
	if ( ! isset( $GLOBALS['posts'][ $id ] ) ) {
		return $wp_error ? new WP_Error( 'missing', '' ) : 0;
	}
	$data = apply_filters( 'wp_insert_post_data', array_merge( (array) get_post( $id ), $args ), $args );
	foreach ( array( 'post_status', 'post_title', 'menu_order' ) as $f ) {
		if ( array_key_exists( $f, $data ) ) {
			$GLOBALS['posts'][ $id ]->$f = 'menu_order' === $f ? (int) $data[ $f ] : $data[ $f ];
		}
	}
	return $id;
}

function get_posts( $args ) {
	$set    = $args['meta_value'] ?? null;
	$status = (array) ( $args['post_status'] ?? 'publish' );
	$out    = array();
	foreach ( $GLOBALS['posts'] as $p ) {
		if ( 'cas_about_photo' !== $p->post_type ) {
			continue;
		}
		if ( null !== $set && ( $GLOBALS['meta'][ $p->ID ]['_cas_about_photo_set'] ?? '' ) !== $set ) {
			continue;
		}
		if ( ! in_array( $p->post_status, $status, true ) && ! in_array( 'any', $status, true ) ) {
			continue;
		}
		$out[] = $p;
	}
	usort( $out, static function ( $a, $b ) {
		return array( $a->menu_order, $a->ID ) <=> array( $b->menu_order, $b->ID );
	} );
	if ( ! empty( $args['fields'] ) && 'ids' === $args['fields'] ) {
		return array_map( static function ( $p ) { return $p->ID; }, $out );
	}
	if ( ! empty( $args['numberposts'] ) && $args['numberposts'] > 0 ) {
		$out = array_slice( $out, 0, (int) $args['numberposts'] );
	}
	return $out;
}

/* ---------------------------------------------------------------- scenario runner */

function mixed_load_reset() {
	$GLOBALS['hook']    = array();
	$GLOBALS['options'] = array();
	$GLOBALS['posts']   = array();
	$GLOBALS['meta']    = array();
	$GLOBALS['thumbs']  = array();
	$GLOBALS['submenus'] = array();
	$GLOBALS['next_id'] = 5000;

	// The production preimage: seven published upper records, nothing in the lower set.
	foreach ( array( 900, 901, 902, 903, 904, 905, 906 ) as $i => $attachment ) {
		$id = 600 + $i;
		$GLOBALS['posts'][ $id ] = (object) array( 'ID' => $id, 'post_type' => 'cas_about_photo', 'post_status' => 'publish', 'post_title' => 'P' . $i, 'menu_order' => $i );
		$GLOBALS['meta'][ $id ]['_cas_about_photo_set'] = 'live-drawing';
		$GLOBALS['thumbs'][ $id ] = $attachment;
	}
}

/**
 * Load a set of files, run the hooks WordPress would run, and report what happened.
 *
 * @param string[] $files Basenames under inc/ to require, in order.
 *
 * @return array
 */
/**
 * Copy exactly $files from the theme's inc/ into a throwaway directory, and return it.
 *
 * The set matters: an omitted file must not exist, so a state can express a truly partial deploy.
 *
 * @param string[] $files Basenames to copy.
 *
 * @return string|false The staged directory, or false on failure.
 */
function mixed_load_stage( $files, $deployed ) {
	$src = dirname( __DIR__, 2 ) . '/wp-content/themes/hello-elementor-child/inc/';
	$dir = sys_get_temp_dir() . '/cas-mixed-' . getmypid() . '-' . md5( implode( '|', $files ) ) . '/';

	if ( is_dir( $dir ) ) {
		foreach ( (array) glob( $dir . '*' ) as $f ) {
			@unlink( $f );
		}
	} elseif ( ! @mkdir( $dir, 0700, true ) ) {
		return false;
	}

	foreach ( $files as $file ) {
		$old = str_starts_with( $file, 'deployed:' );
		$name = $old ? substr( $file, strlen( 'deployed:' ) ) : $file;
		if ( ! @copy( ( $old ? $deployed . '/' : $src ) . $name, $dir . $name ) ) {
			return false;
		}
	}

	return $dir;
}

/**
 * Remove a staged directory and its files.
 *
 * Takes an explicit path: the previous version tested `is_dir( $dir )` and then cleaned anyway,
 * which is backwards, and would have deleted a directory it was told did not exist.
 */
function mixed_load_cleanup( $dir ) {
	if ( ! is_string( $dir ) || '' === $dir || ! is_dir( $dir ) ) {
		return false;
	}

	$it = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::CHILD_FIRST
	);

	foreach ( $it as $item ) {
		$item->isDir() ? @rmdir( $item->getPathname() ) : @unlink( $item->getPathname() );
	}

	return @rmdir( $dir );
}

function mixed_load_run( $files, $deployed ) {
	/*
	 * STAGED TREE (review #3, B2). "The sets module is not deployed yet" is a FILESYSTEM fact,
	 * not an omission from a list. A file that exists on disk is readable, so cas-about.php's
	 * guard would always pass and the failure could not be reproduced. Each state therefore
	 * runs against its own copy of inc/ containing exactly the named files — so the ones left
	 * out genuinely do not exist, and a bare require of one is a real fatal.
	 */
	$root = mixed_load_stage( $files, $deployed );
	$GLOBALS['strips_stage_root'] = $root;

	if ( ! is_readable( $root ) ) {
		return array( 'loaded' => false, 'fatal' => 'staging failed' );
	}

	// Load the staged files in the order functions.php would require them.
	foreach ( $files as $file ) {
		$path = $root . str_replace( 'deployed:', '', $file );

		if ( ! is_readable( $path ) ) {
			return array( 'loaded' => false, 'fatal' => 'missing file ' . $file );
		}

		try {
			require_once $path;
		} catch ( Throwable $e ) {
			return array( 'loaded' => false, 'fatal' => get_class( $e ) . ': ' . $e->getMessage() );
		}
	}

	// WordPress runs init, then admin_menu, then admin_enqueue_scripts on an admin request.
	$phases = array();

	foreach ( array( 'init', 'admin_menu', 'admin_enqueue_scripts' ) as $hook_name ) {
		try {
			if ( 'admin_enqueue_scripts' === $hook_name ) {
				$GLOBALS['pagenow'] = 'admin.php';
				$_GET['page']       = 'cas-content-hub';
			}
			do_action( $hook_name, 'admin.php' );
			$phases[ $hook_name ] = 'ok';
		} catch ( Throwable $e ) {
			$phases[ $hook_name ] = get_class( $e ) . ': ' . $e->getMessage();

			return array( 'loaded' => true, 'phases' => $phases, 'fatal' => $phases[ $hook_name ] );
		}
	}

	$pages = array();

	try {
		$pages = apply_filters( 'cas_content_allowed_pages', array( 'cas-content-hub' ) );
	} catch ( Throwable $e ) {
		return array( 'loaded' => true, 'phases' => $phases, 'fatal' => 'allowed_pages: ' . $e->getMessage() );
	}

	$result = array(
		'loaded'    => true,
		'phases'    => $phases,
		'submenus'  => count( $GLOBALS['submenus'] ),
		'pages'     => $pages,
		'snapshot'  => get_option( 'cas_about_photo_lower_snapshot', 'MISSING' ),
	);
	if ( $deployed ) {
		$result['start'] = mixed_load_submit( 'live-drawing-lower', array( 'cas_photos_commit' => '1' ) );
		$set = 'live-drawing';
		$result['save'] = mixed_load_submit( $set, array(
			'cas_photos_snapshot' => $GLOBALS['submenus'] ? cas_about_photos_snapshot( $set ) : '',
			'cas_photos_order'    => '606,605,604,603,602,601,600',
			'cas_photo_remove'    => array( 600 => '1' ),
		) );
	}
	mixed_load_cleanup( $root );
	return $result;
}

/** Submit a valid, ordinary admin form through the registered screen callback. */
function mixed_load_submit( $set, $input ) {
	$before = serialize( array( $GLOBALS['posts'], $GLOBALS['meta'], $GLOBALS['thumbs'], $GLOBALS['options'] ) );
	$GLOBALS['pagenow'] = 'admin.php';
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_GET['page'] = cas_about_photos_page_slug( $set );
	$_POST = $input + array( '_wpnonce' => 'cas_content_about_photos_' . $set );
	$outcome = 'closed';
	ob_start();
	try {
		do_action( 'admin_init' );
		foreach ( $GLOBALS['submenus'] as $menu ) {
			if ( $menu[4] === $_GET['page'] ) {
				$menu[5]();
				$outcome = str_contains( ob_get_contents(), 'notice-error' ) ? 'blocked' : 'rendered';
				break;
			}
		}
	} catch ( MixedRedirect $redirect ) {
		$outcome = 'saved';
	} catch ( RuntimeException $error ) {
		$outcome = str_starts_with( $error->getMessage(), 'wp_die:' ) ? 'blocked' : $error->getMessage();
	} finally {
		ob_end_clean();
		$_POST = array();
		$_SERVER['REQUEST_METHOD'] = 'GET';
	}
	return array(
		$outcome,
		$before !== serialize( array( $GLOBALS['posts'], $GLOBALS['meta'], $GLOBALS['thumbs'], $GLOBALS['options'] ) ),
		array_column( cas_about_photo_items( $set ), 'id' ),
	);
}

function expected( $cond, $message ) {
	if ( ! $cond ) {
		throw new RuntimeException( $message );
	}
}

/*
 * EACH STATE RUNS IN ITS OWN PROCESS. Hook registration happens at file load, and `require_once`
 * makes a second load in the same process a no-op — so two states in one process would share the
 * first state's hook table and prove nothing about the second. The driver below re-invokes this
 * file with the state named on argv.
 */
if ( isset( $argv[1] ) && '--state' === $argv[1] ) {
	$deployed = '--deployed' === ( $argv[2] ?? '' ) ? $argv[3] : '';
	$files = array_slice( $argv, $deployed ? 4 : 2 );
	mixed_load_reset();
	$result = mixed_load_run( $files, $deployed );
	echo json_encode( $result ), "\n";
	// A fatal inside the run is data for the driver, not a child-process failure: exit 0 so the
	// driver can report WHICH phase broke rather than "the child died".
	exit( 0 );
}

$failures = 0;
$checks   = 0;

/* ------------------------------------------------------------------ states under test */

/*
 * REVIEW #3, B2: THE REAL cas-about.php IS NOW PART OF EVERY STATE.
 *
 * The first version of this matrix kept the OLD cas-about.php in all four states, so it never
 * exercised the state that actually occurs in the runbook's forward order — the new
 * cas-about.php present and the sets module absent — where the bare `require_once` was a PHP
 * fatal. That state is now covered, together with the reverse, and the file is loaded in the
 * shape WordPress loads it: `require_once` from functions.php, before any hook fires.
 */
$states = array(
	// Forward deploy, one file at a time. Every intermediate state must leave wp-admin working.
	'deploy 1/3: sets module only, old cas-about'                  => array( 'cas-about-photo-sets.php' ),
	'deploy 2/3: both modules, old cas-about'                     => array( 'cas-about-photo-sets.php', 'cas-content-about-photos.php' ),
	'deploy 3/3: new cas-about WITHOUT sets module (B2 state)'    => array( 'cas-about.php' ),
	'deploy 3/3b: new cas-about, sets module, no companion'       => array( 'cas-about.php', 'cas-about-photo-sets.php' ),

	// Fully deployed.
	'deployed: all three modules present'                         => array( 'cas-about.php', 'cas-about-photo-sets.php', 'cas-content-about-photos.php' ),

	// Rollback, one file at a time, in the runbook's stated reverse order.
	'rollback 1/3: new cas-about + both modules'                  => array( 'cas-about.php', 'cas-about-photo-sets.php', 'cas-content-about-photos.php' ),
	'rollback 2/3: companion removed, cas-about + sets remain'    => array( 'cas-about.php', 'cas-about-photo-sets.php' ),
	'rollback 3/3: sets module removed while new cas-about stays'  => array( 'cas-about.php' ),
	'rollback edge: companion present, sets module gone'          => array( 'cas-content-about-photos.php' ),
	'rollback edge 2: companion + new cas-about, no sets'         => array( 'cas-about.php', 'cas-content-about-photos.php' ),
);

$deployed = $argv[1] ?? '';
$exact_states = array();
if ( $deployed ) {
	$manifest = array(
		'cas-about.php'                => '0bef28d2054355a05638063a4d8312219854953875a433c2986e17968cba6c14',
		'cas-about-photo-sets.php'      => '990f3f5ccf3ccc9de282fa7a1e436bdfa8e8f00931bebc5b899dbe8358c33bc4',
		'cas-content-about-photos.php'  => 'e1219eba481298517cdf5b69df0c839b30d0dfda31af34e6ce0d5959c2299346',
	);
	foreach ( $manifest as $file => $hash ) {
		$path = $deployed . '/' . $file;
		expected( is_readable( $path ) && $hash === hash_file( 'sha256', $path ), 'Pinned deployed bytes do not match: ' . $file );
	}
	foreach ( range( 0, 7 ) as $versions ) {
		$labels = array();
		$files = array();
		foreach ( array_keys( $manifest ) as $index => $file ) {
			$old = ! ( $versions & ( 1 << $index ) );
			$labels[] = $old ? 'deployed' : 'candidate';
			$files[] = ( $old ? 'deployed:' : '' ) . $file;
		}
		$label = 'exact ' . implode( '/', $labels ) . ' (renderer/sets/editor)';
		$states[ $label ] = $files;
		$exact_states[ $label ] = $versions;
	}
}

foreach ( $states as $label => $files ) {
	++$checks;

	$cmd = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' --state';
	$exact = isset( $exact_states[ $label ] );
	if ( $exact ) {
		$cmd .= ' --deployed ' . escapeshellarg( $deployed );
	}
	foreach ( $files as $file ) {
		$cmd .= ' ' . escapeshellarg( $file );
	}

	$output = array();
	$status = 0;
	exec( $cmd . ' 2>&1', $output, $status );

	/*
	 * The child prints its JSON on the last line. Take from the first `{` ON THAT LINE, not the
	 * last `{` in the output — the payload is nested, so the last brace belongs to an inner
	 * object and slicing there yields invalid JSON.
	 */
	$lines = array_values( array_filter( $output, static function ( $l ) { return '' !== trim( $l ); } ) );
	$raw   = $lines ? (string) end( $lines ) : '';
	$at    = strpos( $raw, '{' );
	$result = false === $at ? null : json_decode( substr( $raw, $at ), true );

	try {
		if ( 0 !== $status || ! is_array( $result ) ) {
			throw new RuntimeException( 'child process failed (exit ' . $status . '): ' . trim( $raw ) );
		}

		if ( ! empty( $result['fatal'] ) ) {
			throw new RuntimeException( 'FATAL in this state: ' . $result['fatal'] );
		}

		expected( 'ok' === ( $result['phases']['init'] ?? '' ), 'init must complete' );
		expected( 'ok' === ( $result['phases']['admin_menu'] ?? '' ), 'admin_menu must complete — this is the R1 fatal window' );
		expected( 'ok' === ( $result['phases']['admin_enqueue_scripts'] ?? '' ), 'admin_enqueue_scripts must complete' );
		expected( is_array( $result['pages'] ), 'the page allowlist filter must return an array' );

		// The initializer must have run wherever the sets module is present.
		$sets_file = in_array( 'cas-about-photo-sets.php', $files, true );
		if ( $exact || $sets_file ) {
			expected( 'MISSING' !== $result['snapshot'], 'the initializer should have captured the deck' );
		}

		/*
		 * The two screens register when every module they need is reachable — and "reachable"
		 * includes cas-about.php pulling the sets module in through its guarded require, which
		 * is that file's whole job. A state naming cas-about.php and the companion but not the
		 * sets module therefore still has the sets module at runtime, and correctly registers
		 * both screens. That is the difference between "file present" and "code loaded".
		 */
		/*
		 * The screens need the sets module FILE to be deployed. cas-about.php requires it only
		 * when it is there, so a state with cas-about.php but no sets module file does NOT
		 * register them — which is the honest, intended degradation. Earlier this test assumed
		 * cas-about.php implied the sets module, which was true only because the whole tree was
		 * on disk; the staged tree makes the difference visible.
		 */
		$companion    = in_array( 'cas-content-about-photos.php', $files, true );
		$old_editor = in_array( 'deployed:cas-content-about-photos.php', $files, true );
		$expected_submenus = ( $old_editor || ( $sets_file && $companion ) ) ? 2 : 0;
		expected( $expected_submenus === $result['submenus'], sprintf( 'submenu count: expected %d, got %d', $expected_submenus, $result['submenus'] ) );

		if ( $exact ) {
			$matched = in_array( $exact_states[ $label ], array( 0, 7 ), true );
			foreach ( array( 'start', 'save' ) as $action ) {
				list( $outcome, $wrote, $deck ) = $result[ $action ];
				if ( $matched ) {
					$visible = 'start' === $action ? array( 903, 904, 905, 906, 900, 901, 902 ) : array( 906, 905, 904, 903, 902, 901 );
					expected( 'saved' === $outcome && $wrote && $deck === $visible, $action . ' should succeed on matching bytes: ' . json_encode( $result[ $action ] ) );
				} else {
					expected( in_array( $outcome, array( 'closed', 'blocked' ), true ) && ! $wrote && 7 === count( $deck ),
						$action . ' must preserve the seven-photo deck and write nothing in a mixed version: ' . json_encode( $result[ $action ] ) );
				}
			}
		}

		printf( "  ok    %s\n", $label );
	} catch ( Throwable $e ) {
		++$failures;
		printf( "  FAIL  %s\n          %s\n", $label, $e->getMessage() );
	}
}

echo $failures
	? sprintf( "\nMIXED-LOAD FAILED: %d of %d states\n", $failures, $checks )
	: sprintf( "\nMixed-load OK: %d states%s\n", $checks, $deployed ? ', including exact deployed/candidate Start and Save' : ' (file-present and file-absent boot; pass the deployed directory to test exact writes)' );

exit( $failures ? 1 : 0 );
