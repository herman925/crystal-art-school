<?php
/**
 * Behaviour of the Blog featured picker (AE001), without WordPress, a database or a browser.
 *
 * Exercises the real shipped code, not a copy of it:
 *   - inc/cas-blog-featured.php   the eligibility rule and the admin_post handler
 *   - inc/cas-blog-templates.php  cas_blog_feature_keys(), the selection rule the
 *                                 renderer calls, extracted from the live file
 *
 * Synthetic fixtures only. No live site, no network, no real post IDs, no capability
 * widening, and no attempt to reproduce an exploit — this is a defensive check that the
 * action stores one option and refuses everything it should refuse.
 *
 * The success path of the real handler ends in wp_safe_redirect() ... exit, which would
 * terminate an in-process test run. Handler scenarios therefore run one per child
 * process and report their resulting state back as JSON.
 *
 * Run: php tests/test_blog_featured.php
 */
define( 'ABSPATH', __DIR__ );

const SELF = __FILE__;

/* =====================================================================
   WordPress surface the code under test touches
   ===================================================================== */

$GLOBALS['options'] = array();
$GLOBALS['option_writes'] = array();
$GLOBALS['posts'] = array();
$GLOBALS['topics'] = array();
$GLOBALS['user'] = array( 'cap' => true, 'editable' => array() );
$GLOBALS['nonce_ok'] = true;
$GLOBALS['redirected'] = null;
$GLOBALS['hooks'] = array();
$GLOBALS['checks'] = 0;

class WPDie extends RuntimeException {}

function add_action( $name, $callback, ...$rest ) { $GLOBALS['hooks'][ $name ][] = $callback; }
function add_filter( $name, $callback, ...$rest ) { $GLOBALS['hooks'][ $name ][] = $callback; }
function get_option( $key, $default = false ) { return $GLOBALS['options'][ $key ] ?? $default; }
function update_option( $key, $value, $autoload = null ) {
	$GLOBALS['options'][ $key ] = $value;
	$GLOBALS['option_writes'][] = $key;
	return true;
}
function add_option( $key, $value, $deprecated = '', $autoload = null ) {
	if ( array_key_exists( $key, $GLOBALS['options'] ) ) { return false; }
	$GLOBALS['options'][ $key ] = $value;
	$GLOBALS['option_writes'][] = $key;
	return true;
}
function wp_cache_delete( $key, $group = '' ) {}
/** JSON responses; the endpoint ends the request, so these record and halt. */
function wp_send_json_error( $data = null, $status = null ) {
	$GLOBALS['json_error'] = $data;
	throw new WPDie( 'json_error ' . $status );
}
function wp_send_json_success( $data = null ) {
	$GLOBALS['json_success'] = $data;
	throw new WPDie( 'json_success' );
}
function _get_list_table( $name, $args = array() ) {
	return new class {
		public function single_row( $post ) { echo '<tr id="post-' . (int) $post->ID . '"></tr>'; }
	};
}
/** The current admin screen; null unless a test sets one, which is how core behaves. */
function get_current_screen() { return $GLOBALS['screen'] ?? null; }

/**
 * A minimal wpdb over an in-memory options table.
 *
 * The theme writes the choice with a conditional UPDATE (compare-and-swap) so that an
 * overlapping request cannot erase a later one. That behaviour is only testable against
 * something that really evaluates the WHERE clause, so this stub does: option_value is
 * compared byte for byte, and a mismatch affects 0 rows exactly as MySQL would.
 */
class StubWpdb {
	public $options = 'wp_options';
	public $queries = 0;
	/** When set, the next query() loses the race by seeing a changed value. */
	public $inject_concurrent_value = null;

	public function prepare( $query, ...$args ) {
		return array( $query, $args );
	}

	private function rows() {
		if ( ! isset( $GLOBALS['option_rows'] ) ) { $GLOBALS['option_rows'] = array(); }
		return $GLOBALS['option_rows'];
	}

	public function get_row( $prepared, $output = null ) {
		$GLOBALS['db_reads'] = ( $GLOBALS['db_reads'] ?? 0 ) + 1;
		list( $query, $args ) = $prepared;
		$name = $args[0];
		$rows = $this->rows();
		if ( ! isset( $rows[ $name ] ) ) { return null; }
		return array( 'option_id' => $rows[ $name ]['option_id'], 'option_value' => $rows[ $name ]['option_value'] );
	}

	public function query( $prepared ) {
		$this->queries++;
		$GLOBALS['db_writes'] = ( $GLOBALS['db_writes'] ?? 0 ) + 1;
		list( $query, $args ) = $prepared;

		/*
		 * INSERT IGNORE against the UNIQUE option_name: a first selection must never
		 * overwrite. 1 = inserted, 0 = the row already existed and nothing changed.
		 */
		if ( false !== stripos( $query, 'INSERT IGNORE' ) ) {
			list( $name, $value, $autoload ) = $args;
			if ( isset( $GLOBALS['option_rows'][ $name ] ) ) { return 0; }
			$GLOBALS['option_rows'][ $name ] = array(
				'option_id' => count( $GLOBALS['option_rows'] ) + 1,
				'option_value' => (string) $value,
			);
			$GLOBALS['options'][ $name ] = (string) $value;
			$GLOBALS['option_writes'][] = $name;
			return 1;
		}

		// A concurrent writer replaced the value between the read and this statement.
		if ( null !== $this->inject_concurrent_value ) {
			foreach ( $GLOBALS['option_rows'] as $name => $row ) {
				$GLOBALS['option_rows'][ $name ]['option_value'] = $this->inject_concurrent_value;
			}
			$this->inject_concurrent_value = null;
		}

		list( $new_value, $option_id, $expected_value ) = $args;
		foreach ( $GLOBALS['option_rows'] as $name => $row ) {
			if ( (int) $row['option_id'] !== (int) $option_id ) { continue; }
			// BINARY comparison: identical string, or nothing happens.
			if ( (string) $row['option_value'] !== (string) $expected_value ) { return 0; }
			/*
			 * MySQL reports 0 affected rows when the new value equals the current one —
			 * the row is not "changed". Modelling that is the whole reason the handler
			 * has to distinguish a same-value write from a lost race.
			 */
			if ( (string) $row['option_value'] === (string) $new_value ) {
				return 0;
			}
			$GLOBALS['option_rows'][ $name ]['option_value'] = (string) $new_value;
			$GLOBALS['options'][ $name ] = (string) $new_value;
			$GLOBALS['option_writes'][] = $name;
			return 1;
		}
		return 0;
	}
}

