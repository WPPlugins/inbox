<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Public side: guest message form, help form, email confirmation, and the
 * secure guest conversation page. Guest forms are protected by a honeypot, a
 * signed timing check, rate limits, email confirmation and an optional CAPTCHA.
 * They carry no nonce so they keep working on cached pages.
 */
class Inbox_Guest {

	public static function init() {
		add_action( 'init', array( __CLASS__, 'maybe_verify' ), 5 );
		foreach ( array( 'inbox_guest_send', 'inbox_guest_reply', 'inbox_help_send' ) as $a ) {
			add_action( 'admin_post_nopriv_' . $a, array( __CLASS__, 'handle_' . substr( $a, 6 ) ) );
			add_action( 'admin_post_' . $a, array( __CLASS__, 'handle_' . substr( $a, 6 ) ) );
		}
	}

	/* ---------- Notices ---------- */

	private static function notices() {
		return array(
			'verify'   => array( 'ok', __( 'Check your email and click the confirmation link to send your message.', 'inbox' ) ),
			'verified' => array( 'ok', __( 'Thanks, your email is confirmed and your message has been delivered.', 'inbox' ) ),
			'replied'  => array( 'ok', __( 'Your reply was sent.', 'inbox' ) ),
			'sent'     => array( 'ok', __( 'Thanks, your request was sent. We\'ll reply in your inbox.', 'inbox' ) ),
			'badlink'  => array( 'error', __( 'That link isn\'t valid. Send your message again.', 'inbox' ) ),
			'expired'  => array( 'error', __( 'That confirmation link has expired. Send your message again.', 'inbox' ) ),
			'bot'      => array( 'error', __( 'We couldn\'t verify that you\'re human. Reload the page and try again.', 'inbox' ) ),
			'captcha'  => array( 'error', __( 'Complete the CAPTCHA and try again.', 'inbox' ) ),
			'rate'     => array( 'error', __( 'You\'re sending messages too quickly. Try again later.', 'inbox' ) ),
			'invalid'  => array( 'error', __( 'Fill in your name, a valid email address and a message.', 'inbox' ) ),
			'words'    => array( 'error', __( 'That message contains words that aren\'t allowed here.', 'inbox' ) ),
			'closed'   => array( 'error', __( 'Messages aren\'t being accepted right now.', 'inbox' ) ),
			'loggedin' => array( 'error', __( 'You\'re logged in. Use your inbox to send messages.', 'inbox' ) ),
			'error'    => array( 'error', __( 'Something went wrong. Try again.', 'inbox' ) ),
		);
	}

