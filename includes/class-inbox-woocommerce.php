<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WooCommerce support. Adds a "Message the seller" button to product pages and
 * a Messages link in My Account. Does nothing when WooCommerce is not active.
 */
class Inbox_WooCommerce {

	public static function init() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		add_action( 'woocommerce_single_product_summary', array( __CLASS__, 'product_button' ), 35 );
		add_filter( 'woocommerce_account_menu_items', array( __CLASS__, 'account_link' ) );
		add_filter( 'woocommerce_get_endpoint_url', array( __CLASS__, 'account_url' ), 10, 2 );
	}

	public static function product_button() {
		if ( ! Inbox_Service::setting( 'wc_contact_button' ) ) {
			return;
		}
		global $product;
		if ( ! $product ) {
			return;
		}
		$post = get_post( $product->get_id() );
		if ( ! $post || ! $post->post_author ) {
			return;
		}
		$label   = __( 'Message the seller', 'inbox' );
		$subject = sprintf(
			/* translators: %s: product name */
			__( 'Question about %s', 'inbox' ),
			$product->get_name()
		);
		echo Inbox_Shortcodes::contact_html( (int) $post->post_author, $label, $subject ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside contact_html().
	}

	public static function account_link( $items ) {
		$items['inbox-messages'] = __( 'Messages', 'inbox' );
		return $items;
	}

	public static function account_url( $url, $endpoint ) {
		return ( 'inbox-messages' === $endpoint ) ? Inbox_Install::page_url( 'inbox' ) : $url;
	}
}