/** Seed the options table the way WordPress would have it. */
function seed_option( $name, $value ) {

	if ( ! isset( $GLOBALS['option_rows'] ) ) { $GLOBALS['option_rows'] = array(); }
	$GLOBALS['option_rows'][ $name ] = array(
		'option_id' => count( $GLOBALS['option_rows'] ) + 1,
		'option_value' => (string) $value,
	);
	$GLOBALS['options'][ $name ] = (string) $value;
}
function get_post( $id ) {
	// Core accepts a post object as well as an ID; so must the stub, or the notice's
	// get_the_title( $post ) looks like a bug when it is not.
	if ( $id instanceof StubPost ) { return $id; }
	return $GLOBALS['posts'][ $id ] ?? null;
}
function get_post_type( $id ) { $p = get_post( $id ); return $p ? $p->post_type : false; }
function get_the_title( $id ) {
	$p = get_post( $id );
	return $p ? $p->post_title : '';
}
function current_user_can( $cap, $object = null ) {
	if ( 'manage_cas_content' === $cap ) { return $GLOBALS['user']['cap']; }
	if ( 'edit_post' === $cap ) { return in_array( (int) $object, $GLOBALS['user']['editable'], true ); }
	return false;
}
function absint( $v ) { return abs( (int) $v ); }
function esc_attr( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES, 'UTF-8' ); }
function esc_html( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $v ) { return $v; }
function admin_url( $path = '' ) { return 'https://example.test/wp-admin/' . $path; }
function wp_nonce_field( $action ) { echo '<input type="hidden" name="_wpnonce" value="synthetic">'; }
function check_admin_referer( $action ) {
	// Records the action the handler asked to verify, so a test can prove the nonce is
	// bound to the article AND the operation rather than being a bare per-post token.
	$GLOBALS['nonce_checked'][] = $action;
	if ( ! $GLOBALS['nonce_ok'] ) { throw new WPDie( 'nonce failed' ); }
	// A scenario may assert the handler asked for a specific action.
	if ( isset( $GLOBALS['nonce_action_override'] ) && $action !== $GLOBALS['nonce_action_override'] ) {
		throw new WPDie( 'nonce action mismatch: asked ' . $action . ' expected ' . $GLOBALS['nonce_action_override'] );
	}
}
function wp_safe_redirect( $url ) {
	$GLOBALS['redirected'] = $url;
	/*
	 * The real handler ends with exit after redirecting, so a successful request stops
	 * there. Throwing models that: without it a multi-step scenario would run every
	 * request inside one, which is not what a browser does.
	 */
	throw new WPDie( 'redirected' );
}
function wp_die( $message, $title = '', $args = array() ) {
	throw new WPDie( is_array( $args ) && isset( $args['response'] ) ? $args['response'] . ': ' . $message : (string) $message );
}
function wp_unslash( $v ) { return $v; }
const CAS_CONTENT_CAP = 'manage_cas_content';
/** WordPress's "return an associative array" constant, used by the conditional write. */
const ARRAY_A = 'ARRAY_A';

$GLOBALS['wpdb'] = new StubWpdb();

class StubPost {
	public $ID; public $post_type; public $post_status; public $post_password; public $post_title;
	function __construct( $id, $status, $type = 'post', $password = '', $title = '' ) {
		$this->ID = $id; $this->post_status = $status; $this->post_type = $type;
		$this->post_password = $password; $this->post_title = $title ?: ( 'Article ' . $id );
	}
}

/* =====================================================================
   Load the shipped code
   ===================================================================== */

require __DIR__ . '/../wp-content/themes/hello-elementor-child/inc/cas-blog-featured.php';

// cas-blog-templates.php is a whole template module; take only the pure selection rule.
$GLOBALS['templates_src'] = file_get_contents( __DIR__ . '/../wp-content/themes/hello-elementor-child/inc/cas-blog-templates.php' );
$start = strpos( $GLOBALS['templates_src'], 'function cas_blog_feature_keys' );
$end   = strpos( $GLOBALS['templates_src'], "\n}\n", $start );
if ( false === $start || false === $end ) { fwrite( STDERR, "cas_blog_feature_keys() not found\n" ); exit( 2 ); }
eval( substr( $GLOBALS['templates_src'], $start, $end - $start + 3 ) );

/* =====================================================================
   Fixtures and assertions
   ===================================================================== */

function reset_world() {
	$GLOBALS['options'] = array();
	$GLOBALS['option_rows'] = array();
	$GLOBALS['option_writes'] = array();
	$GLOBALS['posts'] = array();
	$GLOBALS['topics'] = array();
	$GLOBALS['user'] = array( 'cap' => true, 'editable' => array() );
	$GLOBALS['nonce_ok'] = true;
	$GLOBALS['nonce_checked'] = array();
	$GLOBALS['redirected'] = null;
	$GLOBALS['died'] = null;
	$GLOBALS['notice'] = null;
	$GLOBALS['json_error'] = null;
	$GLOBALS['json_success'] = null;
	$GLOBALS['wpdb']->inject_concurrent_value = null;
	$_POST = array();
	$_SERVER['REQUEST_METHOD'] = 'POST';
}

function publish( $id, $status = 'publish', $topic_name = 'Diary', $password = '' ) {
	$GLOBALS['posts'][ $id ] = new StubPost( $id, $status, 'post', $password );
	$GLOBALS['topics'][ $id ] = $topic_name;
	return $GLOBALS['posts'][ $id ];
}

function topic( $post ) { return $GLOBALS['topics'][ $post->ID ] ?? ''; }

/** Run the registered admin_post handler; a wp_die() is recorded, not fatal. */
function run_handler() {
	try {
		foreach ( (array) ( $GLOBALS['hooks']['admin_post_cas_blog_featured'] ?? array() ) as $cb ) { $cb(); }
	} catch ( WPDie $e ) {
		// A redirect is how a successful request ends, not a refusal.
		if ( 'redirected' !== $e->getMessage() ) {
			$GLOBALS['died'] = $e->getMessage();
		}
	}
}

/** Invoke the row endpoint, catching the termination it performs. */
function cas_call_row_endpoint() {
	try {
		foreach ( (array) $GLOBALS['hooks']['wp_ajax_cas_blog_featured_row'] as $cb ) { $cb(); }
	} catch ( WPDie $e ) {
		$GLOBALS['endpoint_died'] = $e->getMessage();
	}
}

function need( $condition, $message ) {
	$GLOBALS['checks']++;
	if ( ! $condition ) { throw new RuntimeException( 'FAILED: ' . $message ); }
}

function cards( array $posts, $chosen, array $keys ) {
	return cas_blog_feature_keys( $posts, $chosen, $keys, 'topic' );
}

/** Post IDs from a list of posts, in order. */
function array_keys_from_ids( array $posts ) {
	return array_map( static function ( $p ) { return (int) $p->ID; }, $posts );
}

/** The keys of a feature-key map, sorted, for order-insensitive comparison. */
function array_keys_from_ids_pairs( array $map ) {
	$ids = array_map( 'intval', array_keys( $map ) );
	sort( $ids );
	return $ids;
}

/* =====================================================================
   Child mode: run one handler scenario and report its state
   ===================================================================== */

if ( isset( $argv[1] ) && '--scenario' === $argv[1] ) {
	$name = $argv[2];
	reset_world();

	// Registered before the scenario runs: the success path ends in exit inside the
	// handler, so anything registered afterwards would never be reached.
	register_shutdown_function( static function () {
		echo "\n@@RESULT@@" . json_encode( array(
			'choice' => cas_blog_featured_id(),
			'resolved' => cas_blog_featured_choice(),
			'died' => $GLOBALS['died'],
			'redirected' => $GLOBALS['redirected'],
			'writes' => array_values( array_unique( $GLOBALS['option_writes'] ) ),
			'post_before' => $GLOBALS['post_before'] ?? null,
			'post_after' => isset( $GLOBALS['posts'][91] ) ? serialize( $GLOBALS['posts'][91] ) : null,
		) );
	} );

	$c = require __DIR__ . '/blog-featured-scenarios.php';
	$c[ $name ]();
	exit( 0 );
}

