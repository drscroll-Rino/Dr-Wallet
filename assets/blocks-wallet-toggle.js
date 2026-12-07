/* Dr Wallet: "Use my wallet balance" in the Checkout block order summary. Plain script, no build step. */
( function () {
	var wc = window.wc || {};
	var checkout = wc.blocksCheckout;
	var wp = window.wp || {};
	if ( ! checkout || ! checkout.ExperimentalOrderMeta || ! checkout.extensionCartUpdate || ! wp.plugins || ! wp.element ) {
		return;
	}
	var el = wp.element.createElement;
	var Toggle = function ( props ) {
		var ext = props.extensions && props.extensions[ 'dr-wallet' ];
		if ( ! ext || ! ext.allowed || ! ext.label ) {
			return null;
		}
		var Box = checkout.CheckboxControl;
		var onChange = function ( checked ) {
			checkout.extensionCartUpdate( { namespace: 'dr-wallet', data: { use: !! checked } } );
		};
		return Box
			? el( Box, { className: 'dr-wallet-toggle', label: ext.label, checked: !! ext.use, onChange: onChange } )
			: el( 'label', { className: 'dr-wallet-toggle' }, el( 'input', { type: 'checkbox', checked: !! ext.use, onChange: function ( e ) { onChange( e.target.checked ); } } ), ' ', ext.label );
	};
	wp.plugins.registerPlugin( 'dr-wallet-toggle', {
		render: function () {
			// The slot clones its child with { extensions, cart, context }.
			return el( checkout.ExperimentalOrderMeta, null, el( Toggle, null ) );
		},
		scope: 'woocommerce-checkout',
	} );
} )();
