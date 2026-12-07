/* Dr Wallet: the wallet payment method in the Checkout block. Plain script, no build step. */
( function () {
	var wc = window.wc || {};
	var registry = wc.wcBlocksRegistry;
	var settings = wc.wcSettings;
	var element = window.wp && window.wp.element;
	if ( ! registry || ! settings || ! element ) {
		return;
	}
	var all = settings.getSetting( 'paymentMethodData', {} ) || {};
	var data = all.dr_wallet || {};
	var el = element.createElement;
	var title = data.title || '';
	var Content = function () {
		return el( 'div', null, data.description || '' );
	};
	registry.registerPaymentMethod( {
		name: 'dr_wallet',
		label: el( 'span', null, title ),
		ariaLabel: title,
		content: el( Content ),
		edit: el( Content ),
		canMakePayment: function () {
			return true; // The server lists the method only when the wallet covers the whole cart.
		},
		supports: { features: data.supports || [ 'products' ] },
	} );
} )();