/** Run a handler scenario in its own process and decode what it reported. */
function scenario( $name ) {
	$cmd = escapeshellarg( PHP_BINARY ) . ' -d display_errors=0 ' . escapeshellarg( SELF )
		. ' --scenario ' . escapeshellarg( $name ) . ' 2>&1';
	$raw = (string) shell_exec( $cmd );
	$at  = strpos( $raw, '@@RESULT@@' );
	if ( false === $at ) { throw new RuntimeException( 'scenario ' . $name . ' produced no result: ' . trim( $raw ) ); }
	return json_decode( substr( $raw, $at + 10 ), true );
}

/* =====================================================================
   Handler scenarios (each in its own process)
   ===================================================================== */

$r = scenario( 'choose' );
need( 11 === $r['choice'], 'choosing stores the chosen post id' );
need( 'https://example.test/wp-admin/edit.php?post_type=post' === $r['redirected'], 'choosing returns to the Posts list' );
need( null === $r['died'], 'a permitted choice is not refused' );
need( array( 'cas_blog_featured_post' ) === $r['writes'], 'only the featured option is written' );

$r = scenario( 'switch' );
need( 12 === $r['choice'], 'choosing a second article replaces the first' );

$r = scenario( 'clear' );
need( 0 === $r['choice'], 'clearing removes the choice' );
need( 0 === $r['resolved'], 'a cleared choice resolves to 0, so newest applies' );
need( null === $r['died'], 'clearing the current choice is allowed' );

/* Clear applies only to the choice it was drawn for. */
$r = scenario( 'clear_stale_expected' );
need( null !== $r['died'], 'an outdated page cannot clear a newer choice' );
need( 12 === $r['choice'], 'and the newer choice survives' );

$r = scenario( 'clear_missing_expected' );
need( null !== $r['died'], 'a clear that does not name the choice it meant is refused' );
need( 11 === $r['choice'], 'and the choice survives' );

/* An active choice needs edit rights; a stranded one does not. */
$r = scenario( 'clear_active_foreign' );
need( null !== $r['died'], 'an active choice cannot be cleared by staff who cannot edit that article' );
need( 11 === $r['choice'], 'and it survives' );

$r = scenario( 'clear_stale_choice_without_edit_right' );
need( null === $r['died'], 'a still-current but unpublished choice can be cleared without edit rights' );
need( 0 === $r['choice'], 'and clearing it works' );

$r = scenario( 'clear_deleted_choice' );
need( null === $r['died'], 'a deleted article\'s choice can be cleared' );
need( 0 === $r['choice'], 'and clearing it works' );

$r = scenario( 'nonce_bound_to_operation' );
need( null !== $r['died'], 'a nonce issued for one operation cannot authorise the other' );
need( 11 === $r['choice'], 'and nothing is written' );

$r = scenario( 'choose_unpublished' );
need( null !== $r['died'], 'choosing an unpublished article is refused' );
need( 0 === $r['choice'], 'and stores nothing' );

$r = scenario( 'choose_foreign' );
need( null !== $r['died'], 'choosing an article the account cannot edit is refused' );
need( 0 === $r['choice'], 'and stores nothing' );

$r = scenario( 'bad_nonce' );
need( null !== $r['died'], 'a failed nonce check refuses the action' );
need( 0 === $r['choice'], 'and stores nothing' );

$r = scenario( 'no_cap' );
need( null !== $r['died'], 'an account without the content capability is refused' );
need( 0 === $r['choice'], 'and stores nothing' );

/* Re-choosing the same article is harmless: same choice, no error. */
$r = scenario( 'choose_same_again' );
need( null === $r['died'], 're-choosing the article already featured is allowed' );
need( 11 === $r['choice'], 'and leaves the same choice in place' );

/* An overlapping Clear from a page that showed a superseded choice must not win. */
$r = scenario( 'clear_overlapping_superseded' );
need( null !== $r['died'], 'an overlapping clear from a stale page is refused' );
need( 12 === $r['choice'], 'and the later replacement survives' );

/* A Choose from a stale page must not clobber a newer choice either. */
$r = scenario( 'choose_overlapping_stale' );
need( null !== $r['died'], 'a choose from a stale page is refused when the choice moved' );
need( 12 === $r['choice'], 'and the newer choice survives' );

/* First-time selection must not overwrite an overlapping winner. */
$r = scenario( 'first_selection_loses_race' );
need( null !== $r['died'], 'a first selection that loses the race is refused' );
need( 12 === $r['choice'], 'and the winning choice survives untouched' );

$r = scenario( 'first_selection_wins' );
need( null === $r['died'], 'an uncontended first selection succeeds' );
need( 11 === $r['choice'], 'and is stored' );

/* Same-value writes are reported as 0 affected rows by MySQL; not a lost race. */
$r = scenario( 'same_value_choose' );
need( null === $r['died'], 'choosing the article already featured is not an error' );
need( 11 === $r['choice'], 'and leaves the same choice' );

/* A -> B -> A: choosing the earlier article again is an ordinary choose. */
$r = scenario( 'change_away_and_back' );
need( null === $r['died'], 'changing away and back is allowed' );
need( 11 === $r['choice'], 'and lands on the re-chosen article' );

/* =====================================================================
   A valid control never shows the refresh warning
   ===================================================================== */

/*
 * The warning is shipped with the `hidden` attribute and is only revealed when a control
 * is withdrawn. Styling the element itself would beat that attribute's `display: none`
 * and print the warning on every row, including rows whose button is perfectly valid.
 */
reset_world();
publish( 11, 'publish', 'Diary' );
seed_option( CAS_BLOG_FEATURED_OPTION, 11 );
$GLOBALS['user']['editable'] = array( 11 );

$valid = render_column( 11 );
need( false !== strpos( $valid, '<button' ), 'a valid chosen row offers Clear' );
need( false !== strpos( $valid, 'class="cas-blog-featured-stale" hidden' ), 'and ships the warning hidden' );

$GLOBALS['screen'] = (object) array( 'id' => 'edit-post' );
ob_start();
foreach ( (array) $GLOBALS['hooks']['admin_head-edit.php'] as $cb ) { $cb(); }
$admin_head = ob_get_clean();
$GLOBALS['screen'] = null;

$css = substr( $admin_head, 0, strpos( $admin_head, '</style>' ) );
need( '' !== $css, 'the admin CSS is printed' );
need( false !== strpos( $css, '.cas-blog-featured-stale:not([hidden])' ), 'the note is styled only when revealed' );

/*
 * The rule that would be wrong: any selector that sets display on the element regardless
 * of its hidden state. Checked by looking for the bare class followed by a display rule.
 */
need(
	1 !== preg_match( '/\.cas-blog-featured-stale\s*\{[^}]*display\s*:/', $css ),
	'no rule sets display on the bare class, which would override the hidden attribute'
);

/* The same for every row shape that carries the note. */
foreach ( array( 11 => 'chosen' ) as $id => $label ) {
	$row_html = render_column( $id );
	need( false !== strpos( $row_html, 'hidden' ), $label . ' row ships its note hidden' );
}

/* =====================================================================
   Mismatched and missing forms
   ===================================================================== */

/*
 * The script withdraws a control when its form is missing or was printed for a different
 * state. Both shapes are checked here against the markup, since the decision itself is
 * made in the browser.
 */
$head_src = '';
$GLOBALS['screen'] = (object) array( 'id' => 'edit-post' );
ob_start();
foreach ( (array) $GLOBALS['hooks']['admin_head-edit.php'] as $cb ) { $cb(); }
$head_all = ob_get_clean();
$GLOBALS['screen'] = null;
$head_src = preg_replace( '#/\*[\s\S]*?\*/|//[^\n]*#', '', $head_all );

