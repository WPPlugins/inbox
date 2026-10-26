<?php
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$inbox_settings = get_option( 'inbox_settings', array() );

// Messages are only removed when the admin has explicitly opted in.
if ( ! empty( $inbox_settings['delete_on_uninstall'] ) ) {
	global $wpdb;
	foreach ( array( 'messages', 'participants', 'threads', 'blocks' ) as $inbox_table ) {
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}inbox_{$inbox_table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
	foreach ( array( 'inbox_settings', 'inbox_db_version', 'inbox_departments', 'inbox_broadcasts', 'inbox_pages' ) as $inbox_option ) {
		delete_option( $inbox_option );
	}
	$wpdb->query( "DELETE FROM {$wpdb->usermeta} WHERE meta_key IN ('inbox_accept_guests','inbox_email_notify')" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}
