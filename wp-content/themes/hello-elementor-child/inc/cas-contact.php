<?php
/** Website enquiries, delivered through the site's existing WordPress mail transport. */
defined( 'ABSPATH' ) || exit;

function cas_contact_submit() {
	nocache_headers();

	if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
		wp_send_json_error( array( 'message' => 'Please submit the contact form.' ), 405 );
	}
	$nonce = $_POST['cas_contact_nonce'] ?? '';
	if ( ! is_string( $nonce ) || ! wp_verify_nonce( wp_unslash( $nonce ), 'cas_contact_submit' ) ) {
		wp_send_json_error( array( 'message' => 'Please refresh this page and try again.' ), 403 );
	}

	foreach ( array( 'name' => 200, 'email' => 254, 'message' => 10000, 'website' => 200 ) as $field => $limit ) {
		$value = $_POST[ $field ] ?? '';
		if ( ! is_string( $value ) || strlen( $value ) > $limit ) {
			wp_send_json_error( array( 'message' => 'Please check your details and shorten any long fields before trying again.' ), 400 );
		}
	}
	// Honeypot: real visitors leave this hidden field empty.
	if ( '' !== ( $_POST['website'] ?? '' ) ) {
		wp_send_json_error( array( 'message' => 'Unable to submit this message.' ), 400 );
	}
	$name    = sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) );
	$email   = trim( wp_unslash( $_POST['email'] ?? '' ) );
	$message = sanitize_textarea_field( wp_unslash( $_POST['message'] ?? '' ) );
	if ( '' === trim( $name ) || '' === trim( $message ) || ! is_email( $email ) || preg_match( '/[\r\n]/', $email ) ) {
		wp_send_json_error( array( 'message' => 'Please enter your name, a valid email address and a message.' ), 400 );
	}

	$to = cas_social()['email'];
	if ( ! is_string( $to ) || ! is_email( $to ) || preg_match( '/[\r\n]/', $to ) ) {
		wp_send_json_error( array( 'message' => 'The contact form is unavailable. Please use one of the contact links.' ), 503 );
	}

	// Do not trust forwarded IP headers or store visitors' addresses in transient keys.
	$ip       = $_SERVER['REMOTE_ADDR'] ?? '';
	$key      = 'cas_contact_' . hash_hmac( 'sha256', $ip, wp_salt( 'nonce' ) );
	$attempts = (int) get_transient( $key );
	if ( $attempts >= 5 ) {
		wp_send_json_error( array( 'message' => 'Too many messages. Please wait an hour before trying again.' ), 429 );
	}
	set_transient( $key, $attempts + 1, HOUR_IN_SECONDS );

	// Keep the authenticated site From address; replies go to the visitor.
	$sent = wp_mail(
		$to,
		'Message from ' . $name . ' via the website',
		"Name: " . $name . "\nEmail: " . $email . "\n\n" . $message,
		array( 'Content-Type: text/plain; charset=UTF-8', 'Reply-To: ' . $email )
	);
	if ( ! $sent ) {
		wp_send_json_error( array( 'message' => 'Your message could not be sent. Please try again or use one of the contact links.' ), 503 );
	}
	wp_send_json_success( array( 'message' => 'Thank you — your message has been sent to the studio.' ) );
}

add_action( 'wp_ajax_cas_contact_submit', 'cas_contact_submit' );
add_action( 'wp_ajax_nopriv_cas_contact_submit', 'cas_contact_submit' );