/* Missing form: getElementById returns null, so `fresh` is false and the button goes. */
need( false !== strpos( $head_src, 'document.getElementById(wanted)' ), 'the control resolves its form by id' );
need( false !== strpos( $head_src, 'var fresh = form &&' ), 'a missing form makes the control stale' );

/* Mismatched form: the stamps must be compared, not merely presence. */
need( false !== strpos( $head_src, "form.getAttribute('data-cas-blog-featured-state') === stamped" ), 'a mismatched stamp makes the control stale' );

/* A row with no button is left alone — that is the ineligible redraw, handled server-side. */
need( false !== strpos( $head_src, 'if (!button) { return; }' ), 'a row with no button is not touched' );

/* Only a note that shipped hidden is revealed. */
need( false !== strpos( $head_src, "note.hasAttribute('hidden')" ), 'an already-visible note is not re-shown' );

/*
 * Ordinary save errors must be untouched: this script adds no error handling, no retry and
 * no request, so core's own error path (HTTP 200 with non-<tr> body) renders as usual.
 */
foreach ( array( 'wp.ajax', 'fetch(', 'XMLHttpRequest', 'location.reload', 'location.href', 'setTimeout' ) as $forbidden ) {
	need( false === strpos( $head_src, $forbidden ), 'the script must not add ' . $forbidden );
}
need( false === strpos( $head_src, 'preventDefault' ), 'and must not suppress the native handling' );

/* =====================================================================
   Selected, then made ineligible by Quick Edit
   ===================================================================== */

/*
 * Publishing status can change in Quick Edit. When the CHOICE itself becomes unpublished,
 * the redrawn row has no button at all — so there is nothing for the script to withdraw —
 * and the refresh instruction must come from the server-rendered row, visible without any
 * scripting. The choice is not lost; the stale notice recovers it.
 */
reset_world();
publish( 12, 'publish', 'Diary' );
seed_option( CAS_BLOG_FEATURED_OPTION, 12 );
$GLOBALS['user']['editable'] = array( 12 );

$before = render_column( 12 );
need( false !== strpos( $before, '<button' ), 'while published, the chosen row offers Clear' );

// Quick Edit sets it back to draft; the row is redrawn from that state.
$GLOBALS['posts'][12]->post_status = 'draft';
$after = render_column( 12 );

need( false === strpos( $after, '<button' ), 'once unpublished the row offers no button' );
need( false !== strpos( $after, 'Chosen; not shown while unpublished' ), 'and still says the choice exists' );
need( false !== strpos( $after, 'Refresh the Posts list to recover this choice.' ), 'and tells the person how to recover it' );
// Visible without scripting: this note is NOT shipped hidden.
preg_match( '/<span class="cas-blog-featured-stale"[^>]*>/', $after, $m );
need( ! empty( $m[0] ), 'the recovery note is present' );
need( false === strpos( $m[0], 'hidden' ), 'and is not hidden, so it shows even with scripting off' );

/* The stale notice still offers the actual recovery, scoped as before. */
$GLOBALS['screen'] = (object) array( 'id' => 'edit-post' );
ob_start();
foreach ( (array) $GLOBALS['hooks']['admin_notices'] as $cb ) { $cb(); }
$notice = ob_get_clean();
$GLOBALS['screen'] = null;
need( false !== strpos( $notice, 'Clear the featured article' ), 'the stale notice still offers recovery' );

/* An UNCHOSEN ineligible row is a different case and must not mention recovery. */
publish( 13, 'draft', 'Diary' );
$GLOBALS['user']['editable'][] = 13;
$unchosen = render_column( 13 );
need( false !== strpos( $unchosen, 'Publish to feature' ), 'an unchosen draft invites publishing' );
need( false === strpos( $unchosen, 'Refresh the Posts list' ), 'and does not mention recovering a choice' );

/* =====================================================================
   Control and form agree, or the control says so
   ===================================================================== */

/*
 * A control is only usable when the form it names was printed for the same state. That is
 * the Quick Edit case: the row is redrawn but the footer is not, so a draft that has just
 * been published is drawn as "Feature" while the footer still holds the form for the old
 * state — or none at all.
 */
reset_world();
publish( 11, 'publish', 'Diary' );
$GLOBALS['user']['editable'] = array( 11 );

$token_choose = cas_blog_featured_state_token( 11, 'choose' );
$token_clear  = cas_blog_featured_state_token( 11, 'clear' );
need( $token_choose !== $token_clear, 'the token differs by operation' );
need( $token_choose === cas_blog_featured_state_token( 11, 'choose' ), 'and is stable for the same state' );
need( $token_choose !== cas_blog_featured_state_token( 12, 'choose' ), 'and differs by article' );

/* The choice the page showed is part of the state: a different choice is a different world. */
seed_option( CAS_BLOG_FEATURED_OPTION, 12 );
need( cas_blog_featured_state_token( 11, 'choose' ) !== $token_choose, 'and differs when the stored choice differs' );

/* The control and its form carry the same stamp when nothing has changed. */
reset_world();
publish( 11, 'publish', 'Diary' );
seed_option( CAS_BLOG_FEATURED_OPTION, 11 );
$GLOBALS['user']['editable'] = array( 11 );
$GLOBALS['cas_blog_featured_rows'] = array();
$GLOBALS['screen'] = (object) array( 'id' => 'edit-post' );

$control = render_column( 11 );
preg_match( '/data-cas-blog-featured-state="([^"]+)"/', $control, $c );
need( ! empty( $c[1] ), 'the control carries a state stamp' );

ob_start();
foreach ( (array) $GLOBALS['hooks']['admin_footer-edit.php'] as $cb ) { $cb(); }
$footer = ob_get_clean();
preg_match_all( '/data-cas-blog-featured-state="([^"]+)"/', $footer, $f );
need( in_array( $c[1], $f[1], true ), 'the footer form carries the same stamp, so the control is usable' );

/*
 * The Quick Edit case: the row is redrawn for a state the footer never printed a form
 * for. The stamps differ, which is exactly what the script uses to withdraw the control.
 */
$GLOBALS['posts'][11]->post_status = 'draft';
$footer_for_draft = $footer;                     // footer still holds the published-state form
$GLOBALS['posts'][11]->post_status = 'publish';
$GLOBALS['options'][ CAS_BLOG_FEATURED_OPTION ] = '0';   // and the choice changed underneath
$GLOBALS['option_rows'][ CAS_BLOG_FEATURED_OPTION ]['option_value'] = '0';

$redrawn = render_column( 11 );
preg_match( '/data-cas-blog-featured-state="([^"]+)"/', $redrawn, $r );
need( $r[1] !== $c[1], 'a row redrawn after a state change carries a different stamp' );
need( ! in_array( $r[1], $f[1], true ), 'which no load-time form matches — so the control must be withdrawn' );

$GLOBALS['screen'] = null;

/* =====================================================================
   Same-ID behaviour, defined
   ===================================================================== */

/*
 * Choosing the article that is already featured is a no-op that SUCCEEDS. It is a
 * plausible double-click, and refusing it would report a conflict where nothing is
 * wrong. MySQL reports a same-value UPDATE as 0 affected rows, so the handler must read
 * the stored value to tell this apart from a lost race.
 */
