<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Central security helpers: nonces, rate limiting, honeypot and timing checks,
 * guest tokens, and input/output handling. Every form and AJAX handler in the
 * plugin should go through this class.
 */
class Inbox_Security {

	const NONCE_ACTION = 'inbox_action';

	/* ---------- Requests ---------- */

	/**
	 * Verify a nonce from a POST/AJAX request. Dies with 403 on failure.
	 */
	public static function verify_nonce( $field = '_inbox_nonce' ) {
		$nonce = isset( $_REQUEST[ $field ] ) ? sanitize_text_field( wp_unslash( $_REQUEST[ $field ] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			wp_send_json_error( array( 'message' => __( 'Your session expired. Refresh the page and try again.', 'inbox' ) ), 403 );
		}
	}

	public static function nonce_field() {
		return wp_nonce_field( self::NONCE_ACTION, '_inbox_nonce', true, false );
	}

	/**
	 * Logged-in actions: the user must be signed in.
	 */
	public static function require_login() {
		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => __( 'Log in to continue.', 'inbox' ) ), 401 );
		}
	}

	/**
	 * Admin-only actions.
	 */
	public static function require_admin() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You don\'t have permission to do that.', 'inbox' ) ), 403 );
		}
	}

	/* ---------- Rate limiting ---------- */

	/**
	 * Client IP. Uses REMOTE_ADDR only; X-Forwarded-For is spoofable, so sites
	 * behind a trusted proxy must opt in through the filter.
	 */
	public static function client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return apply_filters( 'inbox_client_ip', $ip );
	}

	/**
	 * Returns true if the action is allowed, false if the limit is reached.
	 * Counts one hit per call when allowed.
	 */
	public static function rate_limit( $bucket, $max, $window = HOUR_IN_SECONDS, $subject = '' ) {
		$subject = $subject ? $subject : self::client_ip();
		$key     = 'inbox_rl_' . md5( $bucket . '|' . $subject );
		$count   = (int) get_transient( $key );

		if ( $count >= (int) $max ) {
			return false;
		}
		set_transient( $key, $count + 1, $window );
		return true;
	}

	/* ---------- Bot checks for public (guest) forms ---------- */

	/**
	 * Hidden fields to place in every guest form: a honeypot and a signed timestamp.
	 */
	public static function bot_fields() {
		$time = time();
		$sig  = wp_hash( 'inbox_form|' . $time );
		return '<div style="position:absolute;left:-9999px;" aria-hidden="true">'
			. '<label>Website <input type="text" name="inbox_website" value="" tabindex="-1" autocomplete="off"></label>'
			. '</div>'
			. '<input type="hidden" name="inbox_ts" value="' . esc_attr( $time ) . '">'
			. '<input type="hidden" name="inbox_sig" value="' . esc_attr( $sig ) . '">';
	}

	/**
	 * Returns true when the submission looks human: honeypot empty, signature
	 * valid, and the form was open for at least $min_seconds but under a day.
	 */
	public static function passes_bot_checks( $min_seconds = 3, $max_seconds = 0 ) {
		$max_seconds = $max_seconds ? $max_seconds : 3 * DAY_IN_SECONDS;
		if ( ! empty( $_POST['inbox_website'] ) ) {
			return false;
		}
		$ts  = isset( $_POST['inbox_ts'] ) ? absint( $_POST['inbox_ts'] ) : 0;
		$sig = isset( $_POST['inbox_sig'] ) ? sanitize_text_field( wp_unslash( $_POST['inbox_sig'] ) ) : '';

		if ( ! $ts || ! hash_equals( wp_hash( 'inbox_form|' . $ts ), $sig ) ) {
			return false;
		}
		$age = time() - $ts;
		return ( $age >= $min_seconds && $age <= $max_seconds );
	}

	/* ---------- Guest tokens (secure thread links and email verification) ---------- */

	/**
	 * Secure link token for a guest participant. It is derived with a keyed hash
	 * from a secret server salt, so it can be rebuilt when an email link is needed,
	 * while the database only stores its SHA-256 hash (a database leak alone does
	 * not expose working links).
	 */
	public static function derive_guest_token( $participant_id, $thread_id ) {
		return hash_hmac( 'sha256', 'inbox-guest|' . (int) $participant_id . '|' . (int) $thread_id, wp_salt( 'auth' ) );
	}

	public static function hash_token( $token ) {
		return hash( 'sha256', (string) $token );
	}

	public static function token_matches( $token, $stored_hash ) {
		if ( ! is_string( $token ) || '' === $token || '' === $stored_hash ) {
			return false;
		}
		return hash_equals( $stored_hash, self::hash_token( $token ) );
	}

	/* ---------- Input and output ---------- */

	public static function clean_name( $value ) {
		return mb_substr( sanitize_text_field( wp_unslash( $value ) ), 0, 100 );
	}

	public static function clean_subject( $value ) {
		return mb_substr( sanitize_text_field( wp_unslash( $value ) ), 0, 190 );
	}

	/**
	 * Plain-text message bodies only: tags are stripped on the way in, and the
	 * text is escaped again on the way out.
	 */
	public static function clean_body( $value, $max = 5000 ) {
		$value = sanitize_textarea_field( wp_unslash( $value ) );
		return mb_substr( $value, 0, $max );
	}

	/**
	 * Always use this to print a stored message body.
	 */
	public static function render_body( $body ) {
		return nl2br( esc_html( $body ) );
	}

	/**
	 * Returns a valid email or an empty string.
	 */
	public static function clean_email( $value ) {
		$email = sanitize_email( wp_unslash( $value ) );
		return is_email( $email ) ? $email : '';
	}
}
