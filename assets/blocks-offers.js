/* Dr Wallet: "One offer per order" in the Checkout block order summary. Plain script, no build step. */
( function () {
	var wc = window.wc || {};
	var checkout = wc.blocksCheckout;
	var wp = window.wp || {};
	if ( ! checkout || ! checkout.ExperimentalOrderMeta || ! checkout.extensionCartUpdate || ! wp.plugins || ! wp.element ) {
		return;
	}
	var el = wp.element.createElement;
	var group = function ( kind, title, list, pick ) {
		if ( ! list || list.length < 2 ) {
			return null;
		}
		return el(
			'fieldset',
			{ className: 'dr-wallet-offers__group', style: { border: 0, padding: 0, margin: '0 0 8px' } },
			el( 'legend', { style: { fontWeight: 600 } }, title ),
			list.map( function ( o ) {
				return el(
					'label',
					{ key: o.key, style: { display: 'block', cursor: 'pointer' } },
					el( 'input', {
						type: 'radio',
						name: 'dr-wallet-offer-' + kind,
						value: o.key,
						checked: o.key === pick,
						onChange: function () {
							var data = {};
							data[ kind ] = o.key;
							checkout.extensionCartUpdate( { namespace: 'dr-wallet-offers', data: data } );
						},
					} ),
					' ' + o.label + ': ' + o.price
				);
			} )
		);
	};
	var Offers = function ( props ) {
		var ext = props.extensions && props.extensions[ 'dr-wallet-offers' ];
		if ( ! ext ) {
			return null;
		}
		var d = group( 'discount', ext.discount_title, ext.discount, ext.discount_pick );
		var c = group( 'cashback', ext.cashback_title, ext.cashback, ext.cashback_pick );
		if ( ! d && ! c ) {
			return null;
		}
		return el( 'div', { className: 'dr-wallet-offers' }, d, c, el( 'p', { style: { fontSize: '0.85em', opacity: 0.8 } }, ext.note ) );
	};
	wp.plugins.registerPlugin( 'dr-wallet-offers', {
		render: function () {
			return el( checkout.ExperimentalOrderMeta, null, el( Offers, null ) );
		},
		scope: 'woocommerce-checkout',
	} );
} )();
