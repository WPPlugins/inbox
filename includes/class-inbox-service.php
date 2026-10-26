<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Business rules shared by the AJAX endpoints, guest forms and admin screens.
 */
class Inbox_Service {

	/* ---------- Settings and lookups ---------- */

	public static function settings() {
		return wp_parse_args( get_option( 'inbox_settings', array() ), Inbox_Install::default_settings() );
	}

	public static function setting( $key ) {
		$s = self::settings();
		return isset( $s[ $key ] ) ? $s[ $key ] : null;
	}

	public static function departments() {
		$d = get_option( 'inbox_departments', array() );
		return is_array( $d ) ? $d : array();
	}

	public static function department_staff( $dept_id ) {
		$d   = self::departments();
		$ids = ( isset( $d[ $dept_id ]['staff'] ) ) ? array_map( 'absint', (array) $d[ $dept_id ]['staff'] ) : array();
		$ids = array_values(
			array_filter(
				$ids,
				function ( $id ) {
					return $id && get_userdata( $id );
				}
			)
		);
		if ( ! $ids ) {
			$ids = array_map( 'absint', get_users( array( 'role' => 'administrator', 'fields' => 'ID' ) ) );
		}
		return $ids;
	}

	public static function user_label( $user_id ) {
		$u = get_userdata( (int) $user_id );
		return $u ? $u->display_name : __( 'Deleted user', 'inbox' );
	}

	public static function participant_label( $p ) {
		if ( (int) $p['user_id'] > 0 ) {
			return self::user_label( $p['user_id'] );
		}
		return ( '' !== $p['guest_name'] ) ? $p['guest_name'] : __( 'Guest', 'inbox' );
	}

	public static function accepts_guests( $user_id ) {
		return (bool) self::setting( 'guest_messages' ) && '0' !== get_user_meta( $user_id, 'inbox_accept_guests', true );
	}

	/** False when the text contains a word from the site's blocked list. */
	public static function words_ok( $text ) {
		$list = preg_split( '/[\r\n,]+/', (string) self::setting( 'blocked_words' ), -1, PREG_SPLIT_NO_EMPTY );
		foreach ( (array) $list as $w ) {
			$w = trim( $w );
			if ( '' === $w ) {
				continue;
			}
			if ( preg_match( '/(?<![\p{L}\p{N}])' . preg_quote( $w, '/' ) . '(?![\p{L}\p{N}])/iu', $text ) ) {
				return false;
			}
		}
		return true;
	}

	private static function default_subject( $subject, $body ) {
		return ( '' !== $subject ) ? $subject : wp_trim_words( $body, 8, '…' );
	}

	/* ---------- Member to member ---------- */

	public static function send_member_message( $sender_id, $recipient_id, $subject, $body ) {
		$sender_id    = (int) $sender_id;
		$recipient_id = (int) $recipient_id;
		$body         = trim( $body );

		if ( $sender_id === $recipient_id || ! get_userdata( $recipient_id ) ) {
			return new WP_Error( 'inbox_recipient', __( 'Choose someone to message.', 'inbox' ) );
		}
		if ( '' === $body ) {
			return new WP_Error( 'inbox_empty', __( 'Write a message first.', 'inbox' ) );
		}
		if ( ! self::words_ok( $subject . ' ' . $body ) ) {
			return new WP_Error( 'inbox_words', __( 'That message contains words that aren\'t allowed here.', 'inbox' ) );
		}
		if ( ! Inbox_Security::rate_limit( 'send', 30, HOUR_IN_SECONDS, 'u' . $sender_id ) ) {
			return new WP_Error( 'inbox_rate', __( 'You\'re sending messages too quickly. Try again later.', 'inbox' ) );
		}

		$subject = self::default_subject( $subject, $body );
		$thread  = Inbox_DB::create_thread( 'user', $subject );
		$mine    = Inbox_DB::add_participant( $thread, array( 'user_id' => $sender_id, 'role' => 'member', 'folder' => 'inbox', 'is_read' => 1 ) );

		// A blocked sender is not told. The conversation goes to the recipient's Trash.
		$blocked = Inbox_DB::is_blocked( $recipient_id, $sender_id, '' );
		Inbox_DB::add_participant( $thread, array( 'user_id' => $recipient_id, 'role' => 'member', 'folder' => $blocked ? 'trash' : 'inbox', 'is_read' => 0 ) );
		Inbox_DB::add_message( $thread, $mine, $body );

		if ( ! $blocked ) {
			Inbox_Mail::notify_user( $recipient_id, $thread, $subject, $body, self::user_label( $sender_id ) );
		}
		return $thread;
	}

