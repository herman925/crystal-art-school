<?php
/**
 * WordPress & Tutor authentication hardening, rate limiting, user-enumeration
 * blocking, cookie/header security, minimum password length, and Content Hub
 * login redirect.
 *
 * Loaded from inc/cas-account.php so all hooks run on frontend, /login/,
 * /dashboard/*, wp-login.php, xmlrpc.php, REST API, and admin-ajax.php.
 *
 * @package Crystal_Art_School
 */

defined( 'ABSPATH' ) || exit;

const CAS_AUTH_LOGIN_ERR_COOKIE       = 'cas_login_err';
const CAS_AUTH_LOGIN_ERR_TTL          = 60;
const CAS_AUTH_MIN_PASSWORD_LENGTH    = 10;
const CAS_AUTH_LOGIN_IP_LIMIT         = 10;
const CAS_AUTH_LOGIN_IP_WINDOW        = 900;
const CAS_AUTH_LOGIN_ACCOUNT_LIMIT    = 5;
const CAS_AUTH_LOGIN_ACCOUNT_WINDOW   = 900;
const CAS_AUTH_RESET_ACCOUNT_LIMIT    = 1;
const CAS_AUTH_RESET_ACCOUNT_WINDOW   = 120;
const CAS_AUTH_RESET_IP_LIMIT         = 5;
const CAS_AUTH_RESET_IP_WINDOW        = 3600;
const CAS_AUTH_GENERIC_LOGIN_ERROR    = 'The username or password is incorrect.';
const CAS_AUTH_RATE_LIMIT_LOGIN_ERROR = 'Too many login attempts. Please wait a few minutes and try again.';
const CAS_AUTH_RATE_LIMIT_RESET_ERROR = 'Too many password reset requests. Please wait a few minutes before trying again.';
const CAS_AUTH_PASSWORD_MIN_ERROR     = 'Your password must be at least 10 characters long.';

/* -------------------------------------------------------------------------
 * Shared helpers
 * ---------------------------------------------------------------------- */

/**
 * Return the validated client IP from REMOTE_ADDR (never spoofable proxy headers).
 *
 * @return string
 */
function cas_auth_client_ip() {
	$raw = $_SERVER['REMOTE_ADDR'] ?? '';
	if ( ! is_string( $raw ) ) {
		return '';
	}
	$ip = trim( $raw );
	return false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
}

/**
 * Write a non-PII security audit record using cas_audit_log() when available.
 *
 * @param string $event  Event name.
 * @param string $detail Non-sensitive structured detail string.
 * @return void
 */
function cas_auth_audit( $event, $detail ) {
	if ( function_exists( 'cas_audit_log' ) ) {
		cas_audit_log( $event, $detail );
	} else {
		error_log( 'CAS ' . $event . ' ' . $detail );
	}
}

/* -------------------------------------------------------------------------
 * H1 — Scoped signed flash cookie for Tutor login errors & generic login_errors
 * ---------------------------------------------------------------------- */

/**
 * Replace account-disclosing login errors with generic feedback while keeping
 * safe operational notices (rate limit, expired nonce, missing required input).
 *
 * @param mixed $messages Raw error list from Tutor.
 * @return array<int,string>
 */
function cas_auth_sanitize_login_errors( $messages ) {
	if ( ! is_array( $messages ) ) {
		$messages = is_string( $messages ) && '' !== trim( $messages ) ? array( $messages ) : array();
	}

	$out = array();
	foreach ( $messages as $message ) {
		if ( ! is_string( $message ) ) {
			continue;
		}
		$plain = trim( wp_strip_all_tags( $message ) );
		if ( '' === $plain ) {
			continue;
		}
		if ( CAS_AUTH_RATE_LIMIT_LOGIN_ERROR === $plain ) {
			$out[] = CAS_AUTH_RATE_LIMIT_LOGIN_ERROR;
		} elseif ( false !== stripos( $plain, 'nonce verification failed' ) ) {
			$out[] = 'Your sign-in check expired. Please try again.';
		} elseif ( 0 === strcasecmp( $plain, 'Username is required.' ) ) {
			$out[] = 'Please enter your username or email and password.';
		} else {
			$out[] = CAS_AUTH_GENERIC_LOGIN_ERROR;
		}
	}

	return array_values( array_unique( $out ) );
}

/**
 * Create an HMAC-SHA256 signed payload for the scoped login-error flash cookie.
 *
 * @param array<int,string> $errors Sanitized error messages.
 * @param int|null          $now    Current timestamp override for tests.
 * @return string
 */
function cas_auth_sign_login_errors( array $errors, $now = null ) {
	$now     = null === $now ? time() : (int) $now;
	$payload = base64_encode(
		wp_json_encode(
			array(
				'exp'    => $now + CAS_AUTH_LOGIN_ERR_TTL,
				'errors' => array_values( $errors ),
			)
		)
	);
	$sig     = hash_hmac( 'sha256', $payload, wp_salt( 'auth' ) );
	return $payload . '.' . $sig;
}

/**
 * Verify and decode a signed login-error flash cookie value.
 *
 * @param mixed    $token Raw cookie value.
 * @param int|null $now   Current timestamp override for tests.
 * @return array<int,string>
 */
function cas_auth_verify_login_errors_token( $token, $now = null ) {
	if ( ! is_string( $token ) || '' === $token || strlen( $token ) > 2048 ) {
		return array();
	}
	$parts = explode( '.', $token );
	if ( 2 !== count( $parts ) || '' === $parts[0] || ! preg_match( '/^[a-f0-9]{64}$/', $parts[1] ) ) {
		return array();
	}
	$expected = hash_hmac( 'sha256', $parts[0], wp_salt( 'auth' ) );
	if ( ! hash_equals( $expected, $parts[1] ) ) {
		return array();
	}
	$decoded = base64_decode( $parts[0], true );
	if ( false === $decoded ) {
		return array();
	}
	$data = json_decode( $decoded, true );
	$now  = null === $now ? time() : (int) $now;
	if ( ! is_array( $data ) || ! isset( $data['exp'], $data['errors'] ) || ! is_array( $data['errors'] ) ) {
		return array();
	}
	if ( (int) $data['exp'] < $now ) {
		return array();
	}
	$clean = array();
	foreach ( $data['errors'] as $msg ) {
		if ( is_string( $msg ) && '' !== trim( $msg ) ) {
			$clean[] = $msg;
		}
	}
	return array_values( $clean );
}

