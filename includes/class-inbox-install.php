<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creates and upgrades the Inbox database tables, default pages and schedules.
 *
 * Design: folder and read state live on the participant row, so every person
 * archives, deletes or reads their own copy without affecting the other side.
 */
class Inbox_Install {

	public static function activate() {
		self::create_tables();
		update_option( 'inbox_db_version', INBOX_DB_VERSION );
		add_option( 'inbox_settings', self::default_settings() );

		if ( false === get_option( 'inbox_departments', false ) ) {
			add_option(
				'inbox_departments',
				array(
					1 => array(
						'id'    => 1,
						'name'  => __( 'General support', 'inbox' ),
						'staff' => array(),
					),
				)
			);
		}

		self::create_pages();

		if ( ! wp_next_scheduled( 'inbox_hourly' ) ) {
			wp_schedule_event( time() + 300, 'hourly', 'inbox_hourly' );
		}
		if ( ! wp_next_scheduled( 'inbox_daily' ) ) {
			wp_schedule_event( time() + 600, 'daily', 'inbox_daily' );
		}
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( 'inbox_hourly' );
		wp_clear_scheduled_hook( 'inbox_daily' );
	}

	/**
	 * Runs on every load. Plugin updates don't fire the activation hook, so a
	 * site updating from 1.x gets its tables, pages and schedules here.
	 */
	public static function maybe_upgrade() {
		if ( get_option( 'inbox_db_version' ) !== INBOX_DB_VERSION ) {
			self::activate();
		}
	}

	public static function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'inbox_' . $name;
	}

	public static function default_settings() {
		return array(
			'guest_messages'      => 1,
			'rate_limit'          => 5,
			'captcha_provider'    => 'none',
			'captcha_site_key'    => '',
			'captcha_secret'      => '',
			'email_notify'        => 1,
			'email_excerpt'       => 1,
			'member_directory'    => 0,
			'admin_monitor'       => 0,
			'wc_contact_button'   => 1,
			'blocked_words'       => '',
			'delete_on_uninstall' => 0,
		);
	}

	/**
	 * Creates the Inbox and Help pages once, and remembers their IDs.
	 */
	private static function create_pages() {
		$pages = get_option( 'inbox_pages', array() );
		$defs  = array(
			'inbox' => array( __( 'Inbox', 'inbox' ), '[inbox]' ),
			'help'  => array( __( 'Help', 'inbox' ), '[inbox_help]' ),
		);
		foreach ( $defs as $key => $def ) {
			if ( ! empty( $pages[ $key ] ) && 'publish' === get_post_status( $pages[ $key ] ) ) {
				continue;
			}
			$id = wp_insert_post(
				array(
					'post_title'   => $def[0],
					'post_content' => $def[1],
					'post_status'  => 'publish',
					'post_type'    => 'page',
				)
			);
			if ( $id && ! is_wp_error( $id ) ) {
				$pages[ $key ] = (int) $id;
			}
		}
		update_option( 'inbox_pages', $pages );
	}

	/**
	 * Address of the Inbox page (or Help page), optionally with query args.
	 */
	public static function page_url( $key = 'inbox', $args = array() ) {
		$pages = get_option( 'inbox_pages', array() );
		$url   = ( ! empty( $pages[ $key ] ) && get_permalink( $pages[ $key ] ) ) ? get_permalink( $pages[ $key ] ) : home_url( '/' );
		return $args ? add_query_arg( $args, $url ) : $url;
	}

	private static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$threads = self::table( 'threads' );
		$parts   = self::table( 'participants' );
		$msgs    = self::table( 'messages' );
		$blocks  = self::table( 'blocks' );

		$sql = array();

		$sql[] = "CREATE TABLE {$threads} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  subject varchar(255) NOT NULL DEFAULT '',
  type varchar(20) NOT NULL DEFAULT 'user',
  department_id bigint(20) unsigned NOT NULL DEFAULT 0,
  status varchar(20) NOT NULL DEFAULT 'open',
  created_at datetime NOT NULL,
  last_message_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY type (type),
  KEY department_id (department_id),
  KEY last_message_at (last_message_at)
) {$charset};";

		$sql[] = "CREATE TABLE {$parts} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  thread_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  guest_name varchar(100) NOT NULL DEFAULT '',
  guest_email varchar(190) NOT NULL DEFAULT '',
  guest_token_hash char(64) NOT NULL DEFAULT '',
  email_verified tinyint(1) NOT NULL DEFAULT 0,
  role varchar(20) NOT NULL DEFAULT 'member',
  folder varchar(20) NOT NULL DEFAULT 'inbox',
  is_read tinyint(1) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY thread_id (thread_id),
  KEY user_folder (user_id,folder,is_read),
  KEY guest_email (guest_email),
  KEY guest_token_hash (guest_token_hash)
) {$charset};";

		$sql[] = "CREATE TABLE {$msgs} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  thread_id bigint(20) unsigned NOT NULL,
  participant_id bigint(20) unsigned NOT NULL DEFAULT 0,
  body longtext NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'sent',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY thread_id (thread_id,created_at),
  KEY participant_id (participant_id)
) {$charset};";

		$sql[] = "CREATE TABLE {$blocks} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  blocked_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  blocked_email varchar(190) NOT NULL DEFAULT '',
  reason varchar(20) NOT NULL DEFAULT 'block',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY user_id (user_id),
  KEY blocked_user_id (blocked_user_id),
  KEY blocked_email (blocked_email)
) {$charset};";

		foreach ( $sql as $statement ) {
			dbDelta( $statement );
		}
	}
}
