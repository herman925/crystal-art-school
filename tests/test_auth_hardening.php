<?php
/**
 * Unit & contract tests for Wave 1+2 PR B:
 * - H1: Scoped signed flash cookie for Tutor login errors & generic login_errors
 * - H2: XML-RPC disabled & sliding-window login/reset rate limiting
 * - M1: REST /wp/v2/users & /?author=N enumeration blocking (preserving cas_owner editor)
 * - M2: SameSite=Lax WordPress auth cookies & auth-page security headers
 * - M3: Server-side minimum password length (10+ chars) across registration & resets
 * - M4: Heartbeat nonce refresh (with price-hash guard), nonce vs auth error messages, inline nonce recovery
 * - UX1..UX4: Content Hub login redirect & dashboard link, invite CTA visibility, terms copy, enrol UX
 * - H3, M2(docs), UX5: docs-site/server auth, strict mode, no anon sessions, CSRF, rate limits, next guard
 *
 * Pure PHP CLI test — no WordPress install, no live server, no network, zero secrets.
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ );
define( 'DAY_IN_SECONDS', 86400 );
define( 'YEAR_IN_SECONDS', 31536000 );
define( 'AUTH_COOKIE', 'wordpress_auth' );
define( 'SECURE_AUTH_COOKIE', 'wordpress_sec' );
define( 'LOGGED_IN_COOKIE', 'wordpress_logged_in' );
define( 'USER_COOKIE', 'wordpressuser' );
define( 'PASS_COOKIE', 'wordpresspass' );
define( 'TEST_COOKIE', 'wordpress_test_cookie' );
define( 'COOKIEPATH', '/' );
define( 'SITECOOKIEPATH', '/' );
define( 'ADMIN_COOKIE_PATH', '/wp-admin' );
define( 'PLUGINS_COOKIE_PATH', '/wp-content/plugins' );
define( 'COOKIE_DOMAIN', '' );
define( 'CAS_CONTENT_HUB_SLUG', 'cas-content-hub' );

$GLOBALS['cas_test_filters']    = array();
$GLOBALS['cas_test_transients'] = array();
$GLOBALS['cas_test_audits']     = array();
$GLOBALS['cas_test_options']    = array(
	'home'                            => 'https://crystalau.example.test',
	'users_can_register'              => '0',
	'cas_invite_registration_enabled' => '1',
);
$GLOBALS['cas_test_user_id']    = 0;
$GLOBALS['cas_test_caps']       = array();
$GLOBALS['cas_test_is_admin']   = false;
$GLOBALS['cas_test_is_author']  = false;
$GLOBALS['cas_test_is_page']    = '';
$GLOBALS['cas_test_is_ssl']     = true;
$GLOBALS['cas_test_status']     = 200;
$GLOBALS['cas_test_nocache']    = 0;
$GLOBALS['cas_test_flashes']    = array();
$GLOBALS['cas_test_cookies']    = array();
$GLOBALS['cas_test_is_content'] = array();
$GLOBALS['wp_filter']           = array();
$GLOBALS['wp_query']            = new class {
	public $is_404 = false;
	public function set_404() { $this->is_404 = true; }
};

class WP_Post {
	public $ID;
	public $post_type;
	public $post_status;
	public $post_title;
	public $post_content;
	public function __construct( array $props = array() ) {
		foreach ( $props as $k => $v ) { $this->$k = $v; }
	}
}
class WP_User {
	public $ID;
	public $user_login;
	public $user_email;
	public $display_name;
	public function __construct( $id, $login, $email = '', $name = '' ) {
		$this->ID           = $id;
		$this->user_login   = $login;
		$this->user_email   = $email;
		$this->display_name = $name;
	}
}
class WP_Error {
	public $errors = array();
	public $data   = array();
	public function __construct( $code = '', $message = '', $data = '' ) {
		if ( '' !== $code ) { $this->add( $code, $message, $data ); }
	}
	public function add( $code, $message, $data = '' ) {
		$this->errors[ $code ][] = $message;
		if ( '' !== $data ) { $this->data[ $code ] = $data; }
	}
	public function has_errors() { return ! empty( $this->errors ); }
	public function get_error_codes() { return array_keys( $this->errors ); }
	public function get_error_code() { $c = $this->get_error_codes(); return $c[0] ?? ''; }
	public function get_error_message( $code = '' ) {
		$code = $code ?: $this->get_error_code();
		return $this->errors[ $code ][0] ?? '';
	}
	public function get_error_data( $code = '' ) {
		$code = $code ?: $this->get_error_code();
		return $this->data[ $code ] ?? null;
	}
}

function add_filter( $tag, $cb, $priority = 10, $args = 1 ) {
	$GLOBALS['cas_test_filters'][ $tag ][ $priority ][] = $cb;
	if ( ! isset( $GLOBALS['wp_filter'][ $tag ] ) ) {
		$GLOBALS['wp_filter'][ $tag ] = (object) array( 'callbacks' => array() );
	}
	$GLOBALS['wp_filter'][ $tag ]->callbacks[ $priority ][] = array( 'function' => $cb );
}
function add_action( $tag, $cb, $priority = 10, $args = 1 ) { add_filter( $tag, $cb, $priority, $args ); }
function remove_action( $tag, $cb, $priority = 10 ) {
	if ( ! isset( $GLOBALS['wp_filter'][ $tag ]->callbacks[ $priority ] ) ) { return; }
	foreach ( $GLOBALS['wp_filter'][ $tag ]->callbacks[ $priority ] as $i => $row ) {
		if ( $row['function'] === $cb ) {
			unset( $GLOBALS['wp_filter'][ $tag ]->callbacks[ $priority ][ $i ] );
		}
	}
}
function __return_false() { return false; }
function __return_empty_array() { return array(); }
function wp_unslash( $v ) { return $v; }
function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
function wp_json_encode( $v ) { return json_encode( $v ); }
function wp_salt( $scheme = 'auth' ) { return 'synthetic-unit-test-salt-' . $scheme; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_html__( $s, $d = '' ) { return esc_html( $s ); }
function __( $s, $d = '' ) { return $s; }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $s ) { return (string) $s; }
function is_ssl() { return (bool) $GLOBALS['cas_test_is_ssl']; }
function is_admin() { return (bool) $GLOBALS['cas_test_is_admin']; }
function is_author() { return (bool) $GLOBALS['cas_test_is_author']; }
function is_page( $slug = '' ) { return '' !== $slug && $GLOBALS['cas_test_is_page'] === $slug; }
function is_user_logged_in() { return $GLOBALS['cas_test_user_id'] > 0; }
function get_current_user_id() { return (int) $GLOBALS['cas_test_user_id']; }
function current_user_can( $cap, ...$args ) { return ! empty( $GLOBALS['cas_test_caps'][ $cap ] ); }
function get_option( $k, $default = false ) { return $GLOBALS['cas_test_options'][ $k ] ?? $default; }
function get_transient( $k ) { return $GLOBALS['cas_test_transients'][ $k ] ?? false; }
function set_transient( $k, $v, $ttl = 0 ) { $GLOBALS['cas_test_transients'][ $k ] = $v; return true; }
function delete_transient( $k ) { unset( $GLOBALS['cas_test_transients'][ $k ] ); return true; }
function status_header( $code ) { $GLOBALS['cas_test_status'] = (int) $code; }
function nocache_headers() { $GLOBALS['cas_test_nocache']++; }
function admin_url( $path = '' ) { return 'https://crystalau.example.test/wp-admin/' . ltrim( $path, '/' ); }
function home_url( $path = '' ) { return 'https://crystalau.example.test/' . ltrim( $path, '/' ); }
function add_query_arg( $k, $v, $url = '' ) { return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . $k . '=' . $v; }
function sanitize_key( $s ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) ); }
function sanitize_text_field( $s ) { return trim( (string) $s ); }
function is_email( $s ) { return false !== filter_var( $s, FILTER_VALIDATE_EMAIL ); }
function absint( $v ) { return abs( (int) $v ); }
function get_post( $id = 0 ) { return $GLOBALS['cas_test_posts'][ (int) $id ] ?? null; }
function wp_create_nonce( $action ) { return substr( hash_hmac( 'sha256', (string) $action, 'nonce-secret' ), 0, 12 ); }
function wp_verify_nonce( $nonce, $action ) { return is_string( $nonce ) && hash_equals( wp_create_nonce( $action ), $nonce ) ? 1 : false; }
function cas_audit_log( $event, $detail ) { $GLOBALS['cas_test_audits'][] = array( $event, $detail ); return true; }
function cas_content_is_user( $uid ) { return ! empty( $GLOBALS['cas_test_is_content'][ (int) $uid ] ); }
function tutor() { return (object) array( 'nonce' => '_tutor_nonce', 'nonce_action' => 'tutor_nonce_action' ); }
function tutor_utils() {
	return new class {
		public function is_nonce_verified( $method = 'post' ) { return true; }
	};
}
function tutor_flash_set( $type, $msg ) { $GLOBALS['cas_test_flashes'][] = array( $type, $msg ); }
function wp_die( $msg, $title = '', $args = array() ) { throw new RuntimeException( 'WP_DIE:' . ( $args['response'] ?? 200 ) . ':' . $msg ); }
function cas_account_current_key() { return ''; }

$GLOBALS['cas_auth_cookie_sink'] = static function ( $name, $value, $options ) {
	$GLOBALS['cas_test_cookies'][] = array( 'name' => $name, 'value' => $value, 'options' => $options );
};

require dirname( __DIR__ ) . '/wp-content/themes/hello-elementor-child/inc/cas-auth-hardening.php';

$checks = 0;
function ok( bool $cond, string $msg ): void {
	global $checks;
	$checks++;
	if ( ! $cond ) {
		fwrite( STDERR, "FAIL: {$msg}\n" );
		exit( 1 );
	}
}

/* ---------- H1: Scoped signed flash cookie & generic login_errors ---------- */
$sanitized = cas_auth_sanitize_login_errors( array(
	'<strong>Error:</strong> The password you entered for the username <strong>cas_owner</strong> is incorrect.',
	'Unknown email address. Check again or try your username.',
) );
ok( $sanitized === array( CAS_AUTH_GENERIC_LOGIN_ERROR ), 'H1: sanitizes username-disclosing errors into one generic message' );
ok(
	cas_auth_sanitize_login_errors( array( CAS_AUTH_RATE_LIMIT_LOGIN_ERROR ) ) === array( CAS_AUTH_RATE_LIMIT_LOGIN_ERROR ),
	'H1: preserves generic rate-limit message'
);