/**
 * Per-request store for captured Tutor login errors.
 *
 * @param array<int,string>|null $set   Pass array to overwrite, null to read.
 * @param bool|null              $ready Pass true/false to track capture state.
 * @return array{errors:array<int,string>,captured:bool}
 */
function cas_auth_login_errors_state( $set = null, $ready = null ) {
	static $state = array(
		'errors'   => array(),
		'captured' => false,
	);
	if ( null !== $set ) {
		$state['errors'] = array_values( $set );
	}
	if ( null !== $ready ) {
		$state['captured'] = (bool) $ready;
	}
	return $state;
}

/**
 * Emit or clear the scoped login-error flash cookie.
 *
 * @param string $value   Cookie value (empty string to clear).
 * @param int    $expires Unix expiration timestamp.
 * @return void
 */
function cas_auth_write_login_error_cookie( $value, $expires ) {
	if ( headers_sent() ) {
		return;
	}
	$path   = defined( 'COOKIEPATH' ) && COOKIEPATH ? COOKIEPATH : '/';
	$domain = defined( 'COOKIE_DOMAIN' ) ? COOKIE_DOMAIN : '';
	setcookie(
		CAS_AUTH_LOGIN_ERR_COOKIE,
		$value,
		array(
			'expires'  => (int) $expires,
			'path'     => $path,
			'domain'   => $domain,
			'secure'   => is_ssl(),
			'httponly' => true,
			'samesite' => 'Lax',
		)
	);
}

/**
 * Store sanitized Tutor login errors in a visitor-scoped signed cookie instead
 * of Tutor's global site-wide transient.
 *
 * @param mixed $value Value Tutor is trying to store in tutor_login_errors.
 * @return array<int,string> Empty array so the global transient never stores visitor errors.
 */
function cas_auth_intercept_tutor_login_errors( $value ) {
	$sanitized = cas_auth_sanitize_login_errors( $value );
	if ( ! empty( $sanitized ) ) {
		cas_auth_login_errors_state( $sanitized, true );
		$token = cas_auth_sign_login_errors( $sanitized );
		cas_auth_write_login_error_cookie( $token, time() + CAS_AUTH_LOGIN_ERR_TTL );
		$_COOKIE[ CAS_AUTH_LOGIN_ERR_COOKIE ] = $token;
	}
	return array();
}
add_filter( 'pre_set_transient_tutor_login_errors', 'cas_auth_intercept_tutor_login_errors', 10, 1 );

/**
 * Immediately delete Tutor's global transient if Tutor writes an empty placeholder.
 *
 * @return void
 */
function cas_auth_purge_global_tutor_login_errors() {
	delete_transient( 'tutor_login_errors' );
}
add_action( 'set_transient_tutor_login_errors', 'cas_auth_purge_global_tutor_login_errors', 10 );

/**
 * Capture and consume the scoped login-error flash cookie before HTML output.
 *
 * @return void
 */
function cas_auth_capture_login_errors() {
	$state = cas_auth_login_errors_state();
	if ( $state['captured'] ) {
		return;
	}
	$errors = array();
	if ( isset( $_COOKIE[ CAS_AUTH_LOGIN_ERR_COOKIE ] ) ) {
		$raw    = is_string( $_COOKIE[ CAS_AUTH_LOGIN_ERR_COOKIE ] ) ? wp_unslash( $_COOKIE[ CAS_AUTH_LOGIN_ERR_COOKIE ] ) : '';
		$errors = cas_auth_verify_login_errors_token( $raw );
		cas_auth_write_login_error_cookie( '', time() - 3600 );
		unset( $_COOKIE[ CAS_AUTH_LOGIN_ERR_COOKIE ] );
	}
	cas_auth_login_errors_state( $errors, true );
}
add_action( 'send_headers', 'cas_auth_capture_login_errors', 5 );
add_action( 'template_redirect', 'cas_auth_capture_login_errors', -90 );

/**
 * Return the current visitor's scoped login errors for tutor/login-form.php.
 *
 * @return array<int,string>
 */
function cas_auth_get_login_errors() {
	cas_auth_capture_login_errors();
	return cas_auth_login_errors_state()['errors'];
}

/**
 * Keep wp-login.php login errors generic so invalid usernames/emails are not disclosed.
 *
 * @param string $error Rendered HTML error message.
 * @return string
 */
function cas_auth_filter_wp_login_errors( $error ) {
	global $errors;
	if ( $errors instanceof WP_Error ) {
		$codes = $errors->get_error_codes();
		if ( in_array( 'cas_rate_limited', $codes, true ) ) {
			return esc_html( CAS_AUTH_RATE_LIMIT_LOGIN_ERROR );
		}
		$auth_codes = array(
			'invalid_username',
			'invalid_email',
			'incorrect_password',
			'empty_username',
			'empty_password',
			'authentication_failed',
		);
		if ( array_intersect( $auth_codes, $codes ) ) {
			return esc_html( CAS_AUTH_GENERIC_LOGIN_ERROR );
		}
	}
	return $error;
}
add_filter( 'login_errors', 'cas_auth_filter_wp_login_errors', 20 );

/* -------------------------------------------------------------------------
 * H2 — Disable XML-RPC & sliding-window rate limiting
 * ---------------------------------------------------------------------- */

add_filter( 'xmlrpc_enabled', '__return_false', PHP_INT_MAX );
add_filter( 'xmlrpc_methods', '__return_empty_array', PHP_INT_MAX );

/**
 * Remove X-Pingback header from WordPress responses.
 *
 * @param array<string,string> $headers Response headers.
 * @return array<string,string>
 */
function cas_auth_strip_pingback_header( $headers ) {
	if ( is_array( $headers ) ) {
		unset( $headers['X-Pingback'], $headers['x-pingback'] );
	}
	return $headers;
}
add_filter( 'wp_headers', 'cas_auth_strip_pingback_header', PHP_INT_MAX );

