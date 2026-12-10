/**
 * Malvyn Lip Sync Storefront — settings page behaviour: colour picker
 * init, the "Test connection" (Malvyn account) and "Test Stripe
 * connection" buttons, and the live margin calculator on the
 * pricing table (recomputes as prices or the cost per credit are
 * edited, flagging below-cost prices before they are saved).
 */
( function ( $ ) {
	'use strict';

	$( function () {
		if ( $.fn.wpColorPicker ) {
			$( '.msals-color-picker' ).wpColorPicker();
		}

		if ( ! window.msalsAdmin ) {
			return;
		}

		function wireTest( buttonId, resultId, action, describe ) {
			var $button = $( buttonId );
			var $result = $( resultId );
			if ( ! $button.length ) {
				return;
			}
			$button.on( 'click', function () {
				$result
					.removeClass( 'msals-test-ok msals-test-error' )
					.text( window.msalsAdmin.strings.testing );
				$button.prop( 'disabled', true );

				$.post( window.msalsAdmin.ajaxUrl, {
					action: action,
					nonce: window.msalsAdmin.nonce
				} )
					.done( function ( payload ) {
						if ( payload && payload.success ) {
							$result.addClass( 'msals-test-ok' ).text( describe( payload.data ) );
						} else {
							$result
								.addClass( 'msals-test-error' )
								.text(
									( payload && payload.data && payload.data.message ) ||
										window.msalsAdmin.strings.failed
								);
						}
					} )
					.fail( function () {
						$result.addClass( 'msals-test-error' ).text( window.msalsAdmin.strings.failed );
					} )
					.always( function () {
						$button.prop( 'disabled', false );
					} );
			} );
		}

		wireTest( '#msals-test-connection', '#msals-test-result', 'msals_test_connection', function ( data ) {
			return 'Connected: ' + data.account_name + ' — Lip Sync shelf: ' + data.balance_credits + ' credits' + ( data.shelf_stocked ? ' (stocked)' : ' (not stocked yet)' );
		} );

		wireTest( '#msals-test-stripe', '#msals-stripe-test-result', 'msals_test_stripe', function ( data ) {
			var who = data.display_name || data.account_id || 'Stripe account';
			return 'Connected: ' + who + ' (' + data.mode + ' keys)';
		} );

		// -- Live margin calculator --------------------------------
		var $table = $( '.msals-margin-table' );
		if ( ! $table.length ) {
			return;
		}
		var $costPerCredit = $( '.msals-cost-per-credit' );

		function parseAmount( value ) {
			if ( value === null || value === undefined || String( value ).trim() === '' ) {
				return null;
			}
			var n = parseFloat( value );
			return isNaN( n ) ? null : n;
		}

		function recalc() {
			var costPerCredit = parseAmount( $costPerCredit.val() );
			if ( costPerCredit === null || costPerCredit < 0 ) {
				costPerCredit = 2;
			}
			$table.find( 'tr[data-msals-item]' ).each( function () {
				var $row = $( this );
				var item = $row.attr( 'data-msals-item' );
				var info = window.msalsAdmin.items[ item ];
				if ( ! info ) {
					return;
				}
				var wholesale = info.credits * costPerCredit;
				var $input = $( '.msals-price-input[data-msals-item="' + item + '"]' );
				var retail = $input.length ? parseAmount( $input.val() ) : null;

				$row.find( '.msals-cell-cost' ).text( wholesale.toFixed( 2 ) );
				if ( retail === null ) {
					$row.removeClass( 'msals-below-cost' );
					$row.find( '.msals-cell-price' ).text( 'not offered' );
					$row.find( '.msals-cell-margin' ).text( '—' );
					return;
				}
				var margin = retail - wholesale;
				$row.find( '.msals-cell-price' ).text( retail.toFixed( 2 ) );
				var $margin = $row.find( '.msals-cell-margin' );
				$margin.text( margin.toFixed( 2 ) );
				if ( margin < 0 ) {
					$row.addClass( 'msals-below-cost' );
					$margin.append(
						$( '<strong class="msals-below-cost-note"></strong>' ).text(
							' ' + window.msalsAdmin.strings.belowCost
						)
					);
				} else {
					$row.removeClass( 'msals-below-cost' );
				}
			} );
		}

		$( document ).on( 'input change', '.msals-price-input, .msals-cost-per-credit', recalc );
		recalc();
	} );
} )( jQuery );