$t0    = 1700000000;
$token = cas_auth_sign_login_errors( array( CAS_AUTH_GENERIC_LOGIN_ERROR ), $t0 );
ok( cas_auth_verify_login_errors_token( $token, $t0 + 10 ) === array( CAS_AUTH_GENERIC_LOGIN_ERROR ), 'H1: valid signed flash token verifies' );
ok( cas_auth_verify_login_errors_token( $token, $t0 + 61 ) === array(), 'H1: expired flash token rejected' );
ok( cas_auth_verify_login_errors_token( $token . 'a', $t0 + 1 ) === array(), 'H1: tampered flash token rejected' );
ok( cas_auth_verify_login_errors_token( 'not-a-token', $t0 + 1 ) === array(), 'H1: malformed flash token rejected' );

$transient_val = cas_auth_intercept_tutor_login_errors( array( 'The password you entered for the username cas_dev is incorrect.' ) );
ok( $transient_val === array(), 'H1: pre_set_transient_tutor_login_errors returns empty array so global transient never leaks' );
ok( cas_auth_get_login_errors() === array( CAS_AUTH_GENERIC_LOGIN_ERROR ), 'H1: current visitor receives sanitized error via scoped store/cookie' );

// Verify login-form.php never reads/deletes Tutor's global LOGIN_ERRORS_TRANSIENT_KEY transient.
$login_form_src = file_get_contents( dirname( __DIR__ ) . '/wp-content/themes/hello-elementor-child/tutor/login-form.php' );
ok( ! str_contains( $login_form_src, 'LOGIN_ERRORS_TRANSIENT_KEY' ), 'H1: login-form.php no longer touches global tutor_login_errors transient' );
ok( str_contains( $login_form_src, 'cas_auth_get_login_errors' ), 'H1: login-form.php consumes visitor-scoped errors' );