	/** Reply by a signed-in participant. Returns the new message id. */
	public static function reply( $thread_id, $user_id, $body ) {
		$thread = Inbox_DB::get_thread( $thread_id );
		$me     = $thread ? Inbox_DB::get_participant_for_user( $thread_id, $user_id ) : null;
		if ( ! $thread || ! $me || in_array( $me['folder'], array( 'pending', 'deleted' ), true ) ) {
			return new WP_Error( 'inbox_missing', __( 'That conversation isn\'t available.', 'inbox' ) );
		}
		if ( 'broadcast' === $thread['type'] ) {
			return new WP_Error( 'inbox_broadcast', __( 'You can\'t reply to announcements.', 'inbox' ) );
		}
		if ( 'closed' === $thread['status'] && 'staff' !== $me['role'] ) {
			return new WP_Error( 'inbox_closed', __( 'This conversation is closed.', 'inbox' ) );
		}
		$body = trim( $body );
		if ( '' === $body ) {
			return new WP_Error( 'inbox_empty', __( 'Write a message first.', 'inbox' ) );
		}
		if ( ! self::words_ok( $body ) ) {
			return new WP_Error( 'inbox_words', __( 'That message contains words that aren\'t allowed here.', 'inbox' ) );
		}
		if ( ! Inbox_Security::rate_limit( 'send', 30, HOUR_IN_SECONDS, 'u' . (int) $user_id ) ) {
			return new WP_Error( 'inbox_rate', __( 'You\'re sending messages too quickly. Try again later.', 'inbox' ) );
		}

		$mid = Inbox_DB::add_message( $thread_id, $me['id'], $body );
		if ( 'trash' === $me['folder'] || 'archived' === $me['folder'] ) {
			Inbox_DB::set_folder( $me['id'], 'inbox' );
		}
		self::deliver( $thread, $me, $body );
		return $mid;
	}

	/** Marks the conversation unread for everyone else and sends notifications. */
	public static function deliver( $thread, $sender, $body ) {
		$from = self::participant_label( $sender );
		foreach ( Inbox_DB::get_participants( $thread['id'] ) as $o ) {
			if ( (int) $o['id'] === (int) $sender['id'] || in_array( $o['folder'], array( 'pending', 'deleted' ), true ) ) {
				continue;
			}
			if ( (int) $o['user_id'] > 0 && Inbox_DB::is_blocked( $o['user_id'], $sender['user_id'], $sender['guest_email'] ) ) {
				continue;
			}
			if ( 'trash' === $o['folder'] ) {
				continue;
			}
			Inbox_DB::set_read( $o['id'], false );
			if ( 'archived' === $o['folder'] ) {
				Inbox_DB::set_folder( $o['id'], 'inbox' );
			}
			if ( (int) $o['user_id'] > 0 ) {
				Inbox_Mail::notify_user( $o['user_id'], $thread['id'], $thread['subject'], $body, $from );
			} elseif ( ! empty( $o['email_verified'] ) && '' !== $o['guest_email'] ) {
				Inbox_Mail::notify_guest( $o, $thread, $body, $from );
			}
		}
	}

	/* ---------- Guests ---------- */

	/**
	 * Starts a guest to member conversation. The message stays pending (invisible to
	 * the recipient) until the guest confirms their email.
	 *
	 * @return array|WP_Error|string  array on success, 'silent' when the guest is blocked.
	 */
	public static function start_guest_message( $recipient_id, $name, $email, $subject, $body ) {
		$recipient_id = (int) $recipient_id;
		if ( ! get_userdata( $recipient_id ) ) {
			return new WP_Error( 'inbox_recipient', __( 'We couldn\'t find that person.', 'inbox' ) );
		}
		if ( ! self::accepts_guests( $recipient_id ) ) {
			return new WP_Error( 'inbox_closed', __( 'This person isn\'t accepting messages from visitors.', 'inbox' ) );
		}
		if ( Inbox_DB::is_blocked( $recipient_id, 0, $email ) ) {
			return 'silent';
		}
		$subject = self::default_subject( $subject, $body );
		$thread  = Inbox_DB::create_thread( 'guest', $subject );
		$guest   = Inbox_DB::add_participant( $thread, array( 'guest_name' => $name, 'guest_email' => $email, 'role' => 'guest', 'folder' => 'inbox', 'is_read' => 1 ) );
		Inbox_DB::add_participant( $thread, array( 'user_id' => $recipient_id, 'role' => 'recipient', 'folder' => 'pending', 'is_read' => 0 ) );
		Inbox_DB::add_message( $thread, $guest, $body, 'pending' );
		Inbox_Mail::send_verification( Inbox_DB::get_participant( $guest ), Inbox_DB::get_thread( $thread ) );
		return array( 'thread' => $thread, 'participant' => $guest );
	}