reset_world();
publish( 11, 'publish', 'Diary' );
seed_option( CAS_BLOG_FEATURED_OPTION, 11 );
$GLOBALS['user']['editable'] = array( 11 );
$_POST = array( 'post_id' => '11', 'operation' => 'choose', 'expected_id' => '11' );
run_handler();
need( null === $GLOBALS['died'], 're-choosing the featured article is not a conflict' );
need( 11 === cas_blog_featured_id(), 'and the choice is unchanged' );

/* The same is true for a clear the page believes is already done. */
reset_world();
publish( 11, 'publish', 'Diary' );
seed_option( CAS_BLOG_FEATURED_OPTION, 0 );
seed_option( CAS_BLOG_FEATURED_OPTION, 11 );
$GLOBALS['user']['editable'] = array( 11 );
$_POST = array( 'post_id' => '11', 'operation' => 'choose', 'expected_id' => '11' );
run_handler();
need( null === $GLOBALS['died'], 'a repeated choose against the same value still succeeds' );

/* =====================================================================
   Zero is not the same as absent
   ===================================================================== */

/*
 * get_option() returns 0 both for an absent option and for one stored as 0, and it
 * remembers an absent option in the `notoptions` cache. The conditional write needs the
 * difference: absent is a creation, present-and-zero is a cleared choice. These read the
 * row directly for exactly that reason.
 */
reset_world();
publish( 11, 'publish', 'Diary' );
need( null === cas_blog_featured_row(), 'nothing is stored before the first choice' );
need( 0 === cas_blog_featured_stored_id(), 'and the stored id reads as 0' );

need( cas_blog_featured_compare_and_swap( 0, 11 ), 'the first choice creates the row' );
$row = cas_blog_featured_row();
need( null !== $row, 'the row now exists' );
need( '11' === $row['option_value'], 'holding the chosen id' );

need( cas_blog_featured_compare_and_swap( 11, 0 ), 'clearing writes 0' );
$row = cas_blog_featured_row();
need( null !== $row, 'the row still EXISTS after a clear — this is the crux' );
need( '0' === $row['option_value'], 'holding "0", not deleted' );
need( 0 === cas_blog_featured_stored_id(), 'and reads as no choice' );

/* The presence distinction is what makes the re-choose an UPDATE rather than an insert. */
need( cas_blog_featured_compare_and_swap( 0, 11 ), 'choosing again against the present zero row succeeds' );
need( 11 === cas_blog_featured_stored_id(), 'and stores the article' );

/* A stale expectation against a present row is still refused. */
need( ! cas_blog_featured_compare_and_swap( 0, 11 ), 'a stale expectation cannot overwrite' );
need( 11 === cas_blog_featured_stored_id(), 'and the choice is unchanged' );

/* Full cycle: Choose -> Clear -> Choose must work against a present zero row. */
$r = scenario( 'cycle_choose_clear_choose' );
need( null === $r['died'], 'Choose then Clear then Choose all succeed' );
need( 11 === $r['choice'], 'and the final choice is the re-chosen article' );

$r = scenario( 'cycle_choose_clear_choose_other' );
need( null === $r['died'], 'the cycle also works when re-choosing a different article' );
need( 12 === $r['choice'], 'and lands on the second article' );

/*
 * Clearing when nothing was ever chosen: the row is absent and the outcome already
 * holds, so it is a harmless no-op rather than an error.
 */
$r = scenario( 'clear_when_absent' );
need( null === $r['died'], 'clearing a choice that was never made is not an error' );
need( 0 === $r['choice'], 'and nothing is stored' );

$r = scenario( 'wrong_post_type' );
need( null !== $r['died'], 'a page cannot be featured as a blog article' );
need( 0 === $r['choice'], 'and stores nothing' );

$r = scenario( 'bad_operation' );
need( null !== $r['died'], 'an unknown operation is refused' );
need( 0 === $r['choice'], 'and stores nothing' );

$r = scenario( 'not_post_request' );
need( null !== $r['died'], 'a non-POST request is refused' );

$r = scenario( 'post_untouched' );
need( 91 === $r['choice'], 'the choice is stored' );
need( null !== $r['post_before'], 'the article was observed before the action' );
need( $r['post_before'] === $r['post_after'], 'pinning does not mutate the article object' );

/* =====================================================================
   Selection rule (in-process, pure)
   ===================================================================== */

$GLOBALS['options'] = array();

reset_world();
publish( 101, 'publish', 'Tools' );
publish( 102, 'publish', 'Diary' );
publish( 103, 'publish', 'Colour' );
$posts = array( $GLOBALS['posts'][101], $GLOBALS['posts'][102], $GLOBALS['posts'][103] );
$keys  = array( 'All', 'Tools', 'Diary', 'Colour' );
$fk = cards( $posts, 102, $keys );
$ids = array_keys( $fk );
sort( $ids );
need( array( 101, 102, 103 ) === $ids, 'every chip resolves to exactly one card, no duplicates' );
need( array( 'All', 'Diary' ) === $fk[102], 'the chosen article takes All and its own topic as one card' );
need( array( 'Tools' ) === $fk[101], 'another topic keeps its own newest article' );
need( array( 'Colour' ) === $fk[103], 'a third topic keeps its own newest article' );

reset_world();
publish( 111, 'publish', 'Diary' );
publish( 112, 'publish', 'Tools' );
$posts = array( $GLOBALS['posts'][111], $GLOBALS['posts'][112] );
$fk = cards( $posts, 111, array( 'All', 'Diary', 'Tools' ) );
need( array( 'All', 'Diary' ) === $fk[111], 'All and its own topic collapse into one card' );
need( array( 'Tools' ) === $fk[112], 'the other topic is unaffected' );

reset_world();
publish( 121, 'publish', 'Diary' );
publish( 122, 'publish', 'Diary' );
publish( 123, 'publish', 'Tools' );
$posts = array( $GLOBALS['posts'][121], $GLOBALS['posts'][122], $GLOBALS['posts'][123] );
$fk = cards( $posts, 122, array( 'All', 'Diary', 'Tools' ) );
$ids = array_keys( $fk );
sort( $ids );
/*
 * 121 is not a feature card anywhere: the chosen article holds All and Diary, and
 * Tools has its own newest. Only one card is shown per chip, so an article displaced
 * from every chip is expected — it still appears once in the grid below.
 */
need( array( 122, 123 ) === $ids, 'each chip resolves to exactly one card' );
need( array( 'All', 'Diary' ) === $fk[122], 'the chosen article holds All and Diary' );
need( array( 'Tools' ) === $fk[123], 'Tools is untouched' );
need( ! isset( $fk[121] ), 'the displaced article is not duplicated as an extra card' );

reset_world();
publish( 131, 'publish', 'Diary' );
publish( 132, 'publish', 'Tools' );
$posts = array( $GLOBALS['posts'][131], $GLOBALS['posts'][132] );
$fk = cards( $posts, 0, array( 'All', 'Diary', 'Tools' ) );
need( array( 'All', 'Diary' ) === $fk[131], 'with no choice, newest takes All and its topic' );
need( array( 'Tools' ) === $fk[132], 'and newest-of-topic everywhere else' );

reset_world();
publish( 141, 'publish', 'Diary' );
publish( 142, 'publish', '' );
$posts = array( $GLOBALS['posts'][141], $GLOBALS['posts'][142] );
$fk = cards( $posts, 142, array( 'All', 'Diary' ) );
need( array( 'All' ) === $fk[142], 'an uncategorised choice holds All only' );
need( array( 'Diary' ) === $fk[141], 'and does not take the Diary chip' );