$errors = new WP_Error( 'incorrect_password', 'The password you entered for the username cas_dev is incorrect.' );
ok( cas_auth_filter_wp_login_errors( 'raw error' ) === CAS_AUTH_GENERIC_LOGIN_ERROR, 'H1: wp-login.php errors are genericized' );
$errors = new WP_Error( 'cas_rate_limited', CAS_AUTH_RATE_LIMIT_LOGIN_ERROR );
ok( cas_auth_filter_wp_login_errors( 'raw error' ) === CAS_AUTH_RATE_LIMIT_LOGIN_ERROR, 'H1: wp-login.php preserves rate-limit message' );
$errors = new WP_Error( 'expiredkey', 'Expired key' );
ok( cas_auth_filter_wp_login_errors( 'Expired key' ) === 'Expired key', 'H1: wp-login.php preserves reset key messages' );

/* ---------- H2: XML-RPC & Sliding-Window Rate Limiting ---------- */
ok( isset( $GLOBALS['cas_test_filters']['xmlrpc_enabled'] ), 'H2: xmlrpc_enabled filter registered' );
ok( isset( $GLOBALS['cas_test_filters']['xmlrpc_methods'] ), 'H2: xmlrpc_methods filter registered' );
ok( cas_auth_strip_pingback_header( array( 'X-Pingback' => 'https://example.test/xmlrpc.php', 'X-Other' => '1' ) ) === array( 'X-Other' => '1' ), 'H2: X-Pingback stripped' );

