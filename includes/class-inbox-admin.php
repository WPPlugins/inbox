<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * wp-admin screens: Settings, Support departments, Conversations, Broadcasts.
 * Every action requires manage_options and a valid nonce.
 */
class Inbox_Admin {

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( INBOX_FILE ), array( __CLASS__, 'action_links' ) );
		foreach ( array( 'save_settings', 'save_dept', 'delete_dept', 'delete_thread', 'send_broadcast', 'cancel_broadcast' ) as $a ) {
			add_action( 'admin_post_inbox_' . $a, array( __CLASS__, 'handle_' . $a ) );
		}
	}

	public static function menu() {
		add_menu_page( __( 'Inbox', 'inbox' ), __( 'Inbox', 'inbox' ), 'manage_options', 'inbox', array( __CLASS__, 'page' ), 'dashicons-email-alt', 58 );
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=inbox' ) ) . '">' . esc_html__( 'Settings', 'inbox' ) . '</a>' );
		return $links;
	}

	/* ---------- Helpers ---------- */

	private static function gate( $nonce_action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You don\'t have permission to do that.', 'inbox' ), 403 );
		}
		check_admin_referer( $nonce_action );
	}

	private static function url( $tab = 'settings', $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => 'inbox', 'tab' => $tab ), $args ), admin_url( 'admin.php' ) );
	}

	private static function done( $tab, $msg = 'saved' ) {
		wp_safe_redirect( self::url( $tab, array( 'inbox_msg' => $msg ) ) );
		exit;
	}

	private static function req( $key ) {
		return isset( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- nonce checked in gate(); callers sanitize.
	}

	/* ---------- Page ---------- */

	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'settings'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tabs = array(
			'settings'      => __( 'Settings', 'inbox' ),
			'support'       => __( 'Support departments', 'inbox' ),
			'conversations' => __( 'Conversations', 'inbox' ),
			'broadcast'     => __( 'Announcements', 'inbox' ),
		);
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'settings';
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Inbox', 'inbox' ) . '</h1>';
		if ( isset( $_GET['inbox_msg'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$msgs = array(
				'saved'     => __( 'Saved.', 'inbox' ),
				'deleted'   => __( 'Deleted.', 'inbox' ),
				'scheduled' => __( 'Announcement queued.', 'inbox' ),
				'cancelled' => __( 'Announcement cancelled.', 'inbox' ),
				'lastdept'  => __( 'Keep at least one department.', 'inbox' ),
				'invalid'   => __( 'Fill in the required fields.', 'inbox' ),
			);
			$key = sanitize_key( wp_unslash( $_GET['inbox_msg'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( isset( $msgs[ $key ] ) ) {
				echo '<div class="notice notice-' . ( in_array( $key, array( 'lastdept', 'invalid' ), true ) ? 'warning' : 'success' ) . ' is-dismissible"><p>' . esc_html( $msgs[ $key ] ) . '</p></div>';
			}
		}
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $k => $label ) {
			echo '<a class="nav-tab' . ( $k === $tab ? ' nav-tab-active' : '' ) . '" href="' . esc_url( self::url( $k ) ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav><div style="margin-top:16px;max-width:900px">';
		call_user_func( array( __CLASS__, 'tab_' . $tab ) );
		echo '</div></div>';
	}

	/* ---------- Settings ---------- */

	private static function check_row( $name, $checked, $label, $help = '' ) {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td><label><input type="checkbox" name="' . esc_attr( $name ) . '" value="1"' . checked( $checked, true, false ) . '> ' . esc_html__( 'Enabled', 'inbox' ) . '</label>';
		if ( $help ) {
			echo '<p class="description">' . esc_html( $help ) . '</p>';
		}
		echo '</td></tr>';
	}

	private static function tab_settings() {
		$s = Inbox_Service::settings();
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="inbox_save_settings">
			<?php wp_nonce_field( 'inbox_save_settings' ); ?>
			<h2><?php esc_html_e( 'Visitors', 'inbox' ); ?></h2>
			<table class="form-table" role="presentation">
				<?php
				self::check_row( 'guest_messages', (bool) $s['guest_messages'], __( 'Messages from visitors', 'inbox' ), __( 'Let people who aren\'t logged in write to members and to support. Each person can still turn this off for themselves.', 'inbox' ) );
				?>
				<tr><th scope="row"><label for="rate_limit"><?php esc_html_e( 'Visitor rate limit', 'inbox' ); ?></label></th>
					<td><input type="number" id="rate_limit" name="rate_limit" min="1" max="100" value="<?php echo esc_attr( (int) $s['rate_limit'] ); ?>" class="small-text"> <?php esc_html_e( 'messages per hour, per IP address', 'inbox' ); ?></td></tr>
				<tr><th scope="row"><label for="captcha_provider"><?php esc_html_e( 'CAPTCHA', 'inbox' ); ?></label></th>
					<td>
						<select id="captcha_provider" name="captcha_provider">
							<?php foreach ( Inbox_Captcha::labels() as $k => $label ) : ?>
								<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $s['captcha_provider'], $k ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'Optional. Loads the provider\'s script on pages with a visitor form and sends the visitor\'s response to the provider to be checked. You need your own keys from the provider.', 'inbox' ); ?></p>
						<p><label><?php esc_html_e( 'Site key', 'inbox' ); ?><br><input type="text" name="captcha_site_key" value="<?php echo esc_attr( $s['captcha_site_key'] ); ?>" class="regular-text" autocomplete="off"></label></p>
						<p><label><?php esc_html_e( 'Secret key', 'inbox' ); ?><br><input type="password" name="captcha_secret" value="" class="regular-text" autocomplete="new-password" placeholder="<?php echo $s['captcha_secret'] ? esc_attr__( 'Saved. Leave blank to keep it.', 'inbox' ) : ''; ?>"></label></p>
					</td></tr>
			</table>
			<h2><?php esc_html_e( 'Members', 'inbox' ); ?></h2>
			<table class="form-table" role="presentation">
				<?php
				self::check_row( 'email_notify', (bool) $s['email_notify'], __( 'Email notifications', 'inbox' ), __( 'Email people when they get a new message (at most one email per conversation every 10 minutes).', 'inbox' ) );
				self::check_row( 'email_excerpt', (bool) $s['email_excerpt'], __( 'Message preview in emails', 'inbox' ), __( 'Include the first 200 characters of the message in the notification email.', 'inbox' ) );
				self::check_row( 'member_directory', (bool) $s['member_directory'], __( 'Member search', 'inbox' ), __( 'Let every logged-in member search for other members to message. When off, members reach each other through contact buttons and links, and only editors and above can search.', 'inbox' ) );
				self::check_row( 'wc_contact_button', (bool) $s['wc_contact_button'], __( 'WooCommerce "Message the seller" button', 'inbox' ), class_exists( 'WooCommerce' ) ? '' : __( 'WooCommerce isn\'t active on this site.', 'inbox' ) );
				?>
			</table>
			<h2><?php esc_html_e( 'Content and privacy', 'inbox' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr><th scope="row"><label for="blocked_words"><?php esc_html_e( 'Blocked words', 'inbox' ); ?></label></th>
					<td><textarea id="blocked_words" name="blocked_words" rows="4" class="large-text"><?php echo esc_textarea( $s['blocked_words'] ); ?></textarea>
					<p class="description"><?php esc_html_e( 'One word or phrase per line. Messages containing them are rejected.', 'inbox' ); ?></p></td></tr>
				<?php
				self::check_row( 'admin_monitor', (bool) $s['admin_monitor'], __( 'Admins can read conversations', 'inbox' ), __( 'Off by default to protect members\' privacy. When off, the Conversations tab shows who wrote to whom but not the messages (support requests are always readable).', 'inbox' ) );
				self::check_row( 'delete_on_uninstall', (bool) $s['delete_on_uninstall'], __( 'Delete all data on uninstall', 'inbox' ), __( 'Removes every message, setting and block when the plugin is deleted.', 'inbox' ) );
				?>
			</table>
			<?php submit_button(); ?>
		</form>
		<h2><?php esc_html_e( 'Shortcodes', 'inbox' ); ?></h2>
		<p><code>[inbox]</code> <?php esc_html_e( 'Member inbox (the Inbox page was created for you).', 'inbox' ); ?><br>
		<code>[inbox_help]</code> <?php esc_html_e( 'Help desk form (the Help page was created for you).', 'inbox' ); ?><br>
		<code>[inbox_contact user="12" label="Message me"]</code> <?php esc_html_e( 'Contact button or form. Without a user, it uses the current author.', 'inbox' ); ?></p>
		<?php
	}

	public static function handle_save_settings() {
		self::gate( 'inbox_save_settings' );
		$old    = Inbox_Service::settings();
		$labels = Inbox_Captcha::labels();
		$prov   = sanitize_key( self::req( 'captcha_provider' ) );
		$secret = trim( sanitize_text_field( self::req( 'captcha_secret' ) ) );
		$new    = array(
			'guest_messages'      => empty( $_POST['guest_messages'] ) ? 0 : 1, // phpcs:ignore WordPress.Security.NonceVerification.Missing -- gate().
			'rate_limit'          => min( 100, max( 1, absint( self::req( 'rate_limit' ) ) ) ),
			'captcha_provider'    => isset( $labels[ $prov ] ) ? $prov : 'none',
			'captcha_site_key'    => sanitize_text_field( self::req( 'captcha_site_key' ) ),
			'captcha_secret'      => '' !== $secret ? $secret : $old['captcha_secret'],
			'email_notify'        => empty( $_POST['email_notify'] ) ? 0 : 1, // phpcs:ignore WordPress.Security.NonceVerification.Missing
			'email_excerpt'       => empty( $_POST['email_excerpt'] ) ? 0 : 1, // phpcs:ignore WordPress.Security.NonceVerification.Missing
			'member_directory'    => empty( $_POST['member_directory'] ) ? 0 : 1, // phpcs:ignore WordPress.Security.NonceVerification.Missing
			'admin_monitor'       => empty( $_POST['admin_monitor'] ) ? 0 : 1, // phpcs:ignore WordPress.Security.NonceVerification.Missing
			'wc_contact_button'   => empty( $_POST['wc_contact_button'] ) ? 0 : 1, // phpcs:ignore WordPress.Security.NonceVerification.Missing
			'blocked_words'       => sanitize_textarea_field( self::req( 'blocked_words' ) ),
			'delete_on_uninstall' => empty( $_POST['delete_on_uninstall'] ) ? 0 : 1, // phpcs:ignore WordPress.Security.NonceVerification.Missing
		);
		update_option( 'inbox_settings', $new );
		self::done( 'settings' );
	}

	/* ---------- Support departments ---------- */

	private static function staff_candidates() {
		return get_users(
			array(
				'role__in' => array( 'administrator', 'editor', 'author', 'shop_manager' ),
				'number'   => 200,
				'orderby'  => 'display_name',
				'fields'   => array( 'ID', 'display_name' ),
			)
		);
	}

	private static function tab_support() {
		$depts = Inbox_Service::departments();
		$users = self::staff_candidates();
		$edit  = isset( $_GET['edit'] ) ? absint( $_GET['edit'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$cur   = isset( $depts[ $edit ] ) ? $depts[ $edit ] : array( 'id' => 0, 'name' => '', 'staff' => array() );

		echo '<p>' . esc_html__( 'Departments appear on the Help page. Requests go to the department\'s staff. With no staff chosen, requests go to all administrators.', 'inbox' ) . '</p>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Department', 'inbox' ) . '</th><th>' . esc_html__( 'Staff', 'inbox' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $depts as $d ) {
			$names = array();
			foreach ( (array) $d['staff'] as $sid ) {
				$names[] = Inbox_Service::user_label( $sid );
			}
			echo '<tr><td>' . esc_html( $d['name'] ) . '</td><td>' . esc_html( $names ? implode( ', ', $names ) : __( 'All administrators', 'inbox' ) ) . '</td><td>';
			echo '<a href="' . esc_url( self::url( 'support', array( 'edit' => (int) $d['id'] ) ) ) . '">' . esc_html__( 'Edit', 'inbox' ) . '</a> | ';
			echo '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=inbox_delete_dept&dept=' . (int) $d['id'] ), 'inbox_delete_dept' ) ) . '" onclick="return confirm(\'' . esc_js( __( 'Delete this department?', 'inbox' ) ) . '\')">' . esc_html__( 'Delete', 'inbox' ) . '</a>';
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		?>
		<h2><?php echo esc_html( $cur['id'] ? __( 'Edit department', 'inbox' ) : __( 'Add department', 'inbox' ) ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="inbox_save_dept">
			<input type="hidden" name="dept_id" value="<?php echo esc_attr( (int) $cur['id'] ); ?>">
			<?php wp_nonce_field( 'inbox_save_dept' ); ?>
			<table class="form-table" role="presentation">
				<tr><th scope="row"><label for="dept_name"><?php esc_html_e( 'Name', 'inbox' ); ?></label></th>
					<td><input type="text" id="dept_name" name="dept_name" value="<?php echo esc_attr( $cur['name'] ); ?>" class="regular-text" maxlength="100" required></td></tr>
				<tr><th scope="row"><label for="dept_staff"><?php esc_html_e( 'Staff', 'inbox' ); ?></label></th>
					<td><select id="dept_staff" name="dept_staff[]" multiple size="8" style="min-width:260px">
						<?php foreach ( $users as $u ) : ?>
							<option value="<?php echo esc_attr( (int) $u->ID ); ?>" <?php selected( in_array( (int) $u->ID, array_map( 'intval', (array) $cur['staff'] ), true ) ); ?>><?php echo esc_html( $u->display_name ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'Hold Ctrl or Cmd to pick several people.', 'inbox' ); ?></p></td></tr>
			</table>
			<?php submit_button( $cur['id'] ? __( 'Update department', 'inbox' ) : __( 'Add department', 'inbox' ) ); ?>
		</form>
		<?php
	}

	public static function handle_save_dept() {
		self::gate( 'inbox_save_dept' );
		$name = mb_substr( sanitize_text_field( self::req( 'dept_name' ) ), 0, 100 );
		if ( '' === $name ) {
			self::done( 'support', 'invalid' );
		}
		$staff = array();
		foreach ( (array) ( isset( $_POST['dept_staff'] ) ? wp_unslash( $_POST['dept_staff'] ) : array() ) as $sid ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput
			$sid = absint( $sid );
			if ( $sid && get_userdata( $sid ) ) {
				$staff[] = $sid;
			}
		}
		$depts = Inbox_Service::departments();
		$id    = absint( self::req( 'dept_id' ) );
		if ( ! $id || ! isset( $depts[ $id ] ) ) {
			$id = $depts ? max( array_keys( $depts ) ) + 1 : 1;
		}
		$depts[ $id ] = array( 'id' => $id, 'name' => $name, 'staff' => array_values( array_unique( $staff ) ) );
		update_option( 'inbox_departments', $depts );
		self::done( 'support' );
	}

	public static function handle_delete_dept() {
		self::gate( 'inbox_delete_dept' );
		$id    = isset( $_GET['dept'] ) ? absint( $_GET['dept'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked in gate().
		$depts = Inbox_Service::departments();
		if ( count( $depts ) <= 1 ) {
			self::done( 'support', 'lastdept' );
		}
		unset( $depts[ $id ] );
		update_option( 'inbox_departments', $depts );
		self::done( 'support', 'deleted' );
	}

	/* ---------- Conversations ---------- */

	private static function tab_conversations() {
		global $wpdb;
		$t = Inbox_Install::table( 'threads' );
		$p = Inbox_Install::table( 'participants' );

		if ( isset( $_GET['view'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			self::view_thread( absint( $_GET['view'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		$type   = isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$q      = isset( $_GET['q'] ) ? sanitize_text_field( wp_unslash( $_GET['q'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$paged  = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$per    = 20;

		$where = array( '1=1' );
		if ( in_array( $type, array( 'user', 'guest', 'support', 'broadcast' ), true ) ) {
			$where[] = $wpdb->prepare( 'type = %s', $type );
		}
		if ( in_array( $status, array( 'open', 'closed' ), true ) ) {
			$where[] = $wpdb->prepare( 'status = %s', $status );
		}
		if ( '' !== $q ) {
			$where[] = $wpdb->prepare( 'subject LIKE %s', '%' . $wpdb->esc_like( $q ) . '%' );
		}
		// Hide guest threads that were never confirmed.
		$where[] = "NOT EXISTS (SELECT 1 FROM {$p} g WHERE g.thread_id = {$t}.id AND g.role = 'guest' AND g.email_verified = 0)";
		$w       = implode( ' AND ', $where );

		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE {$w}" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fragments prepared above.
		$rows  = $wpdb->get_results( "SELECT * FROM {$t} WHERE {$w} ORDER BY last_message_at DESC LIMIT " . (int) $per . ' OFFSET ' . (int) ( ( $paged - 1 ) * $per ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		?>
		<form method="get">
			<input type="hidden" name="page" value="inbox"><input type="hidden" name="tab" value="conversations">
			<select name="type"><option value=""><?php esc_html_e( 'All types', 'inbox' ); ?></option>
				<?php foreach ( array( 'user' => __( 'Member', 'inbox' ), 'guest' => __( 'Visitor', 'inbox' ), 'support' => __( 'Support', 'inbox' ), 'broadcast' => __( 'Announcement', 'inbox' ) ) as $k => $l ) : ?>
					<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $type, $k ); ?>><?php echo esc_html( $l ); ?></option>
				<?php endforeach; ?>
			</select>
			<select name="status"><option value=""><?php esc_html_e( 'Any status', 'inbox' ); ?></option>
				<option value="open" <?php selected( $status, 'open' ); ?>><?php esc_html_e( 'Open', 'inbox' ); ?></option>
				<option value="closed" <?php selected( $status, 'closed' ); ?>><?php esc_html_e( 'Closed', 'inbox' ); ?></option>
			</select>
			<input type="search" name="q" value="<?php echo esc_attr( $q ); ?>" placeholder="<?php esc_attr_e( 'Search subjects', 'inbox' ); ?>">
			<?php submit_button( __( 'Filter', 'inbox' ), 'secondary', '', false ); ?>
		</form>
		<table class="widefat striped" style="margin-top:12px"><thead><tr>
			<th><?php esc_html_e( 'Subject', 'inbox' ); ?></th><th><?php esc_html_e( 'Type', 'inbox' ); ?></th><th><?php esc_html_e( 'People', 'inbox' ); ?></th><th><?php esc_html_e( 'Status', 'inbox' ); ?></th><th><?php esc_html_e( 'Last message', 'inbox' ); ?></th><th></th></tr></thead><tbody>
		<?php
		if ( ! $rows ) {
			echo '<tr><td colspan="6">' . esc_html__( 'No conversations found.', 'inbox' ) . '</td></tr>';
		}
		foreach ( $rows as $r ) {
			$names = array();
			foreach ( Inbox_DB::get_participants( $r['id'] ) as $part ) {
				$names[] = Inbox_Service::participant_label( $part );
			}
			echo '<tr><td>' . esc_html( $r['subject'] ) . '</td><td>' . esc_html( $r['type'] ) . '</td><td>' . esc_html( implode( ', ', $names ) ) . '</td><td>' . esc_html( $r['status'] ) . '</td><td>' . esc_html( get_date_from_gmt( $r['last_message_at'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ) . '</td><td>';
			echo '<a href="' . esc_url( self::url( 'conversations', array( 'view' => (int) $r['id'] ) ) ) . '">' . esc_html__( 'View', 'inbox' ) . '</a> | ';
			echo '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=inbox_delete_thread&thread=' . (int) $r['id'] ), 'inbox_delete_thread' ) ) . '" onclick="return confirm(\'' . esc_js( __( 'Delete this conversation for everyone?', 'inbox' ) ) . '\')">' . esc_html__( 'Delete', 'inbox' ) . '</a>';
			echo '</td></tr>';
		}
		echo '</tbody></table>';

		$pages = (int) ceil( $total / $per );
		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post(
				paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%' ),
						'format'  => '',
						'current' => $paged,
						'total'   => $pages,
					)
				)
			) . '</div></div>';
		}
	}

	private static function view_thread( $id ) {
		$thread = Inbox_DB::get_thread( $id );
		echo '<p><a href="' . esc_url( self::url( 'conversations' ) ) . '">&larr; ' . esc_html__( 'All conversations', 'inbox' ) . '</a></p>';
		if ( ! $thread ) {
			echo '<p>' . esc_html__( 'That conversation doesn\'t exist.', 'inbox' ) . '</p>';
			return;
		}
		echo '<h2>' . esc_html( $thread['subject'] ) . '</h2>';
		if ( ! Inbox_Service::setting( 'admin_monitor' ) && 'support' !== $thread['type'] ) {
			echo '<p>' . esc_html__( 'Message content is hidden to protect privacy. Turn on "Admins can read conversations" in Settings to view it.', 'inbox' ) . '</p>';
			return;
		}
		$parts = Inbox_DB::get_participants( $id );
		foreach ( Inbox_DB::get_messages( $id ) as $m ) {
			$author = __( 'Site announcement', 'inbox' );
			foreach ( $parts as $part ) {
				if ( (int) $part['id'] === (int) $m['participant_id'] ) {
					$author = Inbox_Service::participant_label( $part );
				}
			}
			echo '<div style="background:#fff;border:1px solid #dcdcde;padding:10px 14px;margin:0 0 10px"><strong>' . esc_html( $author ) . '</strong> <span style="color:#646970">' . esc_html( get_date_from_gmt( $m['created_at'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ) . '</span><div>' . wp_kses_post( Inbox_Security::render_body( $m['body'] ) ) . '</div></div>';
		}
	}

	public static function handle_delete_thread() {
		self::gate( 'inbox_delete_thread' );
		$id = isset( $_GET['thread'] ) ? absint( $_GET['thread'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked in gate().
		if ( $id ) {
			Inbox_DB::delete_thread( $id );
		}
		self::done( 'conversations', 'deleted' );
	}

	/* ---------- Announcements (broadcasts) ---------- */

	private static function tab_broadcast() {
		global $wp_roles;
		$list = array_reverse( (array) get_option( 'inbox_broadcasts', array() ) );
		?>
		<p><?php esc_html_e( 'Send a message to all members or one role. Each person gets it in their inbox (and by email if they allow it). Members can\'t reply to announcements.', 'inbox' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="inbox_send_broadcast">
			<?php wp_nonce_field( 'inbox_send_broadcast' ); ?>
			<table class="form-table" role="presentation">
				<tr><th scope="row"><label for="b_subject"><?php esc_html_e( 'Subject', 'inbox' ); ?></label></th><td><input type="text" id="b_subject" name="subject" class="regular-text" maxlength="190" required></td></tr>
				<tr><th scope="row"><label for="b_body"><?php esc_html_e( 'Message', 'inbox' ); ?></label></th><td><textarea id="b_body" name="body" rows="6" class="large-text" maxlength="5000" required></textarea></td></tr>
				<tr><th scope="row"><label for="b_role"><?php esc_html_e( 'Send to', 'inbox' ); ?></label></th><td>
					<select id="b_role" name="role"><option value=""><?php esc_html_e( 'All members', 'inbox' ); ?></option>
					<?php foreach ( $wp_roles->roles as $slug => $r ) : ?>
						<option value="<?php echo esc_attr( $slug ); ?>"><?php echo esc_html( translate_user_role( $r['name'] ) ); ?></option>
					<?php endforeach; ?></select></td></tr>
				<tr><th scope="row"><label for="b_when"><?php esc_html_e( 'Schedule', 'inbox' ); ?></label></th><td><input type="datetime-local" id="b_when" name="when"><p class="description"><?php esc_html_e( 'Leave empty to send now. Uses your site time zone.', 'inbox' ); ?></p></td></tr>
			</table>
			<?php submit_button( __( 'Send announcement', 'inbox' ) ); ?>
		</form>
		<h2><?php esc_html_e( 'History', 'inbox' ); ?></h2>
		<table class="widefat striped"><thead><tr><th><?php esc_html_e( 'Subject', 'inbox' ); ?></th><th><?php esc_html_e( 'Status', 'inbox' ); ?></th><th><?php esc_html_e( 'Sent to', 'inbox' ); ?></th><th><?php esc_html_e( 'Scheduled for', 'inbox' ); ?></th><th></th></tr></thead><tbody>
		<?php
		if ( ! $list ) {
			echo '<tr><td colspan="5">' . esc_html__( 'No announcements yet.', 'inbox' ) . '</td></tr>';
		}
		foreach ( $list as $b ) {
			echo '<tr><td>' . esc_html( $b['subject'] ) . '</td><td>' . esc_html( $b['status'] ) . '</td><td>' . (int) $b['sent'] . '</td><td>' . esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $b['send_at'] ) ) . '</td><td>';
			if ( in_array( $b['status'], array( 'scheduled', 'sending' ), true ) ) {
				echo '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=inbox_cancel_broadcast&bid=' . (int) $b['id'] ), 'inbox_cancel_broadcast' ) ) . '">' . esc_html__( 'Cancel', 'inbox' ) . '</a>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	public static function handle_send_broadcast() {
		self::gate( 'inbox_send_broadcast' );
		$subject = Inbox_Security::clean_subject( self::req( 'subject' ) );
		$body    = Inbox_Security::clean_body( self::req( 'body' ) );
		if ( '' === $subject || '' === trim( $body ) ) {
			self::done( 'broadcast', 'invalid' );
		}
		$role = sanitize_key( self::req( 'role' ) );
		if ( '' !== $role && ! get_role( $role ) ) {
			$role = '';
		}
		$when    = sanitize_text_field( self::req( 'when' ) );
		$send_at = time();
		if ( '' !== $when ) {
			try {
				$dt      = new DateTime( $when, wp_timezone() );
				$send_at = max( time(), $dt->getTimestamp() );
			} catch ( Exception $e ) {
				$send_at = time();
			}
		}
		$list   = (array) get_option( 'inbox_broadcasts', array() );
		$id     = $list ? max( wp_list_pluck( $list, 'id' ) ) + 1 : 1;
		$list[] = array(
			'id'           => $id,
			'subject'      => $subject,
			'body'         => $body,
			'role'         => $role,
			'send_at'      => $send_at,
			'status'       => 'scheduled',
			'last_user_id' => 0,
			'sent'         => 0,
		);
		update_option( 'inbox_broadcasts', array_slice( $list, -50 ), false );
		wp_schedule_single_event( $send_at + 5, 'inbox_hourly' );
		self::done( 'broadcast', 'scheduled' );
	}

	public static function handle_cancel_broadcast() {
		self::gate( 'inbox_cancel_broadcast' );
		$bid  = isset( $_GET['bid'] ) ? absint( $_GET['bid'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked in gate().
		$list = (array) get_option( 'inbox_broadcasts', array() );
		foreach ( $list as &$b ) {
			if ( (int) $b['id'] === $bid && in_array( $b['status'], array( 'scheduled', 'sending' ), true ) ) {
				$b['status'] = 'cancelled';
			}
		}
		unset( $b );
		update_option( 'inbox_broadcasts', $list, false );
		self::done( 'broadcast', 'cancelled' );
	}

	/** Cron: delivers due announcements in batches of 100 recipients. */
	public static function process_broadcasts() {
		$list = (array) get_option( 'inbox_broadcasts', array() );
		if ( ! $list ) {
			return;
		}
		$deadline = time() + 20;
		foreach ( $list as &$b ) {
			if ( ! in_array( $b['status'], array( 'scheduled', 'sending' ), true ) || (int) $b['send_at'] > time() ) {
				continue;
			}
			$b['status'] = 'sending';
			do {
				$ids = self::audience_chunk( $b, 100 );
				if ( ! $ids ) {
					$b['status'] = 'done';
					break;
				}
				foreach ( $ids as $uid ) {
					$tid = Inbox_DB::create_thread( 'broadcast', $b['subject'] );
					Inbox_DB::add_participant( $tid, array( 'user_id' => $uid, 'role' => 'member', 'folder' => 'inbox', 'is_read' => 0 ) );
					Inbox_DB::add_message( $tid, 0, $b['body'] );
					Inbox_Mail::notify_user( $uid, $tid, $b['subject'], $b['body'], __( 'Site announcement', 'inbox' ) );
					$b['last_user_id'] = $uid;
					++$b['sent'];
				}
			} while ( time() < $deadline );
		}
		unset( $b );
		update_option( 'inbox_broadcasts', $list, false );

		// More left to send: come back in a minute.
		foreach ( $list as $b ) {
			if ( 'sending' === $b['status'] ) {
				wp_schedule_single_event( time() + 60, 'inbox_hourly' );
				break;
			}
		}
	}

	private static function audience_chunk( $b, $limit ) {
		global $wpdb;
		$caps = $wpdb->get_blog_prefix() . 'capabilities';
		$sql  = "SELECT u.ID FROM {$wpdb->users} u INNER JOIN {$wpdb->usermeta} m ON m.user_id = u.ID AND m.meta_key = %s";
		$args = array( $caps );
		if ( '' !== $b['role'] ) {
			$sql   .= ' AND m.meta_value LIKE %s';
			$args[] = '%' . $wpdb->esc_like( '"' . $b['role'] . '"' ) . '%';
		}
		$sql   .= ' WHERE u.ID > %d ORDER BY u.ID ASC LIMIT %d';
		$args[] = (int) $b['last_user_id'];
		$args[] = (int) $limit;
		return array_map( 'absint', (array) $wpdb->get_col( $wpdb->prepare( $sql, $args ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders built above.
	}
}
