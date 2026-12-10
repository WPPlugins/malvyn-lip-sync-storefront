<?php
/**
 * Admin for Malvyn Lip Sync Storefront.
 *
 * Three screens under one menu:
 *  - Setup: the guided five-step checklist — connect the Lip Sync
 *    shelf (its own key, family sell_lipsync), stock the shelf
 *    ($40 first load for 20 shelf credits, $10 reloads for 5),
 *    dress the store with the free sample pack delivered to the
 *    owner's Malvyn Library at stocking (locked until stocked),
 *    set the single Lip Sync price, then connect Stripe and open
 *    the store. It reads live state and says plainly what is
 *    missing; the storefront cannot open until the prerequisites
 *    are met.
 *  - Settings: the shelf connection, the owner's Stripe keys,
 *    the single retail price with the wholesale-cost and margin
 *    table, and the storefront's design controls.
 *  - Sales: rendered by Msals_Jobs.
 *
 * @package Malvyn_Sell_AI_Lip_Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings, setup checklist, and admin-side helpers.
 */
class Msals_Admin {

	/**
	 * Transient key for the cached account payload (balance display).
	 */
	const ACCOUNT_TRANSIENT = 'msals_account_cache';

	/**
	 * The Malvyn store door for this plugin's shelf family. Every
	 * door/account link in the plugin carries the family marker so
	 * the account the owner opens is stamped for this shelf.
	 */
	const STORE_URL = 'https://store.malvyn.ai/?family=sell_lipsync';

	/**
	 * Default option values.
	 *
	 * @return array
	 */
	public static function default_options() {
		return array(
			'api_key'                 => '',
			'api_base_url'            => MSALS_DEFAULT_API_BASE,
			'stripe_mode'             => 'test',
			'stripe_test_publishable' => '',
			'stripe_test_secret'      => '',
			'stripe_live_publishable' => '',
			'stripe_live_secret'      => '',
			'currency'                => 'USD',
			'cost_per_credit'         => '2.00',
			'price_lipsync'           => '',
			'closed_message'          => __( 'Lip sync is temporarily unavailable. Please check back soon.', 'malvyn-lip-sync-storefront' ),
			'accent_color'            => '#3858e9',
			'button_label'            => __( 'Create', 'malvyn-lip-sync-storefront' ),
			'layout'                  => 'standard',
		);
	}

	/**
	 * Merged settings (stored values over defaults).
	 *
	 * @return array
	 */
	public static function get_options() {
		$stored = get_option( MSALS_OPTION_KEY, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		return array_merge( self::default_options(), $stored );
	}

	/**
	 * Register admin hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'wp_ajax_msals_test_connection', array( __CLASS__, 'ajax_test_connection' ) );
		add_action( 'wp_ajax_msals_test_stripe', array( __CLASS__, 'ajax_test_stripe' ) );
		add_action( 'updated_option', array( __CLASS__, 'maybe_clear_account_cache' ) );
	}

	/**
	 * Top-level menu (Setup checklist as the landing screen) plus
	 * Settings and Sales submenus. (Sales is rendered by Msals_Jobs.)
	 */
	public static function register_menu() {
		add_menu_page(
			__( 'Malvyn Lip Sync Storefront', 'malvyn-lip-sync-storefront' ),
			__( 'Lip Sync Storefront', 'malvyn-lip-sync-storefront' ),
			'manage_options',
			'malvyn-lip-sync-storefront',
			array( __CLASS__, 'render_setup_page' ),
			'dashicons-store',
			58
		);
		add_submenu_page(
			'malvyn-lip-sync-storefront',
			__( 'Setup — Malvyn Lip Sync Storefront', 'malvyn-lip-sync-storefront' ),
			__( 'Setup', 'malvyn-lip-sync-storefront' ),
			'manage_options',
			'malvyn-lip-sync-storefront',
			array( __CLASS__, 'render_setup_page' )
		);
		add_submenu_page(
			'malvyn-lip-sync-storefront',
			__( 'Settings — Malvyn Lip Sync Storefront', 'malvyn-lip-sync-storefront' ),
			__( 'Settings', 'malvyn-lip-sync-storefront' ),
			'manage_options',
			'malvyn-lip-sync-storefront-settings',
			array( __CLASS__, 'render_settings_page' )
		);
	}

	/**
	 * Register the single options array with the Settings API.
	 */
	public static function register_settings() {
		register_setting(
			'msals_settings_group',
			MSALS_OPTION_KEY,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize_options' ),
				'default'           => self::default_options(),
			)
		);

		add_settings_section(
			'msals_connection',
			__( 'Step 1 — Your Lip Sync shelf (the fuel)', 'malvyn-lip-sync-storefront' ),
			array( __CLASS__, 'render_connection_section' ),
			'malvyn-lip-sync-storefront'
		);
		add_settings_field(
			'msals_api_key',
			__( 'Shelf API key', 'malvyn-lip-sync-storefront' ),
			array( __CLASS__, 'field_api_key' ),
			'malvyn-lip-sync-storefront',
			'msals_connection'
		);
		add_settings_field(
			'msals_api_base_url',
			__( 'Service address', 'malvyn-lip-sync-storefront' ),
			array( __CLASS__, 'field_api_base_url' ),
			'malvyn-lip-sync-storefront',
			'msals_connection'
		);

		add_settings_section(
			'msals_pricing',
			__( 'Step 4 — Your price', 'malvyn-lip-sync-storefront' ),
			array( __CLASS__, 'render_pricing_section' ),
			'malvyn-lip-sync-storefront'
		);
		add_settings_field(
			'msals_currency',
			__( 'Selling currency', 'malvyn-lip-sync-storefront' ),
			array( __CLASS__, 'field_currency' ),
			'malvyn-lip-sync-storefront',
			'msals_pricing'
		);
		add_settings_field(
			'msals_cost_per_credit',
			__( 'Your cost per credit', 'malvyn-lip-sync-storefront' ),
			array( __CLASS__, 'field_cost_per_credit' ),
			'malvyn-lip-sync-storefront',
			'msals_pricing'
		);
		add_settings_field(
			'msals_price_lipsync',
			__( 'Lip Sync — price per job', 'malvyn-lip-sync-storefront' ),
			array( __CLASS__, 'field_price_lipsync' ),
			'malvyn-lip-sync-storefront',
			'msals_pricing'
		);

		add_settings_section(
			'msals_payments',
			__( 'Step 5 — Your Stripe account (the till)', 'malvyn-lip-sync-storefront' ),
			array( __CLASS__, 'render_payments_section' ),
			'malvyn-lip-sync-storefront'
		);
		add_settings_field(
			'msals_stripe_mode',
			__( 'Key mode', 'malvyn-lip-sync-storefront' ),
			array( __CLASS__, 'field_stripe_mode' ),
			'malvyn-lip-sync-storefront',
			'msals_payments'
		);
		add_settings_field(
			'msals_stripe_test_keys',
			__( 'Test keys', 'malvyn-lip-sync-storefront' ),
			array( __CLASS__, 'field_stripe_test_keys' ),
			'malvyn-lip-sync-storefront',
			'msals_payments'
		);
		add_settings_field(
			'msals_stripe_live_keys',
			__( 'Live keys', 'malvyn-lip-sync-storefront' ),
			array( __CLASS__, 'field_stripe_live_keys' ),
			'malvyn-lip-sync-storefront',
			'msals_payments'
		);

		add_settings_section(
			'msals_storefront',
			__( 'Storefront design', 'malvyn-lip-sync-storefront' ),
			'__return_false',
			'malvyn-lip-sync-storefront'
		);
		add_settings_field(
			'msals_closed_message',
			__( 'Paused message', 'malvyn-lip-sync-storefront' ),
			array( __CLASS__, 'field_closed_message' ),
			'malvyn-lip-sync-storefront',
			'msals_storefront'
		);
		add_settings_field(
			'msals_accent_color',
			__( 'Accent colour', 'malvyn-lip-sync-storefront' ),
			array( __CLASS__, 'field_accent_color' ),
			'malvyn-lip-sync-storefront',
			'msals_storefront'
		);
		add_settings_field(
			'msals_button_label',
			__( 'Action button label', 'malvyn-lip-sync-storefront' ),
			array( __CLASS__, 'field_button_label' ),
			'malvyn-lip-sync-storefront',
			'msals_storefront'
		);
		add_settings_field(
			'msals_layout',
			__( 'Layout', 'malvyn-lip-sync-storefront' ),
			array( __CLASS__, 'field_layout' ),
			'malvyn-lip-sync-storefront',
			'msals_storefront'
		);
	}