// Login rate limit: 2-4 typos never locked out; 5th failure locks out account; clear on login; 10th IP failure locks out IP.
$_SERVER['REMOTE_ADDR'] = '198.51.100.10';
$GLOBALS['cas_test_transients'] = array();
$GLOBALS['cas_test_audits']     = array();
for ( $i = 1; $i <= 4; $i++ ) {
	ok( null === cas_auth_check_login_rate_limit( 'student_a', $t0 + $i ), "H2: login attempt {$i} allowed (normal typos)" );
	cas_auth_record_failed_login( 'student_a', null, $t0 + $i );
}
cas_auth_record_failed_login( 'student_a', null, $t0 + 5 );
$blocked_acct = cas_auth_check_login_rate_limit( 'student_a', $t0 + 6 );
ok( $blocked_acct instanceof WP_Error && 'cas_rate_limited' === $blocked_acct->get_error_code(), 'H2: 6th attempt for same account is blocked' );
ok( null === cas_auth_check_login_rate_limit( 'student_b', $t0 + 6 ), 'H2: other account from same IP still allowed at 5 IP hits' );
// Verify audit log contains zero IP and zero username!
$last_audit = end( $GLOBALS['cas_test_audits'] );
ok( 'auth_rate_limited' === $last_audit[0] && ! str_contains( $last_audit[1], '198.51.100.10' ) && ! str_contains( $last_audit[1], 'student_a' ), 'H2: audit log has zero PII/IP/username' );
// Verify transient keys do not contain plaintext IP or username.
foreach ( array_keys( $GLOBALS['cas_test_transients'] ) as $tk ) {
	ok( ! str_contains( $tk, '198.51.100.10' ) && ! str_contains( $tk, 'student_a' ), 'H2: transient key is HMAC-hashed (no plaintext PII)' );
}
// Successful login clears account limit.
cas_auth_clear_login_account_limit( 'student_a', new WP_User( 10, 'student_a', 'student_a@example.test' ) );
ok( null === cas_auth_check_login_rate_limit( 'student_a', $t0 + 7 ), 'H2: successful login clears per-account counter' );
// 5 more failures from same IP reach 10/15min IP limit.
for ( $i = 1; $i <= 5; $i++ ) {
	cas_auth_record_failed_login( 'other_' . $i, null, $t0 + 10 + $i );
}
$blocked_ip = cas_auth_check_login_rate_limit( 'fresh_user', $t0 + 20 );
ok( $blocked_ip instanceof WP_Error && 'cas_rate_limited' === $blocked_ip->get_error_code(), 'H2: 10 failures per IP in 15 min blocks 11th attempt' );
ok( null === cas_auth_check_login_rate_limit( 'fresh_user', $t0 + CAS_AUTH_LOGIN_IP_WINDOW + 25 ), 'H2: sliding window expires after 15 min' );

// Password reset rate limiting: 1 per 2 min per account, 5 per hour per IP, deduped per request.
$GLOBALS['cas_test_transients'] = array();
cas_auth_reset_checked_this_request( false );
ok( null === cas_auth_check_and_record_reset_rate_limit( 'nobody@example.test', $t0 ), 'H2: 1st reset request allowed' );
ok( null === cas_auth_check_and_record_reset_rate_limit( 'nobody@example.test', $t0 ), 'H2: same-request dedupe does not self-block' );
cas_auth_reset_checked_this_request( false );
$reset_blocked = cas_auth_check_and_record_reset_rate_limit( 'nobody@example.test', $t0 + 30 );
ok( $reset_blocked instanceof WP_Error && 'cas_rate_limited' === $reset_blocked->get_error_code(), 'H2: 2nd reset for same identifier within 2 min blocked (even nonexistent)' );
cas_auth_reset_checked_this_request( false );
ok( null === cas_auth_check_and_record_reset_rate_limit( 'nobody@example.test', $t0 + 121 ), 'H2: reset allowed after 2 min cooldown' );
for ( $i = 1; $i <= 3; $i++ ) {
	cas_auth_reset_checked_this_request( false );
	ok( null === cas_auth_check_and_record_reset_rate_limit( "u{$i}@example.test", $t0 + 200 + $i ), "H2: reset IP request {$i} within 5/hr allowed" );
}
cas_auth_reset_checked_this_request( false );
$reset_ip_blocked = cas_auth_check_and_record_reset_rate_limit( 'u6@example.test', $t0 + 250 );
ok( $reset_ip_blocked instanceof WP_Error && 'cas_rate_limited' === $reset_ip_blocked->get_error_code(), 'H2: 6th reset request from same IP in 1 hr blocked' );

/* ---------- M1: REST /wp/v2/users & /?author=N blocking ---------- */
$GLOBALS['cas_test_user_id'] = 0;
$GLOBALS['cas_test_caps']    = array();
ok( ! cas_auth_rest_users_allowed( '/wp/v2/users', 'GET', '' ), 'M1: unauthenticated /wp/v2/users blocked' );
ok( ! cas_auth_rest_users_allowed( '/wp/v2/users/1', 'GET', '' ), 'M1: unauthenticated /wp/v2/users/1 blocked' );
ok( cas_auth_rest_users_allowed( '/wp/v2/posts', 'GET', '' ), 'M1: non-users REST route unaffected' );

