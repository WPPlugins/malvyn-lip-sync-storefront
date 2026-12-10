<?php
/**
 * Pricing, margin and shelf-balance guardrail logic for
 * Malvyn Lip Sync Storefront.
 *
 * Two money worlds meet here and are never mixed:
 *  - Wholesale: prepaid credits on the owner's Lip Sync SHELF
 *    (contract addendum v1.2). A shelf is its own credit pot with
 *    its own key (family sell_lipsync): shelf credits are never
 *    part of the account's universal balance, and universal
 *    credits never pay a shelf charge. The shelf balance comes
 *    from GET /account's shelves.lipsync entry; the service is
 *    the source of truth. If the account payload carries no
 *    shelves data, the connected key is not a shelf key and every
 *    balance read fails closed with a WP_Error.
 *  - Retail: the owner's own flat price per Lip Sync job, in the
 *    owner's own currency, collected through the owner's own
 *    Stripe account.
 *
 * The margin machinery shows the owner their wholesale cost next
 * to the retail price: credits x the owner's cost per credit,
 * with a plain below-cost warning before anything goes live.
 *
 * @package Malvyn_Sell_AI_Lip_Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pure pricing calculations plus the shelf balance guardrail.
 */
class Msals_Pricing {

	/**
	 * Contract default rates, used only when the service has not
	 * been reached yet. Live rates always come from GET /account.
	 *
	 * @return array
	 */
	public static function default_rates() {
		return array(
			'lipsync_per_10s' => 2,
		);
	}

	/**
	 * Current rates: the service's figures when reachable, defaults
	 * otherwise.
	 *
	 * @return array
	 */
	public static function rates() {
		$rates   = self::default_rates();
		$account = Msals_Admin::get_account_cached();
		if ( is_array( $account ) && isset( $account['rates'] ) && is_array( $account['rates'] ) ) {
			foreach ( $rates as $key => $default ) {
				if ( isset( $account['rates'][ $key ] ) ) {
					$rates[ $key ] = (int) $account['rates'][ $key ];
				}
			}
		}
		return $rates;
	}

	/**
	 * The Lip Sync shelf entry from the cached account payload
	 * (contract v1.2: shelves.lipsync.{balance_credits, stocked,
	 * family}).
	 *
	 * @return array|WP_Error Shelf entry, or WP_Error when the
	 *                        account cannot be read or the payload
	 *                        carries no shelves data (the connected
	 *                        key is not a Lip Sync shelf key).
	 */
	public static function shelf() {
		$account = Msals_Admin::get_account_cached();
		if ( is_wp_error( $account ) ) {
			return $account;
		}
		if ( ! is_array( $account ) || ! isset( $account['shelves'] ) || ! is_array( $account['shelves'] )
			|| ! isset( $account['shelves']['lipsync'] ) || ! is_array( $account['shelves']['lipsync'] ) ) {
			return new WP_Error(
				'msals_not_shelf_key',
				__( 'This key is not a Lip Sync shelf key. The Lip Sync shelf has its own key, issued on your Malvyn store account when the shelf is first stocked — paste that key in Malvyn Lip Sync Storefront settings.', 'malvyn-lip-sync-storefront' )
			);
		}
		return $account['shelves']['lipsync'];
	}

	/**
	 * Whether the Lip Sync shelf has been stocked (its first load
	 * made). False whenever the shelf cannot be read.
	 *
	 * @return bool
	 */
	public static function shelf_stocked() {
		$shelf = self::shelf();
		if ( is_wp_error( $shelf ) ) {
			return false;
		}
		return ! empty( $shelf['stocked'] );
	}

	/**
	 * Estimated credit cost of a Lip Sync job. The service charges
	 * per 10 seconds of source material and measures the real
	 * duration itself, so one 10-second unit is the floor estimate
	 * used for pricing display and the balance guardrail.
	 *
	 * @return int
	 */
	public static function credit_cost() {
		$rates = self::rates();
		return max( 1, (int) $rates['lipsync_per_10s'] );
	}

	/**
	 * The owner's retail price for a Lip Sync job, in decimal
	 * currency units, or null when the owner has not priced it
	 * (it is not offered for sale). The price is flat per job.
	 *
	 * @return float|null
	 */
	public static function retail_decimal() {
		$options = Msals_Admin::get_options();
		$raw     = isset( $options['price_lipsync'] ) ? (string) $options['price_lipsync'] : '';
		return '' === $raw ? null : (float) $raw;
	}

	/**
	 * Retail price in the currency's minor units (what Stripe
	 * charges), or null when the item is not offered.
	 *
	 * @return int|null
	 */
	public static function retail_minor() {
		$decimal = self::retail_decimal();
		if ( null === $decimal ) {
			return null;
		}
		return self::to_minor_units( $decimal, self::currency() );
	}

