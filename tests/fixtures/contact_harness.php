<?php
/** Isolated handler harness: wp_mail is a local recording stub, with no transport. */
define( 'ABSPATH', __DIR__ );
define( 'HOUR_IN_SECONDS', 3600 );
$input = json_decode( stream_get_contents( STDIN ), true, 512, JSON_THROW_ON_ERROR );
$hooks = $mails = $transients = $writes = array();
$no_cache = false;
class ContactResponse extends RuntimeException {
	public $response;
	public function __construct( $response ) { $this->response = $response; }
}
function add_action( $hook, $callback ) { $GLOBALS['hooks'][ $hook ] = $callback; }
function nocache_headers() { $GLOBALS['no_cache'] = true; }
function wp_unslash( $value ) { return stripslashes( $value ); }
function wp_verify_nonce( $nonce, $action ) { return 'valid' === $nonce && 'cas_contact_submit' === $action; }
function sanitize_text_field( $value ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( $value ) ) ); }
function sanitize_textarea_field( $value ) { return trim( strip_tags( $value ) ); }
function is_email( $value ) { return filter_var( $value, FILTER_VALIDATE_EMAIL ); }
function cas_social() { return array( 'email' => $GLOBALS['input']['recipient'] ?? 'studio@example.test' ); }
function wp_salt( $scheme ) { return 'local-test-salt'; }
function get_transient( $key ) { return $GLOBALS['transients'][ $key ] ?? false; }
function set_transient( $key, $value, $ttl ) {
	$GLOBALS['transients'][ $key ] = $value;
	$GLOBALS['writes'][] = array( 'key' => $key, 'value' => $value, 'ttl' => $ttl );
}
function wp_mail( $to, $subject, $body, $headers ) {
	$GLOBALS['mails'][] = compact( 'to', 'subject', 'body', 'headers' );
	return $GLOBALS['input']['mail_result'] ?? true;
}
function wp_send_json_error( $data, $status = 200 ) { throw new ContactResponse( array( 'success' => false, 'status' => $status, 'data' => $data ) ); }
function wp_send_json_success( $data, $status = 200 ) { throw new ContactResponse( array( 'success' => true, 'status' => $status, 'data' => $data ) ); }
function contact_slash( $value ) { return is_array( $value ) ? array_map( 'contact_slash', $value ) : ( is_string( $value ) ? addslashes( $value ) : $value ); }

require $argv[1];
$responses = array();
foreach ( $input['requests'] as $request ) {
	$_SERVER['REQUEST_METHOD'] = $request['method'] ?? 'POST';
	$_SERVER['REMOTE_ADDR'] = $request['ip'] ?? '192.0.2.1';
	$_SERVER['HTTP_X_FORWARDED_FOR'] = $request['forwarded'] ?? '';
	$_POST = contact_slash( $request['post'] ?? array() );
	try {
		cas_contact_submit();
		throw new RuntimeException( 'The handler did not return a response.' );
	} catch ( ContactResponse $result ) {
		$responses[] = $result->response;
	}
}
echo json_encode( array( 'responses' => $responses, 'mails' => $mails, 'writes' => $writes, 'hooks' => $hooks, 'no_cache' => $no_cache ), JSON_THROW_ON_ERROR );