// Subscriber (logged in without list_users or manage_cas_content).
$GLOBALS['cas_test_user_id'] = 11;
$GLOBALS['cas_test_caps']    = array();
ok( ! cas_auth_rest_users_allowed( '/wp/v2/users/1', 'GET', '' ), 'M1: subscriber blocked from /wp/v2/users/1' );
ok( ! cas_auth_rest_users_allowed( '/wp/v2/users', 'GET', 'authors' ), 'M1: subscriber blocked from /wp/v2/users?who=authors' );
ok( cas_auth_rest_users_allowed( '/wp/v2/users/me', 'GET', '' ), 'M1: logged-in user allowed /wp/v2/users/me' );

// cas_owner (manage_cas_content without list_users).
$GLOBALS['cas_test_user_id'] = 1;
$GLOBALS['cas_test_caps']    = array( 'manage_cas_content' => true );
ok( cas_auth_rest_users_allowed( '/wp/v2/users/1', 'GET', '' ), 'M1: cas_owner allowed own user record' );
ok( cas_auth_rest_users_allowed( '/wp/v2/users', 'GET', 'authors' ), 'M1: cas_owner allowed GET ?who=authors for editor compatibility' );
ok( ! cas_auth_rest_users_allowed( '/wp/v2/users/2', 'GET', '' ), 'M1: cas_owner blocked from reading admin user /wp/v2/users/2' );
ok( ! cas_auth_rest_users_allowed( '/wp/v2/users', 'GET', '' ), 'M1: cas_owner blocked from full user list' );

// Administrator with list_users.
$GLOBALS['cas_test_user_id'] = 2;
$GLOBALS['cas_test_caps']    = array( 'list_users' => true );
ok( cas_auth_rest_users_allowed( '/wp/v2/users/1', 'GET', '' ), 'M1: admin with list_users allowed' );

// /?author=1 canonical redirect & 404 when unauthenticated.
$GLOBALS['cas_test_user_id'] = 0;
$_GET['author'] = '1';
ok( false === cas_auth_block_author_canonical( 'https://crystalau.example.test/author/cas_owner/' ), 'M1: /?author=1 canonical redirect blocked' );
$GLOBALS['wp_query']->is_404 = false;
$GLOBALS['cas_test_status']  = 200;
cas_auth_block_author_archive();
ok( $GLOBALS['wp_query']->is_404 && 404 === $GLOBALS['cas_test_status'], 'M1: unauthenticated /?author=1 returns 404' );
$GLOBALS['cas_test_user_id'] = 2;
ok( 'https://crystalau.example.test/author/cas_owner/' === cas_auth_block_author_canonical( 'https://crystalau.example.test/author/cas_owner/' ), 'M1: authenticated canonical redirect unaffected' );
unset( $_GET['author'] );

/* ---------- M2: SameSite=Lax WP auth cookies & auth page headers ---------- */
$GLOBALS['cas_test_cookies'] = array();
cas_auth_capture_set_auth_cookie( 'auth-tok', $t0 + 172800, $t0 + 172800, 10, 'secure_auth' );
cas_auth_capture_set_logged_in_cookie( 'login-tok', $t0 + 172800 );
$pass_through = cas_auth_send_samesite_auth_cookies( true );
ok( false === $pass_through, 'M2: send_auth_cookies suppresses legacy 7-arg setcookie' );
ok( count( $GLOBALS['cas_test_cookies'] ) === 3, 'M2: emits plugins, admin, and logged_in cookies' );
foreach ( $GLOBALS['cas_test_cookies'] as $c ) {
	ok( 'Lax' === $c['options']['samesite'] && true === $c['options']['httponly'] && true === $c['options']['secure'], 'M2: auth cookie carries Secure + HttpOnly + SameSite=Lax' );
}
// Respect upstream false.
$GLOBALS['cas_test_cookies'] = array();
cas_auth_capture_set_auth_cookie( 'auth-tok', $t0 + 172800, $t0 + 172800, 10, 'secure_auth' );
cas_auth_capture_set_logged_in_cookie( 'login-tok', $t0 + 172800 );
ok( false === cas_auth_send_samesite_auth_cookies( false ) && empty( $GLOBALS['cas_test_cookies'] ), 'M2: respects upstream send_auth_cookies=false' );
// Clear auth cookies also carry SameSite=Lax.
cas_auth_capture_clear_auth_cookie();
ok( false === cas_auth_send_samesite_auth_cookies( true ) && count( $GLOBALS['cas_test_cookies'] ) > 0, 'M2: clear_auth_cookie emits SameSite=Lax clear cookies' );
foreach ( $GLOBALS['cas_test_cookies'] as $c ) {
	ok( 'Lax' === $c['options']['samesite'], 'M2: cleared auth cookie has SameSite=Lax' );
}

/* ---------- M3: Minimum password length (10+ chars) ---------- */
ok( cas_auth_password_too_short( '123456789' ), 'M3: 9-char password rejected' );
ok( ! cas_auth_password_too_short( '1234567890' ), 'M3: 10-char password accepted' );
ok( ! cas_auth_password_too_short( '🎨paint12345' ), 'M3: multibyte 10+ char password accepted' );