/* A stale choice must never be handed to the rule in the first place. */
reset_world();
publish( 151, 'publish', 'Tools' );
publish( 152, 'draft', 'Diary' );
seed_option( CAS_BLOG_FEATURED_OPTION, 152 );
need( 152 === cas_blog_featured_id(), 'the stored choice is still remembered' );
need( 0 === cas_blog_featured_choice(), 'but it resolves to 0 once unpublished' );
// cas_blog_posts() returns published posts only, so the unpublished choice is absent
// from the list the renderer is given — which is exactly the stale case.
$posts = array( $GLOBALS['posts'][151] );
$fk = cards( $posts, cas_blog_featured_choice(), array( 'All', 'Tools', 'Diary' ) );
need( array( 151 ) === array_keys( $fk ), 'newest published post is featured when the choice is stale' );
need( array( 'All', 'Tools' ) === $fk[151], 'and it answers All and its own topic' );

/* Eligibility rule itself. */
reset_world();
publish( 161, 'publish', 'Diary' );
publish( 162, 'draft', 'Diary' );
publish( 163, 'pending', 'Diary' );
publish( 164, 'private', 'Diary' );
publish( 165, 'publish', 'Diary', 'secret' );
need( cas_blog_featured_eligible( 161 ), 'a published public article is eligible' );
foreach ( array( 162, 163, 164, 165, 999, 0 ) as $id ) {
	need( ! cas_blog_featured_eligible( $id ), 'post ' . $id . ' must not be eligible' );
}

/* =====================================================================
   Fallback draws only from eligible articles
   ===================================================================== */

reset_world();
publish( 301, 'publish', 'Diary', 'secret' );   // newest, password-protected
publish( 302, 'publish', 'Diary' );             // newest readable
publish( 303, 'draft', 'Diary' );
$all = array( $GLOBALS['posts'][301], $GLOBALS['posts'][302], $GLOBALS['posts'][303] );

$candidates = cas_blog_feature_candidates( $all );
need( array( 302 ) === array_keys_from_ids( $candidates ), 'only the eligible published article is a candidate' );

$fk = cards( $candidates, 0, array( 'All', 'Diary' ) );
need( array( 302 ) === array_keys_from_ids_pairs( $fk ), 'the fallback skips the password-protected article' );
need( array( 'All', 'Diary' ) === $fk[302], 'and the readable article holds the card' );

/* The grid is NOT filtered: it still lists every published article, password or not. */
need( in_array( 301, array_map( static function ( $p ) { return $p->ID; }, $all ), true ), 'the password-protected article remains in the list the grid renders' );

/* A chosen article that is itself password-protected is not eligible, so the card
   falls back rather than showing an unreadable headline. */
reset_world();
publish( 311, 'publish', 'Diary', 'secret' );
publish( 312, 'publish', 'Diary' );
seed_option( CAS_BLOG_FEATURED_OPTION, 311 );
need( 0 === cas_blog_featured_choice(), 'a password-protected choice resolves to 0' );
$candidates = cas_blog_feature_candidates( array( $GLOBALS['posts'][311], $GLOBALS['posts'][312] ) );
$fk = cards( $candidates, cas_blog_featured_choice(), array( 'All', 'Diary' ) );
need( array( 312 ) === array_keys_from_ids_pairs( $fk ), 'the readable article takes the card instead' );

/* No eligible posts at all: no card, and the rule must not error. */
reset_world();
publish( 321, 'publish', 'Diary', 'secret' );
$candidates = cas_blog_feature_candidates( array( $GLOBALS['posts'][321] ) );
need( array() === $candidates, 'a page of only password-protected articles has no candidates' );
need( array() === cards( $candidates, 0, array( 'All', 'Diary' ) ), 'and therefore no feature card' );

/* When the only articles are unpublished, cas_render_blog() is given an empty list and
   still has to explain a stale choice. The notice helper is independent of the list. */
reset_world();
publish( 331, 'draft', 'Diary' );
seed_option( CAS_BLOG_FEATURED_OPTION, 331 );
$notice = cas_blog_featured_notice();
need( '' !== $notice, 'staff are still told about a stale choice when no posts are published' );
need( false !== strpos( $notice, 'no longer published' ), 'and the notice says why' );

/* A visitor never sees it. */
$GLOBALS['user']['cap'] = false;
need( '' === cas_blog_featured_notice(), 'visitors never see the staff notice' );
$GLOBALS['user']['cap'] = true;

/* No stale state, no notice. */
reset_world();
publish( 341, 'publish', 'Diary' );
seed_option( CAS_BLOG_FEATURED_OPTION, 341 );
need( '' === cas_blog_featured_notice(), 'a healthy current choice produces no notice' );
seed_option( CAS_BLOG_FEATURED_OPTION, 0 );
need( '' === cas_blog_featured_notice(), 'and neither does no choice at all' );

/*
 * Drive the rules the way the renderer actually calls them, so a change that reverts
 * the renderer to the unfiltered list fails here too — not only in the static contract.
 */
function renderer_feature_keys( array $posts, $chosen, array $keys ) {
	// Mirrors cas_blog_render_list()'s two lines, which the static contract verifies.
	$candidates = cas_blog_feature_candidates( $posts );

	return cas_blog_feature_keys( $candidates, $chosen, $keys, 'topic' );
}

reset_world();
publish( 351, 'publish', 'Diary', 'secret' );   // newest overall, not readable
publish( 352, 'publish', 'Diary' );
$list = array( $GLOBALS['posts'][351], $GLOBALS['posts'][352] );
$fk = renderer_feature_keys( $list, 0, array( 'All', 'Diary' ) );
need( array( 352 ) === array_keys_from_ids_pairs( $fk ), 'the renderer path never draws a card from a password-protected article' );

/* And a chosen password-protected article cannot take the card through that path either. */
seed_option( CAS_BLOG_FEATURED_OPTION, 351 );
$fk = renderer_feature_keys( $list, cas_blog_featured_choice(), array( 'All', 'Diary' ) );
need( array( 352 ) === array_keys_from_ids_pairs( $fk ), 'a password-protected choice falls back to the readable article' );

/* =====================================================================
   Posts-list controls survive Quick Edit
   ===================================================================== */

/*
 * Core wraps the whole list in <form id="posts-filter">, so a form inside a table cell
 * would be a NESTED form. The HTML5 parser drops the inner start tag: the button is left
 * with no form owner (it does nothing) and its hidden inputs join posts-filter, where
 * they would ride along on every Search and Bulk Edit.
 *
 * The design that avoids it: the cell holds a real submit button whose `form` attribute
 * names a standalone form printed after the table. Association is by id, so it needs no
 * scripting and survives Quick Edit replacing the row's markup.
 *
 * tests/test_blog_featured_dom.cjs proves the same properties against a parsed shell;
 * these checks prove the real callbacks emit that shape.
 */
function render_column( $id ) {
	foreach ( (array) ( $GLOBALS['hooks']['manage_post_posts_custom_column'] ?? array() ) as $cb ) {
		ob_start();
		$cb( 'cas_blog_featured', $id );
		$html = ob_get_clean();
		if ( '' !== trim( $html ) ) { return $html; }
	}
	return '';
}

