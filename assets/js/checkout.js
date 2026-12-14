/**
 * Registers Synqt with the Checkout block. Plain JS (no build step) using the
 * globals WooCommerce and WordPress already load on the checkout page.
 */
( function () {
	const { registerPaymentMethod } = window.wc.wcBlocksRegistry;
	const { getSetting } = window.wc.wcSettings;
	const { createElement } = window.wp.element;
	const { decodeEntities } = window.wp.htmlEntities;

	const settings = getSetting( 'synqt_data', {} );
	const title = decodeEntities( settings.title || 'Synqt' );
	const Description = () =>
		createElement( 'p', null, decodeEntities( settings.description || '' ) );

	const Label = () =>
		createElement(
			'span',
			{ style: { display: 'flex', alignItems: 'center', gap: '0.5em', width: '100%' } },
			title,
			settings.icon &&
				createElement( 'img', {
					src: settings.icon,
					alt: '',
					style: { height: '24px', width: 'auto', marginLeft: 'auto' },
				} )
		);

	registerPaymentMethod( {
		name: 'synqt',
		label: createElement( Label ),
		ariaLabel: title,
		content: createElement( Description ),
		edit: createElement( Description ),
		canMakePayment: () => true,
		supports: { features: settings.supports || [ 'products' ] },
	} );
} )();