$_POST = array( 'password' => 'short123' );
$reg_err = cas_auth_validate_registration_password( new WP_Error() );
ok( $reg_err->has_errors() && 'cas_password_too_short' === $reg_err->get_error_code(), 'M3: registration_errors rejects <10 char password' );
$tutor_reg = cas_auth_validate_tutor_registration_password( array() );
ok( isset( $tutor_reg['password'] ), 'M3: tutor_student_register_validation_errors rejects <10 char password' );

$_POST = array( 'pass1' => 'tiny' );
$reset_err = new WP_Error();
cas_auth_validate_core_password_reset( $reset_err );
ok( $reset_err->has_errors() && 'cas_password_too_short' === $reset_err->get_error_code(), 'M3: validate_password_reset rejects <10 char password' );

$tutor_handler = static function () {};
add_action( 'tutor_action_tutor_process_reset_password', $tutor_handler, 10 );
$_POST = array( 'password' => '123456789' );
$GLOBALS['cas_test_flashes'] = array();
cas_auth_validate_tutor_password_reset();
ok( ! empty( $GLOBALS['cas_test_flashes'] ) && 'danger' === $GLOBALS['cas_test_flashes'][0][0], 'M3: Tutor reset sets danger flash on short password' );
ok( empty( $GLOBALS['wp_filter']['tutor_action_tutor_process_reset_password']->callbacks[10] ), 'M3: Tutor priority-10 reset callback removed when password too short' );

$_POST = array( 'password' => 'ValidLongPassword123!' );
ok( ! cas_auth_validate_registration_password( new WP_Error() )->has_errors(), 'M3: 10+ char registration password passes' );

/* ---------- UX1: Tutor /login/ redirect for cas_owner ---------- */
$GLOBALS['cas_test_is_content'] = array( 1 => true );
cas_auth_mark_tutor_hub_redirect( 1 );
ok(
	'https://crystalau.example.test/wp-admin/admin.php?page=cas-content-hub' === cas_auth_apply_tutor_hub_redirect( 'https://crystalau.example.test/dashboard/' ),
	'UX1: cas_owner redirected to Content Hub after Tutor login'
);
cas_auth_mark_tutor_hub_redirect( 10 );
ok(
	'https://crystalau.example.test/dashboard/' === cas_auth_apply_tutor_hub_redirect( 'https://crystalau.example.test/dashboard/' ),
	'UX1: student still lands on /dashboard/ after Tutor login'
);
$account_src = file_get_contents( dirname( __DIR__ ) . '/wp-content/themes/hello-elementor-child/inc/cas-account.php' );
ok( str_contains( $account_src, 'Go to Content Hub' ), 'UX1: dashboard hero includes Go to Content Hub link for manage_cas_content' );

/* ---------- UX2: Public signup CTA visibility ---------- */
$wpdb = new class {
	public $options = 'wp_options';
	public $rows    = array();
	public function esc_like( $s ) { return $s; }
	public function prepare( $q, ...$a ) { return array( $q, $a ); }
	public function get_col( $q ) { return $this->rows; }
};
require dirname( __DIR__ ) . '/wp-content/themes/hello-elementor-child/inc/cas-registration-invites.php';
$GLOBALS['cas_test_options']['users_can_register']              = '0';
$GLOBALS['cas_test_options']['cas_invite_registration_enabled'] = '1';
$wpdb->rows = array( json_encode( array( 'state' => 'ready', 'expires' => $t0 - 10 ) ) );
ok( ! cas_account_public_signup_cta_visible( $t0 ), 'UX2: header CTA hidden when only expired invite exists' );
ok( cas_account_registration_available(), 'UX2: direct /student-registration/ remains available in invite mode' );
$wpdb->rows = array( json_encode( array( 'state' => 'ready', 'expires' => $t0 + 3600 ) ) );
ok( cas_account_public_signup_cta_visible( $t0 ), 'UX2: header CTA visible when valid unexpired open invite exists' );
$GLOBALS['cas_test_options']['cas_invite_registration_enabled'] = '0';
ok( ! cas_account_public_signup_cta_visible( $t0 ), 'UX2: header CTA hidden when registration is closed' );
$GLOBALS['cas_test_options']['users_can_register'] = '1';
ok( cas_account_public_signup_cta_visible( $t0 ), 'UX2: header CTA visible when public registration is enabled' );

/* ---------- UX3: Consent text populated ---------- */
ok( str_contains( $account_src, "esc_html_e( 'I agree to the '" ), 'UX3: registration & checkout terms checkboxes carry clear consent text' );
ok( substr_count( $account_src, "esc_html_e( 'I agree to the '" ) >= 2, 'UX3: both member and checkout terms spans populated' );

