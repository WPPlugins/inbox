<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Data access layer. All queries use $wpdb->prepare() or $wpdb->insert/update.
 */
class Inbox_DB {

	public static function now() {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/** MySQL UTC datetime to an ISO string the browser can localise. */
	public static function iso( $mysql ) {
		return $mysql ? str_replace( ' ', 'T', $mysql ) . 'Z' : '';
	}

	/* ---------- Create ---------- */

	public static function create_thread( $type, $subject, $department_id = 0 ) {
		global $wpdb;
		$now = self::now();
		$wpdb->insert(
			Inbox_Install::table( 'threads' ),
			array(
				'subject'         => $subject,
				'type'            => $type,
				'department_id'   => (int) $department_id,
				'status'          => 'open',
				'created_at'      => $now,
				'last_message_at' => $now,
			),
			array( '%s', '%s', '%d', '%s', '%s', '%s' )
		);
		return (int) $wpdb->insert_id;
	}

	public static function add_participant( $thread_id, $args ) {
		global $wpdb;
		$d = wp_parse_args(
			$args,
			array(
				'user_id'        => 0,
				'guest_name'     => '',
				'guest_email'    => '',
				'email_verified' => 0,
				'role'           => 'member',
				'folder'         => 'inbox',
				'is_read'        => 0,
			)
		);
		$wpdb->insert(
			Inbox_Install::table( 'participants' ),
			array(
				'thread_id'        => (int) $thread_id,
				'user_id'          => (int) $d['user_id'],
				'guest_name'       => $d['guest_name'],
				'guest_email'      => $d['guest_email'],
				'guest_token_hash' => '',
				'email_verified'   => (int) $d['email_verified'],
				'role'             => $d['role'],
				'folder'           => $d['folder'],
				'is_read'          => (int) $d['is_read'],
				'created_at'       => self::now(),
			),
			array( '%d', '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%d', '%s' )
		);
		$id = (int) $wpdb->insert_id;

		if ( $id && 'guest' === $d['role'] ) {
			$token = Inbox_Security::derive_guest_token( $id, $thread_id );
			$wpdb->update(
				Inbox_Install::table( 'participants' ),
				array( 'guest_token_hash' => Inbox_Security::hash_token( $token ) ),
				array( 'id' => $id ),
				array( '%s' ),
				array( '%d' )
			);
		}
		return $id;
	}

	public static function add_message( $thread_id, $participant_id, $body, $status = 'sent' ) {
		global $wpdb;
		$now = self::now();
		$wpdb->insert(
			Inbox_Install::table( 'messages' ),
			array(
				'thread_id'      => (int) $thread_id,
				'participant_id' => (int) $participant_id,
				'body'           => $body,
				'status'         => $status,
				'created_at'     => $now,
			),
			array( '%d', '%d', '%s', '%s', '%s' )
		);
		$id = (int) $wpdb->insert_id;
		if ( 'sent' === $status ) {
			$wpdb->update( Inbox_Install::table( 'threads' ), array( 'last_message_at' => $now ), array( 'id' => (int) $thread_id ), array( '%s' ), array( '%d' ) );
		}
		return $id;
	}

	/* ---------- Read ---------- */

	public static function get_thread( $id ) {
		global $wpdb;
		$t = Inbox_Install::table( 'threads' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", $id ), ARRAY_A );
	}

	public static function get_participants( $thread_id ) {
		global $wpdb;
		$p = Inbox_Install::table( 'participants' );
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$p} WHERE thread_id = %d ORDER BY id ASC", $thread_id ), ARRAY_A );
	}

	public static function get_participant_for_user( $thread_id, $user_id ) {
		global $wpdb;
		$p = Inbox_Install::table( 'participants' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p} WHERE thread_id = %d AND user_id = %d AND user_id > 0 LIMIT 1", $thread_id, $user_id ), ARRAY_A );
	}

	public static function get_participant( $id ) {
		global $wpdb;
		$p = Inbox_Install::table( 'participants' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p} WHERE id = %d", $id ), ARRAY_A );
	}

	public static function find_guest_by_token( $token ) {
		global $wpdb;
		if ( ! is_string( $token ) || ! preg_match( '/^[a-f0-9]{64}$/', $token ) ) {
			return null;
		}
		$p   = Inbox_Install::table( 'participants' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p} WHERE guest_token_hash = %s AND role = 'guest' LIMIT 1", Inbox_Security::hash_token( $token ) ), ARRAY_A );
		return ( $row && Inbox_Security::token_matches( $token, $row['guest_token_hash'] ) ) ? $row : null;
	}

	public static function get_messages( $thread_id, $include_pending = false ) {
		global $wpdb;
		$m     = Inbox_Install::table( 'messages' );
		$extra = $include_pending ? '' : " AND status = 'sent'";
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$m} WHERE thread_id = %d{$extra} ORDER BY id ASC", $thread_id ), ARRAY_A );
	}