	public static function notice_html() {
		$code = isset( $_GET['inbox_notice'] ) ? sanitize_key( wp_unslash( $_GET['inbox_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$all  = self::notices();
		if ( '' === $code || ! isset( $all[ $code ] ) ) {
			return '';
		}
		return '<div id="inbox-notice" class="inbox-notice inbox-notice-' . esc_attr( $all[ $code ][0] ) . '" role="status">' . esc_html( $all[ $code ][1] ) . '</div>';
	}

	private static function back( $code, $to = '' ) {
		if ( '' === $to ) {
			$to = isset( $_POST['redirect_to'] ) ? esc_url_raw( wp_unslash( $_POST['redirect_to'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- see class notes.
		}
		$to = wp_validate_redirect( $to, home_url( '/' ) );
		$to = add_query_arg( 'inbox_notice', $code, remove_query_arg( 'inbox_notice', $to ) );
		wp_safe_redirect( $to . '#inbox-notice' );
		exit;
	}

	private static function post( $key ) {
		return isset( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- sanitized by callers; public form.
	}

	/* ---------- Handlers ---------- */

	public static function handle_guest_send() {
		if ( is_user_logged_in() ) {
			self::back( 'loggedin' );
		}
		self::public_checks();

		$email = Inbox_Security::clean_email( self::post( 'email' ) );
		$name  = Inbox_Security::clean_name( self::post( 'name' ) );
		$body  = Inbox_Security::clean_body( self::post( 'body' ) );
		$to    = absint( self::post( 'recipient_id' ) );
		if ( '' === $email || '' === $name || '' === trim( $body ) || ! $to ) {
			self::back( 'invalid' );
		}
		if ( ! Inbox_Security::rate_limit( 'guest_email', 3, HOUR_IN_SECONDS, $email ) ) {
			self::back( 'rate' );
		}
		$subject = Inbox_Security::clean_subject( self::post( 'subject' ) );
		if ( ! Inbox_Service::words_ok( $subject . ' ' . $body ) ) {
			self::back( 'words' );
		}
		$result = Inbox_Service::start_guest_message( $to, $name, $email, $subject, $body );
		if ( is_wp_error( $result ) ) {
			self::back( 'inbox_closed' === $result->get_error_code() ? 'closed' : 'error' );
		}
		self::back( 'verify' );
	}

	public static function handle_help_send() {
		$uid = get_current_user_id();
		if ( $uid ) {
			$nonce = isset( $_POST['_inbox_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_inbox_nonce'] ) ) : '';
			if ( ! wp_verify_nonce( $nonce, Inbox_Security::NONCE_ACTION ) ) {
				self::back( 'error' );
			}
			if ( ! Inbox_Security::rate_limit( 'help', 10, HOUR_IN_SECONDS, 'u' . $uid ) ) {
				self::back( 'rate' );
			}
			$name  = '';
			$email = '';
		} else {
			self::public_checks();
			$email = Inbox_Security::clean_email( self::post( 'email' ) );
			$name  = Inbox_Security::clean_name( self::post( 'name' ) );
			if ( '' === $email || '' === $name ) {
				self::back( 'invalid' );
			}
			if ( ! Inbox_Security::rate_limit( 'guest_email', 3, HOUR_IN_SECONDS, $email ) ) {
				self::back( 'rate' );
			}
		}
		$body = Inbox_Security::clean_body( self::post( 'body' ) );
		if ( '' === trim( $body ) ) {
			self::back( 'invalid' );
		}
		$subject = Inbox_Security::clean_subject( self::post( 'subject' ) );
		if ( ! Inbox_Service::words_ok( $subject . ' ' . $body ) ) {
			self::back( 'words' );
		}
		$result = Inbox_Service::start_support( absint( self::post( 'department_id' ) ), $subject, $body, $uid, $name, $email );
		if ( is_wp_error( $result ) ) {
			self::back( 'error' );
		}
		self::back( $uid ? 'sent' : 'verify' );
	}

	public static function handle_guest_reply() {
		$token = sanitize_text_field( self::post( 'inbox_t' ) );
		$to    = Inbox_Install::page_url( 'inbox', array( 'inbox_t' => $token ) );
		$guest = Inbox_DB::find_guest_by_token( $token );
		if ( ! $guest || ! Inbox_Security::passes_bot_checks() ) {
			self::back( 'bot', $to );
		}
		if ( ! Inbox_Security::rate_limit( 'guest_reply', 10, HOUR_IN_SECONDS, 'g' . $guest['id'] ) ) {
			self::back( 'rate', $to );
		}
		$body = Inbox_Security::clean_body( self::post( 'body' ) );
		$res  = Inbox_Service::guest_reply( $guest, $body );
		if ( is_wp_error( $res ) ) {
			self::back( 'closed', $to );
		}
		self::back( 'replied', $to );
	}

	/** Shared checks for public submissions: bots, CAPTCHA, per-IP rate limit. */
	private static function public_checks() {
		if ( ! Inbox_Service::setting( 'guest_messages' ) ) {
			self::back( 'closed' );
		}
		if ( ! Inbox_Security::passes_bot_checks() ) {
			self::back( 'bot' );
		}
		if ( ! Inbox_Captcha::verify() ) {
			self::back( 'captcha' );
		}
		if ( ! Inbox_Security::rate_limit( 'guest', max( 1, (int) Inbox_Service::setting( 'rate_limit' ) ) ) ) {
			self::back( 'rate' );
		}
	}

	/** Confirmation link from the guest's email. */
	public static function maybe_verify() {
		if ( empty( $_GET['inbox_verify'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- token based.
			return;
		}
		global $wpdb;
		$token = sanitize_text_field( wp_unslash( $_GET['inbox_verify'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$guest = Inbox_DB::find_guest_by_token( $token );
		$base  = Inbox_Install::page_url( 'inbox' );
		if ( ! $guest ) {
			wp_safe_redirect( add_query_arg( 'inbox_notice', 'badlink', $base ) . '#inbox-notice' );
			exit;
		}
		if ( empty( $guest['email_verified'] ) ) {
			$thread = Inbox_DB::get_thread( $guest['thread_id'] );
			if ( ! $thread || strtotime( $thread['created_at'] . ' UTC' ) < time() - 2 * DAY_IN_SECONDS ) {
				wp_safe_redirect( add_query_arg( 'inbox_notice', 'expired', $base ) . '#inbox-notice' );
				exit;
			}
			$wpdb->update( Inbox_Install::table( 'participants' ), array( 'email_verified' => 1 ), array( 'id' => (int) $guest['id'] ), array( '%d' ), array( '%d' ) );
			Inbox_Service::activate_guest_thread( $guest['thread_id'] );
		}
		wp_safe_redirect( add_query_arg( array( 'inbox_t' => $token, 'inbox_notice' => 'verified' ), $base ) . '#inbox-notice' );
		exit;
	}

	/* ---------- Rendering ---------- */

	private static function field_row( $label, $input ) {
		return '<p class="inbox-field"><label>' . esc_html( $label ) . $input . '</label></p>';
	}

	private static function current_url() {
		$host = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '';
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cleaned by esc_url_raw() and validated on redirect.
		return remove_query_arg( 'inbox_notice', esc_url_raw( ( is_ssl() ? 'https://' : 'http://' ) . $host . $uri ) );
	}

	/** "Send a message" form for a visitor writing to a registered user. */
	public static function render_contact_form( $recipient_id, $subject = '' ) {
		static $n = 0;
		++$n;
		$out  = '<form class="inbox-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$out .= '<input type="hidden" name="action" value="inbox_guest_send">';
		$out .= '<input type="hidden" name="recipient_id" value="' . esc_attr( (int) $recipient_id ) . '">';
		$out .= '<input type="hidden" name="redirect_to" value="' . esc_url( self::current_url() ) . '">';
		$out .= Inbox_Security::bot_fields();
		$out .= self::field_row( __( 'Your name', 'inbox' ), '<input type="text" name="name" maxlength="100" required>' );
		$out .= self::field_row( __( 'Your email', 'inbox' ), '<input type="email" name="email" maxlength="190" required>' );
		$out .= self::field_row( __( 'Subject (optional)', 'inbox' ), '<input type="text" name="subject" maxlength="190" value="' . esc_attr( $subject ) . '">' );
		$out .= self::field_row( __( 'Message', 'inbox' ), '<textarea name="body" rows="5" maxlength="5000" required></textarea>' );
		$out .= Inbox_Captcha::render();
		$out .= '<p class="inbox-hint">' . esc_html__( 'We\'ll email you a link to confirm your address before your message is delivered.', 'inbox' ) . '</p>';
		$out .= '<p><button type="submit" class="inbox-btn inbox-btn-primary">' . esc_html__( 'Send message', 'inbox' ) . '</button></p>';
		$out .= '</form>';
		return $out;
	}

	/** Help desk form for a department. */
	public static function render_help_form() {
		$depts = Inbox_Service::departments();
		if ( ! $depts ) {
			return '';
		}
		$logged = is_user_logged_in();
		$out    = '<form class="inbox-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$out   .= '<input type="hidden" name="action" value="inbox_help_send">';
		$out   .= '<input type="hidden" name="redirect_to" value="' . esc_url( self::current_url() ) . '">';

		if ( $logged ) {
			$out .= Inbox_Security::nonce_field();
		} else {
			$out .= Inbox_Security::bot_fields();
			$out .= self::field_row( __( 'Your name', 'inbox' ), '<input type="text" name="name" maxlength="100" required>' );
			$out .= self::field_row( __( 'Your email', 'inbox' ), '<input type="email" name="email" maxlength="190" required>' );
		}
		$options = '';
		foreach ( $depts as $d ) {
			$options .= '<option value="' . esc_attr( (int) $d['id'] ) . '">' . esc_html( $d['name'] ) . '</option>';
		}
		$out .= self::field_row( __( 'Department', 'inbox' ), '<select name="department_id">' . $options . '</select>' );
		$out .= self::field_row( __( 'Subject', 'inbox' ), '<input type="text" name="subject" maxlength="190">' );
		$out .= self::field_row( __( 'How can we help?', 'inbox' ), '<textarea name="body" rows="6" maxlength="5000" required></textarea>' );
		if ( ! $logged ) {
			$out .= Inbox_Captcha::render();
			$out .= '<p class="inbox-hint">' . esc_html__( 'We\'ll email you a link to confirm your address, then our team will reply by email.', 'inbox' ) . '</p>';
		}
		$out .= '<p><button type="submit" class="inbox-btn inbox-btn-primary">' . esc_html__( 'Send request', 'inbox' ) . '</button></p>';
		$out .= '</form>';
		return $out;
	}

	/** The private conversation page a guest reaches from their email link. */
	public static function render_guest_thread( $token ) {
		$guest = Inbox_DB::find_guest_by_token( $token );
		if ( ! $guest ) {
			return '<div class="inbox-notice inbox-notice-error">' . esc_html__( 'That link isn\'t valid.', 'inbox' ) . '</div>';
		}
		$thread = Inbox_DB::get_thread( $guest['thread_id'] );
		if ( ! $thread ) {
			return '<div class="inbox-notice inbox-notice-error">' . esc_html__( 'That conversation isn\'t available.', 'inbox' ) . '</div>';
		}
		if ( empty( $guest['email_verified'] ) ) {
			return '<div class="inbox-notice inbox-notice-ok">' . esc_html__( 'Check your email and click the confirmation link to send your message.', 'inbox' ) . '</div>';
		}
		$parts = Inbox_DB::get_participants( $thread['id'] );
		$out   = '<div class="inbox-guest-thread">' . self::notice_html();
		$out  .= '<h3>' . esc_html( $thread['subject'] ) . '</h3>';
		foreach ( Inbox_DB::get_messages( $thread['id'] ) as $m ) {
			$mine   = ( (int) $m['participant_id'] === (int) $guest['id'] );
			$author = $mine ? __( 'You', 'inbox' ) : __( 'Reply', 'inbox' );
			foreach ( $parts as $p ) {
				if ( ! $mine && (int) $p['id'] === (int) $m['participant_id'] ) {
					$author = Inbox_Service::participant_label( $p );
				}
			}
			$when = get_date_from_gmt( $m['created_at'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );
			$out .= '<div class="inbox-g-msg' . ( $mine ? ' is-mine' : '' ) . '"><div class="inbox-g-meta">' . esc_html( $author . ' · ' . $when ) . '</div><div class="inbox-g-body">' . Inbox_Security::render_body( $m['body'] ) . '</div></div>';
		}
		if ( 'closed' === $thread['status'] ) {
			$out .= '<p class="inbox-hint">' . esc_html__( 'This conversation is closed.', 'inbox' ) . '</p>';
		} else {
			$out .= '<form class="inbox-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			$out .= '<input type="hidden" name="action" value="inbox_guest_reply">';
			$out .= '<input type="hidden" name="inbox_t" value="' . esc_attr( $token ) . '">';
			$out .= Inbox_Security::bot_fields();
			$out .= self::field_row( __( 'Your reply', 'inbox' ), '<textarea name="body" rows="4" maxlength="5000" required></textarea>' );
			$out .= '<p><button type="submit" class="inbox-btn inbox-btn-primary">' . esc_html__( 'Send reply', 'inbox' ) . '</button></p></form>';
		}
		return $out . '</div>';
	}
}