/**
 * Whether this request is a direct XML-RPC request.
 *
 * @return bool
 */
function cas_auth_is_xmlrpc_request() {
	return defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST;
}

/**
 * Reject direct xmlrpc.php requests in PHP as defense in depth.
 *
 * @return void
 */
function cas_auth_block_xmlrpc_request() {
	if ( ! cas_auth_is_xmlrpc_request() ) {
		return;
	}
	status_header( 403 );
	nocache_headers();
	if ( ! headers_sent() ) {
		header( 'Content-Type: text/plain; charset=utf-8' );
	}
	echo 'XML-RPC is disabled.';
	exit;
}
add_action( 'init', 'cas_auth_block_xmlrpc_request', -1000 );

/**
 * Derive an opaque HMAC-SHA256 transient key so neither IPs nor usernames are
 * stored in plaintext in wp_options.
 *
 * @param string $bucket  Bucket identifier.
 * @param string $subject Raw IP or normalized account identifier.
 * @return string
 */
function cas_auth_rl_key( $bucket, $subject ) {
	$normalized = strtolower( trim( (string) $subject ) );
	return 'cas_rl_' . substr( hash_hmac( 'sha256', $bucket . '|' . $normalized, wp_salt( 'auth' ) ), 0, 32 );
}

/**
 * Keep only sliding-window timestamps within [$now - $window, $now + 60].
 *
 * @param mixed $raw    Stored transient value.
 * @param int   $window Window duration in seconds.
 * @param int   $now    Current Unix timestamp.
 * @return array<int,int>
 */
function cas_auth_rl_prune( $raw, $window, $now ) {
	if ( ! is_array( $raw ) ) {
		return array();
	}
	$cutoff = (int) $now - (int) $window;
	$upper  = (int) $now + 60;
	$kept   = array();
	foreach ( $raw as $ts ) {
		if ( is_int( $ts ) || ( is_string( $ts ) && ctype_digit( $ts ) ) ) {
			$val = (int) $ts;
			if ( $val >= $cutoff && $val <= $upper ) {
				$kept[] = $val;
			}
		}
	}
	return $kept;
}

/**
 * Count active attempts in a sliding window.
 *
 * @param string   $bucket  Bucket name.
 * @param string   $subject Subject identifier.
 * @param int      $window  Window in seconds.
 * @param int|null $now     Timestamp override for tests.
 * @return int
 */
function cas_auth_rl_count( $bucket, $subject, $window, $now = null ) {
	$subject = trim( (string) $subject );
	if ( '' === $subject ) {
		return 0;
	}
	$now = null === $now ? time() : (int) $now;
	$key = cas_auth_rl_key( $bucket, $subject );
	return count( cas_auth_rl_prune( get_transient( $key ), $window, $now ) );
}

/**
 * Check whether a subject has reached or exceeded its sliding-window limit.
 *
 * @param string   $bucket  Bucket name.
 * @param string   $subject Subject identifier.
 * @param int      $limit   Maximum allowed attempts inside window.
 * @param int      $window  Window in seconds.
 * @param int|null $now     Timestamp override for tests.
 * @return bool
 */
function cas_auth_rl_is_limited( $bucket, $subject, $limit, $window, $now = null ) {
	$subject = trim( (string) $subject );
	if ( '' === $subject ) {
		return false;
	}
	return cas_auth_rl_count( $bucket, $subject, $window, $now ) >= (int) $limit;
}

/**
 * Record an attempt in a sliding-window bucket.
 *
 * @param string   $bucket  Bucket name.
 * @param string   $subject Subject identifier.
 * @param int      $window  Window in seconds.
 * @param int|null $now     Timestamp override for tests.
 * @return int New count inside the window.
 */
function cas_auth_rl_record( $bucket, $subject, $window, $now = null ) {
	$subject = trim( (string) $subject );
	if ( '' === $subject ) {
		return 0;
	}
	$now    = null === $now ? time() : (int) $now;
	$key    = cas_auth_rl_key( $bucket, $subject );
	$events = cas_auth_rl_prune( get_transient( $key ), $window, $now );
	$events[] = $now;
	set_transient( $key, $events, (int) $window );
	return count( $events );
}

/**
 * Clear a sliding-window bucket.
 *
 * @param string $bucket  Bucket name.
 * @param string $subject Subject identifier.
 * @return void
 */
function cas_auth_rl_clear( $bucket, $subject ) {
	$subject = trim( (string) $subject );
	if ( '' === $subject ) {
		return;
	}
	delete_transient( cas_auth_rl_key( $bucket, $subject ) );
}

/**
 * Check login sliding-window rate limits (per IP and per account).
 *
 * @param string   $username Submitted login/email.
 * @param int|null $now      Timestamp override for tests.
 * @return WP_Error|null
 */
function cas_auth_check_login_rate_limit( $username, $now = null ) {
	$ip      = cas_auth_client_ip();
	$account = is_string( $username ) ? trim( $username ) : '';

	if ( '' !== $ip && cas_auth_rl_is_limited( 'login_ip', $ip, CAS_AUTH_LOGIN_IP_LIMIT, CAS_AUTH_LOGIN_IP_WINDOW, $now ) ) {
		cas_auth_audit( 'auth_rate_limited', 'bucket=login scope=ip' );
		return new WP_Error( 'cas_rate_limited', CAS_AUTH_RATE_LIMIT_LOGIN_ERROR );
	}
	if ( '' !== $account && cas_auth_rl_is_limited( 'login_acct', $account, CAS_AUTH_LOGIN_ACCOUNT_LIMIT, CAS_AUTH_LOGIN_ACCOUNT_WINDOW, $now ) ) {
		cas_auth_audit( 'auth_rate_limited', 'bucket=login scope=account' );
		return new WP_Error( 'cas_rate_limited', CAS_AUTH_RATE_LIMIT_LOGIN_ERROR );
	}
	return null;
}

/**
 * Enforce login rate limits before WordPress checks credentials (covers both
 * wp-login.php and Tutor's wp_signon() flow).
 *
 * @param WP_User|WP_Error|null $user     Authentication result so far.
 * @param string                $username Submitted username/email.
 * @param string                $password Submitted password.
 * @return WP_User|WP_Error|null
 */
