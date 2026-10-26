<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Optional CAPTCHA for public forms: Cloudflare Turnstile, hCaptcha or Google
 * reCAPTCHA v2. The site owner supplies their own keys. When no provider is
 * configured, nothing is loaded and no external service is contacted.
 */
class Inbox_Captcha {

	private static function providers() {
		return array(
			'turnstile' => array(
				'script' => 'https://challenges.cloudflare.com/turnstile/v0/api.js',
				'class'  => 'cf-turnstile',
				'field'  => 'cf-turnstile-response',
				'verify' => 'https://challenges.cloudflare.com/turnstile/v0/siteverify',
			),
			'hcaptcha'  => array(
				'script' => 'https://js.hcaptcha.com/1/api.js',
				'class'  => 'h-captcha',
				'field'  => 'h-captcha-response',
				'verify' => 'https://api.hcaptcha.com/siteverify',
			),
			'recaptcha' => array(
				'script' => 'https://www.google.com/recaptcha/api.js',
				'class'  => 'g-recaptcha',
				'field'  => 'g-recaptcha-response',
				'verify' => 'https://www.google.com/recaptcha/api/siteverify',
			),
		);
	}

	public static function labels() {
		return array(
			'none'      => __( 'None', 'inbox' ),
			'turnstile' => 'Cloudflare Turnstile',
			'hcaptcha'  => 'hCaptcha',
			'recaptcha' => 'Google reCAPTCHA v2',
		);
	}

	public static function provider() {
		$p   = (string) Inbox_Service::setting( 'captcha_provider' );
		$all = self::providers();
		if ( isset( $all[ $p ] ) && Inbox_Service::setting( 'captcha_site_key' ) && Inbox_Service::setting( 'captcha_secret' ) ) {
			return $p;
		}
		return '';
	}

	public static function render() {
		$p = self::provider();
		if ( '' === $p ) {
			return '';
		}
		$all = self::providers();
		wp_enqueue_script( 'inbox-captcha-' . $p, $all[ $p ]['script'], array(), null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- external API script.
		return '<div class="inbox-captcha ' . esc_attr( $all[ $p ]['class'] ) . '" data-sitekey="' . esc_attr( Inbox_Service::setting( 'captcha_site_key' ) ) . '"></div>';
	}

	public static function verify() {
		$p = self::provider();
		if ( '' === $p ) {
			return true;
		}
		$all      = self::providers();
		$field    = $all[ $p ]['field'];
		$response = isset( $_POST[ $field ] ) ? sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- public form, protected by CAPTCHA.
		if ( '' === $response ) {
			return false;
		}
		$res = wp_remote_post(
			$all[ $p ]['verify'],
			array(
				'timeout' => 10,
				'body'    => array(
					'secret'   => Inbox_Service::setting( 'captcha_secret' ),
					'response' => $response,
					'remoteip' => Inbox_Security::client_ip(),
				),
			)
		);
		if ( is_wp_error( $res ) ) {
			return false;
		}
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		return ! empty( $data['success'] );
	}
}
