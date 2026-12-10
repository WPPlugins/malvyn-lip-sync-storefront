<?php
/**
 * Visitor storefront for Malvyn Lip Sync Storefront.
 *
 * One renderer serves both the [malvyn_sell_ai_lip_sync] shortcode
 * and the Gutenberg block. The storefront is PUBLIC — no login: a
 * visitor adds a source video and an audio track, sees the OWNER's
 * flat retail price, and pays the owner through a Stripe Checkout
 * session created with the owner's keys. Generation is submitted
 * only after the payment is confirmed server-side (see
 * Msals_Jobs::confirm_and_submit()).
 *
 * Each source (video, audio) can be uploaded as a file OR given
 * as a URL — the dual-source pattern from the free Lip Sync
 * plugin. Uploads land in a private pending folder on this site
 * first; when BOTH inputs arrived as files, the plugin forwards
 * them to the service (POST /media, contract v1.3) BEFORE payment
 * and the job is later submitted with the returned media ids —
 * the service never fetches from this site. Because that
 * transfer happens before payment, it runs only with the
 * visitor's informed consent: the form explains the transfer in
 * plain language beside an unticked-by-default consent box, and
 * the checkout endpoint refuses to forward — and refuses the
 * sale — without the tick (Guidelines 7 & 9). When either input
 * is a pasted URL, the sale keeps the URL form exactly as
 * before (a submission is one form or the other, never a mix),
 * and nothing is sent anywhere until after payment. A service
 * refusal at forward time reaches the visitor BEFORE any
 * payment is taken, and forwarded media is released
 * (DELETE /media) when a checkout is abandoned or a payment
 * fails.
 *
 * The visitor follows their purchase through a private status
 * link carrying an unguessable token — no account, no email,
 * nothing else shared. Finished clips also land in the owner's
 * Media Library.
 *
 * When the storefront cannot sell — setup incomplete, the shelf
 * unstocked, or the shelf balance empty (the auto-pause
 * guardrail) — visitors see the owner's paused message instead
 * of a checkout.
 *
 * @package Malvyn_Sell_AI_Lip_Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Storefront renderer and visitor AJAX endpoints.
 */
class Msals_Storefront {

	/**
	 * Whether assets have been enqueued for this request already.
	 *
	 * @var bool
	 */
	protected static $assets_enqueued = false;

	/**
	 * Number of storefronts rendered in this request (unique ids).
	 *
	 * @var int
	 */
	protected static $instance_count = 0;

	/**
	 * Checkout creations allowed per visitor IP per hour.
	 */
	const THROTTLE_LIMIT = 10;

	/**
	 * Upload specifications per input kind (the Sell chassis specs):
	 * video mp4/mov/webm up to 100 MB, audio mp3/wav/m4a/ogg up to
	 * 25 MB.
	 *
	 * @return array
	 */
	public static function upload_specs() {
		return array(
			'source' => array(
				'field'     => 'source_file',
				'url_field' => 'source_url',
				'exts'      => array( 'mp4', 'mov', 'webm' ),
				'max'       => 100 * 1024 * 1024,
				'label'     => __( 'video', 'malvyn-lip-sync-storefront' ),
			),
			'audio'  => array(
				'field'     => 'audio_file',
				'url_field' => 'audio_url',
				'exts'      => array( 'mp3', 'wav', 'm4a', 'ogg' ),
				'max'       => 25 * 1024 * 1024,
				'label'     => __( 'audio', 'malvyn-lip-sync-storefront' ),
			),
		);
	}

	/**
	 * Register the shortcode, the block, and the visitor endpoints.
	 */
	public static function init() {
		add_shortcode( 'malvyn_sell_ai_lip_sync', array( __CLASS__, 'render_shortcode' ) );
		add_action( 'init', array( __CLASS__, 'register_block' ) );
		add_action( 'wp_ajax_msals_create_checkout', array( __CLASS__, 'ajax_create_checkout' ) );
		add_action( 'wp_ajax_nopriv_msals_create_checkout', array( __CLASS__, 'ajax_create_checkout' ) );
		add_action( 'wp_ajax_msals_confirm_payment', array( __CLASS__, 'ajax_confirm_payment' ) );
		add_action( 'wp_ajax_nopriv_msals_confirm_payment', array( __CLASS__, 'ajax_confirm_payment' ) );
		add_action( 'wp_ajax_msals_job_status', array( __CLASS__, 'ajax_job_status' ) );
		add_action( 'wp_ajax_nopriv_msals_job_status', array( __CLASS__, 'ajax_job_status' ) );
	}

