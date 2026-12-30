<?php
/**
 * Admin UI: submenu under Amelia with Settings and customer-link Tools.
 *
 * @package Amelia_WC_Customer_Link
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AWCL_Admin {

	public const MENU_SLUG = 'awcl-customer-link';

	public const PARENT_SLUG = 'amelia';

	public const NOTICE_TRANSIENT = 'awcl_tools_notice_';

	public const OPTION_AUTO_CREATE = 'awcl_auto_create_wp_on_customer_add';

	public const OPTION_AUTO_CREATE_AMELIA = 'awcl_auto_create_amelia_on_wp_register';

	public const OPTION_SEND_EMAIL = 'awcl_send_new_user_email_on_auto_create';

	public const OPTION_MAILCHIMP_SUBSCRIBE = 'awcl_subscribe_mailchimp_on_customer_add';

	public const OPTION_COLLECT_BIRTHDAY = 'awcl_collect_birthday_on_booking';

	public const OPTION_COLLECT_BIRTHDAY_CHECKOUT = 'awcl_collect_birthday_on_checkout';

	public const OPTION_CHECKOUT_BIRTHDAY_PROMO = 'awcl_checkout_birthday_promo_text';

	public const OPTION_CHECKOUT_BIRTHDAY_HIDE = 'awcl_checkout_birthday_hide_saved';

	public const OPTION_BIRTHDAY_CF_ID = 'awcl_birthday_cf_id';

	public const OPTION_MARK_FIRST_VISIT = 'awcl_mark_first_visit_appointments';

	public const OPTION_FIRST_VISIT_LABEL = 'awcl_first_visit_label';

	public const OPTION_STAFF_CUSTOMER_SWITCHING = 'awcl_staff_customer_switching';

	/**
	 * Register admin hooks.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'add_submenu' ), 100 );
		add_action( 'admin_post_awcl_save_settings', array( __CLASS__, 'handle_save_settings' ) );
		add_action( 'admin_post_awcl_link_by_email', array( __CLASS__, 'handle_link_by_email' ) );
		add_action( 'admin_post_awcl_create_missing', array( __CLASS__, 'handle_create_missing' ) );
		add_action( 'admin_post_awcl_create_missing_amelia', array( __CLASS__, 'handle_create_missing_amelia' ) );
	}

	/**
	 * Capability required for the Tools page.
	 */
	public static function capability(): string {
		return (string) apply_filters( 'awcl_menu_capability', 'amelia_read_settings' );
	}

	/**
	 * Whether to auto-create a WP user when an Amelia customer is added with no match / no selection.
	 */
	public static function is_auto_create_enabled(): bool {
		return 1 === (int) get_option( self::OPTION_AUTO_CREATE, 0 );
	}

	/**
	 * Whether to auto-create and link an Amelia customer when a new WP/WC customer registers.
	 * Defaults to true until explicitly saved off.
	 */
	public static function is_auto_create_amelia_enabled(): bool {
		$raw = get_option( self::OPTION_AUTO_CREATE_AMELIA, null );
		if ( null === $raw ) {
			return true;
		}
		return 1 === (int) $raw;
	}

	/**
	 * Whether to send the WordPress new-user notification when auto-creating on customer add.
	 * Defaults to true until the option has been saved.
	 */
	public static function should_send_new_user_email(): bool {
		$raw = get_option( self::OPTION_SEND_EMAIL, null );
		if ( null === $raw ) {
			return true;
		}
		return 1 === (int) $raw;
	}

	/**
	 * Whether to subscribe new Amelia customers to Amelia's MailChimp list on customer add.
	 */
	public static function is_mailchimp_subscribe_on_customer_add_enabled(): bool {
		return 1 === (int) get_option( self::OPTION_MAILCHIMP_SUBSCRIBE, 0 );
	}

	/**
	 * Whether to collect date of birth on the booking widget and copy it to native birthday.
	 */
	public static function is_birthday_collection_enabled(): bool {
		return 1 === (int) get_option( self::OPTION_COLLECT_BIRTHDAY, 0 );
	}

	/**
	 * Whether to collect Month + Day birthday on native WooCommerce Block Checkout.
	 */
	public static function is_checkout_birthday_enabled(): bool {
		return 1 === (int) get_option( self::OPTION_COLLECT_BIRTHDAY_CHECKOUT, 0 );
	}

	/**
	 * Promo text shown above the WooCommerce Block Checkout birthday dropdowns.
	 */
	public static function get_checkout_birthday_promo_text(): string {
		$raw = get_option( self::OPTION_CHECKOUT_BIRTHDAY_PROMO, null );
		if ( null === $raw ) {
			return AWCL_Checkout_Birthday::DEFAULT_PROMO;
		}
		return is_string( $raw ) ? trim( wp_strip_all_tags( $raw ) ) : '';
	}

	/**
	 * Whether to hide the checkout birthday fields when the logged-in user already has a birthday saved.
	 */
	public static function should_hide_checkout_birthday_when_saved(): bool {
		$raw = get_option( self::OPTION_CHECKOUT_BIRTHDAY_HIDE, null );
		if ( null === $raw ) {
			return true;
		}
		return 1 === (int) $raw;
	}

	/**
	 * Whether to highlight each customer's first Amelia appointment on Calendar and Bookings.
	 */
	public static function is_first_visit_marking_enabled(): bool {
		return 1 === (int) get_option( self::OPTION_MARK_FIRST_VISIT, 0 );
	}

	/**
	 * Label shown before the service name on first-visit appointments.
	 */
	public static function get_first_visit_label(): string {
		$raw = get_option( self::OPTION_FIRST_VISIT_LABEL, AWCL_First_Visit::DEFAULT_LABEL );
		$label = is_string( $raw ) ? trim( wp_strip_all_tags( $raw ) ) : '';
		if ( '' === $label ) {
			return AWCL_First_Visit::DEFAULT_LABEL;
		}
		// Keep labels short so calendar cards stay readable.
		if ( function_exists( 'mb_substr' ) ) {
			$label = mb_substr( $label, 0, 40 );
		} else {
			$label = substr( $label, 0, 40 );
		}
		return $label;
	}

	/**
	 * Whether Amelia staff (e.g. wpamelia-manager) may use User Switching for customer-only accounts.
	 */
	public static function is_staff_customer_switching_enabled(): bool {
		return 1 === (int) get_option( self::OPTION_STAFF_CUSTOMER_SWITCHING, 0 );
	}

	/**
	 * Add a page under the Amelia top-level menu.
	 */
	public static function add_submenu(): void {
		if ( ! self::amelia_parent_menu_exists() ) {
			return;
		}

		add_submenu_page(
			self::PARENT_SLUG,
			esc_html__( 'Customer Link', 'amelia-wc-customer-link' ),
			esc_html__( 'Customer Link', 'amelia-wc-customer-link' ),
			self::capability(),
			self::MENU_SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Whether the Amelia top-level admin menu is registered.
	 */
	private static function amelia_parent_menu_exists(): bool {
		global $menu;
		if ( ! is_array( $menu ) ) {
			return false;
		}
		foreach ( $menu as $item ) {
			if ( isset( $item[2] ) && self::PARENT_SLUG === $item[2] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Save Settings checkboxes.
	 */
	public static function handle_save_settings(): void {
		self::assert_can_run_tool( 'awcl_save_settings' );

		update_option( self::OPTION_AUTO_CREATE, ! empty( $_POST['awcl_auto_create_wp_on_customer_add'] ) ? 1 : 0 );
		update_option( self::OPTION_AUTO_CREATE_AMELIA, ! empty( $_POST['awcl_auto_create_amelia_on_wp_register'] ) ? 1 : 0 );
		update_option( self::OPTION_SEND_EMAIL, ! empty( $_POST['awcl_send_new_user_email_on_auto_create'] ) ? 1 : 0 );
		update_option( self::OPTION_MAILCHIMP_SUBSCRIBE, ! empty( $_POST['awcl_subscribe_mailchimp_on_customer_add'] ) ? 1 : 0 );
		update_option( self::OPTION_COLLECT_BIRTHDAY, ! empty( $_POST['awcl_collect_birthday_on_booking'] ) ? 1 : 0 );
		update_option( self::OPTION_COLLECT_BIRTHDAY_CHECKOUT, ! empty( $_POST['awcl_collect_birthday_on_checkout'] ) ? 1 : 0 );
		update_option( self::OPTION_CHECKOUT_BIRTHDAY_HIDE, ! empty( $_POST['awcl_checkout_birthday_hide_saved'] ) ? 1 : 0 );

		$promo_raw = isset( $_POST['awcl_checkout_birthday_promo_text'] ) ? wp_unslash( (string) $_POST['awcl_checkout_birthday_promo_text'] ) : '';
		update_option( self::OPTION_CHECKOUT_BIRTHDAY_PROMO, trim( sanitize_text_field( $promo_raw ) ) );

		update_option( self::OPTION_MARK_FIRST_VISIT, ! empty( $_POST['awcl_mark_first_visit_appointments'] ) ? 1 : 0 );
		update_option( self::OPTION_STAFF_CUSTOMER_SWITCHING, ! empty( $_POST['awcl_staff_customer_switching'] ) ? 1 : 0 );

		$label_raw = isset( $_POST['awcl_first_visit_label'] ) ? wp_unslash( (string) $_POST['awcl_first_visit_label'] ) : '';
		$label     = sanitize_text_field( $label_raw );
		$label     = trim( $label );
		update_option(
			self::OPTION_FIRST_VISIT_LABEL,
			'' !== $label ? $label : AWCL_First_Visit::DEFAULT_LABEL
		);

		if ( self::is_birthday_collection_enabled() ) {
			AWCL_Birthday::ensure_field();
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'             => self::MENU_SLUG,
					'settings-updated' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Process link-by-email tool.
	 */
	public static function handle_link_by_email(): void {
		self::assert_can_run_tool( 'awcl_link_by_email' );

		$dry_run = ! isset( $_POST['awcl_apply'] );
		$result  = AWCL_Linker::batch_link_by_email( $dry_run );

		self::set_notice(
			array(
				'tool'    => 'link',
				'dry_run' => $dry_run,
				'ok'      => true,
				'summary' => sprintf(
					/* translators: 1: linked count, 2: skipped count */
					__( 'Link by email finished. linked=%1$d, skipped=%2$d', 'amelia-wc-customer-link' ),
					(int) $result['linked'],
					(int) $result['skipped']
				),
				'lines'   => $result['lines'],
			)
		);

		self::redirect_back();
	}

	/**
	 * Process create-missing tool.
	 */
	public static function handle_create_missing(): void {
		self::assert_can_run_tool( 'awcl_create_missing' );

		$dry_run = true;
		if ( isset( $_POST['awcl_apply'] ) ) {
			$dry_run = false;
		}

		$send_notification = ! empty( $_POST['awcl_send_notification'] );

		$result = AWCL_Linker::batch_create_missing( $dry_run, $send_notification );

		self::set_notice(
			array(
				'tool'    => 'create',
				'dry_run' => $dry_run,
				'ok'      => true,
				'summary' => sprintf(
					/* translators: 1: created count, 2: skipped count */
					__( 'Create missing WP users finished. created=%1$d, skipped=%2$d', 'amelia-wc-customer-link' ),
					(int) $result['created'],
					(int) $result['skipped']
				),
				'lines'   => $result['lines'],
			)
		);

		self::redirect_back();
	}

	/**
	 * Process create-missing-amelia-customers tool.
	 */
	public static function handle_create_missing_amelia(): void {
		self::assert_can_run_tool( 'awcl_create_missing_amelia' );

		$dry_run = ! isset( $_POST['awcl_apply'] );
		$result  = AWCL_Linker::batch_create_missing_amelia_customers( $dry_run );

		self::set_notice(
			array(
				'tool'    => 'create_amelia',
				'dry_run' => $dry_run,
				'ok'      => true,
				'summary' => sprintf(
					/* translators: 1: created count, 2: skipped count */
					__( 'Create missing Amelia customers finished. created=%1$d, skipped=%2$d', 'amelia-wc-customer-link' ),
					(int) $result['created'],
					(int) $result['skipped']
				),
				'lines'   => $result['lines'],
			)
		);

		self::redirect_back();
	}

	/**
	 * @param string $nonce_action Nonce action.
	 */
	private static function assert_can_run_tool( string $nonce_action ): void {
		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), $nonce_action ) ) {
			wp_die( esc_html__( 'Invalid request.', 'amelia-wc-customer-link' ) );
		}

		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'amelia-wc-customer-link' ) );
		}
	}

	/**
	 * @param array{tool:string,dry_run:bool,ok:bool,summary:string,lines:list<string>} $notice Notice payload.
	 */
	private static function set_notice( array $notice ): void {
		set_transient( self::NOTICE_TRANSIENT . get_current_user_id(), $notice, 120 );
	}

	private static function redirect_back(): void {
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::MENU_SLUG ) );
		exit;
	}

	/**
	 * Render Tools page.
	 */
	public static function render_page(): void {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'amelia-wc-customer-link' ) );
		}

		$amelia_ok = AWCL_Plugin::amelia_active();
		$wc_ok     = AWCL_Plugin::woocommerce_active();
		$table_ok  = AWCL_Database::table_exists();

		$linkable_count       = $table_ok ? count( AWCL_Database::get_linkable_by_email() ) : 0;
		$missing_count        = $table_ok ? count( AWCL_Database::get_missing_wp_users() ) : 0;
		$missing_amelia_count = $table_ok ? AWCL_Linker::count_wp_customers_missing_amelia() : 0;

		$notice = get_transient( self::NOTICE_TRANSIENT . get_current_user_id() );
		if ( is_array( $notice ) ) {
			delete_transient( self::NOTICE_TRANSIENT . get_current_user_id() );
		} else {
			$notice = null;
		}

		$settings_updated    = isset( $_GET['settings-updated'] ) && '1' === $_GET['settings-updated']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$auto_create         = self::is_auto_create_enabled();
		$auto_create_amelia  = self::is_auto_create_amelia_enabled();
		$send_email          = self::should_send_new_user_email();
		$mailchimp_subscribe = self::is_mailchimp_subscribe_on_customer_add_enabled();
		$collect_birthday          = self::is_birthday_collection_enabled();
		$collect_birthday_checkout = self::is_checkout_birthday_enabled();
		$checkout_birthday_promo   = self::get_checkout_birthday_promo_text();
		$checkout_birthday_hide    = self::should_hide_checkout_birthday_when_saved();
		$mark_first_visit          = self::is_first_visit_marking_enabled();
		$first_visit_label   = self::get_first_visit_label();
		$staff_switching     = self::is_staff_customer_switching_enabled();

		?>
		<div class="wrap">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>

			<p>
				<?php
				esc_html_e(
					'This plugin complements Amelia Booking. Amelia still creates WordPress users for new customers when that setting is enabled. This plugin heals cases where an Amelia customer is left unlinked from an existing WordPress / WooCommerce account.',
					'amelia-wc-customer-link'
				);
				?>
			</p>

			<?php if ( $settings_updated ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'amelia-wc-customer-link' ); ?></p></div>
			<?php endif; ?>

			<?php if ( is_array( $notice ) ) : ?>
				<?php self::render_tool_notice( $notice ); ?>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Settings', 'amelia-wc-customer-link' ); ?></h2>
			<p class="description">
				<?php
				esc_html_e(
					'Optional behavior when Amelia customers are created or book. Linking to an existing WordPress user by email always runs when safe.',
					'amelia-wc-customer-link'
				);
				?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-bottom:1.5em;max-width:720px;">
				<?php wp_nonce_field( 'awcl_save_settings' ); ?>
				<input type="hidden" name="action" value="awcl_save_settings" />
				<table class="form-table" role="presentation">
					<tbody>
						<tr>
							<th scope="row"><?php esc_html_e( 'Auto-create WordPress user', 'amelia-wc-customer-link' ); ?></th>
							<td>
								<label>
									<input
										type="checkbox"
										name="awcl_auto_create_wp_on_customer_add"
										value="1"
										<?php checked( $auto_create ); ?>
									/>
									<?php
									esc_html_e(
										'Create WordPress user when an Amelia customer is created if one doesn’t already exist and no WordPress user account is selected',
										'amelia-wc-customer-link'
									);
									?>
								</label>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Auto-create Amelia customer', 'amelia-wc-customer-link' ); ?></th>
							<td>
								<label>
									<input
										type="checkbox"
										name="awcl_auto_create_amelia_on_wp_register"
										value="1"
										<?php checked( $auto_create_amelia ); ?>
									/>
									<?php
									esc_html_e(
										'Create and link an Amelia customer (and assign the Amelia Customer role) whenever a new WordPress / WooCommerce customer account is registered',
										'amelia-wc-customer-link'
									);
									?>
								</label>
								<p class="description">
									<?php
									esc_html_e(
										'Ensures customers created through Step 1 of the booking flow, WooCommerce registration, or other forms immediately exist in Amelia → Customers and can access the Amelia Customer Panel even before their first booking. Skips administrators, managers, and providers.',
										'amelia-wc-customer-link'
									);
									?>
								</p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'New-account email', 'amelia-wc-customer-link' ); ?></th>
							<td>
								<label>
									<input
										type="checkbox"
										name="awcl_send_new_user_email_on_auto_create"
										value="1"
										<?php checked( $send_email ); ?>
									/>
									<?php
									esc_html_e(
										'Send WordPress new-account notification email when that user is created',
										'amelia-wc-customer-link'
									);
									?>
								</label>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'MailChimp subscribe', 'amelia-wc-customer-link' ); ?></th>
							<td>
								<label>
									<input
										type="checkbox"
										name="awcl_subscribe_mailchimp_on_customer_add"
										value="1"
										<?php checked( $mailchimp_subscribe ); ?>
									/>
									<?php
									esc_html_e(
										'Subscribe to Amelia MailChimp list when an Amelia customer is created',
										'amelia-wc-customer-link'
									);
									?>
								</label>
								<p class="description">
									<?php
									esc_html_e(
										'Uses Amelia’s MailChimp integration (same as a checked Subscribe checkbox on the frontend). Requires MailChimp enabled, connected, and a list selected in Amelia. Independent of WordPress auto-create.',
										'amelia-wc-customer-link'
									);
									?>
								</p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Birthday collection', 'amelia-wc-customer-link' ); ?></th>
							<td>
								<label>
									<input
										type="checkbox"
										name="awcl_collect_birthday_on_booking"
										value="1"
										<?php checked( $collect_birthday ); ?>
									/>
									<?php
									esc_html_e(
										'Collect Date of birth (with year) on Amelia booking widget',
										'amelia-wc-customer-link'
									);
									?>
								</label>
								<p class="description">
									<?php
									esc_html_e(
										'Adds an optional Date of birth field to Amelia step-by-step and catalog booking widgets (customer custom field with native date picker). Copies the date onto Amelia’s native Date of birth (fill-if-empty; upgrades 1904 sentinel dates to real years). Requires Amelia Custom Fields. Turning this off does not delete the custom field.',
										'amelia-wc-customer-link'
									);
									?>
								</p>

								<p style="margin-top:1em;">
									<label>
										<input
											type="checkbox"
											name="awcl_collect_birthday_on_checkout"
											value="1"
											<?php checked( $collect_birthday_checkout ); ?>
										/>
										<?php
										esc_html_e(
											'Collect Date of birth on WooCommerce Block Checkout',
											'amelia-wc-customer-link'
										);
										?>
									</label>
								</p>
								<p class="description">
									<?php
									esc_html_e(
										'Adds a single optional native Date of birth input (browser calendar / year picker) to WooCommerce Block Checkout. Saves YYYY-MM-DD to Order & User meta and Amelia’s native Date of birth when empty (visible under Amelia → Customers), and syncs MM/DD to Mailchimp’s audience birthday merge field for subscribed contacts.',
										'amelia-wc-customer-link'
									);
									?>
								</p>
								<div style="margin:0.75em 0 0 1.75em;">
									<p>
										<label for="awcl_checkout_birthday_promo_text">
											<?php esc_html_e( 'Text above checkout birthday fields', 'amelia-wc-customer-link' ); ?>
										</label><br />
										<input
											type="text"
											class="large-text"
											id="awcl_checkout_birthday_promo_text"
											name="awcl_checkout_birthday_promo_text"
											value="<?php echo esc_attr( $checkout_birthday_promo ); ?>"
											placeholder="<?php echo esc_attr( AWCL_Checkout_Birthday::DEFAULT_PROMO ); ?>"
										/>
									</p>
									<p style="margin-top:0.5em;">
										<label>
											<input
												type="checkbox"
												name="awcl_checkout_birthday_hide_saved"
												value="1"
												<?php checked( $checkout_birthday_hide ); ?>
											/>
											<?php
											esc_html_e(
												'Hide checkout birthday fields for logged-in customers who already have a birthday on file',
												'amelia-wc-customer-link'
											);
											?>
										</label>
									</p>
								</div>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'First-visit markers', 'amelia-wc-customer-link' ); ?></th>
							<td>
								<label>
									<input
										type="checkbox"
										name="awcl_mark_first_visit_appointments"
										value="1"
										<?php checked( $mark_first_visit ); ?>
									/>
									<?php
									esc_html_e(
										'Highlight first-time appointments on Calendar and Bookings',
										'amelia-wc-customer-link'
									);
									?>
								</label>
								<p class="description">
									<?php
									esc_html_e(
										'Highlights each customer’s first Amelia appointment in orange with the label below on the Calendar and Bookings list. First visit means the earliest approved or pending appointment for that customer (any service). Group appointments are not marked. History starts when Amelia was adopted.',
										'amelia-wc-customer-link'
									);
									?>
								</p>
								<p style="margin-top:0.75em;">
									<label for="awcl_first_visit_label">
										<?php esc_html_e( 'First-visit label', 'amelia-wc-customer-link' ); ?>
									</label><br />
									<input
										type="text"
										class="regular-text"
										id="awcl_first_visit_label"
										name="awcl_first_visit_label"
										value="<?php echo esc_attr( $first_visit_label ); ?>"
										maxlength="40"
										placeholder="<?php echo esc_attr( AWCL_First_Visit::DEFAULT_LABEL ); ?>"
									/>
								</p>
								<p class="description">
									<?php
									printf(
										/* translators: %s: example prefixed service name */
										esc_html__( 'Shown before the service name, e.g. “%s”.', 'amelia-wc-customer-link' ),
										esc_html( $first_visit_label . ' · Hyperbaric Chamber 1 hr.' )
									);
									?>
								</p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Staff customer switching', 'amelia-wc-customer-link' ); ?></th>
							<td>
								<label>
									<input
										type="checkbox"
										name="awcl_staff_customer_switching"
										value="1"
										<?php checked( $staff_switching ); ?>
									/>
									<?php
									esc_html_e(
										'Allow Amelia staff to switch into customer accounts via User Switching',
										'amelia-wc-customer-link'
									);
									?>
								</label>
								<p class="description">
									<?php
									esc_html_e(
										'Grants the switch_to_user capability to Amelia managers/staff (users with amelia_read_others_appointments or amelia_read_customers, such as wpamelia-manager) strictly for customer/subscriber/wpamelia-customer accounts. Staff can never switch into administrators, shop managers, or other staff accounts. Requires the User Switching plugin.',
										'amelia-wc-customer-link'
									);
									?>
								</p>
							</td>
						</tr>
					</tbody>
				</table>
				<?php submit_button( __( 'Save settings', 'amelia-wc-customer-link' ) ); ?>
			</form>

			<hr />

			<h2><?php esc_html_e( 'Status', 'amelia-wc-customer-link' ); ?></h2>
			<table class="widefat striped" style="max-width:720px;">
				<tbody>
					<tr>
						<td><?php esc_html_e( 'Amelia Booking', 'amelia-wc-customer-link' ); ?></td>
						<td><?php echo $amelia_ok ? esc_html__( 'Active', 'amelia-wc-customer-link' ) : esc_html__( 'Not active', 'amelia-wc-customer-link' ); ?></td>
					</tr>
					<tr>
						<td><?php esc_html_e( 'WooCommerce', 'amelia-wc-customer-link' ); ?></td>
						<td><?php echo $wc_ok ? esc_html__( 'Active', 'amelia-wc-customer-link' ) : esc_html__( 'Not active (optional for Tools; recommended for checkout linking)', 'amelia-wc-customer-link' ); ?></td>
					</tr>
					<tr>
						<td><?php esc_html_e( 'Amelia users table', 'amelia-wc-customer-link' ); ?></td>
						<td><?php echo $table_ok ? esc_html( AWCL_Database::users_table() ) : esc_html__( 'Not found', 'amelia-wc-customer-link' ); ?></td>
					</tr>
					<tr>
						<td><?php esc_html_e( 'Unlinked customers matching a WP email', 'amelia-wc-customer-link' ); ?></td>
						<td><?php echo esc_html( (string) $linkable_count ); ?></td>
					</tr>
					<tr>
						<td><?php esc_html_e( 'Unlinked customers with no WP account', 'amelia-wc-customer-link' ); ?></td>
						<td><?php echo esc_html( (string) $missing_count ); ?></td>
					</tr>
					<tr>
						<td><?php esc_html_e( 'WP customers with no Amelia customer', 'amelia-wc-customer-link' ); ?></td>
						<td><?php echo esc_html( (string) $missing_amelia_count ); ?></td>
					</tr>
					<tr>
						<td><?php esc_html_e( 'Birthday custom field', 'amelia-wc-customer-link' ); ?></td>
						<td><?php echo esc_html( AWCL_Birthday::admin_status_text() ); ?></td>
					</tr>
				</tbody>
			</table>

			<hr />

			<h2><?php esc_html_e( 'Link by email', 'amelia-wc-customer-link' ); ?></h2>
			<p class="description">
				<?php
				esc_html_e(
					'Finds Amelia customers with empty externalId whose email matches a WordPress user, adds the Amelia Customer role, and sets externalId. Skips WP user #1 and privileged roles. Always dry-run first.',
					'amelia-wc-customer-link'
				);
				?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-bottom:1.5em;">
				<?php wp_nonce_field( 'awcl_link_by_email' ); ?>
				<input type="hidden" name="action" value="awcl_link_by_email" />
				<p>
					<button type="submit" name="awcl_dry_run" value="1" class="button button-secondary">
						<?php esc_html_e( 'Dry run', 'amelia-wc-customer-link' ); ?>
					</button>
					<button
						type="submit"
						name="awcl_apply"
						value="1"
						class="button button-primary"
						onclick="return confirm('<?php echo esc_js( __( 'Apply link-by-email for matching customers?', 'amelia-wc-customer-link' ) ); ?>');"
					>
						<?php esc_html_e( 'Apply links', 'amelia-wc-customer-link' ); ?>
					</button>
				</p>
			</form>

			<hr />

			<h2><?php esc_html_e( 'Create missing WordPress users', 'amelia-wc-customer-link' ); ?></h2>
			<p class="description">
				<?php
				esc_html_e(
					'Creates WordPress accounts for Amelia customers that have no matching WP user by email, assigns Amelia Customer (and WooCommerce Customer when available), and sets externalId. Does not email passwords unless you check the box below.',
					'amelia-wc-customer-link'
				);
				?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'awcl_create_missing' ); ?>
				<input type="hidden" name="action" value="awcl_create_missing" />
				<p>
					<label>
						<input type="checkbox" name="awcl_send_notification" value="1" />
						<?php esc_html_e( 'Send WordPress new-user notification emails', 'amelia-wc-customer-link' ); ?>
					</label>
				</p>
				<p>
					<button type="submit" name="awcl_dry_run" value="1" class="button button-secondary">
						<?php esc_html_e( 'Dry run', 'amelia-wc-customer-link' ); ?>
					</button>
					<button
						type="submit"
						name="awcl_apply"
						value="1"
						class="button button-primary"
						onclick="return confirm('<?php echo esc_js( __( 'Create WordPress users for Amelia customers with no account?', 'amelia-wc-customer-link' ) ); ?>');"
					>
						<?php esc_html_e( 'Create users', 'amelia-wc-customer-link' ); ?>
					</button>
				</p>
			</form>

			<hr />

			<h2><?php esc_html_e( 'Create missing Amelia customers', 'amelia-wc-customer-link' ); ?></h2>
			<p class="description">
				<?php
				esc_html_e(
					'Creates linked Amelia customer records (and assigns the Amelia Customer role) for existing WordPress / WooCommerce customer accounts that do not yet exist in Amelia → Customers. Skips WP user #1 and staff/admin roles. Always dry-run first.',
					'amelia-wc-customer-link'
				);
				?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'awcl_create_missing_amelia' ); ?>
				<input type="hidden" name="action" value="awcl_create_missing_amelia" />
				<p>
					<button type="submit" name="awcl_dry_run" value="1" class="button button-secondary">
						<?php esc_html_e( 'Dry run', 'amelia-wc-customer-link' ); ?>
					</button>
					<button
						type="submit"
						name="awcl_apply"
						value="1"
						class="button button-primary"
						onclick="return confirm('<?php echo esc_js( __( 'Create linked Amelia customer records for WordPress customers that do not have one yet?', 'amelia-wc-customer-link' ) ); ?>');"
					>
						<?php esc_html_e( 'Create Amelia customers', 'amelia-wc-customer-link' ); ?>
					</button>
				</p>
			</form>
		</div>
		<?php
	}

	/**
	 * @param array{tool?:string,dry_run?:bool,ok?:bool,summary?:string,lines?:list<string>} $notice Notice.
	 */
	private static function render_tool_notice( array $notice ): void {
		$class = ! empty( $notice['ok'] ) ? 'notice-success' : 'notice-error';
		$dry   = ! empty( $notice['dry_run'] );
		?>
		<div class="notice <?php echo esc_attr( $class ); ?> is-dismissible" style="padding:12px;">
			<p>
				<strong>
					<?php
					echo esc_html(
						$dry
							? __( 'Dry run result', 'amelia-wc-customer-link' )
							: __( 'Apply result', 'amelia-wc-customer-link' )
					);
					?>
				</strong>
				— <?php echo esc_html( (string) ( $notice['summary'] ?? '' ) ); ?>
			</p>
			<?php if ( ! empty( $notice['lines'] ) && is_array( $notice['lines'] ) ) : ?>
				<pre style="max-height:360px;overflow:auto;white-space:pre-wrap;background:#fff;border:1px solid #c3c4c7;padding:12px;"><?php
					echo esc_html( implode( "\n", $notice['lines'] ) );
				?></pre>
			<?php endif; ?>
		</div>
		<?php
	}
}