function cas_auth_authenticate_rate_limit( $user, $username, $password ) {
	if ( '' === trim( (string) $username ) && '' === (string) $password ) {
		return $user;
	}
	$blocked = cas_auth_check_login_rate_limit( (string) $username );
	return $blocked instanceof WP_Error ? $blocked : $user;
}
add_filter( 'authenticate', 'cas_auth_authenticate_rate_limit', 5, 3 );

/**
 * Enforce login rate limits before Tutor calls wp_signon().
 *
 * @param WP_Error $validation_error Tutor login errors object.
 * @param string   $username         Submitted username/email.
 * @param string   $password         Submitted password.
 * @return WP_Error
 */
function cas_auth_tutor_login_rate_limit( $validation_error, $username, $password ) {
	if ( $validation_error instanceof WP_Error && ! $validation_error->has_errors() && '' !== trim( (string) $username ) ) {
		$blocked = cas_auth_check_login_rate_limit( (string) $username );
		if ( $blocked instanceof WP_Error ) {
			$validation_error->add( 'cas_rate_limited', $blocked->get_error_message() );
		}
	}
	return $validation_error;
}
add_filter( 'tutor_process_login_errors', 'cas_auth_tutor_login_rate_limit', 5, 3 );

/**
 * Record failed login attempts once per request (excluding already-rate-limited rejections).
 *
 * @param string        $username Submitted username/email.
 * @param WP_Error|null $error    Authentication error.
 * @param int|null      $now      Timestamp override for tests.
 * @return void
 */
function cas_auth_record_failed_login( $username, $error = null, $now = null ) {
	if ( $error instanceof WP_Error && in_array( 'cas_rate_limited', $error->get_error_codes(), true ) ) {
		return;
	}
	$ip      = cas_auth_client_ip();
	$account = is_string( $username ) ? trim( $username ) : '';
	if ( '' !== $ip ) {
		cas_auth_rl_record( 'login_ip', $ip, CAS_AUTH_LOGIN_IP_WINDOW, $now );
	}
	if ( '' !== $account ) {
		cas_auth_rl_record( 'login_acct', $account, CAS_AUTH_LOGIN_ACCOUNT_WINDOW, $now );
	}
}
add_action( 'wp_login_failed', 'cas_auth_record_failed_login', 10, 2 );

/**
 * Clear the per-account login counter after a successful sign-in (per-IP stays intact).
 *
 * @param string       $user_login Authenticated login.
 * @param WP_User|null $user       Authenticated user.
 * @return void
 */
function cas_auth_clear_login_account_limit( $user_login, $user = null ) {
	cas_auth_rl_clear( 'login_acct', (string) $user_login );
	if ( $user instanceof WP_User && ! empty( $user->user_email ) ) {
		cas_auth_rl_clear( 'login_acct', (string) $user->user_email );
	}
}
add_action( 'wp_login', 'cas_auth_clear_login_account_limit', 10, 2 );

/**
 * Track whether the current request already passed password-reset rate limiting
 * so Tutor's pre-process filter and lostpassword_post do not double-count.
 *
 * @param bool|null $set Optional state setter.
 * @return bool
 */
function cas_auth_reset_checked_this_request( $set = null ) {
	static $checked = false;
	if ( null !== $set ) {
		$checked = (bool) $set;
	}
	return $checked;
}

/**
 * Enforce sliding-window cooldown (1 / 2 min per submitted identifier) and
 * per-IP cap (5 / hour) on password reset requests to protect daily SMTP quota.
 * Keyed on the raw submitted identifier before user lookup so account existence
 * is never leaked.
 *
 * @param string   $login Submitted username or email.
 * @param int|null $now   Timestamp override for tests.
 * @return WP_Error|null
 */
function cas_auth_check_and_record_reset_rate_limit( $login, $now = null ) {
	if ( cas_auth_reset_checked_this_request() ) {
		return null;
	}
	$ip      = cas_auth_client_ip();
	$account = is_string( $login ) ? trim( $login ) : '';

	if ( '' !== $ip && cas_auth_rl_is_limited( 'reset_ip', $ip, CAS_AUTH_RESET_IP_LIMIT, CAS_AUTH_RESET_IP_WINDOW, $now ) ) {
		cas_auth_audit( 'auth_rate_limited', 'bucket=password_reset scope=ip' );
		return new WP_Error( 'cas_rate_limited', CAS_AUTH_RATE_LIMIT_RESET_ERROR );
	}
	if ( '' !== $account && cas_auth_rl_is_limited( 'reset_acct', $account, CAS_AUTH_RESET_ACCOUNT_LIMIT, CAS_AUTH_RESET_ACCOUNT_WINDOW, $now ) ) {
		cas_auth_audit( 'auth_rate_limited', 'bucket=password_reset scope=account' );
		return new WP_Error( 'cas_rate_limited', CAS_AUTH_RATE_LIMIT_RESET_ERROR );
	}

	if ( '' !== $ip ) {
		cas_auth_rl_record( 'reset_ip', $ip, CAS_AUTH_RESET_IP_WINDOW, $now );
	}
	if ( '' !== $account ) {
		cas_auth_rl_record( 'reset_acct', $account, CAS_AUTH_RESET_ACCOUNT_WINDOW, $now );
	}
	cas_auth_reset_checked_this_request( true );
	return null;
}

/**
 * Rate-limit Tutor's /dashboard/retrieve-password/ before user lookup and mail.
 *
 * @param mixed $result Existing filter result.
 * @return mixed
 */