	/**
	 * One page of thread rows for a user's folder. Returns up to $per_page + 1
	 * rows so the caller can tell whether another page exists.
	 */
	public static function list_threads( $user_id, $folder, $search = '', $page = 1, $per_page = 20 ) {
		global $wpdb;
		$t = Inbox_Install::table( 'threads' );
		$p = Inbox_Install::table( 'participants' );
		$m = Inbox_Install::table( 'messages' );

		$where = array( $wpdb->prepare( 'p.user_id = %d', $user_id ) );
		if ( 'sent' === $folder ) {
			$where[] = "p.folder NOT IN ('trash','deleted','pending')";
			$where[] = "EXISTS (SELECT 1 FROM {$m} ms WHERE ms.thread_id = t.id AND ms.participant_id = p.id AND ms.status = 'sent')";
		} else {
			$where[] = $wpdb->prepare( 'p.folder = %s', $folder );
		}
		if ( '' !== $search ) {
			$like    = '%' . $wpdb->esc_like( $search ) . '%';
			$where[] = $wpdb->prepare( "(t.subject LIKE %s OR EXISTS (SELECT 1 FROM {$m} mq WHERE mq.thread_id = t.id AND mq.status = 'sent' AND mq.body LIKE %s))", $like, $like );
		}
		$offset = max( 0, (int) $page - 1 ) * (int) $per_page;
		$sql    = "SELECT t.id, t.subject, t.type, t.status, t.last_message_at, p.id AS pid, p.folder, p.is_read FROM {$t} t INNER JOIN {$p} p ON p.thread_id = t.id WHERE " . implode( ' AND ', $where ) . $wpdb->prepare( ' ORDER BY t.last_message_at DESC, t.id DESC LIMIT %d OFFSET %d', (int) $per_page + 1, $offset );
		return $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fragments above are prepared.
	}

