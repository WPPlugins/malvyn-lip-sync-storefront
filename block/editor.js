/**
 * Malvyn Lip Sync Storefront — block editor script.
 *
 * The block is dynamic: the front end is rendered on the server by
 * the same code that powers the [malvyn_sell_ai_lip_sync] shortcode. In the
 * editor we show a simple placeholder so the block is easy to find
 * and place.
 */
( function ( blocks, element ) {
	var el = element.createElement;

	blocks.registerBlockType( 'malvyn-sell-ai-lip-sync/storefront', {
		edit: function () {
			return el(
				'div',
				{
					className: 'msals-block-placeholder',
					style: {
						border: '1px dashed #3858e9',
						borderRadius: '4px',
						padding: '24px',
						textAlign: 'center',
						color: '#3858e9',
						background: '#f0f4ff'
					}
				},
				el( 'strong', null, 'Malvyn Lip Sync Storefront' ),
				el(
					'p',
					{ style: { margin: '8px 0 0' } },
					'Your storefront appears here on the published page: visitors add a video and an audio track, pay through your Stripe account, and track their finished lip sync on this page.'
				)
			);
		},
		save: function () {
			return null; // Dynamic block: rendered on the server.
		}
	} );
} )( window.wp.blocks, window.wp.element );