	/**
	 * Sanitize one money field: empty stays empty (item not offered);
	 * otherwise a non-negative amount with two decimals.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	protected static function sanitize_money( $value ) {
		if ( ! isset( $value ) || '' === trim( (string) $value ) ) {
			return '';
		}
		$amount = (float) $value;
		if ( $amount < 0 ) {
			// A negative price is a typo, not a giveaway: treat the
			// item as not offered rather than priced at zero.
			return '';
		}
		return number_format( $amount, 2, '.', '' );
	}

	/**
	 * Sanitize the whole options array on save.
	 *
	 * @param mixed $input Raw submitted values.
	 * @return array
	 */
	public static function sanitize_options( $input ) {
		$input    = is_array( $input ) ? $input : array();
		$defaults = self::default_options();
		$clean    = $defaults;

		$clean['api_key'] = isset( $input['api_key'] ) ? sanitize_text_field( trim( (string) $input['api_key'] ) ) : '';

		$base = isset( $input['api_base_url'] ) ? esc_url_raw( trim( (string) $input['api_base_url'] ) ) : '';
		$clean['api_base_url'] = '' !== $base ? untrailingslashit( $base ) : $defaults['api_base_url'];

		$mode = isset( $input['stripe_mode'] ) ? (string) $input['stripe_mode'] : '';
		$clean['stripe_mode'] = 'live' === $mode ? 'live' : 'test';

		foreach ( array( 'stripe_test_publishable', 'stripe_test_secret', 'stripe_live_publishable', 'stripe_live_secret' ) as $key_field ) {
			$clean[ $key_field ] = isset( $input[ $key_field ] ) ? sanitize_text_field( trim( (string) $input[ $key_field ] ) ) : '';
		}

		$currency = isset( $input['currency'] ) ? strtoupper( (string) $input['currency'] ) : '';
		$clean['currency'] = isset( Msals_Pricing::currencies()[ $currency ] ) ? $currency : 'USD';

		$cost = isset( $input['cost_per_credit'] ) ? (float) $input['cost_per_credit'] : 2.0;
		$clean['cost_per_credit'] = number_format( max( 0, $cost ), 2, '.', '' );

		$clean['price_lipsync'] = self::sanitize_money( isset( $input['price_lipsync'] ) ? $input['price_lipsync'] : '' );

		$closed = isset( $input['closed_message'] ) ? sanitize_textarea_field( (string) $input['closed_message'] ) : '';
		$clean['closed_message'] = '' !== $closed ? $closed : $defaults['closed_message'];

		$color = isset( $input['accent_color'] ) ? sanitize_hex_color( (string) $input['accent_color'] ) : null;
		$clean['accent_color'] = $color ? $color : $defaults['accent_color'];

		$label = isset( $input['button_label'] ) ? sanitize_text_field( (string) $input['button_label'] ) : '';
		$clean['button_label'] = '' !== $label ? $label : $defaults['button_label'];

		$layout = isset( $input['layout'] ) ? (string) $input['layout'] : '';
		$clean['layout'] = in_array( $layout, array( 'standard', 'compact' ), true ) ? $layout : 'standard';

		delete_transient( self::ACCOUNT_TRANSIENT );
		return $clean;
	}

