<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plain-text email notifications. New-message alerts are throttled to one per
 * conversation and person every 10 minutes.
 */
class Inbox_Mail {

	public static function send( $to, $subject, $message ) {
		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		return wp_mail( $to, '[' . $site . '] ' . $subject, $message );
	}

	public static function notify_user( $user_id, $thread_id, $subject, $body, $from ) {
		if ( ! Inbox_Service::setting( 'email_notify' ) ) {
			return;
		}
		if ( '0' === get_user_meta( $user_id, 'inbox_email_notify', true ) ) {
			return;
		}
		$u = get_userdata( $user_id );
		if ( ! $u || ! is_email( $u->user_email ) ) {
			return;
		}
		$key = 'inbox_mn_' . md5( $thread_id . '|' . $user_id );
		if ( get_transient( $key ) ) {
			return;
		}
		set_transient( $key, 1, 10 * MINUTE_IN_SECONDS );

		/* translators: 1: sender name, 2: conversation subject */
		$lines = array( sprintf( __( '%1$s sent you a message: %2$s', 'inbox' ), $from, $subject ) );
		if ( Inbox_Service::setting( 'email_excerpt' ) ) {
			$lines[] = '';
			$lines[] = wp_html_excerpt( $body, 200, '…' );
		}
		$lines[] = '';
		$lines[] = __( 'Open your inbox:', 'inbox' ) . ' ' . Inbox_Install::page_url( 'inbox', array( 'inbox_open' => (int) $thread_id ) );
		$lines[] = '';
		$lines[] = __( 'You can turn off these emails in your inbox settings.', 'inbox' );

		/* translators: %s: sender name */
		self::send( $u->user_email, sprintf( __( 'New message from %s', 'inbox' ), $from ), implode( "\n", $lines ) );
	}

	/** Email a verified guest that someone replied. */
	public static function notify_guest( $guest, $thread, $body, $from ) {
		$key = 'inbox_mn_' . md5( $thread['id'] . '|g' . $guest['id'] );
		if ( get_transient( $key ) ) {
			return;
		}
		set_transient( $key, 1, 10 * MINUTE_IN_SECONDS );

		$url   = Inbox_Install::page_url( 'inbox', array( 'inbox_t' => Inbox_DB::guest_token( $guest ) ) );
		$lines = array(
			/* translators: 1: sender name, 2: conversation subject */
			sprintf( __( '%1$s replied to your message: %2$s', 'inbox' ), $from, $thread['subject'] ),
			'',
			wp_html_excerpt( $body, 200, '…' ),
			'',
			__( 'Read and reply here:', 'inbox' ) . ' ' . $url,
			'',
			__( 'Keep this link private. Anyone who has it can read and reply to this conversation.', 'inbox' ),
		);
		/* translators: %s: sender name */
		self::send( $guest['guest_email'], sprintf( __( 'Reply from %s', 'inbox' ), $from ), implode( "\n", $lines ) );
	}

	/** Ask a guest to confirm their email before the message is delivered. */
	public static function send_verification( $guest, $thread ) {
		$url   = add_query_arg( 'inbox_verify', Inbox_DB::guest_token( $guest ), home_url( '/' ) );
		$lines = array(
			__( 'Confirm your email address to send your message:', 'inbox' ),
			'',
			$url,
			'',
			__( 'If you didn\'t write to this site, ignore this email and nothing will be sent. This link works for 48 hours.', 'inbox' ),
		);
		self::send( $guest['guest_email'], __( 'Confirm your message', 'inbox' ), implode( "\n", $lines ) );
	}
}