	/**
	 * The owner's selling currency code.
	 *
	 * @return string
	 */
	public static function currency() {
		$options = Msals_Admin::get_options();
		$code    = isset( $options['currency'] ) ? strtoupper( (string) $options['currency'] ) : 'USD';
		return isset( self::currencies()[ $code ] ) ? $code : 'USD';
	}

	/**
	 * Currencies the storefront can price and charge in (v1 list:
	 * common two-decimal and zero-decimal Stripe currencies).
	 *
	 * @return array code => label.
	 */
	public static function currencies() {
		return array(
			'USD' => 'US Dollar (USD)',
			'EUR' => 'Euro (EUR)',
			'GBP' => 'British Pound (GBP)',
			'CAD' => 'Canadian Dollar (CAD)',
			'AUD' => 'Australian Dollar (AUD)',
			'NZD' => 'New Zealand Dollar (NZD)',
			'CHF' => 'Swiss Franc (CHF)',
			'SEK' => 'Swedish Krona (SEK)',
			'NOK' => 'Norwegian Krone (NOK)',
			'DKK' => 'Danish Krone (DKK)',
			'PLN' => 'Polish Zloty (PLN)',
			'SGD' => 'Singapore Dollar (SGD)',
			'HKD' => 'Hong Kong Dollar (HKD)',
			'JPY' => 'Japanese Yen (JPY)',
			'KRW' => 'South Korean Won (KRW)',
		);
	}

	/**
	 * Zero-decimal currencies: their minor unit is the currency unit
	 * itself, so Stripe amounts are whole numbers.
	 *
	 * @return array
	 */
	public static function zero_decimal_currencies() {
		return array( 'JPY', 'KRW' );
	}

	/**
	 * Convert a decimal amount to minor units for a currency.
	 *
	 * @param float  $decimal  Amount in currency units.
	 * @param string $currency Currency code.
	 * @return int
	 */
	public static function to_minor_units( $decimal, $currency ) {
		if ( in_array( strtoupper( (string) $currency ), self::zero_decimal_currencies(), true ) ) {
			return (int) round( (float) $decimal );
		}
		return (int) round( (float) $decimal * 100 );
	}

	/**
	 * Convert minor units back to a decimal amount.
	 *
	 * @param int    $minor    Amount in minor units.
	 * @param string $currency Currency code.
	 * @return float
	 */
	public static function from_minor_units( $minor, $currency ) {
		if ( in_array( strtoupper( (string) $currency ), self::zero_decimal_currencies(), true ) ) {
			return (float) $minor;
		}
		return (float) $minor / 100;
	}

	/**
	 * Format a decimal amount for display, with the currency symbol
	 * where one is unambiguous, the code otherwise.
	 *
	 * @param float  $decimal  Amount in currency units.
	 * @param string $currency Currency code (defaults to the owner's).
	 * @return string
	 */
	public static function format_money( $decimal, $currency = '' ) {
		$currency = '' !== $currency ? strtoupper( (string) $currency ) : self::currency();
		$symbols  = array(
			'USD' => '$',
			'CAD' => '$',
			'AUD' => '$',
			'NZD' => '$',
			'HKD' => '$',
			'SGD' => '$',
			'EUR' => '€',
			'GBP' => '£',
			'JPY' => '¥',
			'KRW' => '₩',
			'PLN' => 'zł',
		);
		$decimals = in_array( $currency, self::zero_decimal_currencies(), true ) ? 0 : 2;
		$number   = number_format( (float) $decimal, $decimals );
		if ( isset( $symbols[ $currency ] ) ) {
			return $symbols[ $currency ] . $number;
		}
		return $currency . ' ' . $number;
	}

	/**
	 * What one prepaid credit costs the owner, in their selling
	 * currency (owner-entered; shelf credits load at 2.00 per
	 * credit — $40 first shelf load (20 credits), then $10 reloads
	 * (5 credits)). Used only for the margin display — the service
	 * itself only ever sees credits.
	 *
	 * @return float
	 */
	public static function cost_per_credit() {
		$options = Msals_Admin::get_options();
		$value   = isset( $options['cost_per_credit'] ) ? (float) $options['cost_per_credit'] : 2.0;
		return $value >= 0 ? $value : 2.0;
	}

	/**
	 * Wholesale cost of one Lip Sync job at the 10-second reference
	 * size, in the owner's currency: credits x cost per credit.
	 *
	 * @return float
	 */
	public static function wholesale_cost() {
		return self::credit_cost() * self::cost_per_credit();
	}