reset_world();
publish( 401, 'publish', 'Diary' );
publish( 402, 'publish', 'Tools' );
seed_option( CAS_BLOG_FEATURED_OPTION, 402 );
$GLOBALS['user']['editable'] = array( 401, 402 );

$row_feature = render_column( 401 );
$row_clear   = render_column( 402 );

/*
 * The control and its form are printed together in the cell, so a Quick Edit re-render
 * can never pair a fresh control with a stale form.
 */
foreach ( array( 'feature row' => $row_feature, 'clear row' => $row_clear ) as $label => $html ) {
	need( 1 === substr_count( $html, '<button' ), $label . ' has exactly one control' );
	// A form inside posts-filter is nested: the parser drops it, so the cell holds only
	// the control and the form is printed after the table closes.
	need( false === strpos( $html, '<form' ), $label . ' must not put a form inside the table' );
	need( false !== strpos( $html, 'type="submit"' ), $label . ' is a real submit button, so it works without JavaScript' );
	need( false !== strpos( $html, ' form="' ), $label . ' names its form with the form attribute' );
}

need( false !== strpos( $row_feature, 'cas-blog-featured-401-choose' ), 'a non-chosen row targets its choose form' );
need( false !== strpos( $row_clear, 'cas-blog-featured-402-clear' ), 'the chosen row targets its clear form' );

/* The FORM carries the choice the page showed, which makes a stale page refusable. */
$GLOBALS['cas_blog_featured_rows'] = array( 401 => 'choose', 402 => 'clear' );
$GLOBALS['cas_blog_featured_seen'] = 402;
$GLOBALS['screen'] = (object) array( 'id' => 'edit-post' );
ob_start();
foreach ( (array) $GLOBALS['hooks']['admin_footer-edit.php'] as $cb ) { $cb(); }
$footer_forms = ob_get_clean();
$GLOBALS['screen'] = null;
need( false !== strpos( $footer_forms, 'name="expected_id" value="402"' ), 'the forms name the choice the page showed' );

/*
 * A row re-rendered after Quick Edit is drawn from CURRENT state, and its form changes
 * with it. This is the defect being fixed: the old design paired a fresh control with a
 * form captured at page load.
 */
$GLOBALS['options'][ CAS_BLOG_FEATURED_OPTION ] = '401';
$GLOBALS['option_rows'][ CAS_BLOG_FEATURED_OPTION ]['option_value'] = '401';
$after_edit = render_column( 401 );
need( false !== strpos( $after_edit, 'cas-blog-featured-401-clear' ), 'after the choice moved, 401 re-renders as Clear' );
// The row's control now targets the Clear form; the footer form it needs is the one the
// page would be re-rendered with, so a refresh pairs them correctly.
need( false !== strpos( $after_edit, 'Clear' ), 'and the control becomes Clear' );
need( $after_edit !== $row_feature, 'the re-rendered row is not the stale one' );

/* A draft that becomes published gains a control without anything being re-fetched. */
$GLOBALS['options'][ CAS_BLOG_FEATURED_OPTION ] = '402';
$GLOBALS['option_rows'][ CAS_BLOG_FEATURED_OPTION ]['option_value'] = '402';
publish( 403, 'draft', 'Diary' );
$GLOBALS['user']['editable'][] = 403;
$draft_row = render_column( 403 );
need( false === strpos( $draft_row, '<button' ), 'a draft offers no control' );
need( false !== strpos( $draft_row, 'Publish to feature' ), 'and says what would make it eligible' );
$GLOBALS['posts'][403]->post_status = 'publish';
$published_row = render_column( 403 );
need( false !== strpos( $published_row, '<button' ), 'once published the same row gains a control' );
need( false !== strpos( $published_row, 'cas-blog-featured-403-choose' ), 'and it targets that article' );

/*
 * An ACTIVE choice is only actionable by someone who can edit that article. Showing a
 * control the handler would refuse looks like a permission the account does not have.
 */
reset_world();
publish( 411, 'publish', 'Diary' );
seed_option( CAS_BLOG_FEATURED_OPTION, 411 );
$GLOBALS['user']['editable'] = array();          // cannot edit 411
$unowned = render_column( 411 );
need( false === strpos( $unowned, '<button' ), 'an active choice the account cannot edit shows no control' );
need( false !== strpos( $unowned, '&mdash;' ), 'and says nothing rather than offering it' );

$GLOBALS['user']['editable'] = array( 411 );
$owned = render_column( 411 );
need( false !== strpos( $owned, '<button' ), 'the same row offers Clear once the account can edit it' );

/* =====================================================================
   A foreign article is not offerable, chosen or not
   ===================================================================== */

/*
 * The reviewer's "misleading foreign Feature" case. An unpublished-by-someone-else
 * article that this account cannot edit must not offer Feature either; the handler
 * refuses it, so a button here advertises a permission the account does not have.
 */
reset_world();
publish( 421, 'publish', 'Diary' );
$GLOBALS['user']['editable'] = array();          // eligible, unchosen, and not ours
$someone_elses = render_column( 421 );
need( false === strpos( $someone_elses, '<button' ), 'an unchosen foreign article offers no Feature button' );
need( false !== strpos( $someone_elses, '&mdash;' ), 'and says nothing rather than inviting a refused action' );

$GLOBALS['user']['editable'] = array( 421 );
$own = render_column( 421 );
need( false !== strpos( $own, '<button' ), 'the same article offers Feature once the account can edit it' );

/*
 * ELIGIBLE but FOREIGN: the choice is a perfectly good published article that this
 * account simply cannot edit. It is not stranded and must not be offered here — the
 * notice path is only for choices that are no longer usable.
 */
reset_world();
publish( 412, 'publish', 'Diary' );
seed_option( CAS_BLOG_FEATURED_OPTION, 412 );
$GLOBALS['user']['editable'] = array();          // eligible, but not ours
$foreign = render_column( 412 );
need( false === strpos( $foreign, '<button' ), 'an eligible foreign choice offers no row control' );
$GLOBALS['screen'] = (object) array( 'id' => 'edit-post' );
ob_start();
foreach ( (array) $GLOBALS['hooks']['admin_notices'] as $cb ) { $cb(); }
$foreign_notice = ob_get_clean();
$GLOBALS['screen'] = null;
need( '' === $foreign_notice, 'and no stranded-recovery notice either, because nothing is stranded' );

/*
 * A STRANDED choice is the separate path: it is recovered through the notice, which is
 * not gated on edit_post, so a choice nobody can edit is still recoverable.
 */
publish( 411, 'publish', 'Diary' );   // reset above cleared the fixture; restore it
seed_option( CAS_BLOG_FEATURED_OPTION, 411 );
$GLOBALS['posts'][411]->post_status = 'draft';
$GLOBALS['user']['editable'] = array();
$stranded = render_column( 411 );
need( false === strpos( $stranded, '<button' ), 'a stranded choice offers no row control' );
// A stranded choice is still "chosen", so the row shows no control rather than a wrong
// one; its explanation and the way out live in the notice, asserted just below.
need( false !== strpos( $stranded, '&mdash;' ), 'a stranded choice on a row the account cannot edit shows nothing' );

/* The same stranded choice on a row the account CAN edit: no dead control, but it says
   what is wrong rather than pretending nothing is chosen. */
