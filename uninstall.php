<?php
/**
 * Malvyn Lip Sync Storefront — uninstall cleanup.
 *
 * Removes the plugin's options, cached account transient, throttle
 * transients, scheduled polling event, and all local sales records
 * (including any leftover visitor upload files referenced by those
 * records). Media Library clips imported from finished jobs are
 * the site owner's property and are deliberately NOT deleted.
 *
 * @package Malvyn_Sell_AI_Lip_Sync
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Options and transients.
delete_option( 'msals_options' );
delete_transient( 'msals_account_cache' );

// Scheduled polling event.
$msals_timestamp = wp_next_scheduled( 'msals_poll_jobs' );
if ( $msals_timestamp ) {
	wp_unschedule_event( $msals_timestamp, 'msals_poll_jobs' );
}
wp_clear_scheduled_hook( 'msals_poll_jobs' );

// Sales records (posts + their meta). Leftover pending uploads are
// removed with their records; imported Media Library attachments
// are left untouched on purpose.
$msals_records = get_posts(
	array(
		'post_type'      => 'msals_job',
		'post_status'    => 'any',
		'posts_per_page' => -1,
		'fields'         => 'ids',
	)
);
foreach ( $msals_records as $msals_record_id ) {
	foreach ( array( '_msals_source_file', '_msals_audio_file' ) as $msals_file_key ) {
		$msals_path = (string) get_post_meta( (int) $msals_record_id, $msals_file_key, true );
		if ( '' !== $msals_path && file_exists( $msals_path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			unlink( $msals_path );
		}
	}
	wp_delete_post( (int) $msals_record_id, true );
}