/* ---------- M4 & UX4: cas-enrol.php validation & inline nonce expiry ---------- */
$enrol_src = file_get_contents( dirname( __DIR__ ) . '/wp-content/themes/hello-elementor-child/inc/cas-enrol.php' );
ok( ! str_contains( $enrol_src, 'check_admin_referer' ), 'M4: cas-enrol.php no longer dead-ends with check_admin_referer' );
ok( str_contains( $enrol_src, 'No email is sent to the student automatically.' ), 'UX4: cas-enrol.php clearly states no email is sent' );
ok( str_contains( $enrol_src, '>Cancel</a>' ), 'UX4: cas-enrol.php confirm step includes explicit Cancel link' );
ok( str_contains( $enrol_src, 'staff or non-student account' ), 'UX4: cas-enrol.php distinguishes staff account error' );
ok( str_contains( $enrol_src, 'not published' ), 'UX4: cas-enrol.php distinguishes unpublished course error' );

$coupons_src = file_get_contents( dirname( __DIR__ ) . '/wp-content/themes/hello-elementor-child/inc/cas-coupons.php' );
ok( ! str_contains( $coupons_src, 'check_admin_referer' ), 'M4: cas-coupons.php no longer dead-ends with check_admin_referer' );
ok( str_contains( $coupons_src, 'Your session or security check expired.' ), 'M4: cas-coupons.php shows inline session-expired message' );

// Heartbeat nonce refresh test (M4).
function cas_can_view_builder_duration( $id ) { return 42 === (int) $id; }
function cas_builder_sale_may_edit( $id ) { return 42 === (int) $id; }
function cas_price_current( $id ) { return array( 'type' => 'paid', 'regular' => '25.00', 'sale' => '' ); }
function cas_builder_sale_version( $id, $price ) { return 'ver-' . $id; }
require dirname( __DIR__ ) . '/wp-content/themes/hello-elementor-child/inc/cas-content-builder.php';
$GLOBALS['cas_test_user_id'] = 1;
$GLOBALS['cas_test_caps']    = array( 'manage_cas_content' => true );
$matching_hash = hash( 'sha256', wp_json_encode( cas_price_current( 42 ) ) );
$hb = cas_builder_heartbeat_received( array(), array(
	'cas_course_id'       => 42,
	'cas_sale_price_hash' => $matching_hash,
	'cas_admin_page'      => 'cas-coupons',
	'cas_coupon_id'       => 7,
) );
ok( ! empty( $hb['cas_auth_nonces']['tutor_nonce'] ), 'M4: Heartbeat refreshes _tutor_nonce' );
ok( ! empty( $hb['cas_auth_nonces']['duration_nonce'] ), 'M4: Heartbeat refreshes duration_nonce' );
ok( ! empty( $hb['cas_auth_nonces']['medium_add_nonce'] ), 'M4: Heartbeat refreshes medium_add_nonce' );
ok( 'ver-42' === ( $hb['cas_auth_nonces']['sale_version'] ?? '' ), 'M4: Heartbeat refreshes sale_version when saved price unchanged' );
ok( ! empty( $hb['cas_auth_nonces']['coupons_save_nonce'] ), 'M4: Heartbeat refreshes coupons_save_nonce' );
$hb_stale = cas_builder_heartbeat_received( array(), array(
	'cas_course_id'       => 42,
	'cas_sale_price_hash' => str_repeat( '0', 64 ),
) );
ok( ! isset( $hb_stale['cas_auth_nonces']['sale_version'] ), 'M4: Heartbeat does NOT re-sign sale_version if saved price drifted concurrently' );

/* ---------- H3, M2(docs), UX5: docs-site/server/* ---------- */
$tmp_docs = sys_get_temp_dir() . '/cas-docs-unit-' . bin2hex( random_bytes( 6 ) );
mkdir( $tmp_docs, 0700, true );
putenv( 'CAS_DOCS_STATE_DIR=' . $tmp_docs );
require dirname( __DIR__ ) . '/docs-site/server/auth.php';

// UX5: next URL sanitization blocks logout/login loops and external URLs.
ok( '/' === docs_sanitize_next( '/logout.php' ), 'UX5: docs rejects ?next=/logout.php' );
ok( '/' === docs_sanitize_next( '/login.php' ), 'UX5: docs rejects ?next=/login.php' );
ok( '/' === docs_sanitize_next( '/LOGOUT.PHP' ), 'UX5: docs rejects uppercase /LOGOUT.PHP' );
ok( '/' === docs_sanitize_next( '//evil.example' ), 'UX5: docs rejects protocol-relative next' );
ok( '/' === docs_sanitize_next( '/\\evil.example' ), 'UX5: docs rejects backslash next' );
ok( '/courses' === docs_sanitize_next( '/courses' ), 'UX5: docs allows valid internal path /courses' );