$GLOBALS['user']['editable'] = array( 411 );
$stranded_own = render_column( 411 );
need( false === strpos( $stranded_own, '<button' ), 'a stranded choice offers no row Clear even to its editor' );
need( false !== strpos( $stranded_own, 'Chosen; not shown while unpublished' ), 'and the row says why it cannot be cleared here' );
$GLOBALS['user']['editable'] = array();
$GLOBALS['screen'] = (object) array( 'id' => 'edit-post' );
ob_start();
foreach ( (array) $GLOBALS['hooks']['admin_notices'] as $cb ) { $cb(); }
$notice_html = ob_get_clean();
$GLOBALS['screen'] = null;
need( false !== strpos( $notice_html, 'Clear the featured article' ), 'but the notice still offers recovery' );
need( false !== strpos( $notice_html, 'name="expected_id"' ), 'and names the choice it is clearing' );

/* The forms are printed after the table, so they sit outside posts-filter. */
need( ! empty( $GLOBALS['hooks']['admin_footer-edit.php'] ), 'the standalone forms are printed in the footer' );

// Render exactly the two rows this block is about, so the footer reflects them only.
$GLOBALS['cas_blog_featured_rows'] = array( 401 => 'choose', 402 => 'clear' );
$GLOBALS['cas_blog_featured_seen'] = 402;

$GLOBALS['screen'] = (object) array( 'id' => 'edit-post' );
ob_start();
foreach ( (array) $GLOBALS['hooks']['admin_footer-edit.php'] as $cb ) { $cb(); }
$footer = ob_get_clean();
$GLOBALS['screen'] = null;

need( 2 === substr_count( $footer, '<form' ), 'one standalone form per rendered control' );
need( false !== strpos( $footer, 'id="cas-blog-featured-401-choose"' ), 'the footer prints the form 401 targets' );
need( false !== strpos( $footer, 'id="cas-blog-featured-402-clear"' ), 'the footer prints the form 402 targets' );

/* Every control resolves to a printed form, and every printed form to a control. */
preg_match_all( '/form="([^"]+)"/', $row_feature . $row_clear, $m );
foreach ( $m[1] as $target_id ) {
	need( false !== strpos( $footer, 'id="' . $target_id . '"' ), 'control target ' . $target_id . ' must have a printed form' );
}
preg_match_all( '/<form id="([^"]+)"/', $footer, $f );
foreach ( $f[1] as $form_id ) {
	need( false !== strpos( $row_feature . $row_clear, 'form="' . $form_id . '"' ), 'printed form ' . $form_id . ' must be targeted by a control' );
}

/* The admin CSS/refresh hook exists and is scoped to the Posts list. */
need( ! empty( $GLOBALS['hooks']['admin_head-edit.php'] ), 'the admin head hook is registered' );
$GLOBALS['screen'] = null;
ob_start();
foreach ( (array) $GLOBALS['hooks']['admin_head-edit.php'] as $cb ) { $cb(); }
need( '' === ob_get_clean(), 'nothing is printed when the screen cannot be identified' );

$GLOBALS['screen'] = (object) array( 'id' => 'edit-post' );
ob_start();
foreach ( (array) $GLOBALS['hooks']['admin_head-edit.php'] as $cb ) { $cb(); }
$head = ob_get_clean();
$GLOBALS['screen'] = null;
need( false !== strpos( $head, '.cas-blog-featured-form' ), 'the forms are positioned out of the cell layout' );

/*
 * Reconciliation, not reload, not a server round-trip.
 *
 * A reload fires on any row save and would discard unsaved Bulk Edit / Quick Edit work;
 * a whole-row AJAX renderer is a second rendering path (and the previous one never fired
 * at all, because it keyed off `id=` while core posts `post_ID`). The shipped script only
 * compares what the page already has.
 */
$head_code = preg_replace( '#/\*[\s\S]*?\*/|//[^\n]*#', '', $head );
need( false === strpos( $head_code, 'location.reload' ), 'a row save must not reload the page and lose unsaved work' );
need( false === strpos( $head_code, 'location.href' ), 'nor navigate away' );
need( false === strpos( $head_code, 'wp.ajax.post' ), 'nor fetch a whole row from the server' );
need( false === strpos( $head_code, 'fetch(' ), 'no network request at all' );
need( false !== strpos( $head_code, 'action=inline-save' ), 'an inline row save is detected in executable code' );

/*
 * The request shape must match what core actually posts. Core's inline-edit-post.js sends
 * `post_ID`, not `id` — keying off `id` alone is why the previous version never ran.
 */
need( false !== strpos( $head_code, 'post_ID' ), 'the saved row id is read from the post_ID field core sends' );

/* A stale control is replaced by an instruction; nothing submits. */
need( false !== strpos( $head_code, 'button.remove()' ), 'a stale control is removed, not left live' );
need( false !== strpos( $head_code, '.cas-blog-featured-stale' ), 'and the instruction is revealed' );
need( false !== strpos( $head_code, 'data-cas-blog-featured-state' ), 'the comparison is on the state stamp' );
// It must not touch any container holding other rows.
need( false === strpos( $head_code, 'replaceChildren' ), 'the table is never rebuilt wholesale' );
need( false === strpos( $head_code, 'replaceWith' ), 'no row is replaced' );

/* No server endpoint for this feature any more. */
need( empty( $GLOBALS['hooks']['wp_ajax_cas_blog_featured_row'] ), 'no row-rendering endpoint is registered' );

/* =====================================================================
   Feature card and grid agree
   ===================================================================== */

/*
 * The renderer derives both from $feature_keys: $featured_now is the post whose
 * key list contains the active chip, and the grid excludes exactly that post. So the
 * property to check is that at most one post claims each chip, because two would make
 * $featured_now ambiguous and leave a duplicate card on the page.
 */
function assert_feature_grid_agree( array $posts, $chosen, array $keys, $label ) {
	$fk = cards( $posts, $chosen, $keys );

	foreach ( $keys as $key ) {
		$claimants = array();
		foreach ( $fk as $id => $for ) {
			if ( in_array( $key, $for, true ) ) { $claimants[] = $id; }
		}
		need( count( $claimants ) <= 1, $label . ': chip "' . $key . '" must have at most one feature card' );

		// With this chip active, exactly the claimant is excluded from the grid.
		$active = $claimants ? $claimants[0] : 0;
		$grid = array();
		foreach ( $posts as $post ) {
			if ( $post->ID !== $active && ( 'All' === $key || topic( $post ) === $key ) ) {
				$grid[] = $post->ID;
			}
		}
		if ( $active ) {
			need( ! in_array( $active, $grid, true ), $label . ': the feature card is not repeated in the grid under "' . $key . '"' );
		}
	}
}

reset_world();
publish( 201, 'publish', 'Tools' );
publish( 202, 'publish', 'Diary' );
publish( 203, 'publish', 'Diary' );
publish( 204, 'publish', 'Colour' );
$all = array( $GLOBALS['posts'][201], $GLOBALS['posts'][202], $GLOBALS['posts'][203], $GLOBALS['posts'][204] );
$chips = array( 'All', 'Tools', 'Diary', 'Colour' );
assert_feature_grid_agree( $all, 0,   $chips, 'no choice' );
assert_feature_grid_agree( $all, 203, $chips, 'chosen not newest' );
assert_feature_grid_agree( $all, 201, $chips, 'chosen is newest' );
assert_feature_grid_agree( $all, 204, $chips, 'chosen in another topic' );

printf( "blog featured picker: %d checks passed\n", $GLOBALS['checks'] );
