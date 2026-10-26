<?php
/**
 * Plugin Name: Inbox – Private Messaging, Guest Messages & Help Desk
 * Plugin URI:  https://androidbubble.com/blog/wordpress/plugins/inbox
 * Description: Private messaging for WordPress: members, vendors, guests and support departments, with a real inbox (reply, archive, delete, block). WooCommerce ready.
 * Version:     2.0.0
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * Author:      Fahad Mahmood
 * Author URI:  http://www.androidbubble.com/blog
 * Text Domain: inbox
 * License:     GPL2
 * License URI: http://www.gnu.org/licenses/gpl-2.0.html
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'INBOX_VERSION', '2.0.0' );
define( 'INBOX_DB_VERSION', '1' );
define( 'INBOX_FILE', __FILE__ );
define( 'INBOX_DIR', plugin_dir_path( __FILE__ ) );
define( 'INBOX_URL', plugin_dir_url( __FILE__ ) );

foreach ( array( 'install', 'security', 'db', 'service', 'mail', 'captcha', 'guest', 'ajax', 'shortcodes', 'woocommerce', 'admin' ) as $inbox_part ) {
	require_once INBOX_DIR . 'includes/class-inbox-' . $inbox_part . '.php';
}
unset( $inbox_part );

register_activation_hook( __FILE__, array( 'Inbox_Install', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Inbox_Install', 'deactivate' ) );

function inbox_init() {

	Inbox_Guest::init();
	Inbox_Ajax::init();
	Inbox_Shortcodes::init();
	Inbox_WooCommerce::init();
	if ( is_admin() ) {
		Inbox_Admin::init();
	}
}
add_action( 'plugins_loaded', 'inbox_init' );

// Creates tables, pages and schedules after a plugin update (activation hooks don't run on updates).
// Runs on init so the page post type is registered.
add_action( 'init', array( 'Inbox_Install', 'maybe_upgrade' ), 20 );

// Cron callbacks must exist on every request, not only in wp-admin.
add_action( 'inbox_hourly', array( 'Inbox_Admin', 'process_broadcasts' ) );
