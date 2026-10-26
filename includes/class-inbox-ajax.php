<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * AJAX endpoints for the signed-in inbox. Every endpoint checks the nonce and
 * that the user is logged in, and only touches conversations the user is part of.
 */
class Inbox_Ajax {

	private static $actions = array( 'init', 'list', 'open', 'compose', 'reply', 'move', 'unread', 'block', 'status', 'empty_trash', 'users', 'prefs', 'unblock' );

	public static function init() {
		foreach ( self::$actions as $a ) {
			add_action( 'wp_ajax_inbox_' . $a, array( __CLASS__, 'handle_' . $a ) );
		}
	}

	/* ---------- Helpers ---------- */

	private static function guard() {
		Inbox_Security::verify_nonce();
		Inbox_Security::require_login();
		return get_current_user_id();
	}

	private static function fail( $message, $code = 400 ) {
		wp_send_json_error( array( 'message' => $message ), $code );
	}

	private static function post_text( $key ) {
		return isset( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- nonce checked in guard(); callers sanitize.
	}

	/** Loads a thread plus the current user's participant row, or ends the request. */
	private static function load( $uid ) {
		$id     = absint( self::post_text( 'id' ) );
		$thread = $id ? Inbox_DB::get_thread( $id ) : null;
		$me     = $thread ? Inbox_DB::get_participant_for_user( $id, $uid ) : null;
		if ( ! $thread || ! $me || 'pending' === $me['folder'] ) {
			self::fail( __( 'That conversation isn\'t available.', 'inbox' ), 404 );
		}
		return array( $thread, $me );
	}

	private static function message_out( $m, $me, $parts ) {
		$author = __( 'Site announcement', 'inbox' );
		foreach ( $parts as $p ) {
			if ( (int) $p['id'] === (int) $m['participant_id'] ) {
				$author = Inbox_Service::participant_label( $p );
			}
		}
		return array(
			'id'     => (int) $m['id'],
			'mine'   => ( (int) $m['participant_id'] === (int) $me['id'] ),
			'author' => $author,
			'body'   => $m['body'],
			'when'   => Inbox_DB::iso( $m['created_at'] ),
		);
	}

	/* ---------- Endpoints ---------- */

	public static function handle_init() {
		$uid = self::guard();
		$s   = Inbox_Service::settings();
		wp_send_json_success(
			array(
				'counts'  => Inbox_DB::unread_counts( $uid ),
				'prefs'   => array(
					'accept_guests'  => ( '0' !== get_user_meta( $uid, 'inbox_accept_guests', true ) ),
					'email_notify'   => ( '0' !== get_user_meta( $uid, 'inbox_email_notify', true ) ),
					'guests_enabled' => (bool) $s['guest_messages'],
					'emails_enabled' => (bool) $s['email_notify'],
				),
				'can_search' => ( (bool) $s['member_directory'] || current_user_can( 'edit_posts' ) ),
				'blocks'  => self::blocks_out( $uid ),
			)
		);
	}

	public static function handle_list() {
		$uid    = self::guard();
		$folder = sanitize_key( self::post_text( 'folder' ) );
		if ( ! in_array( $folder, array( 'inbox', 'requests', 'sent', 'archived', 'trash' ), true ) ) {
			$folder = 'inbox';
		}
		$q    = mb_substr( sanitize_text_field( self::post_text( 'q' ) ), 0, 100 );
		$page = max( 1, absint( self::post_text( 'page' ) ) );
		$rows = Inbox_DB::list_threads( $uid, $folder, $q, $page, 20 );
		$more = count( $rows ) > 20;
		$rows = array_slice( $rows, 0, 20 );
		wp_send_json_success(
			array(
				'threads' => Inbox_DB::decorate( $rows, $uid ),
				'more'    => $more,
				'counts'  => Inbox_DB::unread_counts( $uid ),
			)
		);
	}

	public static function handle_open() {
		$uid = self::guard();
		list( $thread, $me ) = self::load( $uid );
		$parts = Inbox_DB::get_participants( $thread['id'] );

		if ( 0 === (int) $me['is_read'] ) {
			Inbox_DB::set_read( $me['id'], true );
		}
		$others = array();
		foreach ( $parts as $p ) {
			if ( (int) $p['id'] === (int) $me['id'] || 'pending' === $p['folder'] ) {
				continue;
			}
			$others[] = array(
				'label' => Inbox_Service::participant_label( $p ),
				'email' => ( 'guest' === $p['role'] && in_array( $me['role'], array( 'staff', 'recipient' ), true ) ) ? $p['guest_email'] : '',
				'guest' => ( 'guest' === $p['role'] ),
			);
		}
		$can_reply = ( 'broadcast' !== $thread['type'] ) && ( 'closed' !== $thread['status'] || 'staff' === $me['role'] );

		$out = array();
		foreach ( Inbox_DB::get_messages( $thread['id'] ) as $m ) {
			$out[] = self::message_out( $m, $me, $parts );
		}
		wp_send_json_success(
			array(
				'thread'   => array(
					'id'        => (int) $thread['id'],
					'subject'   => $thread['subject'],
					'type'      => $thread['type'],
					'status'    => $thread['status'],
					'folder'    => $me['folder'],
					'is_staff'  => ( 'staff' === $me['role'] ),
					'can_reply' => $can_reply,
					'blockable' => (bool) Inbox_Service::blockable_target( $thread, $me, $parts ),
					'others'    => $others,
				),
				'messages' => $out,
				'counts'   => Inbox_DB::unread_counts( $uid ),
			)
		);
	}

	public static function handle_compose() {
		$uid    = self::guard();
		$to     = absint( self::post_text( 'to' ) );
		$result = Inbox_Service::send_member_message( $uid, $to, Inbox_Security::clean_subject( self::post_text( 'subject' ) ), Inbox_Security::clean_body( self::post_text( 'body' ) ) );
		if ( is_wp_error( $result ) ) {
			self::fail( $result->get_error_message() );
		}
		wp_send_json_success( array( 'id' => (int) $result ) );
	}

	public static function handle_reply() {
		$uid    = self::guard();
		$id     = absint( self::post_text( 'id' ) );
		$result = Inbox_Service::reply( $id, $uid, Inbox_Security::clean_body( self::post_text( 'body' ) ) );
		if ( is_wp_error( $result ) ) {
			self::fail( $result->get_error_message() );
		}
		wp_send_json_success( array( 'id' => (int) $result ) );
	}

	public static function handle_move() {
		$uid = self::guard();
		list( $thread, $me ) = self::load( $uid );
		$to = sanitize_key( self::post_text( 'to' ) );
		if ( ! in_array( $to, array( 'inbox', 'archived', 'trash', 'deleted' ), true ) ) {
			self::fail( __( 'That action isn\'t available.', 'inbox' ) );
		}
		if ( 'deleted' === $to && 'trash' !== $me['folder'] ) {
			self::fail( __( 'Move the conversation to Trash first.', 'inbox' ) );
		}
		Inbox_DB::set_folder( $me['id'], $to );
		wp_send_json_success( array( 'counts' => Inbox_DB::unread_counts( $uid ) ) );
	}

	public static function handle_unread() {
		$uid = self::guard();
		list( $thread, $me ) = self::load( $uid );
		Inbox_DB::set_read( $me['id'], false );
		wp_send_json_success( array( 'counts' => Inbox_DB::unread_counts( $uid ) ) );
	}

	public static function handle_block() {
		$uid = self::guard();
		list( $thread, $me ) = self::load( $uid );
		$target = Inbox_Service::blockable_target( $thread, $me, Inbox_DB::get_participants( $thread['id'] ) );
		if ( ! $target ) {
			self::fail( __( 'You can\'t block this sender.', 'inbox' ) );
		}
		$reason = ( 'spam' === sanitize_key( self::post_text( 'reason' ) ) ) ? 'spam' : 'block';
		Inbox_DB::add_block( $uid, $target['user_id'], $target['guest_email'], $reason );
		Inbox_DB::set_folder( $me['id'], 'trash' );
		wp_send_json_success( array( 'counts' => Inbox_DB::unread_counts( $uid ), 'blocks' => self::blocks_out( $uid ) ) );
	}

	public static function handle_status() {
		$uid = self::guard();
		list( $thread, $me ) = self::load( $uid );
		if ( 'staff' !== $me['role'] ) {
			self::fail( __( 'Only support staff can do that.', 'inbox' ), 403 );
		}
		$status = ( 'closed' === sanitize_key( self::post_text( 'status' ) ) ) ? 'closed' : 'open';
		Inbox_DB::set_status( $thread['id'], $status );
		wp_send_json_success( array( 'status' => $status ) );
	}

	public static function handle_empty_trash() {
		$uid = self::guard();
		Inbox_DB::empty_trash( $uid );
		wp_send_json_success( array( 'counts' => Inbox_DB::unread_counts( $uid ) ) );
	}

	/** Recipient picker. Only available when the site enables the member directory (or for editors and above). */
	public static function handle_users() {
		$uid = self::guard();
		$s   = Inbox_Service::settings();
		if ( ! $s['member_directory'] && ! current_user_can( 'edit_posts' ) ) {
			self::fail( __( 'Member search is turned off.', 'inbox' ), 403 );
		}
		if ( ! Inbox_Security::rate_limit( 'users', 60, HOUR_IN_SECONDS, 'u' . $uid ) ) {
			self::fail( __( 'Too many searches. Try again later.', 'inbox' ), 429 );
		}
		$q = sanitize_text_field( self::post_text( 'q' ) );
		if ( mb_strlen( $q ) < 2 ) {
			wp_send_json_success( array( 'users' => array() ) );
		}
		$users = get_users(
			array(
				'search'         => '*' . $q . '*',
				'search_columns' => array( 'display_name', 'user_login', 'user_nicename' ),
				'exclude'        => array( $uid ),
				'number'         => 8,
				'fields'         => array( 'ID', 'display_name' ),
			)
		);
		$out = array();
		foreach ( $users as $u ) {
			$out[] = array( 'id' => (int) $u->ID, 'name' => $u->display_name );
		}
		wp_send_json_success( array( 'users' => $out ) );
	}

	public static function handle_prefs() {
		$uid = self::guard();
		update_user_meta( $uid, 'inbox_accept_guests', empty( $_POST['accept_guests'] ) ? '0' : '1' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		update_user_meta( $uid, 'inbox_email_notify', empty( $_POST['email_notify'] ) ? '0' : '1' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		wp_send_json_success();
	}

	public static function handle_unblock() {
		$uid = self::guard();
		Inbox_DB::remove_block( $uid, absint( self::post_text( 'block_id' ) ) );
		wp_send_json_success( array( 'blocks' => self::blocks_out( $uid ) ) );
	}

	private static function blocks_out( $uid ) {
		$out = array();
		foreach ( Inbox_DB::get_blocks( $uid ) as $b ) {
			$out[] = array(
				'id'     => (int) $b['id'],
				'label'  => ( (int) $b['blocked_user_id'] > 0 ) ? Inbox_Service::user_label( $b['blocked_user_id'] ) : $b['blocked_email'],
				'reason' => $b['reason'],
			);
		}
		return $out;
	}
}
