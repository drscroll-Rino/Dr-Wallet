/* Dr Wallet: tell the server which payment method is chosen in the Checkout block, so discount rules that depend on
   the payment method show the right total before the order is placed. Plain script, no build step. */
( function () {
	var wc = window.wc || {};
	var wp = window.wp || {};
	var checkout = wc.blocksCheckout;
	if ( ! checkout || ! checkout.extensionCartUpdate || ! wp.data || ! wp.data.subscribe ) {
		return;
	}
	var last = null;
	var timer = null;
	wp.data.subscribe( function () {
		var store = wp.data.select( 'wc/store/payment' );
		if ( ! store || ! store.getActivePaymentMethod ) {
			return;
		}
		var method = store.getActivePaymentMethod();
		if ( ! method || method === last ) {
			return;
		}
		last = method;
		clearTimeout( timer );
		timer = setTimeout( function () {
			checkout.extensionCartUpdate( { namespace: 'dr-wallet-payment', data: { method: method } } );
		}, 150 );
	} );
} )();
