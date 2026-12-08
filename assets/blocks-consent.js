/* Dr Wallet: "no refund once paid" consent in the Checkout block order summary. Plain script, no build step.
   The server refuses the order until the box is ticked; this only draws the box and reports the choice. */
( function () {
	var wc = window.wc || {};
	var checkout = wc.blocksCheckout;
	var wp = window.wp || {};
	if ( ! checkout || ! checkout.ExperimentalOrderMeta || ! checkout.extensionCartUpdate || ! wp.plugins || ! wp.element ) {
		return;
	}
	var el = wp.element.createElement;
	var Consent = function ( props ) {
		var ext = props.extensions && props.extensions[ 'dr-wallet-consent' ];
		if ( ! ext || ! ext.required || ! ext.label ) {
			return null;
		}
		var onChange = function ( checked ) {
			checkout.extensionCartUpdate( { namespace: 'dr-wallet-consent', data: { accepted: !! checked } } );
		};
		var Box = checkout.CheckboxControl;
		return Box
			? el( Box, { className: 'dr-wallet-no-refund', label: ext.label, checked: !! ext.accepted, onChange: onChange } )
			: el( 'label', { className: 'dr-wallet-no-refund' }, el( 'input', { type: 'checkbox', checked: !! ext.accepted, onChange: function ( e ) { onChange( e.target.checked ); } } ), ' ', ext.label );
	};
	wp.plugins.registerPlugin( 'dr-wallet-consent', {
		render: function () {
			return el( checkout.ExperimentalOrderMeta, null, el( Consent, null ) );
		},
		scope: 'woocommerce-checkout',
	} );
} )();