function cas_auth_tutor_reset_rate_limit( $result ) {
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	$raw = isset( $_POST['user_login'] ) && is_scalar( $_POST['user_login'] ) ? (string) wp_unslash( $_POST['user_login'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
	if ( '' === trim( $raw ) ) {
		return $result;
	}
	$blocked = cas_auth_check_and_record_reset_rate_limit( $raw );
	return $blocked instanceof WP_Error ? $blocked : $result;
}
add_filter( 'tutor_before_retrieve_password_form_process', 'cas_auth_tutor_reset_rate_limit', 50 );

/**
 * Rate-limit core lostpassword_post as well (deduplicated with Tutor filter above).
 *
 * @param WP_Error $errors Lost password errors.
 * @return void
 */
function cas_auth_core_reset_rate_limit( $errors ) {
	if ( ! $errors instanceof WP_Error || $errors->has_errors() ) {
		return;
	}
	$raw = isset( $_POST['user_login'] ) && is_scalar( $_POST['user_login'] ) ? (string) wp_unslash( $_POST['user_login'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
	if ( '' === trim( $raw ) ) {
		return;
	}
	$blocked = cas_auth_check_and_record_reset_rate_limit( $raw );
	if ( $blocked instanceof WP_Error ) {
		$errors->add( 'cas_rate_limited', $blocked->get_error_message() );
	}
}
add_action( 'lostpassword_post', 'cas_auth_core_reset_rate_limit', 10, 1 );

/* -------------------------------------------------------------------------
 * M1 — Block user enumeration via REST /wp/v2/users and /?author=N
 * ---------------------------------------------------------------------- */

/**
 * Decide whether the current request may access a /wp/v2/users REST route.
 *
 * Allows:
 * - Any non-users route
 * - Authenticated users with list_users
 * - Authenticated /wp/v2/users/me
 * - Authenticated manage_cas_content querying themselves or GET ?who=authors
 *   (which cas-content-role.php's rest_user_query already scopes to the owner)
 *
 * @param string $route  Matched REST route.
 * @param string $method HTTP method.
 * @param string $who    Optional REST `who` parameter.
 * @return bool
 */
function cas_auth_rest_users_allowed( $route, $method = 'GET', $who = '' ) {
	if ( ! is_string( $route ) || ! preg_match( '#^/wp/v2/users(?:/(?P<tail>[^/]+))?/?$#', $route, $match ) ) {
		return true;
	}
	if ( ! is_user_logged_in() ) {
		return false;
	}
	if ( current_user_can( 'list_users' ) ) {
		return true;
	}
	$tail = $match['tail'] ?? '';
	if ( 'me' === $tail ) {
		return true;
	}
	if ( current_user_can( 'manage_cas_content' ) ) {
		if ( '' !== $tail && ctype_digit( $tail ) && (int) $tail === (int) get_current_user_id() ) {
			return true;
		}
		if ( '' === $tail && 'GET' === strtoupper( (string) $method ) && 'authors' === (string) $who ) {
			return true;
		}
	}
	return false;
}

/**
 * Block unauthorized REST user enumeration on both /wp/v2/users and /wp/v2/users/{id}.
 *
 * @param mixed           $result  Pre-dispatch result.
 * @param WP_REST_Server  $server  REST server instance.
 * @param WP_REST_Request $request REST request.
 * @return mixed
 */
function cas_auth_rest_pre_dispatch_users( $result, $server, $request ) {
	if ( null !== $result || ! is_object( $request ) || ! method_exists( $request, 'get_route' ) ) {
		return $result;
	}
	$route  = (string) $request->get_route();
	$method = method_exists( $request, 'get_method' ) ? (string) $request->get_method() : 'GET';
	$who    = method_exists( $request, 'get_param' ) ? (string) $request->get_param( 'who' ) : '';
	if ( ! cas_auth_rest_users_allowed( $route, $method, $who ) ) {
		return new WP_Error(
			'rest_user_cannot_view',
			'Sorry, you are not allowed to list users.',
			array( 'status' => is_user_logged_in() ? 403 : 401 )
		);
	}
	return $result;
}
add_filter( 'rest_pre_dispatch', 'cas_auth_rest_pre_dispatch_users', 10, 3 );

/**
 * Defense in depth: tighten permission callbacks on /wp/v2/users routes as well.
 *
 * @param array<string,mixed> $endpoints Registered REST endpoints.
 * @return array<string,mixed>
 */
function cas_auth_rest_endpoints_users( $endpoints ) {
	if ( ! is_array( $endpoints ) ) {
		return $endpoints;
	}
	foreach ( array( '/wp/v2/users', '/wp/v2/users/(?P<id>[\d]+)' ) as $key ) {
		if ( empty( $endpoints[ $key ] ) || ! is_array( $endpoints[ $key ] ) ) {
			continue;
		}
		foreach ( $endpoints[ $key ] as $index => $handler ) {
			if ( ! is_array( $handler ) || ! isset( $handler['permission_callback'] ) ) {
				continue;
			}
			$orig = $handler['permission_callback'];
			$endpoints[ $key ][ $index ]['permission_callback'] = static function ( $request ) use ( $orig ) {
				$route  = is_object( $request ) && method_exists( $request, 'get_route' ) ? (string) $request->get_route() : '/wp/v2/users';
				$method = is_object( $request ) && method_exists( $request, 'get_method' ) ? (string) $request->get_method() : 'GET';
				$who    = is_object( $request ) && method_exists( $request, 'get_param' ) ? (string) $request->get_param( 'who' ) : '';
				if ( ! cas_auth_rest_users_allowed( $route, $method, $who ) ) {
					return new WP_Error(
						'rest_user_cannot_view',
						'Sorry, you are not allowed to list users.',
						array( 'status' => is_user_logged_in() ? 403 : 401 )
					);
				}
				return is_callable( $orig ) ? call_user_func( $orig, $request ) : true;
			};
		}
	}
	return $endpoints;
}
add_filter( 'rest_endpoints', 'cas_auth_rest_endpoints_users', 99 );

/**
 * Whether this unauthenticated request is probing /?author=N or /author/...
 *
 * @return bool
 */
function cas_auth_is_author_enum_request() {
	if ( is_admin() || is_user_logged_in() ) {
		return false;
	}
	if ( function_exists( 'is_author' ) && is_author() ) {
		return true;
	}
	return isset( $_GET['author'] ) && is_scalar( $_GET['author'] ) && '' !== trim( (string) wp_unslash( $_GET['author'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
}

/**
 * Prevent canonical redirects from revealing user_nicename on /?author=N.
 *
 * @param string|false $redirect_url Canonical redirect URL.
 * @return string|false
 */
function cas_auth_block_author_canonical( $redirect_url ) {
	return cas_auth_is_author_enum_request() ? false : $redirect_url;
}
add_filter( 'redirect_canonical', 'cas_auth_block_author_canonical', 1 );

/**
 * Return 404 on unauthenticated author archive / ?author=N probes.
 *
 * @return void
 */
function cas_auth_block_author_archive() {
	if ( ! cas_auth_is_author_enum_request() ) {
		return;
	}
	global $wp_query;
	if ( is_object( $wp_query ) && method_exists( $wp_query, 'set_404' ) ) {
		$wp_query->set_404();
	}
	status_header( 404 );
	nocache_headers();
}
add_action( 'template_redirect', 'cas_auth_block_author_archive', 1 );

/* -------------------------------------------------------------------------
 * M2 (app-layer) — Auth-page security headers & SameSite=Lax auth cookies
 * ---------------------------------------------------------------------- */

/**
 * Whether the current frontend request is an authentication or account page
 * (/login/, /dashboard/*, /student-registration/).
 *
 * @return bool
 */
function cas_auth_is_auth_page() {
	if ( is_admin() ) {
		return false;
	}
	if ( function_exists( 'is_page' ) && is_page( 'login' ) ) {
		return true;
	}
	if ( function_exists( 'cas_account_current_key' ) && in_array( cas_account_current_key(), array( 'dashboard', 'register' ), true ) ) {
		return true;
	}
	$post = function_exists( 'get_post' ) ? get_post() : null;
	if ( $post instanceof WP_Post && function_exists( 'has_shortcode' ) ) {
		foreach ( array( 'cas_login', 'cas_signup', 'cas_dashboard' ) as $tag ) {
			if ( has_shortcode( $post->post_content, $tag ) ) {
				return true;
			}
		}
	}
	return false;
}

/**
 * Emit clickjacking protection and no-cache headers on /login/, /dashboard/*,
 * and /student-registration/.
 *
 * @return void
 */
function cas_auth_send_auth_page_headers() {
	if ( ! cas_auth_is_auth_page() ) {
		return;
	}
	if ( ! defined( 'DONOTCACHEPAGE' ) ) {
		define( 'DONOTCACHEPAGE', true );
	}
	if ( ! headers_sent() ) {
		header( 'X-Frame-Options: SAMEORIGIN' );
		header( "Content-Security-Policy: frame-ancestors 'self'" );
		nocache_headers();
	}
}
add_action( 'send_headers', 'cas_auth_send_auth_page_headers', 10 );
add_action( 'template_redirect', 'cas_auth_send_auth_page_headers', -100 );

/**
 * Track pending WordPress auth cookie operations so send_auth_cookies can emit
 * them with explicit SameSite=Lax without breaking WP 7.1.5 pluggable flow.
 *
 * @param string     $mode    'get', 'set_auth', 'set_logged_in', 'clear', or 'reset'.
 * @param array|null $payload Cookie attributes.
 * @return array<string,mixed>
 */
function cas_auth_cookie_state( $mode = 'get', $payload = null ) {
	static $state = array();
	if ( 'reset' === $mode ) {
		$prev  = $state;
		$state = array();
		return $prev;
	}
	if ( 'set_auth' === $mode && is_array( $payload ) ) {
		$state['op']     = 'set';
		$state['auth']   = $payload;
	} elseif ( 'set_logged_in' === $mode && is_array( $payload ) ) {
		$state['op']        = 'set';
		$state['logged_in'] = $payload;
	} elseif ( 'clear' === $mode ) {
		$state = array( 'op' => 'clear' );
	}
	return $state;
}

/**
 * Capture AUTH_COOKIE / SECURE_AUTH_COOKIE data from wp_set_auth_cookie().
 */
function cas_auth_capture_set_auth_cookie( $auth_cookie, $expire, $expiration, $user_id, $scheme ) {
	cas_auth_cookie_state(
		'set_auth',
		array(
			'cookie' => (string) $auth_cookie,
			'expire' => (int) $expire,
			'scheme' => (string) $scheme,
		)
	);
}
add_action( 'set_auth_cookie', 'cas_auth_capture_set_auth_cookie', 10, 5 );

/**
 * Capture LOGGED_IN_COOKIE data from wp_set_auth_cookie().
 */
function cas_auth_capture_set_logged_in_cookie( $logged_in_cookie, $expire ) {
	cas_auth_cookie_state(
		'set_logged_in',
		array(
			'cookie' => (string) $logged_in_cookie,
			'expire' => (int) $expire,
		)
	);
}
add_action( 'set_logged_in_cookie', 'cas_auth_capture_set_logged_in_cookie', 10, 2 );

/**
 * Capture wp_clear_auth_cookie().
 */
function cas_auth_capture_clear_auth_cookie() {
	cas_auth_cookie_state( 'clear' );
}
add_action( 'clear_auth_cookie', 'cas_auth_capture_clear_auth_cookie', 10 );

/**
 * Helper for emitting a cookie with PHP 7.3+ options array (injectable in tests).
 *
 * @param string              $name    Cookie name.
 * @param string              $value   Cookie value.
 * @param array<string,mixed> $options Cookie options.
 * @return void
 */
function cas_auth_emit_cookie( $name, $value, array $options ) {
	if ( isset( $GLOBALS['cas_auth_cookie_sink'] ) && is_callable( $GLOBALS['cas_auth_cookie_sink'] ) ) {
		call_user_func( $GLOBALS['cas_auth_cookie_sink'], $name, $value, $options );
		return;
	}
	if ( ! headers_sent() ) {
		setcookie( $name, $value, $options );
	}
}

/**
 * Intercept WP's send_auth_cookies filter at PHP_INT_MAX so auth cookies are
 * emitted with explicit SameSite=Lax while respecting any earlier `false` filter.
 *
 * @param bool $send Whether WordPress should send cookies.
 * @return bool
 */
function cas_auth_send_samesite_auth_cookies( $send ) {
	$state = cas_auth_cookie_state( 'reset' );
	if ( ! $send ) {
		return false;
	}

	$op = $state['op'] ?? '';
	if ( 'set' === $op && ! empty( $state['auth'] ) && ! empty( $state['logged_in'] ) ) {
		$auth            = $state['auth'];
		$logged_in       = $state['logged_in'];
		$secure          = 'secure_auth' === $auth['scheme'];
		$auth_name       = $secure ? SECURE_AUTH_COOKIE : AUTH_COOKIE;
		$home_scheme     = wp_parse_url( get_option( 'home' ), PHP_URL_SCHEME );
		$secure_logged   = $secure && 'https' === $home_scheme;
		$domain          = COOKIE_DOMAIN;

		cas_auth_emit_cookie(
			$auth_name,
			$auth['cookie'],
			array(
				'expires'  => $auth['expire'],
				'path'     => PLUGINS_COOKIE_PATH,
				'domain'   => $domain,
				'secure'   => $secure,
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
		cas_auth_emit_cookie(
			$auth_name,
			$auth['cookie'],
			array(
				'expires'  => $auth['expire'],
				'path'     => ADMIN_COOKIE_PATH,
				'domain'   => $domain,
				'secure'   => $secure,
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
		cas_auth_emit_cookie(
			LOGGED_IN_COOKIE,
			$logged_in['cookie'],
			array(
				'expires'  => $logged_in['expire'],
				'path'     => COOKIEPATH,
				'domain'   => $domain,
				'secure'   => $secure_logged,
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
		if ( COOKIEPATH !== SITECOOKIEPATH ) {
			cas_auth_emit_cookie(
				LOGGED_IN_COOKIE,
				$logged_in['cookie'],
				array(
					'expires'  => $logged_in['expire'],
					'path'     => SITECOOKIEPATH,
					'domain'   => $domain,
					'secure'   => $secure_logged,
					'httponly' => true,
					'samesite' => 'Lax',
				)
			);
		}
		return false;
	}

	if ( 'clear' === $op ) {
		$past   = time() - YEAR_IN_SECONDS;
		$domain = COOKIE_DOMAIN;
		$ssl    = is_ssl();
		$clear  = array(
			array( AUTH_COOKIE, ADMIN_COOKIE_PATH, true ),
			array( SECURE_AUTH_COOKIE, ADMIN_COOKIE_PATH, true ),
			array( AUTH_COOKIE, PLUGINS_COOKIE_PATH, true ),
			array( SECURE_AUTH_COOKIE, PLUGINS_COOKIE_PATH, true ),
			array( LOGGED_IN_COOKIE, COOKIEPATH, true ),
			array( LOGGED_IN_COOKIE, SITECOOKIEPATH, true ),
			array( 'wp-settings-' . get_current_user_id(), SITECOOKIEPATH, false ),
			array( 'wp-settings-time-' . get_current_user_id(), SITECOOKIEPATH, false ),
			array( AUTH_COOKIE, COOKIEPATH, true ),
			array( AUTH_COOKIE, SITECOOKIEPATH, true ),
			array( SECURE_AUTH_COOKIE, COOKIEPATH, true ),
			array( SECURE_AUTH_COOKIE, SITECOOKIEPATH, true ),
			array( USER_COOKIE, COOKIEPATH, true ),
			array( PASS_COOKIE, COOKIEPATH, true ),
			array( USER_COOKIE, SITECOOKIEPATH, true ),
			array( PASS_COOKIE, SITECOOKIEPATH, true ),
		);
		foreach ( $clear as $row ) {
			cas_auth_emit_cookie(
				$row[0],
				' ',
				array(
					'expires'  => $past,
					'path'     => $row[1],
					'domain'   => $domain,
					'secure'   => $ssl,
					'httponly' => $row[2],
					'samesite' => 'Lax',
				)
			);
		}
		return false;
	}

	return $send;
}
add_filter( 'send_auth_cookies', 'cas_auth_send_samesite_auth_cookies', PHP_INT_MAX );

/**
 * Append SameSite=Lax to wordpress_test_cookie emitted by wp-login.php before login_init.
 *
 * @return void
 */
function cas_auth_harden_test_cookie() {
	if ( headers_sent() || ! defined( 'TEST_COOKIE' ) || ! function_exists( 'headers_list' ) ) {
		return;
	}
	$prefix  = 'Set-Cookie: ' . TEST_COOKIE . '=';
	$cookies = array();
	$changed = false;
	foreach ( headers_list() as $line ) {
		if ( 0 !== stripos( $line, 'Set-Cookie:' ) ) {
			continue;
		}
		if ( 0 === stripos( $line, $prefix ) && false === stripos( $line, 'SameSite=' ) ) {
			$line   .= '; SameSite=Lax';
			$changed = true;
		}
		$cookies[] = $line;
	}
	if ( $changed ) {
		header_remove( 'Set-Cookie' );
		foreach ( $cookies as $line ) {
			header( $line, false );
		}
	}
}
add_action( 'login_init', 'cas_auth_harden_test_cookie', 1 );

/* -------------------------------------------------------------------------
 * M3 — Server-side minimum password length (10+ characters)
 * ---------------------------------------------------------------------- */

/**
 * Whether a password is shorter than the required minimum length.
 *
 * @param mixed $password Raw password string.
 * @return bool
 */
function cas_auth_password_too_short( $password ) {
	if ( ! is_string( $password ) ) {
		return true;
	}
	$len = function_exists( 'mb_strlen' ) ? mb_strlen( $password, 'UTF-8' ) : strlen( $password );
	return $len < CAS_AUTH_MIN_PASSWORD_LENGTH;
}

/**
 * Enforce minimum password length on registration (Tutor & core registration_errors).
 *
 * @param WP_Error $errors Registration errors.
 * @return WP_Error
 */
function cas_auth_validate_registration_password( $errors ) {
	if ( ! $errors instanceof WP_Error ) {
		return $errors;
	}
	foreach ( array( 'password', 'user_pass' ) as $field ) {
		if ( isset( $_POST[ $field ] ) && is_string( $_POST[ $field ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$pwd = wp_unslash( $_POST[ $field ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			if ( '' !== $pwd && cas_auth_password_too_short( $pwd ) ) {
				$errors->add( 'cas_password_too_short', CAS_AUTH_PASSWORD_MIN_ERROR );
				break;
			}
		}
	}
	return $errors;
}
add_filter( 'registration_errors', 'cas_auth_validate_registration_password', 5, 1 );

/**
 * Defense in depth on Tutor's registration validation error array.
 *
 * @param array<string,string> $errors Tutor registration errors.
 * @return array<string,string>
 */
function cas_auth_validate_tutor_registration_password( $errors ) {
	if ( ! is_array( $errors ) ) {
		return $errors;
	}
	if ( isset( $_POST['password'] ) && is_string( $_POST['password'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$pwd = wp_unslash( $_POST['password'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( '' !== $pwd && cas_auth_password_too_short( $pwd ) && ! isset( $errors['cas_password_too_short'] ) && ! isset( $errors['password'] ) ) {
			$errors['password'] = CAS_AUTH_PASSWORD_MIN_ERROR;
		}
	}
	return $errors;
}
add_filter( 'tutor_student_register_validation_errors', 'cas_auth_validate_tutor_registration_password', 5, 1 );

/**
 * Enforce minimum password length on core wp-login.php password reset.
 *
 * @param WP_Error $errors Password reset errors.
 * @return void
 */
function cas_auth_validate_core_password_reset( $errors ) {
	if ( ! $errors instanceof WP_Error ) {
		return;
	}
	if ( isset( $_POST['pass1'] ) && is_string( $_POST['pass1'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$pwd = wp_unslash( $_POST['pass1'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( '' !== $pwd && cas_auth_password_too_short( $pwd ) ) {
			$errors->add( 'cas_password_too_short', CAS_AUTH_PASSWORD_MIN_ERROR );
		}
	}
}
add_action( 'validate_password_reset', 'cas_auth_validate_core_password_reset', 5, 1 );

/**
 * Enforce minimum password length on Tutor's password reset form before
 * FormHandler::tutor_process_reset_password() runs at priority 10.
 *
 * @return void
 */
function cas_auth_validate_tutor_password_reset() {
	if ( ! isset( $_POST['password'] ) || ! is_string( $_POST['password'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
		return;
	}
	$pwd = wp_unslash( $_POST['password'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	if ( '' === $pwd || ! cas_auth_password_too_short( $pwd ) ) {
		return;
	}
	if ( function_exists( 'tutor_utils' ) && method_exists( tutor_utils(), 'is_nonce_verified' ) && ! tutor_utils()->is_nonce_verified( 'post' ) ) {
		return;
	}
	if ( function_exists( 'tutor_flash_set' ) ) {
		tutor_flash_set( 'danger', CAS_AUTH_PASSWORD_MIN_ERROR );
	}
	// Prevent Tutor's priority-10 handler from resetting the password with a short value.
	global $wp_filter;
	if ( isset( $wp_filter['tutor_action_tutor_process_reset_password']->callbacks[10] ) ) {
		foreach ( $wp_filter['tutor_action_tutor_process_reset_password']->callbacks[10] as $cb ) {
			remove_action( 'tutor_action_tutor_process_reset_password', $cb['function'], 10 );
		}
	}
}
add_action( 'tutor_action_tutor_process_reset_password', 'cas_auth_validate_tutor_password_reset', 5 );

/**
 * Also enforce minimum password length on Tutor's logged-in security settings password change.
 *
 * @return void
 */
function cas_auth_validate_tutor_profile_password_reset() {
	if ( ! isset( $_POST['new_password'] ) || ! is_string( $_POST['new_password'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
		return;
	}
	$pwd = wp_unslash( $_POST['new_password'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	if ( '' !== $pwd && cas_auth_password_too_short( $pwd ) ) {
		if ( function_exists( 'tutor_utils' ) && method_exists( tutor_utils(), 'is_nonce_verified' ) && ! tutor_utils()->is_nonce_verified( 'post' ) ) {
			return;
		}
		wp_send_json_error( array( 'message' => CAS_AUTH_PASSWORD_MIN_ERROR ) );
	}
}
add_action( 'wp_ajax_tutor_profile_password_reset', 'cas_auth_validate_tutor_profile_password_reset', 5 );

/* -------------------------------------------------------------------------
 * UX1 — Redirect cas_content users to Content Hub after Tutor /login/ sign-in
 * ---------------------------------------------------------------------- */

/**
 * Request flag set when a cas_content user completes Tutor's /login/ form.
 *
 * @param bool|null $set Optional setter.
 * @return bool
 */
function cas_auth_tutor_hub_redirect_flag( $set = null ) {
	static $redirect = false;
	if ( null !== $set ) {
		$redirect = (bool) $set;
	}
	return $redirect;
}

/**
 * Flag cas_content accounts after Tutor's login succeeds so Tutor's final
 * wp_safe_redirect() sends them to Content Hub instead of trapping them on /dashboard/.
 *
 * @param int $user_id Authenticated user ID.
 * @return void
 */
function cas_auth_mark_tutor_hub_redirect( $user_id ) {
	if ( function_exists( 'cas_content_is_user' ) && cas_content_is_user( (int) $user_id ) && defined( 'CAS_CONTENT_HUB_SLUG' ) ) {
		cas_auth_tutor_hub_redirect_flag( true );
	}
}
add_action( 'tutor_after_login_success', 'cas_auth_mark_tutor_hub_redirect', 99, 1 );

/**
 * Rewrite Tutor's post-login redirect to Content Hub for flagged cas_content logins.
 *
 * @param string $location Target redirect URL.
 * @return string
 */
function cas_auth_apply_tutor_hub_redirect( $location ) {
	if ( ! cas_auth_tutor_hub_redirect_flag() ) {
		return $location;
	}
	cas_auth_tutor_hub_redirect_flag( false );
	if ( ! defined( 'CAS_CONTENT_HUB_SLUG' ) ) {
		return $location;
	}
	$path = (string) wp_parse_url( (string) $location, PHP_URL_PATH );
	if ( false !== strpos( $path, '/wp-admin/' ) ) {
		return $location;
	}
	return admin_url( 'admin.php?page=' . CAS_CONTENT_HUB_SLUG );
}
add_filter( 'wp_redirect', 'cas_auth_apply_tutor_hub_redirect', 10, 1 );
