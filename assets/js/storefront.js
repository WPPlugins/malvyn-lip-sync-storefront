/**
 * Malvyn Lip Sync Storefront — storefront behaviour.
 *
 * Vanilla JS (no dependencies). Handles: the flat price display,
 * the dual-source form (each input — source video, audio — can
 * be an uploaded file OR a pasted URL), checkout creation (the
 * browser is then sent to Stripe's hosted checkout), and the
 * tracking panel: confirming the payment server-side on return
 * and polling the purchase status until the clip is ready.
 */
( function () {
	'use strict';

	var TERMINAL = { imported: true, failed: true, import_failed: true, expired: true };

	function onReady( fn ) {
		if ( document.readyState === 'loading' ) {
			document.addEventListener( 'DOMContentLoaded', fn );
		} else {
			fn();
		}
	}

	function post( data ) {
		var body;
		if ( data instanceof FormData ) {
			body = data;
		} else {
			body = new URLSearchParams();
			Object.keys( data ).forEach( function ( key ) {
				body.append( key, data[ key ] );
			} );
			body = body.toString();
		}
		return fetch( window.msalsStorefront.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: data instanceof FormData ? {} : { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body
		} ).then( function ( response ) {
			return response.json();
		} );
	}

	function initStorefront( root ) {
		var form = root.querySelector( '.msals-form-lipsync' );
		var message = root.querySelector( '.msals-message' );
		var priceEl = root.querySelector( '.msals-price' );

		if ( priceEl && window.msalsStorefront.prices.lipsync ) {
			priceEl.textContent = window.msalsStorefront.strings.priceLabel.replace(
				'%s',
				window.msalsStorefront.prices.lipsync.display
			);
		}

		function setMessage( text, kind ) {
			if ( ! message ) {
				return;
			}
			message.textContent = text || '';
			message.className = 'msals-message' + ( kind ? ' msals-message-' + kind : '' );
		}

		if ( ! form ) {
			return;
		}

		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();

			var sourceFile = form.querySelector( '.msals-source-file' );
			var sourceUrl = form.querySelector( '.msals-source-url' );
			var audioFile = form.querySelector( '.msals-audio-file' );
			var audioUrl = form.querySelector( '.msals-audio-url' );

			var hasSource = ( sourceFile && sourceFile.files.length ) || ( sourceUrl && sourceUrl.value.trim() !== '' );
			var hasAudio = ( audioFile && audioFile.files.length ) || ( audioUrl && audioUrl.value.trim() !== '' );
			if ( ! hasSource ) {
				setMessage( window.msalsStorefront.strings.needSource, 'error' );
				return;
			}
			if ( ! hasAudio ) {
				setMessage( window.msalsStorefront.strings.needAudio, 'error' );
				return;
			}

			// When both inputs are uploaded files, the files are
			// sent to the processing service before payment — that
			// needs the visitor's explicit consent (the server
			// enforces the same gate; this is the friendly stop).
			var consent = form.querySelector( '.msals-media-consent' );
			var bothFiles = sourceFile && sourceFile.files.length && audioFile && audioFile.files.length;
			if ( bothFiles && consent && ! consent.checked ) {
				setMessage( window.msalsStorefront.strings.needConsent, 'error' );
				return;
			}

			var button = form.querySelector( '.msals-submit' );
			var originalLabel = button ? button.textContent : '';
			if ( button ) {
				button.disabled = true;
				button.textContent = window.msalsStorefront.strings.working;
			}
			setMessage( '', '' );

			var body = new FormData();
			body.append( 'action', 'msals_create_checkout' );
			body.append( 'nonce', window.msalsStorefront.nonce );
			body.append( 'service', 'lipsync' );
			body.append( 'return_url', window.location.href.split( '?' )[ 0 ].split( '#' )[ 0 ] );
			if ( sourceFile && sourceFile.files.length ) {
				body.append( 'source_file', sourceFile.files[ 0 ] );
			} else {
				body.append( 'source_url', sourceUrl.value.trim() );
			}
			if ( audioFile && audioFile.files.length ) {
				body.append( 'audio_file', audioFile.files[ 0 ] );
			} else {
				body.append( 'audio_url', audioUrl.value.trim() );
			}
			if ( consent && consent.checked ) {
				body.append( 'media_consent', '1' );
			}

			post( body )
				.then( function ( payload ) {
					if ( ! payload || ! payload.success ) {
						if ( button ) {
							button.disabled = false;
							button.textContent = originalLabel;
						}
						setMessage(
							( payload && payload.data && payload.data.message ) ||
								window.msalsStorefront.strings.networkError,
							'error'
						);
						return;
					}
					setMessage( window.msalsStorefront.strings.redirecting, 'success' );
					window.location.href = payload.data.checkout_url;
				} )
				.catch( function () {
					if ( button ) {
						button.disabled = false;
						button.textContent = originalLabel;
					}
					setMessage( window.msalsStorefront.strings.networkError, 'error' );
				} );
		} );
	}

	function initTracking( panel ) {
		var token = panel.getAttribute( 'data-msals-token' );
		if ( ! token ) {
			return;
		}
		var statusEl = panel.querySelector( '.msals-tracking-status' );
		var labelEl = panel.querySelector( '.msals-tracking-label' );
		var timer = null;

		function currentStatus() {
			return statusEl ? statusEl.getAttribute( 'data-msals-status' ) : '';
		}

		function applyUpdate( job ) {
			if ( ! statusEl || ! job ) {
				return;
			}
			statusEl.setAttribute( 'data-msals-status', job.status );
			if ( labelEl && job.label ) {
				labelEl.textContent = job.label;
			}
			if ( job.status === 'imported' && job.media_url && ! panel.querySelector( 'video' ) ) {
				var video = document.createElement( 'video' );
				video.className = 'msals-tracking-video';
				video.controls = true;
				video.preload = 'metadata';
				video.src = job.media_url;
				panel.appendChild( video );
				var p = document.createElement( 'p' );
				var a = document.createElement( 'a' );
				a.className = 'msals-download';
				a.href = job.media_url;
				a.setAttribute( 'download', '' );
				a.textContent = 'Download your video';
				p.appendChild( a );
				panel.appendChild( p );
			}
			schedule();
		}

		function schedule() {
			if ( timer ) {
				window.clearTimeout( timer );
				timer = null;
			}
			if ( ! TERMINAL[ currentStatus() ] ) {
				timer = window.setTimeout( poll, window.msalsStorefront.pollInterval );
			}
		}

		function poll() {
			post( {
				action: 'msals_job_status',
				nonce: window.msalsStorefront.nonce,
				token: token
			} )
				.then( function ( payload ) {
					if ( payload && payload.success ) {
						applyUpdate( payload.data );
					} else {
						schedule();
					}
				} )
				.catch( schedule );
		}

		if ( panel.hasAttribute( 'data-msals-confirm' ) ) {
			// Just back from Stripe: ask the server to verify the
			// payment (it reads the session back from Stripe itself)
			// and start the generation.
			post( {
				action: 'msals_confirm_payment',
				nonce: window.msalsStorefront.nonce,
				token: token
			} )
				.then( function ( payload ) {
					if ( payload && payload.success && payload.data.label ) {
						applyUpdate( payload.data );
					}
					schedule();
				} )
				.catch( schedule );
		} else {
			schedule();
		}
	}

	onReady( function () {
		if ( ! window.msalsStorefront ) {
			return;
		}
		document.querySelectorAll( '.msals-storefront' ).forEach( initStorefront );
		document.querySelectorAll( '.msals-tracking' ).forEach( initTracking );
	} );
} )();
