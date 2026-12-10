<?php
/**
 * Visitor job lifecycle for Malvyn Lip Sync Storefront.
 *
 * A sale moves through two confirmations, in this order, always:
 *  1. The visitor pays the OWNER through Stripe Checkout. A local
 *     record is created first (status `awaiting_payment`) holding
 *     the generation request and an unguessable tracking token.
 *  2. Payment is verified SERVER-SIDE by reading the Checkout
 *     session back from Stripe — the browser's return to the
 *     success URL is never trusted on its own. Only a `paid`
 *     session submits the generation to the Malvyn service,
 *     spending the owner's prepaid Lip Sync shelf credits.
 *
 * WP-Cron (every two minutes) sweeps records still awaiting payment
 * (visitors who closed the tab after paying), retries paid records
 * whose submission failed, polls submitted jobs, and imports
 * finished clips into the owner's Media Library.
 *
 * Refunds, honestly split: a failed job refunds the OWNER's
 * shelf credits in full, automatically, on the service side (to
 * the shelf pot, contract v1.2). The
 * visitor's money sits in the owner's Stripe account, so the
 * record is flagged "visitor paid — refund due from owner" in the
 * Sales list; refunding the visitor is the owner's to do.
 *
 * @package Malvyn_Sell_AI_Lip_Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Visitor job records, payment confirmation, polling, sales list.
 */
class Msals_Jobs {

	const POST_TYPE = 'msals_job';