	/**
	 * Clear the cached account when our options change (key edits).
	 *
	 * @param string $option Option name that was updated.
	 */
	public static function maybe_clear_account_cache( $option ) {
		if ( MSALS_OPTION_KEY === $option ) {
			delete_transient( self::ACCOUNT_TRANSIENT );
		}
	}

	/**
	 * Enqueue admin assets on our screens only.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public static function enqueue_assets( $hook ) {
		$ours = array(
			'toplevel_page_malvyn-lip-sync-storefront',
			'sell-ai-lip-sync_page_malvyn-lip-sync-storefront-settings',
			'sell-ai-lip-sync_page_malvyn-lip-sync-storefront-sales',
		);
		if ( ! in_array( $hook, $ours, true ) ) {
			return;
		}
		wp_enqueue_style( 'wp-color-picker' );
		wp_enqueue_script( 'wp-color-picker' );
		wp_enqueue_style(
			'msals-admin',
			MSALS_PLUGIN_URL . 'assets/css/admin.css',
			array(),
			MSALS_VERSION
		);
		wp_enqueue_script(
			'msals-admin',
			MSALS_PLUGIN_URL . 'assets/js/admin.js',
			array( 'jquery', 'wp-color-picker' ),
			MSALS_VERSION,
			true
		);

		// Live rate for the margin calculator (the single item).
		$row   = Msals_Pricing::margin_row();
		$items = array(
			'lipsync' => array(
				'credits' => $row['credits'],
			),
		);
		wp_localize_script(
			'msals-admin',
			'msalsAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'msals_admin_nonce' ),
				'items'   => $items,
				'strings' => array(
					'testing'   => __( 'Testing…', 'malvyn-lip-sync-storefront' ),
					'failed'    => __( 'Connection test failed.', 'malvyn-lip-sync-storefront' ),
					'belowCost' => __( 'Below your cost — you would lose money on every sale at this price.', 'malvyn-lip-sync-storefront' ),
				),
			)
		);
	}

	/**
	 * Account payload, cached in a transient for five minutes so the
	 * admin screens and the balance guardrail don't call the service
	 * on every page load.
	 *
	 * @param bool $force_refresh Skip the cache and call the service.
	 * @return array|WP_Error
	 */
	public static function get_account_cached( $force_refresh = false ) {
		if ( ! $force_refresh ) {
			$cached = get_transient( self::ACCOUNT_TRANSIENT );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}
		$account = Msals_API::get_account();
		if ( ! is_wp_error( $account ) ) {
			set_transient( self::ACCOUNT_TRANSIENT, $account, 5 * MINUTE_IN_SECONDS );
		}
		return $account;
	}