	/**
	 * Register the Gutenberg block from block.json, rendering on the
	 * server through the same code path as the shortcode.
	 */
	public static function register_block() {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}
		register_block_type(
			MSALS_PLUGIN_DIR . 'block',
			array(
				'render_callback' => array( __CLASS__, 'render_block' ),
			)
		);
	}

	/**
	 * Shortcode callback.
	 *
	 * @param array $atts Shortcode attributes (unused in v1).
	 * @return string
	 */
	public static function render_shortcode( $atts ) {
		return self::render();
	}

	/**
	 * Block render callback.
	 *
	 * @param array $attributes Block attributes (unused in v1).
	 * @return string
	 */
	public static function render_block( $attributes ) {
		return self::render();
	}

	// -----------------------------------------------------------------
	// Rendering
	// -----------------------------------------------------------------

	/**
	 * Render the storefront (plus the tracking panel when the URL
	 * carries a visitor token).
	 *
	 * @return string HTML.
	 */
	public static function render() {
		self::enqueue_assets();
		self::$instance_count++;

		$options = Msals_Admin::get_options();
		$accent  = sanitize_hex_color( $options['accent_color'] );
		if ( ! $accent ) {
			$accent = Msals_Admin::default_options()['accent_color'];
		}

		ob_start();
		?>
		<div class="msals-storefront msals-layout-<?php echo esc_attr( $options['layout'] ); ?>" style="--msals-accent: <?php echo esc_attr( $accent ); ?>;">
			<?php
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render_tracking_panel escapes its values.
			echo self::render_tracking_panel();
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render_shop escapes its values.
			echo self::render_shop( $options );
			?>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * The tracking panel for ?msals_track=<token>: live status of
	 * one purchase, the finished clip with a download link when
	 * ready, and the honest failure note when not.
	 *
	 * @return string HTML (empty when no token is in the URL).
	 */
	protected static function render_tracking_panel() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only status view keyed by an unguessable token; no state changes.
		$token = isset( $_GET['msals_track'] ) ? sanitize_text_field( wp_unslash( $_GET['msals_track'] ) ) : '';
		if ( '' === $token ) {
			return '';
		}
		$post = Msals_Jobs::find_by_token( $token );
		ob_start();
		?>
		<div class="msals-tracking" data-msals-token="<?php echo esc_attr( $token ); ?>" <?php echo isset( $_GET['msals_session'] ) ? 'data-msals-confirm="1"' : ''; ?>>
			<?php if ( ! $post ) : ?>
				<p class="msals-tracking-note"><?php esc_html_e( 'This tracking link was not recognised. If you just paid, keep the link from your checkout page and try again in a moment.', 'malvyn-lip-sync-storefront' ); ?></p>
			<?php else : ?>
				<?php
				$payload = Msals_Jobs::job_payload( $post );
				$status  = $payload['status'];
				?>
				<h3 class="msals-tracking-heading"><?php esc_html_e( 'Your lip sync', 'malvyn-lip-sync-storefront' ); ?></h3>
				<p class="msals-tracking-status" data-msals-status="<?php echo esc_attr( $status ); ?>">
					<strong><?php echo esc_html( $payload['title'] ); ?></strong> —
					<span class="msals-tracking-label"><?php echo esc_html( Msals_Jobs::status_label( $status ) ); ?></span>
				</p>
				<?php if ( 'imported' === $status && $payload['media_url'] ) : ?>
					<video class="msals-tracking-video" controls preload="metadata" src="<?php echo esc_url( $payload['media_url'] ); ?>"></video>
					<p><a class="msals-download" href="<?php echo esc_url( $payload['media_url'] ); ?>" download><?php esc_html_e( 'Download your video', 'malvyn-lip-sync-storefront' ); ?></a></p>
				<?php elseif ( 'failed' === $status || 'import_failed' === $status ) : ?>
					<p class="msals-tracking-note"><?php esc_html_e( 'This lip sync failed. Your payment is refunded by the site owner — the sale has been flagged for them. If your refund has not arrived within a few days, please contact the site.', 'malvyn-lip-sync-storefront' ); ?></p>
				<?php elseif ( 'expired' === $status ) : ?>
					<p class="msals-tracking-note"><?php esc_html_e( 'This checkout was not completed, so nothing was charged and no lip sync was started. You can buy again below whenever you are ready.', 'malvyn-lip-sync-storefront' ); ?></p>
				<?php else : ?>
					<p class="msals-tracking-note"><?php esc_html_e( 'Keep this page link — it is your private window on this purchase. The finished lip sync will appear right here.', 'malvyn-lip-sync-storefront' ); ?></p>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * The shop itself: the guidance column and the one purchase
	 * form, or the owner's paused message when the storefront
	 * cannot sell.
	 *
	 * @param array $options Plugin options.
	 * @return string HTML.
	 */
	protected static function render_shop( $options ) {
		$status = Msals_Pricing::storefront_status();
		if ( ! $status['open'] ) {
			return '<div class="msals-closed"><p>' . esc_html( $options['closed_message'] ) . '</p></div>';
		}

		ob_start();
		?>
		<div class="msals-columns">
			<aside class="msals-guide" aria-label="<?php esc_attr_e( 'How lip sync works', 'malvyn-lip-sync-storefront' ); ?>">
				<h3 class="msals-guide-heading"><?php esc_html_e( 'Record once, sell in every language', 'malvyn-lip-sync-storefront' ); ?></h3>
				<p><?php esc_html_e( 'Give it a video of one person talking, plus the audio you want them to say — a new voice, or a whole new language. You get back the same video, lips matched to the new audio.', 'malvyn-lip-sync-storefront' ); ?></p>
				<p><strong><?php esc_html_e( 'For the best result:', 'malvyn-lip-sync-storefront' ); ?></strong></p>
				<ul class="msals-guide-list">
					<li><?php esc_html_e( 'The speaker\'s face is visible, looking at the camera', 'malvyn-lip-sync-storefront' ); ?></li>
					<li><?php esc_html_e( 'Front-on, not in profile', 'malvyn-lip-sync-storefront' ); ?></li>
					<li><?php esc_html_e( 'Steady, even light — no harsh shadows on the face', 'malvyn-lip-sync-storefront' ); ?></li>
				</ul>
				<p><?php esc_html_e( 'Clips up to 60 seconds. If a job fails, you are refunded by the site owner — the sale is flagged for them automatically.', 'malvyn-lip-sync-storefront' ); ?></p>
				<p class="msals-price" aria-live="polite"></p>
			</aside>

			<div class="msals-main">
				<form class="msals-form msals-form-lipsync" novalidate enctype="multipart/form-data">
					<label class="msals-field-label" for="<?php echo esc_attr( self::uid( 'source' ) ); ?>"><?php esc_html_e( 'Your video', 'malvyn-lip-sync-storefront' ); ?></label>
					<input type="file" class="msals-source-file" id="<?php echo esc_attr( self::uid( 'source' ) ); ?>" accept="video/mp4,video/quicktime,video/webm" />
					<label class="msals-or-label" for="<?php echo esc_attr( self::uid( 'source-url' ) ); ?>"><?php esc_html_e( '…or paste a video URL', 'malvyn-lip-sync-storefront' ); ?></label>
					<input type="url" class="msals-source-url" id="<?php echo esc_attr( self::uid( 'source-url' ) ); ?>" placeholder="https://…" />

					<label class="msals-field-label" for="<?php echo esc_attr( self::uid( 'audio' ) ); ?>"><?php esc_html_e( 'Your audio', 'malvyn-lip-sync-storefront' ); ?></label>
					<input type="file" class="msals-audio-file" id="<?php echo esc_attr( self::uid( 'audio' ) ); ?>" accept="audio/mpeg,audio/wav,audio/x-wav,audio/mp4,audio/ogg" />
					<label class="msals-or-label" for="<?php echo esc_attr( self::uid( 'audio-url' ) ); ?>"><?php esc_html_e( '…or paste an audio URL', 'malvyn-lip-sync-storefront' ); ?></label>
					<input type="url" class="msals-audio-url" id="<?php echo esc_attr( self::uid( 'audio-url' ) ); ?>" placeholder="https://…" />

					<p class="msals-form-note">
						<?php
						printf(
							/* translators: %s: the owner's flat Lip Sync price. */
							esc_html__( 'One flat price per job: %s. Upload a file or paste a URL for each — whichever suits you. The finished clip syncs the speaker in your video to your audio.', 'malvyn-lip-sync-storefront' ),
							esc_html( Msals_Pricing::format_money( (float) Msals_Pricing::retail_decimal() ) )
						);
						?>
					</p>
					<div class="msals-consent">
						<p class="msals-form-note"><?php esc_html_e( 'How your material is handled: if you upload both files, the files are sent to Malvyn\'s processing service before you pay, so they can be checked and your lip sync prepared. If you paste a URL for either input instead, nothing is sent before payment — the URLs are sent after you pay.', 'malvyn-lip-sync-storefront' ); ?></p>
						<label class="msals-consent-label" for="<?php echo esc_attr( self::uid( 'consent' ) ); ?>">
							<input type="checkbox" class="msals-media-consent" id="<?php echo esc_attr( self::uid( 'consent' ) ); ?>" name="media_consent" value="1" />
							<?php esc_html_e( 'I agree to my video and audio files being sent to Malvyn\'s processing service before payment, so my lip sync can be prepared.', 'malvyn-lip-sync-storefront' ); ?>
						</label>
					</div>
					<button type="submit" class="msals-submit"><?php echo esc_html( $options['button_label'] ); ?></button>
					<p class="msals-form-note"><?php esc_html_e( 'You pay securely through Stripe. Your lip sync is generated after payment, and this page becomes your private tracking link.', 'malvyn-lip-sync-storefront' ); ?></p>
				</form>

				<div class="msals-message" role="status" aria-live="polite"></div>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Unique-ish element id suffix per storefront instance.
	 *
	 * @param string $part Element name.
	 * @return string
	 */
	protected static function uid( $part ) {
		return 'msals-' . $part . '-' . max( 1, self::$instance_count );
	}

	/**
	 * Enqueue the storefront's CSS/JS once per request, with the
	 * price the UI needs (the owner's flat retail price, formatted
	 * and in minor units).
	 */
	protected static function enqueue_assets() {
		if ( self::$assets_enqueued ) {
			return;
		}
		self::$assets_enqueued = true;

		wp_enqueue_style(
			'msals-storefront',
			MSALS_PLUGIN_URL . 'assets/css/storefront.css',
			array(),
			MSALS_VERSION
		);
		wp_enqueue_script(
			'msals-storefront',
			MSALS_PLUGIN_URL . 'assets/js/storefront.js',
			array(),
			MSALS_VERSION,
			true
		);

		$prices       = array();
		$lipsync_minor = Msals_Pricing::retail_minor();
		if ( null !== $lipsync_minor ) {
			$prices['lipsync'] = array(
				'minor'   => $lipsync_minor,
				'display' => Msals_Pricing::format_money( Msals_Pricing::from_minor_units( $lipsync_minor, Msals_Pricing::currency() ) ),
			);
		}

		wp_localize_script(
			'msals-storefront',
			'msalsStorefront',
			array(
				'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
				'nonce'        => wp_create_nonce( 'msals_storefront_nonce' ),
				'prices'       => $prices,
				'pollInterval' => 15000,
				'strings'      => array(
					'working'      => __( 'Working…', 'malvyn-lip-sync-storefront' ),
					'redirecting'  => __( 'Taking you to secure checkout…', 'malvyn-lip-sync-storefront' ),
					'needSource'   => __( 'Please add your source video — upload a file or paste its URL.', 'malvyn-lip-sync-storefront' ),
					'needAudio'    => __( 'Please add your audio — upload a file or paste its URL.', 'malvyn-lip-sync-storefront' ),
					'needConsent'  => __( 'Please tick the consent box so your files can be sent to the processing service — it is needed when you upload both files, because they are sent before payment to prepare your lip sync.', 'malvyn-lip-sync-storefront' ),
					'networkError' => __( 'Something went wrong. Please try again.', 'malvyn-lip-sync-storefront' ),
					/* translators: %s: formatted price. */
					'priceLabel'   => __( 'Price: %s', 'malvyn-lip-sync-storefront' ),
				),
			)
		);
	}

	// -----------------------------------------------------------------
	// Visitor AJAX endpoints
	// -----------------------------------------------------------------

	/**
	 * Count this visitor IP's recent checkout creations (simple
	 * anti-abuse throttle for the public endpoint).
	 *
	 * @return bool True when the visitor may create another checkout.
	 */
	protected static function throttle_ok() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
		$key   = 'msals_throttle_' . md5( $ip );
		$count = (int) get_transient( $key );
		if ( $count >= self::THROTTLE_LIMIT ) {
			return false;
		}
		set_transient( $key, $count + 1, HOUR_IN_SECONDS );
		return true;
	}

	/**
	 * AJAX: validate a purchase, guard the owner's shelf balance,
	 * create the sale record and the Stripe Checkout session, and
	 * return the checkout URL. No generation happens here —
	 * payment first.
	 */
	public static function ajax_create_checkout() {
		check_ajax_referer( 'msals_storefront_nonce', 'nonce' );

		if ( ! self::throttle_ok() ) {
			wp_send_json_error( array( 'message' => __( 'Too many checkout attempts. Please wait a little and try again.', 'malvyn-lip-sync-storefront' ) ), 429 );
		}

		$options = Msals_Admin::get_options();
		$status  = Msals_Pricing::storefront_status();
		if ( ! $status['open'] ) {
			wp_send_json_error( array( 'message' => $options['closed_message'] ) );
		}

		$return_url = self::validated_return_url( isset( $_POST['return_url'] ) ? esc_url_raw( wp_unslash( $_POST['return_url'] ) ) : '' );

		$inputs = self::resolve_inputs();
		if ( is_wp_error( $inputs ) ) {
			wp_send_json_error( array( 'message' => $inputs->get_error_message() ) );
		}

		$data = array_merge(
			array(
				'service'    => 'lipsync',
				'return_url' => $return_url,
			),
			$inputs
		);

		$retail_minor = Msals_Pricing::retail_minor();
		if ( null === $retail_minor || $retail_minor <= 0 ) {
			self::delete_upload_files( $data );
			wp_send_json_error( array( 'message' => __( 'Lip Sync is not on sale right now.', 'malvyn-lip-sync-storefront' ) ) );
		}

		// The shelf guardrail, per job: never take a visitor's
		// money for a job the owner's shelf credits cannot start.
		if ( ! Msals_Pricing::balance_covers( Msals_Pricing::credit_cost() ) ) {
			self::delete_upload_files( $data );
			wp_send_json_error( array( 'message' => $options['closed_message'] ) );
		}

		// Informed-consent gate (Guidelines 7 & 9): when BOTH
		// inputs are uploaded files, their bytes are about to be
		// forwarded to the service BEFORE payment. That transfer
		// needs the visitor's explicit opt-in, collected on the
		// form as an unticked-by-default checkbox. No consent:
		// no forwarding, no sale — the local uploads are removed
		// and the visitor is told why.
		if ( ! empty( $data['source_file'] ) && ! empty( $data['audio_file'] ) && ! self::media_consent_given() ) {
			self::delete_upload_files( $data );
			wp_send_json_error( array( 'message' => __( 'Please tick the consent box on the form first: when both inputs are uploaded files, the files are sent to Malvyn\'s processing service before payment so your lip sync can be prepared, and that transfer needs your agreement. Nothing was sent and nothing was charged.', 'malvyn-lip-sync-storefront' ) ) );
		}

		// Contract v1.3, normative order step 1: forward the
		// visitor's files to the service NOW, before payment, and
		// hold the media ids on the pending sale. A refusal (the
		// service probes the actual bytes) reaches the visitor
		// here — before any money moves.
		$forwarded = self::forward_uploads( $data );
		if ( is_wp_error( $forwarded ) ) {
			self::delete_upload_files( $data );
			wp_send_json_error( array( 'message' => $forwarded->get_error_message() ) );
		}
		$data = $forwarded;

		$post_id = Msals_Jobs::create_pending_record( $data );
		if ( is_wp_error( $post_id ) ) {
			self::release_media_ids( $data );
			self::delete_upload_files( $data );
			wp_send_json_error( array( 'message' => __( 'Something went wrong. Please try again.', 'malvyn-lip-sync-storefront' ) ) );
		}
		$post  = get_post( $post_id );
		$token = (string) get_post_meta( $post_id, '_msals_token', true );

		$success_url = add_query_arg(
			array(
				'msals_track'   => $token,
				'msals_session' => '{CHECKOUT_SESSION_ID}',
			),
			$return_url
		);
		$cancel_url  = add_query_arg( array( 'msals_track' => $token ), $return_url );

		$session = Msals_Stripe::create_checkout_session(
			array(
				'amount_minor' => $retail_minor,
				'currency'     => Msals_Pricing::currency(),
				'product_name' => sprintf( '%s — %s', get_bloginfo( 'name' ), __( 'Lip Sync video', 'malvyn-lip-sync-storefront' ) ),
				'success_url'  => $success_url,
				'cancel_url'   => $cancel_url,
				'metadata'     => array( 'msals_record' => (string) $post_id ),
			)
		);
		if ( is_wp_error( $session ) || ! isset( $session['id'] ) || ! isset( $session['url'] ) ) {
			// No checkout, no sale: retire the record, release any
			// forwarded media, and remove any uploads.
			update_post_meta( $post_id, '_msals_status', 'expired' );
			Msals_Jobs::release_media( $post );
			Msals_Jobs::cleanup_uploads( $post );
			wp_send_json_error( array( 'message' => is_wp_error( $session ) ? $session->get_error_message() : __( 'Checkout could not be started. Please try again.', 'malvyn-lip-sync-storefront' ) ) );
		}

		update_post_meta( $post_id, '_msals_stripe_session', sanitize_text_field( (string) $session['id'] ) );

		wp_send_json_success(
			array(
				'checkout_url' => (string) $session['url'],
				'track_url'    => Msals_Jobs::track_url( $post ),
			)
		);
	}

	/**
	 * AJAX: confirm a purchase's payment (server-side, via Stripe)
	 * and start its generation. Keyed by the visitor token; the
	 * session id the browser carries is never trusted — the record's
	 * stored session is the one read back.
	 */
	public static function ajax_confirm_payment() {
		check_ajax_referer( 'msals_storefront_nonce', 'nonce' );
		$post = self::record_from_request();
		if ( ! $post ) {
			wp_send_json_error( array( 'message' => __( 'This tracking link was not recognised.', 'malvyn-lip-sync-storefront' ) ), 404 );
		}
		wp_send_json_success( Msals_Jobs::confirm_and_submit( $post ) );
	}

	/**
	 * AJAX: live status for one purchase, by token. A record still
	 * awaiting payment gets a fresh server-side confirmation check
	 * here too, so the tracking page settles even when the visitor
	 * never lands on the success URL.
	 */
	public static function ajax_job_status() {
		check_ajax_referer( 'msals_storefront_nonce', 'nonce' );
		$post = self::record_from_request();
		if ( ! $post ) {
			wp_send_json_error( array( 'message' => __( 'This tracking link was not recognised.', 'malvyn-lip-sync-storefront' ) ), 404 );
		}
		if ( 'awaiting_payment' === (string) get_post_meta( $post->ID, '_msals_status', true ) ) {
			wp_send_json_success( Msals_Jobs::confirm_and_submit( $post ) );
		}
		$payload          = Msals_Jobs::job_payload( $post );
		$payload['label'] = Msals_Jobs::status_label( $payload['status'] );
		wp_send_json_success( $payload );
	}

	/**
	 * Resolve the job record for a visitor AJAX call from its token.
	 *
	 * @return WP_Post|null
	 */
	protected static function record_from_request() {
		$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';
		return Msals_Jobs::find_by_token( $token );
	}

	/**
	 * Validate the page URL the visitor is buying from: same site,
	 * query stripped (the plugin adds its own parameters).
	 *
	 * @param string $url Candidate URL from the browser.
	 * @return string
	 */
	protected static function validated_return_url( $url ) {
		$fallback = home_url( '/' );
		if ( '' === $url ) {
			return $fallback;
		}
		$host       = wp_parse_url( $url, PHP_URL_HOST );
		$home_host  = wp_parse_url( $fallback, PHP_URL_HOST );
		if ( ! $host || $host !== $home_host ) {
			return $fallback;
		}
		$parts = wp_parse_url( $url );
		$clean = ( isset( $parts['scheme'] ) ? $parts['scheme'] : 'https' ) . '://' . $host;
		if ( isset( $parts['port'] ) ) {
			$clean .= ':' . $parts['port'];
		}
		$clean .= isset( $parts['path'] ) ? $parts['path'] : '/';
		return $clean;
	}

	// -----------------------------------------------------------------
	// Dual-source inputs: upload OR URL, converging on URLs
	// -----------------------------------------------------------------

	/**
	 * Sanitize a visitor-supplied media URL: only absolute http(s)
	 * URLs survive; anything else (empty, relative, javascript:,
	 * other schemes) becomes an empty string.
	 *
	 * @param mixed $url Raw input.
	 * @return string Sanitized URL or ''.
	 */
	public static function sanitize_media_url( $url ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return '';
		}
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return '';
		}
		return esc_url_raw( $url );
	}

	/**
	 * Validate one uploaded file against its kind's spec (presence,
	 * size cap, extension whitelist) without moving it anywhere.
	 *
	 * @param array  $file The $_FILES entry for the upload.
	 * @param string $kind 'source' or 'audio'.
	 * @return WP_Error|null WP_Error describing the problem, or
	 *                       null when the file is acceptable.
	 */
	public static function validate_upload( array $file, $kind ) {
		$specs = self::upload_specs();
		if ( ! isset( $specs[ $kind ] ) ) {
			return new WP_Error( 'msals_upload_kind', __( 'Unknown upload type.', 'malvyn-lip-sync-storefront' ) );
		}
		$spec = $specs[ $kind ];
		if ( ! isset( $file['error'] ) || UPLOAD_ERR_OK !== (int) $file['error'] || empty( $file['tmp_name'] ) ) {
			return new WP_Error(
				'msals_upload_missing',
				sprintf(
					/* translators: %s: "video" or "audio". */
					__( 'Please choose a %s file to upload, or paste its URL.', 'malvyn-lip-sync-storefront' ),
					$spec['label']
				)
			);
		}
		if ( (int) ( isset( $file['size'] ) ? $file['size'] : 0 ) > $spec['max'] ) {
			return new WP_Error(
				'msals_upload_too_big',
				sprintf(
					/* translators: 1: "video" or "audio", 2: size limit in MB. */
					__( 'That %1$s file is too large (limit %2$d MB).', 'malvyn-lip-sync-storefront' ),
					$spec['label'],
					(int) ( $spec['max'] / ( 1024 * 1024 ) )
				)
			);
		}
		$ext = strtolower( pathinfo( (string) ( isset( $file['name'] ) ? $file['name'] : '' ), PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, $spec['exts'], true ) ) {
			return new WP_Error(
				'msals_upload_type',
				sprintf(
					/* translators: 1: "video" or "audio", 2: allowed extensions. */
					__( 'That %1$s file type is not supported (use %2$s).', 'malvyn-lip-sync-storefront' ),
					$spec['label'],
					implode( ', ', $spec['exts'] )
				)
			);
		}
		return null;
	}

	/**
	 * Resolve both inputs from the current request: for each kind,
	 * an uploaded file wins when one was sent; otherwise the
	 * pasted URL is used. Both routes converge on URLs.
	 *
	 * @return array|WP_Error {source_url, audio_url, source_file, audio_file}
	 */
	protected static function resolve_inputs() {
		$out = array(
			'source_url'  => '',
			'audio_url'   => '',
			'source_file' => '',
			'audio_file'  => '',
		);
		foreach ( self::upload_specs() as $kind => $spec ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- the file array is validated by validate_upload + wp_handle_upload below.
			$file = isset( $_FILES[ $spec['field'] ] ) && is_array( $_FILES[ $spec['field'] ] ) ? $_FILES[ $spec['field'] ] : null;
			$has_file = $file && isset( $file['error'] ) && UPLOAD_ERR_NO_FILE !== (int) $file['error'] && ! empty( $file['tmp_name'] );
			if ( $has_file ) {
				$stored = self::store_upload( $file, $kind );
				if ( is_wp_error( $stored ) ) {
					self::delete_upload_files( $out );
					return $stored;
				}
				$out[ $kind . '_url' ]  = $stored['url'];
				$out[ $kind . '_file' ] = $stored['file'];
				continue;
			}
			$raw = isset( $_POST[ $spec['url_field'] ] ) ? wp_unslash( $_POST[ $spec['url_field'] ] ) : '';
			$url = self::sanitize_media_url( is_string( $raw ) ? $raw : '' );
			if ( '' === $url ) {
				self::delete_upload_files( $out );
				return new WP_Error(
					'msals_input_missing',
					sprintf(
						/* translators: %s: "video" or "audio". */
						__( 'Please add your %s — upload a file or paste a valid URL.', 'malvyn-lip-sync-storefront' ),
						$spec['label']
					)
				);
			}
			$out[ $kind . '_url' ] = $url;
		}
		return $out;
	}

	/**
	 * Send uploads into a dedicated pending folder.
	 *
	 * @param array $dirs Upload directory data.
	 * @return array
	 */
	public static function pending_upload_dir( $dirs ) {
		$dirs['subdir'] = '/msals-pending';
		$dirs['path']   = $dirs['basedir'] . '/msals-pending';
		$dirs['url']    = $dirs['baseurl'] . '/msals-pending';
		return $dirs;
	}

	/**
	 * Validate and store one uploaded file in the pending folder.
	 * The file's URL is what the service receives after payment;
	 * the file is deleted when the job finishes.
	 *
	 * @param array  $file The $_FILES entry.
	 * @param string $kind 'source' or 'audio'.
	 * @return array|WP_Error {url, file}
	 */
	protected static function store_upload( array $file, $kind ) {
		$error = self::validate_upload( $file, $kind );
		if ( $error ) {
			return $error;
		}
		if ( ! function_exists( 'wp_handle_upload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		add_filter( 'upload_dir', array( __CLASS__, 'pending_upload_dir' ) );
		$handled = wp_handle_upload( $file, array( 'test_form' => false ) );
		remove_filter( 'upload_dir', array( __CLASS__, 'pending_upload_dir' ) );
		if ( ! is_array( $handled ) || isset( $handled['error'] ) || empty( $handled['url'] ) ) {
			return new WP_Error(
				'msals_upload_failed',
				isset( $handled['error'] ) ? (string) $handled['error'] : __( 'The upload failed. Please try again.', 'malvyn-lip-sync-storefront' )
			);
		}
		return array(
			'url'  => (string) $handled['url'],
			'file' => isset( $handled['file'] ) ? (string) $handled['file'] : '',
		);
	}

	/**
	 * Whether the visitor ticked the media-transfer consent box
	 * on the storefront form. The box is rendered unticked by
	 * default; only an explicit '1' counts as consent.
	 *
	 * @return bool
	 */
	protected static function media_consent_given() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the storefront nonce is verified by the AJAX caller (check_ajax_referer) before this runs.
		$raw = isset( $_POST['media_consent'] ) ? sanitize_text_field( wp_unslash( $_POST['media_consent'] ) ) : '';
		return '1' === $raw;
	}

	/**
	 * Forward the visitor's uploaded files to the service
	 * (POST /media, contract v1.3) and add the returned media ids
	 * to the sale data. Media-id submission is all-or-nothing —
	 * a submission carries either both media ids or both URLs,
	 * never a mix — so forwarding happens only when BOTH inputs
	 * arrived as uploaded files; a pasted-URL input keeps the
	 * whole sale on the URL form, unchanged. On a refusal the
	 * already-forwarded file is released again before the error
	 * is returned, so a refused checkout leaves nothing behind.
	 *
	 * @param array $data Sale data from resolve_inputs().
	 * @return array|WP_Error Sale data, with source_media_id /
	 *                        audio_media_id added when forwarded.
	 */
	protected static function forward_uploads( array $data ) {
		if ( empty( $data['source_file'] ) || empty( $data['audio_file'] ) ) {
			return $data;
		}
		$map = array(
			'source' => array(
				'file' => 'source_file',
				'id'   => 'source_media_id',
				'kind' => 'source_video',
			),
			'audio'  => array(
				'file' => 'audio_file',
				'id'   => 'audio_media_id',
				'kind' => 'audio',
			),
		);
		foreach ( $map as $spec ) {
			$result = Msals_API::upload_media( (string) $data[ $spec['file'] ], 'lipsync', $spec['kind'] );
			if ( is_wp_error( $result ) ) {
				self::release_media_ids( $data );
				return $result;
			}
			$data[ $spec['id'] ] = isset( $result['media_id'] ) ? (string) $result['media_id'] : '';
			if ( '' === $data[ $spec['id'] ] ) {
				self::release_media_ids( $data );
				return new WP_Error(
					'msals_media_no_id',
					__( 'The generation service did not accept the upload. Please try again.', 'malvyn-lip-sync-storefront' )
				);
			}
		}
		return $data;
	}

	/**
	 * Release any forwarded media ids carried on a sale data array
	 * (used when checkout creation fails before a record exists —
	 * once a record exists, Msals_Jobs::release_media() owns the
	 * release). Best-effort: the service expires unbound media on
	 * its own after 24 hours.
	 *
	 * @param array $data Data possibly carrying media ids.
	 */
	protected static function release_media_ids( array $data ) {
		foreach ( array( 'source_media_id', 'audio_media_id' ) as $key ) {
			if ( ! empty( $data[ $key ] ) ) {
				Msals_API::delete_media( (string) $data[ $key ] );
			}
		}
	}

	/**
	 * Delete already-stored upload files from a partial data array
	 * (used when a later step of checkout creation fails).
	 *
	 * @param array $data Data possibly carrying source_file/audio_file.
	 */
	protected static function delete_upload_files( array $data ) {
		foreach ( array( 'source_file', 'audio_file' ) as $key ) {
			if ( ! empty( $data[ $key ] ) && file_exists( (string) $data[ $key ] ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				unlink( (string) $data[ $key ] );
			}
		}
	}
}
