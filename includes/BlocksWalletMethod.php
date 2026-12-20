<?php
/**
 * The wallet payment method in the Checkout block (WooCommerce Blocks). Only loaded from the
 * `woocommerce_blocks_payment_method_type_registration` hook, so the parent class always exists.
 *
 * Whether the method is offered for a given cart is still decided on the server by Gateway::is_available() (the Store
 * API lists only available gateways in the cart's `payment_methods`); the script only draws it.
 *
 * @package DrWallet
 */

namespace DrWallet;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

final class BlocksWalletMethod extends AbstractPaymentMethodType {

	/** @var string Gateway id. */
	protected $name = 'dr_wallet';

	public function initialize() {
		$s              = get_option( 'woocommerce_dr_wallet_settings', array() );
		$this->settings = is_array( $s ) ? $s : array();
	}

	public function is_active() {
		$enabled = isset( $this->settings['enabled'] ) ? $this->settings['enabled'] : 'yes'; // The gateway's own default.
		return 'yes' === $enabled && Features::enabled( 'wallet_payment' );
	}

	public function get_payment_method_script_handles() {
		wp_register_script( 'dr-wallet-blocks-method', plugins_url( 'assets/blocks-wallet-method.js', DR_WALLET_FILE ), array( 'wc-blocks-registry', 'wc-settings', 'wp-element' ), \DrWallet\Plugin::assetVersion( 'assets/blocks-wallet-method.js' ), true );
		return array( 'dr-wallet-blocks-method' );
	}

	public function get_payment_method_data() {
		$title = (string) $this->get_setting( 'title', '' );
		$desc  = (string) $this->get_setting( 'description', '' );
		return array(
			'title'       => '' !== $title ? $title : __( 'Wallet balance', 'dr-wallet' ),
			'description' => '' !== $desc ? $desc : __( 'Pay with your wallet balance.', 'dr-wallet' ),
			'supports'    => array( 'products' ),
		);
	}
}