	/**
	 * Maximum times a paid-but-unsubmitted record is retried before
	 * it is left flagged for the owner.
	 */
	const MAX_SUBMIT_ATTEMPTS = 50;

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_post_type' ) );
		add_action( 'admin_menu', array( __CLASS__, 'register_sales_menu' ), 11 );
		add_action( MSALS_CRON_HOOK, array( __CLASS__, 'run_cron' ) );
	}

	/**
	 * The private sales-record post type. Not public, no rewrite,
	 * no own UI — the Sales list under the plugin menu renders it.
	 */
	public static function register_post_type() {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'              => array(
					'name'          => __( 'Malvyn Lip Sync Storefront Sales', 'malvyn-lip-sync-storefront' ),
					'singular_name' => __( 'Malvyn Lip Sync Storefront Sale', 'malvyn-lip-sync-storefront' ),
				),
				'public'              => false,
				'publicly_queryable'  => false,
				'show_ui'             => false,
				'show_in_menu'        => false,
				'show_in_rest'        => false,
				'exclude_from_search' => true,
				'has_archive'         => false,
				'rewrite'             => false,
				'supports'            => array( 'title' ),
				'capability_type'     => 'post',
				'map_meta_cap'        => true,
			)
		);
	}

	/**
	 * Sales submenu under the plugin's top-level menu.
	 */
	public static function register_sales_menu() {
		add_submenu_page(
			'malvyn-lip-sync-storefront',
			__( 'Sales — Malvyn Lip Sync Storefront', 'malvyn-lip-sync-storefront' ),
			__( 'Sales', 'malvyn-lip-sync-storefront' ),
			'manage_options',
			'malvyn-lip-sync-storefront-sales',
			array( __CLASS__, 'render_sales_page' )
		);
	}

	// -----------------------------------------------------------------
	// Records
	// -----------------------------------------------------------------

	/**
	 * Create the local record for a visitor purchase BEFORE the
	 * Stripe Checkout session exists. The lip sync request (source
	 * + audio URLs) rides on the record; nothing is submitted to
	 * the service until the payment is confirmed.
	 *
	 * @param array $data Validated storefront input: source_url,
	 *                    audio_url, source_file, audio_file,
	 *                    source_media_id, audio_media_id (v1.3,
	 *                    when both inputs were uploaded files),
	 *                    return_url.
	 * @return int|WP_Error Post id, or WP_Error.
	 */
	public static function create_pending_record( array $data ) {
		$post_id = wp_insert_post(
			array(
				'post_type'   => self::POST_TYPE,
				'post_status' => 'publish',
				'post_author' => 0,
				'post_title'  => __( 'Lip Sync job', 'malvyn-lip-sync-storefront' ),
			),
			true
		);
		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		$token = wp_generate_password( 40, false );
		update_post_meta( $post_id, '_msals_token', $token );
		update_post_meta( $post_id, '_msals_status', 'awaiting_payment' );
		update_post_meta( $post_id, '_msals_service', 'lipsync' );
		update_post_meta( $post_id, '_msals_source_url', isset( $data['source_url'] ) ? (string) $data['source_url'] : '' );
		update_post_meta( $post_id, '_msals_audio_url', isset( $data['audio_url'] ) ? (string) $data['audio_url'] : '' );
		// Contract v1.3: when both inputs arrived as uploaded files,
		// the storefront forwarded them to the service BEFORE
		// payment and the returned media ids ride on the record;
		// submission then uses the media-id form, never a mix.
		update_post_meta( $post_id, '_msals_source_media_id', isset( $data['source_media_id'] ) ? (string) $data['source_media_id'] : '' );
		update_post_meta( $post_id, '_msals_audio_media_id', isset( $data['audio_media_id'] ) ? (string) $data['audio_media_id'] : '' );
		update_post_meta( $post_id, '_msals_source_file', isset( $data['source_file'] ) ? (string) $data['source_file'] : '' );
		update_post_meta( $post_id, '_msals_audio_file', isset( $data['audio_file'] ) ? (string) $data['audio_file'] : '' );
		update_post_meta( $post_id, '_msals_return_url', isset( $data['return_url'] ) ? (string) $data['return_url'] : '' );
		update_post_meta( $post_id, '_msals_retail_minor', Msals_Pricing::retail_minor() );
		update_post_meta( $post_id, '_msals_currency', Msals_Pricing::currency() );
		update_post_meta( $post_id, '_msals_paid', 0 );
		update_post_meta( $post_id, '_msals_credits_charged', 0 );
		update_post_meta( $post_id, '_msals_credits_refunded', 0 );
		update_post_meta( $post_id, '_msals_refund_due_minor', 0 );
		update_post_meta( $post_id, '_msals_attachment_id', 0 );
		update_post_meta( $post_id, '_msals_import_attempts', 0 );
		update_post_meta( $post_id, '_msals_submit_attempts', 0 );
		update_post_meta( $post_id, '_msals_error', '' );
		return $post_id;
	}

	/**
	 * Find a record by its visitor tracking token.
	 *
	 * @param string $token Token from the visitor's status link.
	 * @return WP_Post|null
	 */
	public static function find_by_token( $token ) {
		$token = trim( (string) $token );
		if ( '' === $token ) {
			return null;
		}
		$query = new WP_Query(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'meta_query'     => array(
					array(
						'key'   => '_msals_token',
						'value' => $token,
					),
				),
				'no_found_rows'  => true,
			)
		);
		return $query->posts ? $query->posts[0] : null;
	}

	/**
	 * The visitor's private status link: the storefront page they
	 * bought from, carrying only the unguessable token.
	 *
	 * @param WP_Post $post Job record.
	 * @return string
	 */
	public static function track_url( $post ) {
		$base = (string) get_post_meta( $post->ID, '_msals_return_url', true );
		if ( '' === $base ) {
			$base = home_url( '/' );
		}
		return add_query_arg( 'msals_track', (string) get_post_meta( $post->ID, '_msals_token', true ), $base );
	}

	/**
	 * Visitor-facing payload for one record (status page + AJAX).
	 *
	 * @param WP_Post $post Job record.
	 * @return array
	 */
	public static function job_payload( $post ) {
		$attachment_id = (int) get_post_meta( $post->ID, '_msals_attachment_id', true );
		$media_url     = $attachment_id ? (string) wp_get_attachment_url( $attachment_id ) : '';
		$status        = (string) get_post_meta( $post->ID, '_msals_status', true );
		return array(
			'local_id'   => $post->ID,
			'title'      => $post->post_title,
			'service'    => (string) get_post_meta( $post->ID, '_msals_service', true ),
			'status'     => $status,
			'paid'       => 1 === (int) get_post_meta( $post->ID, '_msals_paid', true ),
			'media_url'  => $media_url,
			'track_url'  => self::track_url( $post ),
			'date'       => get_the_date( '', $post ),
		);
	}

	/**
	 * Human label for an internal status, visitor wording.
	 *
	 * @param string $status Internal status.
	 * @return string
	 */
	public static function status_label( $status ) {
		$labels = array(
			'awaiting_payment'  => __( 'Waiting for payment', 'malvyn-lip-sync-storefront' ),
			'paid_unsubmitted'  => __( 'Payment received — preparing your generation', 'malvyn-lip-sync-storefront' ),
			'submitting'        => __( 'Payment received — preparing your generation', 'malvyn-lip-sync-storefront' ),
			'queued'            => __( 'Queued', 'malvyn-lip-sync-storefront' ),
			'running'           => __( 'Generating…', 'malvyn-lip-sync-storefront' ),
			'completed'         => __( 'Finishing…', 'malvyn-lip-sync-storefront' ),
			'imported'          => __( 'Ready', 'malvyn-lip-sync-storefront' ),
			'failed'            => __( 'Failed', 'malvyn-lip-sync-storefront' ),
			'import_failed'     => __( 'Import failed', 'malvyn-lip-sync-storefront' ),
			'expired'           => __( 'Payment not completed', 'malvyn-lip-sync-storefront' ),
		);
		return isset( $labels[ $status ] ) ? $labels[ $status ] : $status;
	}

	// -----------------------------------------------------------------
	// Payment confirmation + generation submission
	// -----------------------------------------------------------------

	/**
	 * Verify the record's Stripe payment server-side and, when (and
	 * only when) Stripe says the session is paid, submit the
	 * generation to the Malvyn service. Safe to call repeatedly:
	 * records that already moved past payment return as-is.
	 *
	 * @param WP_Post $post Job record.
	 * @return array Visitor payload, with an 'error' key added when
	 *               the payment could not be checked.
	 */
	public static function confirm_and_submit( $post ) {
		$status = (string) get_post_meta( $post->ID, '_msals_status', true );
		if ( 'awaiting_payment' !== $status ) {
			return self::job_payload( $post );
		}

		$session_id = (string) get_post_meta( $post->ID, '_msals_stripe_session', true );
		if ( '' === $session_id ) {
			$payload          = self::job_payload( $post );
			$payload['error'] = __( 'This purchase has no payment session yet.', 'malvyn-lip-sync-storefront' );
			return $payload;
		}

		$session = Msals_Stripe::retrieve_session( $session_id );
		if ( is_wp_error( $session ) ) {
			$payload          = self::job_payload( $post );
			$payload['error'] = $session->get_error_message();
			return $payload;
		}

		$session_state = isset( $session['status'] ) ? (string) $session['status'] : '';
		if ( 'expired' === $session_state ) {
			update_post_meta( $post->ID, '_msals_status', 'expired' );
			self::release_media( $post );
			self::cleanup_uploads( $post );
			return self::job_payload( $post );
		}

		if ( ! isset( $session['payment_status'] ) || 'paid' !== $session['payment_status'] ) {
			// Not paid (yet). Nothing is submitted; the cron sweep
			// will look again, and an unpaid session simply expires.
			return self::job_payload( $post );
		}

		// Paid. Record the money facts from Stripe's own response —
		// the amount actually paid, not what the browser claimed.
		update_post_meta( $post->ID, '_msals_paid', 1 );
		if ( isset( $session['payment_intent'] ) && $session['payment_intent'] ) {
			update_post_meta( $post->ID, '_msals_payment_intent', sanitize_text_field( (string) $session['payment_intent'] ) );
		}
		if ( isset( $session['amount_total'] ) ) {
			update_post_meta( $post->ID, '_msals_retail_minor', (int) $session['amount_total'] );
		}
		if ( isset( $session['currency'] ) && $session['currency'] ) {
			update_post_meta( $post->ID, '_msals_currency', strtoupper( sanitize_text_field( (string) $session['currency'] ) ) );
		}

		self::submit_generation( $post );
		return self::job_payload( $post );
	}

	/**
	 * Submit the record's generation request to the Malvyn service.
	 * Callers: confirm_and_submit() right after payment, and the
	 * cron retry sweep for records whose first attempt failed.
	 *
	 * @param WP_Post $post Job record (payment already verified).
	 */
	protected static function submit_generation( $post ) {
		// Flip to 'submitting' before the API call so a concurrent
		// confirm (visitor return + cron sweep) cannot double-submit.
		update_post_meta( $post->ID, '_msals_status', 'submitting' );
		update_post_meta( $post->ID, '_msals_submit_started', time() );
		$attempts = (int) get_post_meta( $post->ID, '_msals_submit_attempts', true ) + 1;
		update_post_meta( $post->ID, '_msals_submit_attempts', $attempts );

		// Contract v1.3: a record holding BOTH media ids submits
		// the media-id form (the service already holds the media —
		// no fetch from this site ever happens). A record without
		// them (either input was pasted as a URL) submits the URL
		// form exactly as before. Never a mix.
		$source_media_id = (string) get_post_meta( $post->ID, '_msals_source_media_id', true );
		$audio_media_id  = (string) get_post_meta( $post->ID, '_msals_audio_media_id', true );
		if ( '' !== $source_media_id && '' !== $audio_media_id ) {
			$body = array(
				'service'         => 'lipsync',
				'source_media_id' => $source_media_id,
				'audio_media_id'  => $audio_media_id,
			);
		} else {
			$body = array(
				'service'    => 'lipsync',
				'source_url' => (string) get_post_meta( $post->ID, '_msals_source_url', true ),
				'audio_url'  => (string) get_post_meta( $post->ID, '_msals_audio_url', true ),
			);
		}

		$result = Msals_API::submit_job( $body );

		if ( is_wp_error( $result ) ) {
			// A record that already carries a job id HAS a job on
			// the service: this call was a duplicate submit (the
			// visitor-return and cron-sweep confirms are only
			// partly guarded, so two submits can race). The
			// service rightly refuses the already-bound media —
			// and that refusal must never overwrite the success
			// state. Hand the record to the poller instead, which
			// tracks the real job through to delivery.
			if ( '' !== (string) get_post_meta( $post->ID, '_msals_job_id', true ) ) {
				update_post_meta( $post->ID, '_msals_status', 'running' );
				update_post_meta( $post->ID, '_msals_error', '' );
				update_post_meta( $post->ID, '_msals_refund_due_minor', 0 );
				return;
			}
			// The visitor has paid but no generation is running and
			// no credits were charged. Flag it for the owner (their
			// refund to give) and let cron retry — the usual cause
			// is an empty credit balance the owner can top up.
			update_post_meta( $post->ID, '_msals_status', 'paid_unsubmitted' );
			update_post_meta( $post->ID, '_msals_error', $result->get_error_message() );
			update_post_meta( $post->ID, '_msals_refund_due_minor', (int) get_post_meta( $post->ID, '_msals_retail_minor', true ) );
			return;
		}

		update_post_meta( $post->ID, '_msals_job_id', isset( $result['job_id'] ) ? sanitize_text_field( (string) $result['job_id'] ) : '' );
		update_post_meta( $post->ID, '_msals_credits_charged', isset( $result['credits_charged'] ) ? (int) $result['credits_charged'] : 0 );
		update_post_meta( $post->ID, '_msals_status', isset( $result['status'] ) ? sanitize_key( (string) $result['status'] ) : 'queued' );
		update_post_meta( $post->ID, '_msals_error', '' );
		update_post_meta( $post->ID, '_msals_refund_due_minor', 0 );
		delete_transient( Msals_Admin::ACCOUNT_TRANSIENT );
	}

	// -----------------------------------------------------------------
	// Cron: payment sweep, submit retries, job polling + import
	// -----------------------------------------------------------------

	/**
	 * WP-Cron entry point (every two minutes).
	 */
	public static function run_cron() {
		self::sweep_pending_payments();
		self::retry_unsubmitted();
		self::poll_pending_jobs();
	}

	/**
	 * Confirm payments for records whose visitors never came back
	 * to the success URL (tab closed after paying), and expire
	 * abandoned checkouts.
	 */
	protected static function sweep_pending_payments() {
		if ( ! Msals_Stripe::is_connected() ) {
			return;
		}
		$query = new WP_Query(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 10,
				'orderby'        => 'date',
				'order'          => 'ASC',
				'meta_query'     => array(
					array(
						'key'   => '_msals_status',
						'value' => 'awaiting_payment',
					),
				),
				'no_found_rows'  => true,
			)
		);
		foreach ( $query->posts as $post ) {
			try {
				self::confirm_and_submit( $post );
			} catch ( Throwable $e ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( sprintf( 'Malvyn Lip Sync Storefront: payment sweep failed for record %d: %s', $post->ID, $e->getMessage() ) );
			}
		}
		wp_reset_postdata();
	}

	/**
	 * Retry paid records whose generation submission failed (up to
	 * the attempt cap), and unstick records left in 'submitting' by
	 * a request that died mid-call. A record that already carries
	 * a job id is never resubmitted — it is handed to the poller.
	 */
	protected static function retry_unsubmitted() {
		if ( ! Msals_API::is_connected() ) {
			return;
		}
		$query = new WP_Query(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 10,
				'orderby'        => 'date',
				'order'          => 'ASC',
				'meta_query'     => array(
					array(
						'key'     => '_msals_status',
						'value'   => array( 'paid_unsubmitted', 'submitting' ),
						'compare' => 'IN',
					),
				),
				'no_found_rows'  => true,
			)
		);
		foreach ( $query->posts as $post ) {
			// A record carrying a job id already has its job on
			// the service (a duplicate submit raced the real
			// one). Never resubmit it — the service refuses the
			// already-bound media, and that refusal is what
			// wedged such records in paid_unsubmitted. Hand it
			// to the poller instead: restore the status the
			// poller tracks, clear the stale error and refund
			// flag, and let this same cron run's poll finish
			// the sale.
			if ( '' !== (string) get_post_meta( $post->ID, '_msals_job_id', true ) ) {
				update_post_meta( $post->ID, '_msals_status', 'running' );
				update_post_meta( $post->ID, '_msals_error', '' );
				update_post_meta( $post->ID, '_msals_refund_due_minor', 0 );
				continue;
			}
			$status = (string) get_post_meta( $post->ID, '_msals_status', true );
			if ( 'submitting' === $status ) {
				$started = (int) get_post_meta( $post->ID, '_msals_submit_started', true );
				if ( $started && ( time() - $started ) < 600 ) {
					continue; // A submission may genuinely be in flight.
				}
			}
			if ( (int) get_post_meta( $post->ID, '_msals_submit_attempts', true ) >= self::MAX_SUBMIT_ATTEMPTS ) {
				continue; // Left flagged for the owner.
			}
			try {
				self::submit_generation( $post );
			} catch ( Throwable $e ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( sprintf( 'Malvyn Lip Sync Storefront: submit retry failed for record %d: %s', $post->ID, $e->getMessage() ) );
			}
		}
		wp_reset_postdata();
	}

	/**
	 * Poll every submitted job once against the service.
	 */
	public static function poll_pending_jobs() {
		if ( ! Msals_API::is_connected() ) {
			return;
		}
		$query = new WP_Query(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 20,
				'orderby'        => 'date',
				'order'          => 'ASC',
				'meta_query'     => array(
					array(
						'key'     => '_msals_status',
						'value'   => array( 'queued', 'running', 'completed' ),
						'compare' => 'IN',
					),
				),
				'no_found_rows'  => true,
			)
		);
		foreach ( $query->posts as $post ) {
			try {
				self::poll_one_job( $post );
			} catch ( Throwable $e ) {
				// One job's failure must never abort the whole run.
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( sprintf( 'Malvyn Lip Sync Storefront: poll failed for job %d: %s', $post->ID, $e->getMessage() ) );
			}
		}
		wp_reset_postdata();
	}

	/**
	 * Poll one job against the service and apply the result locally.
	 *
	 * @param WP_Post $post Job record.
	 */
	protected static function poll_one_job( $post ) {
		$job_id = (string) get_post_meta( $post->ID, '_msals_job_id', true );
		if ( '' === $job_id ) {
			update_post_meta( $post->ID, '_msals_status', 'failed' );
			update_post_meta( $post->ID, '_msals_error', __( 'Missing service job reference.', 'malvyn-lip-sync-storefront' ) );
			self::flag_visitor_refund( $post );
			return;
		}

		$local_status = (string) get_post_meta( $post->ID, '_msals_status', true );

		// Locally "completed" means the clip is ready but the Media
		// Library import has not succeeded yet — retry the import
		// without asking the service again.
		if ( 'completed' === $local_status ) {
			$result_url = (string) get_post_meta( $post->ID, '_msals_result_url', true );
			if ( '' !== $result_url ) {
				self::import_result( $post, $result_url );
			}
			return;
		}

		$remote = Msals_API::get_job( $job_id );
		if ( is_wp_error( $remote ) ) {
			// Transient service problem: leave the job pending and
			// let the next cron run try again.
			return;
		}

		$status = isset( $remote['status'] ) ? sanitize_key( (string) $remote['status'] ) : $local_status;
		update_post_meta( $post->ID, '_msals_credits_charged', isset( $remote['credits_charged'] ) ? (int) $remote['credits_charged'] : (int) get_post_meta( $post->ID, '_msals_credits_charged', true ) );
		update_post_meta( $post->ID, '_msals_credits_refunded', isset( $remote['credits_refunded'] ) ? (int) $remote['credits_refunded'] : 0 );

		if ( 'failed' === $status ) {
			update_post_meta( $post->ID, '_msals_status', 'failed' );
			update_post_meta(
				$post->ID,
				'_msals_error',
				isset( $remote['error'] ) && $remote['error'] ? sanitize_text_field( (string) $remote['error'] ) : __( 'The generation failed.', 'malvyn-lip-sync-storefront' )
			);
			// The service has refunded the owner's credits in full.
			// The visitor's payment is the owner's money to return.
			self::flag_visitor_refund( $post );
			self::cleanup_uploads( $post );
			delete_transient( Msals_Admin::ACCOUNT_TRANSIENT );
			return;
		}

		if ( 'completed' === $status ) {
			$result_url = isset( $remote['result_url'] ) && $remote['result_url'] ? esc_url_raw( (string) $remote['result_url'] ) : '';
			if ( '' === $result_url ) {
				update_post_meta( $post->ID, '_msals_status', 'failed' );
				update_post_meta( $post->ID, '_msals_error', __( 'The generation completed but no file was returned.', 'malvyn-lip-sync-storefront' ) );
				self::flag_visitor_refund( $post );
				return;
			}
			update_post_meta( $post->ID, '_msals_result_url', $result_url );
			self::import_result( $post, $result_url );
			return;
		}

		// queued / running — record progress and wait for the next run.
		update_post_meta( $post->ID, '_msals_status', $status );
	}

	/**
	 * Flag a paid record whose visitor is owed their money back by
	 * the owner: the generation failed (credits already refunded to
	 * the owner by the service) or could not be started at all.
	 *
	 * @param WP_Post $post Job record.
	 */
	protected static function flag_visitor_refund( $post ) {
		if ( 1 === (int) get_post_meta( $post->ID, '_msals_paid', true ) ) {
			update_post_meta( $post->ID, '_msals_refund_due_minor', (int) get_post_meta( $post->ID, '_msals_retail_minor', true ) );
		}
	}

	/**
	 * Release a record's forwarded media on the service
	 * (DELETE /media, contract v1.3).
	 *
	 * THE RELEASE RULE: media is released ONLY when a sale is
	 * abandoned before payment completes — the checkout session
	 * could not be created, or the session expired unpaid (the
	 * confirm path above, which the cron sweep also runs). Media
	 * is NEVER released for a paid sale: not when submission fails
	 * (paid_unsubmitted retries resubmit the SAME media ids), not
	 * when retries reach the attempt cap (the record stays flagged
	 * for the owner, media ids stay on it), and not at a job's
	 * terminal state (bound media is deleted by the service under
	 * its own retention rule). The paid check below is the guard:
	 * a paid record's media is never touched here. Release is
	 * best-effort — a failed DELETE leaves the media to its
	 * 24-hour expiry on the service, and the ids stay on the
	 * record in that case.
	 *
	 * @param WP_Post $post Job record.
	 */
	public static function release_media( $post ) {
		if ( 1 === (int) get_post_meta( $post->ID, '_msals_paid', true ) ) {
			return;
		}
		foreach ( array( '_msals_source_media_id', '_msals_audio_media_id' ) as $key ) {
			$media_id = (string) get_post_meta( $post->ID, $key, true );
			if ( '' === $media_id ) {
				continue;
			}
			$result = Msals_API::delete_media( $media_id );
			if ( ! is_wp_error( $result ) ) {
				update_post_meta( $post->ID, $key, '' );
			}
		}
	}

	/**
	 * Delete a record's uploaded Lip Sync source files (they live
	 * under uploads/msals-pending/). Called when a record reaches a
	 * terminal state — the service has finished with them by then.
	 *
	 * @param WP_Post $post Job record.
	 */
	public static function cleanup_uploads( $post ) {
		foreach ( array( '_msals_source_file', '_msals_audio_file' ) as $key ) {
			$path = (string) get_post_meta( $post->ID, $key, true );
			if ( '' !== $path && file_exists( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				unlink( $path );
			}
			if ( '' !== $path ) {
				update_post_meta( $post->ID, $key, '' );
			}
		}
	}

	/**
	 * Download a finished clip and sideload it into the Media
	 * Library. Bounded retries: after five failed attempts the job
	 * is marked import_failed so it stops consuming cron runs.
	 *
	 * @param WP_Post $post       Job record.
	 * @param string  $result_url Download URL from the service.
	 */
	protected static function import_result( $post, $result_url ) {
		$attempts = (int) get_post_meta( $post->ID, '_msals_import_attempts', true );
		if ( $attempts >= 5 ) {
			update_post_meta( $post->ID, '_msals_status', 'import_failed' );
			update_post_meta( $post->ID, '_msals_error', __( 'The finished clip could not be imported into the Media Library after several attempts.', 'malvyn-lip-sync-storefront' ) );
			return;
		}
		update_post_meta( $post->ID, '_msals_import_attempts', $attempts + 1 );

		// wp_tempnam() and media_handle_sideload() live in wp-admin
		// includes, which WP-Cron never loads — require them up
		// front, before anything uses them.
		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! function_exists( 'media_handle_sideload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}

		$response = wp_remote_get(
			$result_url,
			array(
				'timeout'  => 120,
				'stream'   => true,
				'filename' => wp_tempnam( $result_url ),
			)
		);
		if ( is_wp_error( $response ) ) {
			/* translators: %s: download error message from WordPress. */
			self::record_import_error( $post, sprintf( __( 'Download failed: %s', 'malvyn-lip-sync-storefront' ), $response->get_error_message() ) );
			return; // Try again on the next cron run.
		}
		$tmp = isset( $response['filename'] ) ? $response['filename'] : '';
		if ( ! $tmp || ! file_exists( $tmp ) ) {
			self::record_import_error( $post, __( 'The downloaded clip could not be found on disk.', 'malvyn-lip-sync-storefront' ) );
			return;
		}

		$ext  = pathinfo( wp_parse_url( $result_url, PHP_URL_PATH ), PATHINFO_EXTENSION );
		$ext  = $ext ? strtolower( $ext ) : 'mp4';
		$file = array(
			'name'     => sanitize_file_name( 'malvyn-lip-sync-storefront-' . $post->ID . '.' . $ext ),
			'tmp_name' => $tmp,
		);

		$attachment_id = media_handle_sideload( $file, $post->ID, $post->post_title );
		if ( is_wp_error( $attachment_id ) ) {
			if ( file_exists( $tmp ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				unlink( $tmp );
			}
			/* translators: %s: import error message from WordPress. */
			self::record_import_error( $post, sprintf( __( 'Media Library import failed: %s', 'malvyn-lip-sync-storefront' ), $attachment_id->get_error_message() ) );
			return; // Retry on the next cron run, up to the attempt cap.
		}

		update_post_meta( $post->ID, '_msals_attachment_id', (int) $attachment_id );
		update_post_meta( $post->ID, '_msals_status', 'imported' );
		update_post_meta( $post->ID, '_msals_error', '' );
		self::cleanup_uploads( $post );
	}

	/**
	 * Record why an import attempt failed — in the record, so the
	 * failure is diagnosable from the Sales list, and in the PHP
	 * error log.
	 *
	 * @param WP_Post $post    Job record.
	 * @param string  $message Failure reason.
	 */
	protected static function record_import_error( $post, $message ) {
		update_post_meta( $post->ID, '_msals_error', $message );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log( sprintf( 'Malvyn Lip Sync Storefront: import failed for job %d: %s', $post->ID, $message ) );
	}

	// -----------------------------------------------------------------
	// Admin sales list
	// -----------------------------------------------------------------

	/**
	 * The Sales list: every visitor purchase with what the visitor
	 * paid, what it cost in credits, the job status, and the
	 * refund-due flag where the owner owes a visitor their money
	 * back.
	 */
	public static function render_sales_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'malvyn-lip-sync-storefront' ) );
		}
		$query = new WP_Query(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 50,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'no_found_rows'  => true,
			)
		);
		?>
		<div class="wrap msals-sales-page">
			<h1><?php esc_html_e( 'Malvyn Lip Sync Storefront — Sales', 'malvyn-lip-sync-storefront' ); ?></h1>
			<p><?php esc_html_e( 'Every visitor purchase. "Credits back" is the service refunding YOUR credits when a generation fails — automatic and in full. A "Refund due" flag means the visitor paid and is owed their money back by you: refund them from your Stripe dashboard (the payment link is in the row).', 'malvyn-lip-sync-storefront' ); ?></p>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Item', 'malvyn-lip-sync-storefront' ); ?></th>
						<th><?php esc_html_e( 'Visitor paid', 'malvyn-lip-sync-storefront' ); ?></th>
						<th><?php esc_html_e( 'Credits charged', 'malvyn-lip-sync-storefront' ); ?></th>
						<th><?php esc_html_e( 'Credits back', 'malvyn-lip-sync-storefront' ); ?></th>
						<th><?php esc_html_e( 'Status', 'malvyn-lip-sync-storefront' ); ?></th>
						<th><?php esc_html_e( 'Flags', 'malvyn-lip-sync-storefront' ); ?></th>
						<th><?php esc_html_e( 'Date', 'malvyn-lip-sync-storefront' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php if ( ! $query->have_posts() ) : ?>
					<tr><td colspan="7"><?php esc_html_e( 'No sales yet.', 'malvyn-lip-sync-storefront' ); ?></td></tr>
				<?php endif; ?>
				<?php
				foreach ( $query->posts as $post ) :
					$status      = (string) get_post_meta( $post->ID, '_msals_status', true );
					$paid        = 1 === (int) get_post_meta( $post->ID, '_msals_paid', true );
					$retail      = (int) get_post_meta( $post->ID, '_msals_retail_minor', true );
					$currency    = (string) get_post_meta( $post->ID, '_msals_currency', true );
					$refund_due  = (int) get_post_meta( $post->ID, '_msals_refund_due_minor', true );
					$intent      = (string) get_post_meta( $post->ID, '_msals_payment_intent', true );
					$media       = (int) get_post_meta( $post->ID, '_msals_attachment_id', true );
					$media_url   = $media ? (string) wp_get_attachment_url( $media ) : '';
					$error       = (string) get_post_meta( $post->ID, '_msals_error', true );
					?>
					<tr>
						<td>
							<strong><?php echo esc_html( $post->post_title ); ?></strong><br />
							<?php esc_html_e( 'Lip Sync video', 'malvyn-lip-sync-storefront' ); ?>
							<?php if ( $media_url ) : ?>
								<br /><a href="<?php echo esc_url( $media_url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'View clip', 'malvyn-lip-sync-storefront' ); ?></a>
							<?php endif; ?>
							<br /><a href="<?php echo esc_url( self::track_url( $post ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Visitor status link', 'malvyn-lip-sync-storefront' ); ?></a>
						</td>
						<td>
							<?php
							if ( $paid ) {
								echo esc_html( Msals_Pricing::format_money( Msals_Pricing::from_minor_units( $retail, $currency ), $currency ) );
								if ( $intent ) {
									printf(
										'<br /><a href="%s" target="_blank" rel="noopener">%s</a>',
										esc_url( Msals_Stripe::dashboard_payment_url( $intent ) ),
										esc_html__( 'View in Stripe', 'malvyn-lip-sync-storefront' )
									);
								}
							} else {
								esc_html_e( 'Not paid', 'malvyn-lip-sync-storefront' );
							}
							?>
						</td>
						<td><?php echo esc_html( (string) (int) get_post_meta( $post->ID, '_msals_credits_charged', true ) ); ?></td>
						<td><?php echo esc_html( (string) (int) get_post_meta( $post->ID, '_msals_credits_refunded', true ) ); ?></td>
						<td><?php echo esc_html( self::status_label( $status ) ); ?></td>
						<td>
							<?php if ( $refund_due > 0 && $paid ) : ?>
								<strong class="msals-refund-due">
									<?php
									printf(
										/* translators: %s: formatted refund amount. */
										esc_html__( 'Visitor paid — refund due from you: %s', 'malvyn-lip-sync-storefront' ),
										esc_html( Msals_Pricing::format_money( Msals_Pricing::from_minor_units( $refund_due, $currency ), $currency ) )
									);
									?>
								</strong>
							<?php endif; ?>
							<?php if ( $error ) : ?>
								<br /><span class="msals-job-error"><?php echo esc_html( $error ); ?></span>
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( get_the_date( '', $post ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
		wp_reset_postdata();
	}
}