	/** Last sent message and other participants for a set of thread rows. */
	public static function decorate( $rows, $user_id ) {
		global $wpdb;
		if ( ! $rows ) {
			return array();
		}
		$ids = array_map( 'absint', wp_list_pluck( $rows, 'id' ) );
		$in  = implode( ',', $ids );
		$m   = Inbox_Install::table( 'messages' );
		$p   = Inbox_Install::table( 'participants' );

		$last = array();
		$res  = $wpdb->get_results( "SELECT m.thread_id, m.body FROM {$m} m INNER JOIN (SELECT thread_id, MAX(id) AS mid FROM {$m} WHERE thread_id IN ({$in}) AND status = 'sent' GROUP BY thread_id) x ON x.mid = m.id", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- ids are cast to int.
		foreach ( (array) $res as $r ) {
			$last[ (int) $r['thread_id'] ] = $r['body'];
		}
		$others = array();
		$res    = $wpdb->get_results( "SELECT thread_id, user_id, guest_name, role FROM {$p} WHERE thread_id IN ({$in}) AND folder <> 'pending'", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- ids are cast to int.
		foreach ( (array) $res as $r ) {
			if ( (int) $r['user_id'] === (int) $user_id && (int) $user_id > 0 ) {
				continue;
			}
			$others[ (int) $r['thread_id'] ][] = Inbox_Service::participant_label( $r );
		}

		$out = array();
		foreach ( $rows as $r ) {
			$tid   = (int) $r['id'];
			$from  = isset( $others[ $tid ] ) ? implode( ', ', array_slice( $others[ $tid ], 0, 2 ) ) : '';
			if ( 'broadcast' === $r['type'] ) {
				$from = __( 'Site announcement', 'inbox' );
			}
			$out[] = array(
				'id'      => $tid,
				'subject' => $r['subject'],
				'type'    => $r['type'],
				'status'  => $r['status'],
				'when'    => self::iso( $r['last_message_at'] ),
				'unread'  => ( 0 === (int) $r['is_read'] ),
				'from'    => $from,
				'preview' => isset( $last[ $tid ] ) ? wp_html_excerpt( $last[ $tid ], 110, '…' ) : '',
			);
		}
		return $out;
	}

	public static function unread_counts( $user_id ) {
		global $wpdb;
		$p   = Inbox_Install::table( 'participants' );
		$res = $wpdb->get_results( $wpdb->prepare( "SELECT folder, COUNT(*) AS c FROM {$p} WHERE user_id = %d AND is_read = 0 AND folder IN ('inbox','requests') GROUP BY folder", $user_id ), ARRAY_A );
		$out = array( 'inbox' => 0, 'requests' => 0 );
		foreach ( (array) $res as $r ) {
			$out[ $r['folder'] ] = (int) $r['c'];
		}
		return $out;
	}

	/* ---------- Update ---------- */

	public static function set_folder( $participant_id, $folder ) {
		global $wpdb;
		return $wpdb->update( Inbox_Install::table( 'participants' ), array( 'folder' => $folder ), array( 'id' => (int) $participant_id ), array( '%s' ), array( '%d' ) );
	}

	public static function set_read( $participant_id, $read ) {
		global $wpdb;
		return $wpdb->update( Inbox_Install::table( 'participants' ), array( 'is_read' => $read ? 1 : 0 ), array( 'id' => (int) $participant_id ), array( '%d' ), array( '%d' ) );
	}

	public static function set_status( $thread_id, $status ) {
		global $wpdb;
		return $wpdb->update( Inbox_Install::table( 'threads' ), array( 'status' => $status ), array( 'id' => (int) $thread_id ), array( '%s' ), array( '%d' ) );
	}

	public static function empty_trash( $user_id ) {
		global $wpdb;
		return $wpdb->update( Inbox_Install::table( 'participants' ), array( 'folder' => 'deleted' ), array( 'user_id' => (int) $user_id, 'folder' => 'trash' ), array( '%s' ), array( '%d', '%s' ) );
	}

	/* ---------- Delete ---------- */

	public static function delete_thread( $thread_id ) {
		global $wpdb;
		$thread_id = (int) $thread_id;
		$wpdb->delete( Inbox_Install::table( 'messages' ), array( 'thread_id' => $thread_id ), array( '%d' ) );
		$wpdb->delete( Inbox_Install::table( 'participants' ), array( 'thread_id' => $thread_id ), array( '%d' ) );
		$wpdb->delete( Inbox_Install::table( 'threads' ), array( 'id' => $thread_id ), array( '%d' ) );
	}

	/** Removes unverified guest threads older than 48 hours and fully deleted threads. */
	public static function purge() {
		global $wpdb;
		$t = Inbox_Install::table( 'threads' );
		$p = Inbox_Install::table( 'participants' );

		$cut = gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS );
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT t.id FROM {$t} t INNER JOIN {$p} g ON g.thread_id = t.id AND g.role = 'guest' AND g.email_verified = 0 WHERE t.created_at < %s", $cut ) );
		foreach ( (array) $ids as $id ) {
			self::delete_thread( $id );
		}

		$ids = $wpdb->get_col( "SELECT t.id FROM {$t} t WHERE NOT EXISTS (SELECT 1 FROM {$p} x WHERE x.thread_id = t.id AND x.folder <> 'deleted')" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- no user input.
		foreach ( (array) $ids as $id ) {
			self::delete_thread( $id );
		}
	}

	/**
	 * Raw secure-link token for a guest participant (rebuilt from the server salt).
	 * Keeps the stored hash in sync if the site salts ever change.
	 */
	public static function guest_token( $p ) {
		global $wpdb;
		$token = Inbox_Security::derive_guest_token( $p['id'], $p['thread_id'] );
		$hash  = Inbox_Security::hash_token( $token );
		if ( $hash !== $p['guest_token_hash'] ) {
			$wpdb->update( Inbox_Install::table( 'participants' ), array( 'guest_token_hash' => $hash ), array( 'id' => (int) $p['id'] ), array( '%s' ), array( '%d' ) );
		}
		return $token;
	}

	/* ---------- Blocks ---------- */

	public static function is_blocked( $recipient_id, $sender_user_id = 0, $sender_email = '' ) {
		global $wpdb;
		$b = Inbox_Install::table( 'blocks' );
		$n = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$b} WHERE user_id = %d AND ((blocked_user_id > 0 AND blocked_user_id = %d) OR (blocked_email <> '' AND blocked_email = %s))",
				$recipient_id,
				$sender_user_id,
				strtolower( $sender_email )
			)
		);
		return (int) $n > 0;
	}

	public static function add_block( $user_id, $blocked_user_id, $blocked_email, $reason ) {
		global $wpdb;
		if ( self::is_blocked( $user_id, $blocked_user_id, $blocked_email ) ) {
			return;
		}
		$wpdb->insert(
			Inbox_Install::table( 'blocks' ),
			array(
				'user_id'         => (int) $user_id,
				'blocked_user_id' => (int) $blocked_user_id,
				'blocked_email'   => strtolower( $blocked_email ),
				'reason'          => 'spam' === $reason ? 'spam' : 'block',
				'created_at'      => self::now(),
			),
			array( '%d', '%d', '%s', '%s', '%s' )
		);
	}

	public static function get_blocks( $user_id ) {
		global $wpdb;
		$b = Inbox_Install::table( 'blocks' );
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$b} WHERE user_id = %d ORDER BY id DESC LIMIT 200", $user_id ), ARRAY_A );
	}

	public static function remove_block( $user_id, $block_id ) {
		global $wpdb;
		return $wpdb->delete( Inbox_Install::table( 'blocks' ), array( 'id' => (int) $block_id, 'user_id' => (int) $user_id ), array( '%d', '%d' ) );
	}
}