	/**
	 * The full margin picture for the single sellable item, at the
	 * 10-second reference size. The service measures the real
	 * duration and charges per 10 seconds, so longer clips cost
	 * proportionally more credits than the reference row shows —
	 * the note travels with the row so the table never overstates
	 * the margin.
	 *
	 * @return array{credits:int, wholesale:float, retail:float|null, margin:float|null, below_cost:bool, note:string}
	 */
	public static function margin_row() {
		$credits   = self::credit_cost();
		$wholesale = $credits * self::cost_per_credit();
		$retail    = self::retail_decimal();
		$margin    = null === $retail ? null : $retail - $wholesale;
		return array(
			'credits'    => $credits,
			'wholesale'  => $wholesale,
			'retail'     => $retail,
			'margin'     => $margin,
			'below_cost' => null !== $margin && $margin < 0,
			'note'       => __( 'Reference cost for a 10-second clip. The service measures the real duration and charges per 10 seconds, so longer clips cost proportionally more credits.', 'malvyn-lip-sync-storefront' ),
		);
	}

	/**
	 * Items the storefront can currently sell: the one Lip Sync
	 * item, when it is priced.
	 *
	 * @return array List of array( 'service' => 'lipsync', 'tier' => '' ).
	 */
	public static function offered_items() {
		if ( null === self::retail_decimal() ) {
			return array();
		}
		return array(
			array(
				'service' => 'lipsync',
				'tier'    => '',
			),
		);
	}

	/**
	 * The owner's current Lip Sync SHELF balance, from the cached
	 * account. This is deliberately NOT the account's universal
	 * balance_credits: shelf sales draw on the shelf pot only.
	 *
	 * @return int|WP_Error Shelf balance, or WP_Error when the
	 *                      account cannot be read or the key is
	 *                      not a shelf key.
	 */
	public static function balance() {
		$shelf = self::shelf();
		if ( is_wp_error( $shelf ) ) {
			return $shelf;
		}
		return isset( $shelf['balance_credits'] ) ? (int) $shelf['balance_credits'] : 0;
	}

	/**
	 * The balance guardrail: the plant never extends credit, so a
	 * sale may only start when the owner's prepaid SHELF balance
	 * covers the job's credit cost. When the shelf balance cannot
	 * even be read, the guardrail fails closed — the storefront
	 * pauses rather than selling blind.
	 *
	 * @param int $credits Credit cost of the job being sold.
	 * @return bool
	 */
	public static function balance_covers( $credits ) {
		$balance = self::balance();
		if ( is_wp_error( $balance ) ) {
			return false;
		}
		return $balance >= (int) $credits;
	}

	/**
	 * Storefront open/closed state with plain-language reasons,
	 * shared by the storefront renderer, the setup checklist and
	 * the checkout endpoint so all three always agree.
	 *
	 * Open requires: shelf key connected, Stripe connected, the
	 * Lip Sync price set, the shelf STOCKED, and a readable shelf
	 * balance above zero. (The per-job balance check happens again
	 * at checkout.)
	 *
	 * @return array{open:bool, reasons:string[]}
	 */
	public static function storefront_status() {
		$reasons = array();
		if ( ! Msals_API::is_connected() ) {
			$reasons[] = __( 'The Lip Sync shelf key is not connected yet.', 'malvyn-lip-sync-storefront' );
		}
		if ( ! Msals_Stripe::is_connected() ) {
			$reasons[] = __( 'Stripe is not connected yet, so visitors cannot pay.', 'malvyn-lip-sync-storefront' );
		}
		if ( ! self::offered_items() ) {
			$reasons[] = __( 'No Lip Sync price is set yet.', 'malvyn-lip-sync-storefront' );
		}
		if ( Msals_API::is_connected() ) {
			$balance = self::balance();
			if ( is_wp_error( $balance ) ) {
				if ( 'msals_not_shelf_key' === $balance->get_error_code() ) {
					$reasons[] = __( 'This key is not a Lip Sync shelf key — paste the key issued for your Lip Sync shelf.', 'malvyn-lip-sync-storefront' );
				} else {
					$reasons[] = __( 'The Lip Sync shelf balance could not be read, so selling is paused.', 'malvyn-lip-sync-storefront' );
				}
			} elseif ( ! self::shelf_stocked() ) {
				$reasons[] = __( 'Your Lip Sync shelf is not stocked yet — the first load is $40 for 20 shelf credits.', 'malvyn-lip-sync-storefront' );
			} elseif ( $balance <= 0 ) {
				$reasons[] = __( 'Your Lip Sync shelf balance is empty, so selling is paused until you reload it.', 'malvyn-lip-sync-storefront' );
			}
		}
		return array(
			'open'    => empty( $reasons ),
			'reasons' => $reasons,
		);
	}
}
