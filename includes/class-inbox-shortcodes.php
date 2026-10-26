<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shortcodes: [inbox], [inbox_help], [inbox_contact]. Also profile options,
 * the admin bar unread badge, and scheduled cleanup.
 */
class Inbox_Shortcodes {

	public static function init() {
		add_shortcode( 'inbox', array( __CLASS__, 'inbox' ) );
		add_shortcode( 'inbox_help', array( __CLASS__, 'help' ) );
		add_shortcode( 'inbox_contact', array( __CLASS__, 'contact' ) );

		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar' ), 80 );
		add_action( 'show_user_profile', array( __CLASS__, 'profile_fields' ) );
		add_action( 'edit_user_profile', array( __CLASS__, 'profile_fields' ) );
		add_action( 'personal_options_update', array( __CLASS__, 'save_profile' ) );
		add_action( 'edit_user_profile_update', array( __CLASS__, 'save_profile' ) );
		add_action( 'inbox_daily', array( 'Inbox_DB', 'purge' ) );
	}

	private static function assets() {
		wp_enqueue_style( 'inbox-app', INBOX_URL . 'assets/css/inbox.css', array(), INBOX_VERSION );
	}

	/* ---------- [inbox] ---------- */

	public static function inbox() {
		self::assets();

		// A guest's private conversation link.
		if ( isset( $_GET['inbox_t'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- token based.
			$token = sanitize_text_field( wp_unslash( $_GET['inbox_t'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return '<div class="inbox-wrap">' . Inbox_Guest::render_guest_thread( $token ) . '</div>';
		}
		if ( ! is_user_logged_in() ) {
			$login = wp_login_url( Inbox_Install::page_url( 'inbox' ) );
			return '<div class="inbox-wrap">' . Inbox_Guest::notice_html() . '<p>' . sprintf(
				/* translators: %s: login link */
				esc_html__( 'Please %s to see your messages.', 'inbox' ),
				'<a href="' . esc_url( $login ) . '">' . esc_html__( 'log in', 'inbox' ) . '</a>'
			) . '</p></div>';
		}

		wp_enqueue_script( 'inbox-app', INBOX_URL . 'assets/js/inbox.js', array(), INBOX_VERSION, true );

		$compose = array( 'to' => 0, 'label' => '', 'subject' => '' );
		$to      = isset( $_GET['inbox_to'] ) ? absint( $_GET['inbox_to'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- opens a form only.
		if ( $to && $to !== get_current_user_id() && get_userdata( $to ) ) {
			$compose['to']      = $to;
			$compose['label']   = Inbox_Service::user_label( $to );
			$compose['subject'] = isset( $_GET['inbox_subject'] ) ? mb_substr( sanitize_text_field( wp_unslash( $_GET['inbox_subject'] ) ), 0, 190 ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
		$open = isset( $_GET['inbox_open'] ) ? absint( $_GET['inbox_open'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		wp_localize_script(
			'inbox-app',
			'InboxConfig',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( Inbox_Security::NONCE_ACTION ),
				'compose' => $compose,
				'open'    => $open,
				'i18n'    => self::js_strings(),
			)
		);
		return '<div class="inbox-wrap"><div id="inbox-app" class="inbox-app"><noscript>' . esc_html__( 'Turn on JavaScript to use your inbox.', 'inbox' ) . '</noscript></div></div>';
	}

	private static function js_strings() {
		return array(
			'newMessage'   => __( 'New message', 'inbox' ),
			'inbox'        => __( 'Inbox', 'inbox' ),
			'requests'     => __( 'Requests', 'inbox' ),
			'sent'         => __( 'Sent', 'inbox' ),
			'archived'     => __( 'Archived', 'inbox' ),
			'trash'        => __( 'Trash', 'inbox' ),
			'settings'     => __( 'Settings', 'inbox' ),
			'search'       => __( 'Search messages', 'inbox' ),
			'empty'        => __( 'Nothing here yet.', 'inbox' ),
			'loadMore'     => __( 'Load more', 'inbox' ),
			'selectThread' => __( 'Select a conversation to read it.', 'inbox' ),
			'back'         => __( 'Back', 'inbox' ),
			'reply'        => __( 'Write a reply', 'inbox' ),
			'send'         => __( 'Send', 'inbox' ),
			'archive'      => __( 'Archive', 'inbox' ),
			'unarchive'    => __( 'Move to inbox', 'inbox' ),
			'delete'       => __( 'Move to trash', 'inbox' ),
			'restore'      => __( 'Restore', 'inbox' ),
			'deleteForever' => __( 'Delete forever', 'inbox' ),
			'emptyTrash'   => __( 'Empty trash', 'inbox' ),
			'markUnread'   => __( 'Mark as unread', 'inbox' ),
			'accept'       => __( 'Accept request', 'inbox' ),
			'block'        => __( 'Block sender', 'inbox' ),
			'spam'         => __( 'Report spam', 'inbox' ),
			'closeThread'  => __( 'Close conversation', 'inbox' ),
			'reopenThread' => __( 'Reopen conversation', 'inbox' ),
			'closedNote'   => __( 'This conversation is closed.', 'inbox' ),
			'noReply'      => __( 'You can\'t reply to this conversation.', 'inbox' ),
			'guest'        => __( 'Guest', 'inbox' ),
			'to'           => __( 'To', 'inbox' ),
			'subject'      => __( 'Subject', 'inbox' ),
			'message'      => __( 'Message', 'inbox' ),
			'findPerson'   => __( 'Search for a person', 'inbox' ),
			'noSearch'     => __( 'Open a person\'s profile or contact button to message them.', 'inbox' ),
			'cancel'       => __( 'Cancel', 'inbox' ),
			'sentOk'       => __( 'Message sent.', 'inbox' ),
			'confirmDelete' => __( 'Delete this conversation permanently?', 'inbox' ),
			'confirmBlock' => __( 'Block this sender? The conversation will move to Trash and they won\'t be able to reach you.', 'inbox' ),
			'confirmEmpty' => __( 'Empty the trash? These conversations will be deleted from your inbox.', 'inbox' ),
			'acceptGuests' => __( 'Let visitors (people who aren\'t logged in) message me', 'inbox' ),
			'acceptGuestsOff' => __( 'Messages from visitors are turned off for this site.', 'inbox' ),
			'emailNotify'  => __( 'Email me when I get a new message', 'inbox' ),
			'emailNotifyOff' => __( 'Email notifications are turned off for this site.', 'inbox' ),
			'blocked'      => __( 'Blocked senders', 'inbox' ),
			'noBlocked'    => __( 'You haven\'t blocked anyone.', 'inbox' ),
			'unblock'      => __( 'Unblock', 'inbox' ),
			'saved'        => __( 'Saved', 'inbox' ),
			'error'        => __( 'Something went wrong. Try again.', 'inbox' ),
			'loading'      => __( 'Loading…', 'inbox' ),
			'you'          => __( 'You', 'inbox' ),
			'announcement' => __( 'Announcement', 'inbox' ),
			'support'      => __( 'Support', 'inbox' ),
		);
	}

	/* ---------- [inbox_help] ---------- */

	public static function help() {
		self::assets();
		$form = Inbox_Guest::render_help_form();
		if ( '' === $form ) {
			return '';
		}
		if ( ! is_user_logged_in() && ! Inbox_Service::setting( 'guest_messages' ) ) {
			return '<div class="inbox-wrap"><p>' . sprintf(
				/* translators: %s: login link */
				esc_html__( 'Please %s to contact support.', 'inbox' ),
				'<a href="' . esc_url( wp_login_url( Inbox_Install::page_url( 'help' ) ) ) . '">' . esc_html__( 'log in', 'inbox' ) . '</a>'
			) . '</p></div>';
		}
		return '<div class="inbox-wrap">' . Inbox_Guest::notice_html() . $form . '</div>';
	}

	/* ---------- [inbox_contact user="" label="" subject=""] ---------- */

	public static function contact( $atts ) {
		$atts = shortcode_atts( array( 'user' => '', 'label' => '', 'subject' => '' ), $atts, 'inbox_contact' );
		$uid  = self::resolve_user( $atts['user'] );
		return $uid ? self::contact_html( $uid, $atts['label'], $atts['subject'] ) : '';
	}

	private static function resolve_user( $value ) {
		if ( '' !== $value ) {
			$u = is_numeric( $value ) ? get_userdata( (int) $value ) : get_user_by( 'login', sanitize_user( $value ) );
			return $u ? (int) $u->ID : 0;
		}
		if ( is_author() ) {
			return (int) get_queried_object_id();
		}
		return (int) get_the_author_meta( 'ID' );
	}

	/** Button for signed-in users, or an inline form for visitors. Reused by WooCommerce. */
	public static function contact_html( $user_id, $label = '', $subject = '' ) {
		$user_id = (int) $user_id;
		if ( ! $user_id || ! get_userdata( $user_id ) || $user_id === get_current_user_id() ) {
			return '';
		}
		self::assets();
		$label = '' !== $label ? $label : sprintf(
			/* translators: %s: person's name */
			__( 'Message %s', 'inbox' ),
			Inbox_Service::user_label( $user_id )
		);
		if ( is_user_logged_in() ) {
			$url = Inbox_Install::page_url( 'inbox', array( 'inbox_to' => $user_id, 'inbox_subject' => $subject ) );
			return '<p class="inbox-contact"><a class="inbox-btn inbox-btn-primary" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a></p>';
		}
		if ( ! Inbox_Service::accepts_guests( $user_id ) ) {
			return '';
		}
		return '<details class="inbox-contact"><summary class="inbox-btn inbox-btn-primary">' . esc_html( $label ) . '</summary>' . Inbox_Guest::notice_html() . Inbox_Guest::render_contact_form( $user_id, $subject ) . '</details>';
	}

	/* ---------- Admin bar ---------- */

	public static function admin_bar( $bar ) {
		if ( ! is_user_logged_in() ) {
			return;
		}
		$c     = Inbox_DB::unread_counts( get_current_user_id() );
		$total = $c['inbox'] + $c['requests'];
		$bar->add_node(
			array(
				'id'    => 'inbox-unread',
				'title' => esc_html__( 'Inbox', 'inbox' ) . ( $total ? ' (' . (int) $total . ')' : '' ),
				'href'  => esc_url( Inbox_Install::page_url( 'inbox' ) ),
			)
		);
	}

	/* ---------- Profile options ---------- */

	public static function profile_fields( $user ) {
		$guests = ( '0' !== get_user_meta( $user->ID, 'inbox_accept_guests', true ) );
		$notify = ( '0' !== get_user_meta( $user->ID, 'inbox_email_notify', true ) );
		?>
		<h2><?php esc_html_e( 'Inbox', 'inbox' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th><?php esc_html_e( 'Messages from visitors', 'inbox' ); ?></th>
				<td><label><input type="checkbox" name="inbox_accept_guests" value="1" <?php checked( $guests ); ?>> <?php esc_html_e( 'Let visitors who aren\'t logged in message me', 'inbox' ); ?></label></td>
			</tr>
			<tr>
				<th><?php esc_html_e( 'Email notifications', 'inbox' ); ?></th>
				<td><label><input type="checkbox" name="inbox_email_notify" value="1" <?php checked( $notify ); ?>> <?php esc_html_e( 'Email me when I get a new message', 'inbox' ); ?></label></td>
			</tr>
		</table>
		<?php
	}

	public static function save_profile( $user_id ) {
		if ( ! current_user_can( 'edit_user', $user_id ) ) {
			return;
		}
		// WordPress verifies the profile form nonce before these hooks run.
		update_user_meta( $user_id, 'inbox_accept_guests', empty( $_POST['inbox_accept_guests'] ) ? '0' : '1' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		update_user_meta( $user_id, 'inbox_email_notify', empty( $_POST['inbox_email_notify'] ) ? '0' : '1' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
	}
}