// H3: docs_boot(false) does NOT create a PHP session when no cookie is present.
unset( $_COOKIE[ DOCS_COOKIE_NAME ] );
docs_boot( false );
ok( PHP_SESSION_NONE === session_status(), 'H3: docs_boot(false) creates no session without cas_docs cookie' );
$sess_dir = $tmp_docs . '/sessions';
ok( ! is_dir( $sess_dir ) || count( glob( $sess_dir . '/sess_*' ) ?: array() ) === 0, 'H3: zero session files created on anonymous request' );

// H3 & UX5: docs_boot(true) enables strict mode, 4h gc_maxlifetime, and dedicated session path.
@docs_boot( true );
ok( '1' === ini_get( 'session.use_strict_mode' ), 'H3: docs enables session.use_strict_mode=1' );
ok( (string) DOCS_SESSION_LIFETIME === ini_get( 'session.gc_maxlifetime' ), 'UX5: docs sets 4-hour gc_maxlifetime' );
ok( session_save_path() === $sess_dir, 'UX5: docs uses dedicated private session save path' );

// H3: CSRF token generation & verification.
$csrf = docs_csrf_token();
ok( strlen( $csrf ) === 64, 'H3: docs generates 256-bit CSRF token' );
ok( docs_verify_csrf( $csrf ), 'H3: docs accepts valid CSRF token' );
ok( ! docs_verify_csrf( '' ), 'H3: docs rejects empty CSRF token' );
ok( ! docs_verify_csrf( str_repeat( '0', 64 ) ), 'H3: docs rejects wrong CSRF token' );
session_write_close();

// H2(docs): File-backed rate limiting & non-PII logging outside webroot.
$_SERVER['REMOTE_ADDR'] = '203.0.113.42';
for ( $i = 1; $i <= 4; $i++ ) {
	ok( null === docs_login_rate_limited( 'crystal', $t0 + $i ), "H2(docs): failure {$i} allowed before limit" );
	docs_record_login_failure( 'crystal', $t0 + $i );
}
docs_record_login_failure( 'crystal', $t0 + 5 );
ok( 'account' === docs_login_rate_limited( 'crystal', $t0 + 6 ), 'H2(docs): 5 failures block account' );
ok( null === docs_login_rate_limited( 'other_reader', $t0 + 6 ), 'H2(docs): other username not blocked at 5 IP hits' );
for ( $i = 1; $i <= 5; $i++ ) {
	docs_record_login_failure( 'u' . $i, $t0 + 10 + $i );
}
ok( 'ip' === docs_login_rate_limited( 'fresh', $t0 + 20 ), 'H2(docs): 10 failures block IP' );
docs_log_auth_event( 'docs_login_failed', 'reason=invalid_credentials' );
$log_file = $tmp_docs . '/logs/auth.log';
ok( is_file( $log_file ) && str_contains( file_get_contents( $log_file ), 'docs_login_failed reason=invalid_credentials' ), 'H2(docs): failure logged outside webroot' );

// Verify docs handlers emit security headers & POST+CSRF logout.
$docs_auth_src   = file_get_contents( dirname( __DIR__ ) . '/docs-site/server/auth.php' );
$docs_login_src  = file_get_contents( dirname( __DIR__ ) . '/docs-site/server/login.php' );
$docs_logout_src = file_get_contents( dirname( __DIR__ ) . '/docs-site/server/logout.php' );
$docs_gate_src   = file_get_contents( dirname( __DIR__ ) . '/docs-site/server/gate.php' );
ok( str_contains( $docs_auth_src, "X-Frame-Options: DENY" ) && str_contains( $docs_auth_src, "frame-ancestors 'none'" ), 'M2(docs): clickjacking headers in shared helper' );
ok( str_contains( $docs_auth_src, "'samesite' => 'Lax'" ) && str_contains( $docs_auth_src, "'secure'   => true" ), 'H3: docs_clear_cookie uses options array with SameSite=Lax' );
ok( str_contains( $docs_login_src, 'docs_verify_csrf' ) && str_contains( $docs_login_src, 'name="csrf_token"' ), 'H3: docs login.php enforces CSRF' );
ok( str_contains( $docs_logout_src, "REQUEST_METHOD'] === 'POST'" ) && str_contains( $docs_logout_src, 'docs_verify_csrf' ) && str_contains( $docs_logout_src, 'docs_boot(false)' ), 'H3: docs logout.php requires POST+CSRF and skips anon session' );
ok( str_contains( $docs_gate_src, 'docs_boot(false)' ) && str_contains( $docs_gate_src, 'docs_send_security_headers()' ), 'H3/M2(docs): gate.php skips anon session and sends security headers' );
ok( ! str_contains( $docs_login_src, 'Herman' ) && ! str_contains( $docs_logout_src, 'Herman' ), 'Docs pages never name the developer' );

// Cleanup temp dir.
$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $tmp_docs, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
foreach ( $it as $f ) {
	$f->isDir() ? @rmdir( $f->getPathname() ) : @unlink( $f->getPathname() );
}
@rmdir( $tmp_docs );

echo "Auth hardening: {$checks} checks passed.\n";