	/**
	 * Opens a help request, from a signed-in user ($user_id) or a guest (name + email).
	 *
	 * @return array|WP_Error
	 */
	public static function start_support( $dept_id, $subject, $body, $user_id = 0, $name = '', $email = '' ) {
		$depts = self::departments();
		if ( ! isset( $depts[ $dept_id ] ) ) {
			return new WP_Error( 'inbox_dept', __( 'Choose a department.', 'inbox' ) );
		}
		$staff = array_values( array_diff( self::department_staff( $dept_id ), array( (int) $user_id ) ) );
		if ( ! $staff ) {
			return new WP_Error( 'inbox_nostaff', __( 'No one is available to answer right now.', 'inbox' ) );
		}
		$subject = ( '' !== $subject ) ? $subject : $depts[ $dept_id ]['name'];
		$thread  = Inbox_DB::create_thread( 'support', $subject, $dept_id );

		if ( $user_id ) {
			$me     = Inbox_DB::add_participant( $thread, array( 'user_id' => $user_id, 'role' => 'requester', 'folder' => 'inbox', 'is_read' => 1 ) );
			$folder = 'inbox';
			$status = 'sent';
		} else {
			$me     = Inbox_DB::add_participant( $thread, array( 'guest_name' => $name, 'guest_email' => $email, 'role' => 'guest', 'folder' => 'inbox', 'is_read' => 1 ) );
			$folder = 'pending';
			$status = 'pending';
		}
		foreach ( $staff as $sid ) {
			Inbox_DB::add_participant( $thread, array( 'user_id' => $sid, 'role' => 'staff', 'folder' => $folder, 'is_read' => 0 ) );
		}
		Inbox_DB::add_message( $thread, $me, $body, $status );

		if ( $user_id ) {
			foreach ( $staff as $sid ) {
				Inbox_Mail::notify_user( $sid, $thread, $subject, $body, self::user_label( $user_id ) );
			}
		} else {
			Inbox_Mail::send_verification( Inbox_DB::get_participant( $me ), Inbox_DB::get_thread( $thread ) );
		}
		return array( 'thread' => $thread, 'participant' => $me );
	}

	/** Called when a guest confirms their email: delivers the pending message. */
	public static function activate_guest_thread( $thread_id ) {
		global $wpdb;
		$thread = Inbox_DB::get_thread( $thread_id );
		if ( ! $thread ) {
			return;
		}
		$wpdb->update( Inbox_Install::table( 'messages' ), array( 'status' => 'sent' ), array( 'thread_id' => (int) $thread_id, 'status' => 'pending' ), array( '%s' ), array( '%d', '%s' ) );
		$wpdb->update( Inbox_Install::table( 'threads' ), array( 'last_message_at' => Inbox_DB::now() ), array( 'id' => (int) $thread_id ), array( '%s' ), array( '%d' ) );

		$parts    = Inbox_DB::get_participants( $thread_id );
		$guest    = null;
		foreach ( $parts as $p ) {
			if ( 'guest' === $p['role'] ) {
				$guest = $p;
			}
		}
		$messages = Inbox_DB::get_messages( $thread_id );
		$body     = $messages ? $messages[0]['body'] : '';
		$from     = $guest ? self::participant_label( $guest ) : __( 'Guest', 'inbox' );

		foreach ( $parts as $p ) {
			if ( 'pending' !== $p['folder'] ) {
				continue;
			}
			$blocked = $guest && Inbox_DB::is_blocked( $p['user_id'], 0, $guest['guest_email'] );
			Inbox_DB::set_folder( $p['id'], $blocked ? 'trash' : ( 'guest' === $thread['type'] ? 'requests' : 'inbox' ) );
			Inbox_DB::set_read( $p['id'], false );
			if ( ! $blocked ) {
				Inbox_Mail::notify_user( $p['user_id'], $thread_id, $thread['subject'], $body, $from );
			}
		}
	}

	/** A verified guest replies through their secure link. */
	public static function guest_reply( $guest, $body ) {
		$thread = Inbox_DB::get_thread( $guest['thread_id'] );
		if ( ! $thread || empty( $guest['email_verified'] ) ) {
			return new WP_Error( 'inbox_missing', __( 'That conversation isn\'t available.', 'inbox' ) );
		}
		if ( 'closed' === $thread['status'] ) {
			return new WP_Error( 'inbox_closed', __( 'This conversation is closed.', 'inbox' ) );
		}
		$body = trim( $body );
		if ( '' === $body ) {
			return new WP_Error( 'inbox_empty', __( 'Write a message first.', 'inbox' ) );
		}
		if ( ! self::words_ok( $body ) ) {
			return new WP_Error( 'inbox_words', __( 'That message contains words that aren\'t allowed here.', 'inbox' ) );
		}
		Inbox_DB::add_message( $thread['id'], $guest['id'], $body );
		self::deliver( $thread, $guest, $body );
		return true;
	}

	/* ---------- Blocking ---------- */

	/** The participant that `$me` is allowed to block in this conversation, if any. */
	public static function blockable_target( $thread, $me, $parts ) {
		if ( 'broadcast' === $thread['type'] || ! in_array( $me['role'], array( 'member', 'recipient', 'staff' ), true ) ) {
			return null;
		}
		foreach ( $parts as $o ) {
			if ( (int) $o['id'] === (int) $me['id'] ) {
				continue;
			}
			if ( in_array( $o['role'], array( 'member', 'guest', 'requester' ), true ) ) {
				return $o;
			}
		}
		return null;
	}
}
