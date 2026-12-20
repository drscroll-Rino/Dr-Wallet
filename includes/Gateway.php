<?php
/**
 * "Wallet balance" payment gateway: full payment from the wallet.
 * (Partial payment is the checkout toggle handled by Checkout; this gateway is
 * hidden while the toggle is on so the two paths never double-spend.)
 *
 * @package DrWallet
 */

namespace DrWallet;

class Gateway extends \WC_Payment_Gateway {

	public function __construct() {
		$this->id                 = 'dr_wallet';
		$this->has_fields         = false;
		$this->method_title       = __( 'Dr Wallet', 'dr-wallet' );
		$this->method_description = __( 'Let customers pay the whole order from their wallet balance.', 'dr-wallet' );
		$this->supports           = array( 'products' );

		$this->init_form_fields();
		$this->init_settings();

		$this->title       = $this->get_option( 'title' ) ? $this->get_option( 'title' ) : __( 'Wallet balance', 'dr-wallet' );
		$this->description = $this->get_option( 'description' ) ? $this->get_option( 'description' ) : __( 'Pay with your wallet balance.', 'dr-wallet' );
		// Feature flag wins over the gateway's own switch.
		$this->enabled = Features::enabled( 'wallet_payment' ) ? $this->get_option( 'enabled', 'yes' ) : 'no';

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'     => array(
				'title'   => __( 'Enable/Disable', 'dr-wallet' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable wallet payment', 'dr-wallet' ),
				'default' => 'yes',
			),
			'title'       => array(
				'title'   => __( 'Title', 'dr-wallet' ),
				'type'    => 'text',
				'default' => __( 'Wallet balance', 'dr-wallet' ),
			),
			'description' => array(
				'title'   => __( 'Description', 'dr-wallet' ),
				'type'    => 'textarea',
				'default' => __( 'Pay with your wallet balance.', 'dr-wallet' ),
			),
		);
	}

	/** Available only when the eligible wallet balance covers the whole cart. */
	public function is_available() {
		if ( ! parent::is_available() || ! Features::enabled( 'wallet_payment' ) || ! is_user_logged_in() ) {
			return false;
		}
		if ( WalletFreeze::isFrozen( get_current_user_id() ) ) {
			return false; // Frozen for review: the balance cannot pay.
		}
		if ( ! WC()->cart || ( WC()->session && WC()->session->get( Checkout::SESSION_FLAG ) ) ) {
			return false;
		}
		$currency = strtoupper( (string) get_woocommerce_currency() );
		if ( ! Currency::isSupported( $currency ) ) {
			return false;
		}
		$total = Money::fromNumeric( (string) WC()->cart->get_total( 'edit' ) );
		if ( ! $total->isPositive() ) {
			return false;
		}
		$lines = array();
		$sum   = Money::zero();
		foreach ( WC()->cart->get_cart() as $item ) {
			$amount = Money::fromNumeric( (string) ( isset( $item['line_total'] ) ? $item['line_total'] : 0 ) )->add( Money::fromNumeric( (string) ( isset( $item['line_tax'] ) ? $item['line_tax'] : 0 ) ) );
			if ( ! $amount->isPositive() ) {
				continue;
			}
			$lines[] = array(
				'product_id'   => (int) $item['product_id'],
				'variation_id' => (int) ( isset( $item['variation_id'] ) ? $item['variation_id'] : 0 ),
				'category_ids' => wc_get_product_term_ids( (int) $item['product_id'], 'product_cat' ),
				'amount'       => $amount,
			);
			$sum     = $sum->add( $amount );
		}
		$alloc = Plugin::checkout()->allocate( get_current_user_id(), $currency, $lines, Money::max( Money::zero(), $total->sub( $sum ) ), $total );
		return $alloc->total()->compare( $total ) >= 0;
	}

	/**
	 * A refused wallet payment. The classic checkout shows notices; the Checkout block (Store API) clears them and shows
	 * the message of an exception instead, so there the message is thrown.
	 *
	 * @throws \Exception In a Store API request.
	 */
	private function fail( string $message ): array {
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			throw new \Exception( $message ); // phpcs:ignore WordPress.Security.EscapeOutput -- shown escaped by the block.
		}
		wc_add_notice( $message, 'error' );
		return array( 'result' => 'failure', 'redirect' => '' );
	}

	public function process_payment( $order_id ) {
		$order    = wc_get_order( $order_id );
		$checkout = Plugin::checkout();
		if ( ! $order || $order->get_user_id() <= 0 || (int) $order->get_user_id() !== get_current_user_id() ) {
			return $this->fail( __( 'You must be logged in to pay with your wallet.', 'dr-wallet' ) );
		}
		if ( $order->get_meta( Topup::META ) ) {
			// A top-up paid from the wallet would turn scoped/expiring or other-currency balance into a fresh open batch.
			return $this->fail( __( 'A wallet top-up cannot be paid with the wallet.', 'dr-wallet' ) );
		}
		if ( '' !== (string) $order->get_meta( Checkout::META_ALLOC ) && ( 'yes' === $order->get_meta( Checkout::META_PARTIAL ) || 'yes' === $order->get_meta( Checkout::META_SPENT ) ) ) {
			// The order already has a wallet part (partial payment): a new allocation would replace it and that part would
			// never be debited. The rest is paid with another method.
			return $this->fail( __( 'Part of this order is already paid from your wallet. Pay the rest with another payment method.', 'dr-wallet' ) );
		}
		$currency = strtoupper( (string) $order->get_currency() );
		if ( ! Currency::isSupported( $currency ) ) {
			return $this->fail( __( 'Wallet payment is not available for this currency.', 'dr-wallet' ) );
		}
		$short = false;
		try {
			$total                 = Money::fromNumeric( (string) $order->get_total() );
			list( $lines, $extra ) = $checkout->lines_from_order( $order );
			$alloc                 = $checkout->allocate( (int) $order->get_user_id(), $currency, $lines, $extra, $total );
			$short                 = $alloc->total()->compare( $total ) < 0;
		} catch ( \Throwable $e ) {
			error_log( 'Dr Wallet: wallet allocation failed for order ' . (int) $order_id . ': ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			return $this->fail( __( 'The wallet payment could not be completed. Please try again.', 'dr-wallet' ) );
		}
		if ( $short ) {
			return $this->fail( __( 'Your eligible wallet balance is not enough for this order.', 'dr-wallet' ) );
		}
		try {
			$order->update_meta_data( Checkout::META_ALLOC, wp_json_encode( $alloc->toArray() ) );
			$order->save();
			$checkout->spend_now( $order );
		} catch ( \Throwable $e ) {
			error_log( 'Dr Wallet: gateway payment failed for order ' . (int) $order_id . ': ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			if ( 'yes' !== $order->get_meta( Checkout::META_SPENT ) ) {
				// Nothing was taken: a later payment by another method must not find a wallet part to debit.
				$order->delete_meta_data( Checkout::META_ALLOC );
				$order->save();
			}
			return $this->fail( __( 'The wallet payment could not be completed. Please try again.', 'dr-wallet' ) );
		}
		$order->payment_complete();
		WC()->cart->empty_cart();
		return array(
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		);
	}
}