	/**
	 * AJAX: test the saved shelf key and report account + SHELF
	 * balance. Administrators only, nonce checked.
	 */
	public static function ajax_test_connection() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'malvyn-lip-sync-storefront' ) ), 403 );
		}
		check_ajax_referer( 'msals_admin_nonce', 'nonce' );

		$account = self::get_account_cached( true );
		if ( is_wp_error( $account ) ) {
			wp_send_json_error( array( 'message' => $account->get_error_message() ) );
		}
		$balance = Msals_Pricing::balance();
		if ( is_wp_error( $balance ) ) {
			wp_send_json_error( array( 'message' => $balance->get_error_message() ) );
		}
		wp_send_json_success(
			array(
				'account_name'    => isset( $account['account_name'] ) ? (string) $account['account_name'] : '',
				'balance_credits' => (int) $balance,
				'shelf_stocked'   => Msals_Pricing::shelf_stocked(),
			)
		);
	}

	/**
	 * AJAX: test the saved Stripe secret key (active mode) against
	 * the owner's own Stripe account. Administrators only.
	 */
	public static function ajax_test_stripe() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'malvyn-lip-sync-storefront' ) ), 403 );
		}
		check_ajax_referer( 'msals_admin_nonce', 'nonce' );

		$account = Msals_Stripe::test_connection();
		if ( is_wp_error( $account ) ) {
			wp_send_json_error( array( 'message' => $account->get_error_message() ) );
		}
		wp_send_json_success(
			array(
				'account_id'   => isset( $account['id'] ) ? (string) $account['id'] : '',
				'display_name' => isset( $account['business_profile']['name'] ) ? (string) $account['business_profile']['name'] : ( isset( $account['email'] ) ? (string) $account['email'] : '' ),
				'mode'         => Msals_Stripe::mode(),
			)
		);
	}

	/**
	 * Whether WooCommerce is active on this site. Detected for the
	 * setup checklist: in this version payments run through the
	 * owner's directly connected Stripe account (see the readme
	 * FAQ); the detection is reported honestly, not hidden.
	 *
	 * @return bool
	 */
	public static function woocommerce_active() {
		if ( class_exists( 'WooCommerce' ) ) {
			return true;
		}
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return is_plugin_active( 'woocommerce/woocommerce.php' );
	}

	/**
	 * Whether any published content carries the storefront
	 * (shortcode or block), for the setup checklist's last step.
	 *
	 * @return bool
	 */
	public static function storefront_placed() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one cached checklist lookup; content search has no WP_Query equivalent for raw shortcode text.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_status IN ('publish','private') AND (post_content LIKE %s OR post_content LIKE %s) LIMIT 1",
				'%[malvyn_sell_ai_lip_sync%',
				'%malvyn-sell-ai-lip-sync/storefront%'
			)
		);
		return null !== $found;
	}

	/**
	 * The checklist's live state, in one place so the Setup screen
	 * and any test of it always agree:
	 *  - step 1 done: a shelf key is connected and the account reads
	 *    back WITH shelves data (a universal key does not count).
	 *  - step 2 done: the shelf is stocked AND its balance is > 0.
	 *  - step 3: locked until the shelf is stocked; active after.
	 *  - step 4 done: the Lip Sync price is set.
	 *  - step 5 done: Stripe connected AND the storefront placed.
	 *
	 * @return array
	 */
	public static function checklist_state() {
		$connected = Msals_API::is_connected();
		$account   = $connected ? self::get_account_cached() : null;
		$balance   = $connected ? Msals_Pricing::balance() : null;
		$stocked   = $connected ? Msals_Pricing::shelf_stocked() : false;
		return array(
			'connected'     => $connected,
			'account'       => is_array( $account ) ? $account : null,
			'shelf_error'   => is_wp_error( $balance ) ? $balance : null,
			'balance'       => is_int( $balance ) ? $balance : null,
			'stocked'       => $stocked,
			'step1_done'    => $connected && is_array( $account ) && ! is_wp_error( $balance ),
			'step2_done'    => $stocked && is_int( $balance ) && $balance > 0,
			'step3_locked'  => ! $stocked,
			'step4_done'    => (bool) Msals_Pricing::offered_items(),
			'step5_done'    => Msals_Stripe::is_connected() && self::storefront_placed(),
		);
	}

	// -----------------------------------------------------------------
	// Setup checklist
	// -----------------------------------------------------------------

	/**
	 * The Setup screen: storefront status plus the five guided
	 * steps with their live states — connect the shelf, stock the
	 * shelf, dress the store with the free sample pack (locked
	 * until stocked: stock first, samples second), set the price,
	 * then connect Stripe and open the store.
	 */
	public static function render_setup_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'malvyn-lip-sync-storefront' ) );
		}
		$settings_url = admin_url( 'admin.php?page=malvyn-lip-sync-storefront-settings' );
		$status       = Msals_Pricing::storefront_status();
		$state        = self::checklist_state();
		$account      = $state['account'];
		$balance      = $state['balance'];
		$stocked      = $state['stocked'];
		?>
		<div class="wrap msals-setup">
			<h1><?php esc_html_e( 'Malvyn Lip Sync Storefront — Setup', 'malvyn-lip-sync-storefront' ); ?></h1>
			<p class="msals-intro"><?php esc_html_e( 'This plugin puts a lip sync storefront on your site: your visitors pay you, the jobs run against your prepaid Lip Sync shelf credits, and you keep the difference. Two prerequisites run the whole thing — your stocked Lip Sync shelf is the fuel, and your own Stripe account is the till. You are the merchant: visitor payments, refunds and customer care are yours; generation and shelf-credit refunds are the service\'s.', 'malvyn-lip-sync-storefront' ); ?></p>

			<div class="msals-status-panel <?php echo $status['open'] ? 'msals-open' : 'msals-paused'; ?>">
				<?php if ( $status['open'] ) : ?>
					<p><strong><?php esc_html_e( 'Your storefront is OPEN.', 'malvyn-lip-sync-storefront' ); ?></strong>
					<?php
					printf(
						/* translators: %d: Lip Sync shelf credit balance. */
						esc_html__( 'Lip Sync shelf balance: %d credits. Selling pauses automatically if the shelf balance reaches zero.', 'malvyn-lip-sync-storefront' ),
						(int) $balance
					);
					?>
					</p>
				<?php else : ?>
					<p><strong><?php esc_html_e( 'Your storefront is PAUSED.', 'malvyn-lip-sync-storefront' ); ?></strong> <?php esc_html_e( 'Visitors see your paused message instead of a checkout. To open:', 'malvyn-lip-sync-storefront' ); ?></p>
					<ul>
						<?php foreach ( $status['reasons'] as $reason ) : ?>
							<li><?php echo esc_html( $reason ); ?></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			</div>

			<ol class="msals-checklist">
				<li class="<?php echo $state['step1_done'] ? 'done' : 'todo'; ?>">
					<h2><?php esc_html_e( '1. Connect your Lip Sync shelf', 'malvyn-lip-sync-storefront' ); ?></h2>
					<?php if ( $state['step1_done'] ) : ?>
						<p>
							<?php
							printf(
								/* translators: %s: account name. */
								esc_html__( 'Connected: %s — Lip Sync shelf key accepted.', 'malvyn-lip-sync-storefront' ),
								esc_html( isset( $account['account_name'] ) ? (string) $account['account_name'] : '' )
							);
							?>
						</p>
					<?php elseif ( $state['shelf_error'] && 'msals_not_shelf_key' === $state['shelf_error']->get_error_code() ) : ?>
						<p><strong><?php esc_html_e( 'This key is not a Lip Sync shelf key.', 'malvyn-lip-sync-storefront' ); ?></strong> <?php esc_html_e( 'The Lip Sync shelf has its own key, separate from any other Malvyn key. Yours is issued on your store account when the shelf is first stocked — paste that key in Settings.', 'malvyn-lip-sync-storefront' ); ?></p>
					<?php else : ?>
						<p><?php esc_html_e( 'Paste your Lip Sync shelf key in Settings, save, and press Test connection. This shelf has its own key, issued on your store account when the shelf is first stocked — it is not your account\'s general key, and only lip sync sales draw on this shelf.', 'malvyn-lip-sync-storefront' ); ?></p>
					<?php endif; ?>
					<p><a class="button" href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'Open Settings', 'malvyn-lip-sync-storefront' ); ?></a>
					<a class="button" href="<?php echo esc_url( self::STORE_URL ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Your Malvyn account', 'malvyn-lip-sync-storefront' ); ?></a></p>
				</li>
				<li class="<?php echo $state['step2_done'] ? 'done' : 'todo'; ?>">
					<h2><?php esc_html_e( '2. Stock your Lip Sync shelf', 'malvyn-lip-sync-storefront' ); ?></h2>
					<?php if ( $state['step2_done'] ) : ?>
						<p>
							<?php
							printf(
								/* translators: %d: Lip Sync shelf credit balance. */
								esc_html__( 'Shelf balance: %d credits. The shelf balance is separate from any other Malvyn balance you hold — only lip sync sales draw on it — and selling pauses on its own if it reaches zero. Shelf credits are good for 24 months from purchase.', 'malvyn-lip-sync-storefront' ),
								(int) $balance
							);
							?>
						</p>
					<?php elseif ( $stocked ) : ?>
						<p><strong><?php esc_html_e( 'Your shelf is stocked but its balance is empty.', 'malvyn-lip-sync-storefront' ); ?></strong> <?php esc_html_e( 'Reload it on your store account: reloads are $10 (5 credits) each. The shelf balance is separate from any other Malvyn balance you hold — only lip sync sales draw on it. Shelf credits are good for 24 months from purchase.', 'malvyn-lip-sync-storefront' ); ?></p>
					<?php else : ?>
						<p><?php esc_html_e( 'Stock the shelf on your store account: the first load is $40 (20 credits), and reloads are $10 (5 credits) each. The shelf balance is separate from any other Malvyn balance you hold — only lip sync sales draw on it. Shelf credits are good for 24 months from purchase.', 'malvyn-lip-sync-storefront' ); ?></p>
					<?php endif; ?>
					<p><a class="button" href="<?php echo esc_url( self::STORE_URL ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Stock your shelf', 'malvyn-lip-sync-storefront' ); ?></a></p>
				</li>
				<?php if ( ! $state['step3_locked'] ) : ?>
				<li>
					<h2><?php esc_html_e( '3. Dress your store with the free sample pack', 'malvyn-lip-sync-storefront' ); ?></h2>
					<p><?php esc_html_e( 'Your shelf is stocked — and the free sample pack was delivered to your Malvyn Library when it was stocked. Download it there and place its clips on your store page, so visitors see finished lip syncs before they buy. A new store opens empty — a form with nothing to look at; the samples show what your shop can do.', 'malvyn-lip-sync-storefront' ); ?></p>
					<p><a class="button" href="https://store.malvyn.ai/library" target="_blank" rel="noopener"><?php esc_html_e( 'Open your Malvyn Library', 'malvyn-lip-sync-storefront' ); ?></a></p>
				</li>
				<?php else : ?>
				<li class="locked">
					<h2><?php esc_html_e( '3. Dress your store with the free sample pack', 'malvyn-lip-sync-storefront' ); ?></h2>
					<p><?php esc_html_e( 'Stock first, samples second: this step unlocks once your Lip Sync shelf is stocked (step 2). The free sample pack is delivered to your Malvyn Library at stocking time.', 'malvyn-lip-sync-storefront' ); ?></p>
				</li>
				<?php endif; ?>
				<li class="<?php echo $state['step4_done'] ? 'done' : 'todo'; ?>">
					<h2><?php esc_html_e( '4. Set your price', 'malvyn-lip-sync-storefront' ); ?></h2>
					<p><?php esc_html_e( 'One flat price per Lip Sync job, set by you. The pricing screen shows your wholesale credit cost beside it, with your margin — and warns you before a price goes live below your cost.', 'malvyn-lip-sync-storefront' ); ?>
					<?php if ( $state['step4_done'] ) {
						esc_html_e( 'Your Lip Sync price is live.', 'malvyn-lip-sync-storefront' );
					} ?>
					</p>
					<p><a class="button" href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'Open Settings', 'malvyn-lip-sync-storefront' ); ?></a></p>
				</li>
				<li class="<?php echo $state['step5_done'] ? 'done' : 'todo'; ?>">
					<h2><?php esc_html_e( '5. Connect Stripe and open your store', 'malvyn-lip-sync-storefront' ); ?></h2>
					<p>
					<?php if ( Msals_Stripe::is_connected() ) : ?>
						<?php
						printf(
							/* translators: %s: key mode, test or live. */
							esc_html__( 'Stripe keys saved (%s mode). Visitor payments go directly into this account.', 'malvyn-lip-sync-storefront' ),
							esc_html( Msals_Stripe::mode() )
						);
						?>
					<?php else : ?>
						<?php esc_html_e( 'You will need your own Stripe account to sell. Opening a Stripe account is free and takes a few minutes. In Settings, paste your Stripe publishable and secret keys (test keys first, if you like) — you will find them in your Stripe dashboard. Visitors pay you through your own Stripe account — the plugin never touches their money.', 'malvyn-lip-sync-storefront' ); ?>
					<?php endif; ?>
					</p>
					<?php if ( self::woocommerce_active() ) : ?>
						<p class="msals-note"><?php esc_html_e( 'WooCommerce is active on this site — noted. In this version of the plugin, storefront payments run through the Stripe account you connect here, not through WooCommerce checkout. WooCommerce checkout integration is planned for a later version.', 'malvyn-lip-sync-storefront' ); ?></p>
					<?php endif; ?>
					<p><?php esc_html_e( 'Then place the storefront: add the Malvyn Lip Sync Storefront block to any page, or use the [malvyn_sell_ai_lip_sync] shortcode. That page is your shopfront — it is also where visitors land to watch their finished clips.', 'malvyn-lip-sync-storefront' ); ?>
					<?php if ( self::storefront_placed() ) {
						esc_html_e( 'The storefront was found on a published page.', 'malvyn-lip-sync-storefront' );
					} ?>
					</p>
					<p><a class="button" href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'Open Settings', 'malvyn-lip-sync-storefront' ); ?></a></p>
				</li>
			</ol>
		</div>
		<?php
	}

	// -----------------------------------------------------------------
	// Settings page rendering
	// -----------------------------------------------------------------

	/**
	 * The settings page.
	 */
	public static function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'malvyn-lip-sync-storefront' ) );
		}
		$options = self::get_options();
		?>
		<div class="wrap msals-settings">
			<h1><?php esc_html_e( 'Malvyn Lip Sync Storefront — Settings', 'malvyn-lip-sync-storefront' ); ?></h1>
			<?php self::render_balance_panel( $options ); ?>
			<form method="post" action="options.php">
				<?php
				settings_fields( 'msals_settings_group' );
				do_settings_sections( 'malvyn-lip-sync-storefront' );
				submit_button();
				?>
			</form>
			<p class="msals-privacy-note">
				<?php esc_html_e( 'How it works: a visitor pays you through your own Stripe account. Only after Stripe confirms the payment does this plugin send the lip sync job to the Malvyn service, spending your prepaid Lip Sync shelf credits. Finished clips are downloaded into this site\'s Media Library and the visitor watches them through a private link. If a job fails, its shelf credits return to your shelf in full, automatically — and the sale is flagged in your Sales list, because refunding the visitor is yours to do, from your Stripe dashboard.', 'malvyn-lip-sync-storefront' ); ?>
			</p>
		</div>
		<?php
	}

	/**
	 * Connection status + live SHELF balance panel above the form.
	 *
	 * @param array $options Current options.
	 */
	protected static function render_balance_panel( $options ) {
		?>
		<div class="msals-balance-panel">
			<?php if ( ! Msals_API::is_connected() ) : ?>
				<p><strong><?php esc_html_e( 'Lip Sync shelf not connected yet.', 'malvyn-lip-sync-storefront' ); ?></strong>
				<?php esc_html_e( 'Paste your Lip Sync shelf key below and save, then test the connection.', 'malvyn-lip-sync-storefront' ); ?></p>
			<?php else : ?>
				<?php
				$account = self::get_account_cached();
				if ( is_wp_error( $account ) ) :
					?>
					<p><strong><?php esc_html_e( 'Connected key saved, but the service could not be reached:', 'malvyn-lip-sync-storefront' ); ?></strong>
					<?php echo esc_html( $account->get_error_message() ); ?></p>
				<?php else : ?>
					<?php
					$balance = Msals_Pricing::balance();
					?>
					<p>
						<strong><?php esc_html_e( 'Account:', 'malvyn-lip-sync-storefront' ); ?></strong>
						<?php echo esc_html( isset( $account['account_name'] ) ? (string) $account['account_name'] : '' ); ?>
					</p>
					<?php if ( is_wp_error( $balance ) ) : ?>
						<p><strong><?php esc_html_e( 'This key is not a Lip Sync shelf key.', 'malvyn-lip-sync-storefront' ); ?></strong>
						<?php esc_html_e( 'The Lip Sync shelf has its own key, issued on your store account when the shelf is first stocked. Paste that key below.', 'malvyn-lip-sync-storefront' ); ?></p>
					<?php else : ?>
						<p>
							<strong><?php esc_html_e( 'Lip Sync shelf balance:', 'malvyn-lip-sync-storefront' ); ?></strong>
							<?php
							printf(
								/* translators: %d: shelf credit balance. */
								esc_html__( '%d credits', 'malvyn-lip-sync-storefront' ),
								(int) $balance
							);
							?>
							&nbsp;·&nbsp;
							<?php echo Msals_Pricing::shelf_stocked() ? esc_html__( 'Shelf stocked', 'malvyn-lip-sync-storefront' ) : esc_html__( 'Shelf not stocked yet', 'malvyn-lip-sync-storefront' ); ?>
						</p>
						<p class="msals-rates">
							<?php
							printf(
								/* translators: %d: Lip Sync rate in credits per 10 seconds. */
								esc_html__( 'Current rate — Lip Sync: %d credit(s) per 10 seconds of source material, measured on the real duration by the service. The shelf balance is separate from any other Malvyn balance; only lip sync sales draw on it.', 'malvyn-lip-sync-storefront' ),
								isset( $account['rates']['lipsync_per_10s'] ) ? (int) $account['rates']['lipsync_per_10s'] : 2
							);
							?>
						</p>
					<?php endif; ?>
				<?php endif; ?>
				<p>
					<button type="button" class="button" id="msals-test-connection"><?php esc_html_e( 'Test connection', 'malvyn-lip-sync-storefront' ); ?></button>
					<span id="msals-test-result" role="status" aria-live="polite"></span>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Intro text for the connection section.
	 */
	public static function render_connection_section() {
		echo '<p>' . esc_html__( 'Connect this site to your Lip Sync shelf with its own API key. The shelf key is issued on your store account when the shelf is first stocked; keep it private — it spends your shelf credits. Shelf credits are prepaid and separate from any other Malvyn balance: load them on the shelf, and your storefront draws against that shelf balance only.', 'malvyn-lip-sync-storefront' ) . '</p>';
	}

	/**
	 * Shelf API key field.
	 */
	public static function field_api_key() {
		$options = self::get_options();
		printf(
			'<input type="password" class="regular-text" name="%1$s[api_key]" value="%2$s" autocomplete="off" spellcheck="false" />',
			esc_attr( MSALS_OPTION_KEY ),
			esc_attr( $options['api_key'] )
		);
		echo '<p class="description">' . esc_html__( 'Stored in this site\'s options, visible only to administrators.', 'malvyn-lip-sync-storefront' ) . '</p>';
	}

	/**
	 * Service address field (advanced; rarely changed).
	 */
	public static function field_api_base_url() {
		$options = self::get_options();
		printf(
			'<input type="url" class="regular-text" name="%1$s[api_base_url]" value="%2$s" spellcheck="false" />',
			esc_attr( MSALS_OPTION_KEY ),
			esc_attr( $options['api_base_url'] )
		);
		echo '<p class="description">' . esc_html__( 'Leave this at the default unless you have been given a different service address.', 'malvyn-lip-sync-storefront' ) . '</p>';
	}

	/**
	 * Intro text for the payments section, including the Stripe
	 * test button and the WooCommerce note.
	 */
	public static function render_payments_section() {
		echo '<p>' . esc_html__( 'Your visitors pay YOU. Connect your own Stripe account here — the plugin creates a Stripe Checkout for each purchase with these keys and confirms the payment with Stripe before any lip sync starts. This plugin never sees or holds visitor money. Start with test keys, run a test purchase, then switch to live keys when you are ready to sell.', 'malvyn-lip-sync-storefront' ) . '</p>';
		if ( self::woocommerce_active() ) {
			echo '<p class="msals-note">' . esc_html__( 'WooCommerce is active on this site — noted for the checklist. In this version, storefront payments run through the Stripe keys below, not through WooCommerce checkout; WooCommerce checkout integration is planned for a later version.', 'malvyn-lip-sync-storefront' ) . '</p>';
		}
		?>
		<p>
			<button type="button" class="button" id="msals-test-stripe"><?php esc_html_e( 'Test Stripe connection', 'malvyn-lip-sync-storefront' ); ?></button>
			<span id="msals-stripe-test-result" role="status" aria-live="polite"></span>
		</p>
		<?php
	}

	/**
	 * Stripe key mode select.
	 */
	public static function field_stripe_mode() {
		$options = self::get_options();
		printf( '<select name="%s[stripe_mode]">', esc_attr( MSALS_OPTION_KEY ) );
		foreach ( array(
			'test' => __( 'Test keys', 'malvyn-lip-sync-storefront' ),
			'live' => __( 'Live keys', 'malvyn-lip-sync-storefront' ),
		) as $value => $label ) {
			printf(
				'<option value="%1$s" %2$s>%3$s</option>',
				esc_attr( $value ),
				selected( $options['stripe_mode'], $value, false ),
				esc_html( $label )
			);
		}
		echo '</select>';
		echo '<p class="description">' . esc_html__( 'Which key pair the storefront charges with. Test mode never moves real money.', 'malvyn-lip-sync-storefront' ) . '</p>';
	}

	/**
	 * One publishable + secret key pair.
	 *
	 * @param string $mode 'test' or 'live'.
	 */
	protected static function field_stripe_keys( $mode ) {
		$options = self::get_options();
		foreach ( array(
			'publishable' => __( 'Publishable key', 'malvyn-lip-sync-storefront' ),
			'secret'      => __( 'Secret key', 'malvyn-lip-sync-storefront' ),
		) as $kind => $label ) {
			$name = 'stripe_' . $mode . '_' . $kind;
			printf(
				'<label class="msals-key-label">%1$s<br /><input type="%2$s" class="regular-text" name="%3$s[%4$s]" value="%5$s" autocomplete="off" spellcheck="false" /></label><br />',
				esc_html( $label ),
				'secret' === $kind ? 'password' : 'text',
				esc_attr( MSALS_OPTION_KEY ),
				esc_attr( $name ),
				esc_attr( $options[ $name ] )
			);
		}
	}

	/**
	 * Test key pair fields.
	 */
	public static function field_stripe_test_keys() {
		self::field_stripe_keys( 'test' );
		echo '<p class="description">' . esc_html__( 'From your Stripe dashboard (Developers → API keys), test mode. Test card: 4242 4242 4242 4242, any future date and CVC.', 'malvyn-lip-sync-storefront' ) . '</p>';
	}

	/**
	 * Live key pair fields.
	 */
	public static function field_stripe_live_keys() {
		self::field_stripe_keys( 'live' );
		echo '<p class="description">' . esc_html__( 'From your Stripe dashboard (Developers → API keys), live mode. Secret keys are stored in this site\'s options and shown only to administrators.', 'malvyn-lip-sync-storefront' ) . '</p>';
	}

	/**
	 * Intro for the pricing section: the wholesale cost and margin
	 * table for the single item. The field below sets the price;
	 * this table shows what each sale costs and earns.
	 */
	public static function render_pricing_section() {
		echo '<p>' . esc_html__( 'Your visitors pay your price. This table keeps the maths honest: what one Lip Sync job costs you in prepaid shelf credits, what that costs in money at your cost per credit, and what you keep per sale. A price under your cost is flagged before it can do damage. Leave the price empty to not offer lip sync for sale.', 'malvyn-lip-sync-storefront' ) . '</p>';
		$margin = Msals_Pricing::margin_row();
		?>
		<table class="widefat striped msals-margin-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Item', 'malvyn-lip-sync-storefront' ); ?></th>
					<th><?php esc_html_e( 'Wholesale credits', 'malvyn-lip-sync-storefront' ); ?></th>
					<th><?php esc_html_e( 'Your cost', 'malvyn-lip-sync-storefront' ); ?></th>
					<th><?php esc_html_e( 'Your price', 'malvyn-lip-sync-storefront' ); ?></th>
					<th><?php esc_html_e( 'You keep', 'malvyn-lip-sync-storefront' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<tr data-msals-item="lipsync" class="<?php echo $margin['below_cost'] ? 'msals-below-cost' : ''; ?>">
					<td><?php esc_html_e( 'Lip Sync (per job)', 'malvyn-lip-sync-storefront' ); ?></td>
					<td class="msals-cell-credits"><?php echo esc_html( (string) $margin['credits'] ); ?></td>
					<td class="msals-cell-cost"><?php echo esc_html( Msals_Pricing::format_money( $margin['wholesale'] ) ); ?></td>
					<td class="msals-cell-price"><?php echo null === $margin['retail'] ? esc_html__( 'not offered', 'malvyn-lip-sync-storefront' ) : esc_html( Msals_Pricing::format_money( $margin['retail'] ) ); ?></td>
					<td class="msals-cell-margin">
						<?php
						if ( null === $margin['margin'] ) {
							echo '—';
						} else {
							echo esc_html( Msals_Pricing::format_money( $margin['margin'] ) );
							if ( $margin['below_cost'] ) {
								echo ' <strong class="msals-below-cost-note">' . esc_html__( 'Below your cost — you would lose money on every sale at this price.', 'malvyn-lip-sync-storefront' ) . '</strong>';
							}
						}
						?>
					</td>
				</tr>
			</tbody>
		</table>
		<p class="description"><?php echo esc_html( $margin['note'] ); ?></p>
		<?php
	}

	/**
	 * Selling currency select.
	 */
	public static function field_currency() {
		$options = self::get_options();
		printf( '<select name="%s[currency]">', esc_attr( MSALS_OPTION_KEY ) );
		foreach ( Msals_Pricing::currencies() as $code => $label ) {
			printf(
				'<option value="%1$s" %2$s>%3$s</option>',
				esc_attr( $code ),
				selected( $options['currency'], $code, false ),
				esc_html( $label )
			);
		}
		echo '</select>';
		echo '<p class="description">' . esc_html__( 'The currency your price is in and your Stripe account charges in.', 'malvyn-lip-sync-storefront' ) . '</p>';
	}

	/**
	 * Cost per credit field.
	 */
	public static function field_cost_per_credit() {
		$options = self::get_options();
		printf(
			'<input type="text" inputmode="decimal" class="small-text msals-cost-per-credit" name="%1$s[cost_per_credit]" value="%2$s" />',
			esc_attr( MSALS_OPTION_KEY ),
			esc_attr( $options['cost_per_credit'] )
		);
		echo '<p class="description">' . esc_html__( 'What one prepaid shelf credit costs you, in your selling currency. Shelf credits load at 2.00 per credit — a $40 first shelf load (20 credits), then $10 reloads (5 credits each). Used only for the margin table above — the service itself only ever counts credits.', 'malvyn-lip-sync-storefront' ) . '</p>';
	}

	/**
	 * Lip Sync price field.
	 */
	public static function field_price_lipsync() {
		$options = self::get_options();
		printf(
			'<input type="text" inputmode="decimal" class="small-text msals-price-input" data-msals-item="lipsync" name="%1$s[price_lipsync]" value="%2$s" placeholder="—" /> %3$s',
			esc_attr( MSALS_OPTION_KEY ),
			esc_attr( $options['price_lipsync'] ),
			esc_html( Msals_Pricing::currency() )
		);
		echo '<p class="description">' . esc_html__( 'Flat price per Lip Sync job. The service charges per 10 seconds of source material, measured on the real audio length — longer clips cost proportionally more credits than the 10-second reference in the table above.', 'malvyn-lip-sync-storefront' ) . '</p>';
	}

	/**
	 * Paused message field: what visitors see instead of a checkout
	 * whenever the storefront cannot sell (setup incomplete, the
	 * shelf unstocked, or the shelf balance empty).
	 */
	public static function field_closed_message() {
		$options = self::get_options();
		printf(
			'<textarea class="large-text" rows="2" name="%1$s[closed_message]">%2$s</textarea>',
			esc_attr( MSALS_OPTION_KEY ),
			esc_textarea( $options['closed_message'] )
		);
		echo '<p class="description">' . esc_html__( 'Shown to visitors when the storefront is paused — including automatically when your shelf balance reaches zero.', 'malvyn-lip-sync-storefront' ) . '</p>';
	}

	/**
	 * Accent colour field (WordPress colour picker).
	 */
	public static function field_accent_color() {
		$options = self::get_options();
		printf(
			'<input type="text" class="msals-color-picker" name="%1$s[accent_color]" value="%2$s" data-default-color="%3$s" />',
			esc_attr( MSALS_OPTION_KEY ),
			esc_attr( $options['accent_color'] ),
			esc_attr( self::default_options()['accent_color'] )
		);
	}

	/**
	 * Action button label field.
	 */
	public static function field_button_label() {
		$options = self::get_options();
		printf(
			'<input type="text" class="regular-text" name="%1$s[button_label]" value="%2$s" />',
			esc_attr( MSALS_OPTION_KEY ),
			esc_attr( $options['button_label'] )
		);
		echo '<p class="description">' . esc_html__( 'The label on the storefront\'s action button. "Create" is the default.', 'malvyn-lip-sync-storefront' ) . '</p>';
	}

	/**
	 * Layout select.
	 */
	public static function field_layout() {
		$options = self::get_options();
		$choices = array(
			'standard' => __( 'Standard', 'malvyn-lip-sync-storefront' ),
			'compact'  => __( 'Compact', 'malvyn-lip-sync-storefront' ),
		);
		printf( '<select name="%s[layout]">', esc_attr( MSALS_OPTION_KEY ) );
		foreach ( $choices as $value => $label ) {
			printf(
				'<option value="%1$s" %2$s>%3$s</option>',
				esc_attr( $value ),
				selected( $options['layout'], $value, false ),
				esc_html( $label )
			);
		}
		echo '</select>';
	}
}
