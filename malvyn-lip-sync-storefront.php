<?php
/**
 * Plugin Name:       Malvyn Lip Sync Storefront
 * Plugin URI:        https://malvyn.ai/sell-ai-lip-sync
 * Description:       Sell lip sync on your own WordPress site. Visitors pay you through your own Stripe account; jobs draw on your prepaid Lip Sync shelf credits, and failed jobs refund your shelf credits in full, automatically.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Malvyn
 * Author URI:        https://malvyn.ai
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       malvyn-lip-sync-storefront
 * Domain Path:       /languages
 *
 * @package Malvyn_Sell_AI_Lip_Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'MSALS_VERSION', '1.0.0' );
define( 'MSALS_PLUGIN_FILE', __FILE__ );
define( 'MSALS_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'MSALS_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'MSALS_OPTION_KEY', 'msals_options' );
define( 'MSALS_DEFAULT_API_BASE', 'https://store.malvyn.ai/api/v1' );
define( 'MSALS_CRON_HOOK', 'msals_poll_jobs' );
define( 'MSALS_CRON_SCHEDULE', 'msals_every_two_minutes' );

require_once MSALS_PLUGIN_DIR . 'includes/class-msals-api.php';
require_once MSALS_PLUGIN_DIR . 'includes/class-msals-pricing.php';
require_once MSALS_PLUGIN_DIR . 'includes/class-msals-stripe.php';
require_once MSALS_PLUGIN_DIR . 'includes/class-msals-admin.php';
require_once MSALS_PLUGIN_DIR . 'includes/class-msals-jobs.php';
require_once MSALS_PLUGIN_DIR . 'includes/class-msals-storefront.php';

/**
 * Add the two-minute cron schedule used for payment confirmation and
 * job polling.
 *
 * @param array $schedules Existing schedules.
 * @return array
 */
function msals_add_cron_schedule( $schedules ) {
	if ( ! isset( $schedules[ MSALS_CRON_SCHEDULE ] ) ) {
		$schedules[ MSALS_CRON_SCHEDULE ] = array(
			'interval' => 120,
			'display'  => __( 'Every Two Minutes (Malvyn Lip Sync Storefront)', 'malvyn-lip-sync-storefront' ),
		);
	}
	return $schedules;
}
add_filter( 'cron_schedules', 'msals_add_cron_schedule' );

/**
 * Activation: seed default options and schedule the polling event.
 */
function msals_activate() {
	if ( false === get_option( MSALS_OPTION_KEY ) ) {
		add_option( MSALS_OPTION_KEY, Msals_Admin::default_options() );
	}
	// Make sure the custom post type exists before any flush.
	Msals_Jobs::register_post_type();
	flush_rewrite_rules();
	if ( ! wp_next_scheduled( MSALS_CRON_HOOK ) ) {
		wp_schedule_event( time(), MSALS_CRON_SCHEDULE, MSALS_CRON_HOOK );
	}
}
register_activation_hook( __FILE__, 'msals_activate' );

/**
 * Deactivation: stop the polling event. Options, sales records and
 * imported media are kept (uninstall.php handles full cleanup).
 */
function msals_deactivate() {
	$timestamp = wp_next_scheduled( MSALS_CRON_HOOK );
	if ( $timestamp ) {
		wp_unschedule_event( $timestamp, MSALS_CRON_HOOK );
	}
	flush_rewrite_rules();
}
register_deactivation_hook( __FILE__, 'msals_deactivate' );

/**
 * Wire up the plugin's components.
 */
function msals_init() {
	Msals_Jobs::init();
	Msals_Storefront::init();
	if ( is_admin() ) {
		Msals_Admin::init();
	}
}
add_action( 'plugins_loaded', 'msals_init' );
