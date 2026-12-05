<?php
/**
 * Customer wallet top-up: My Account endpoint `dr-wallet-topup`, shown only when the top-up
 * feature is on AND the gate allows the current user. Submitting creates a pending WooCommerce
 * order with one fee line; when that order is paid/completed the wallet batch is credited
 * (source `topup`, key `order:{id}:topup`).
 *
 * The WooCommerce flow is NOT covered by unit tests (decisions live in TopupGate / SettingsValidator).
 *
 * @package DrWallet
 */

namespace DrWallet;

class Topup {

	const ENDPOINT = 'dr-wallet-topup';
	const META     = '_dr_wallet_topup';
	const ACTION   = 'dr_wallet_topup';
	const NONCE    = 'dr_wallet_topup_nonce';

	/** @var Ledger */
	private $ledger;

	public function __construct( Ledger $ledger ) {
		$this->ledger = $ledger;
	}

	public function register(): void {
		add_action( 'init', array( $this, 'add_endpoint' ) );
		add_filter( 'query_vars', array( $this, 'query_vars' ), 0 );
		add_filter( 'woocommerce_account_menu_items', array( $this, 'menu_item' ) );
		add_action( 'woocommerce_account_' . self::ENDPOINT . '_endpoint', array( $this, 'render' ) );
		add_action( 'template_redirect', array( $this, 'handle_submit' ) );
		add_action( 'woocommerce_payment_complete', array( $this, 'credit_for_order' ), 20, 1 );
		add_action( 'woocommerce_order_status_completed', array( $this, 'credit_for_order' ), 20, 1 );
	}

	public function add_endpoint(): void {
		add_rewrite_endpoint( self::ENDPOINT, EP_ROOT | EP_PAGES );
		if ( '1' !== get_option( 'dr_wallet_rewrite_flushed', '' ) ) {
			flush_rewrite_rules( false ); // Once, so the new endpoint resolves without visiting Permalinks.
			update_option( 'dr_wallet_rewrite_flushed', '1' );
		}
	}

	/** @param array $vars Query vars. */
	public function query_vars( $vars ) {
		$vars[] = self::ENDPOINT;
		return $vars;
	}

	public function allowed(): bool {
		return is_user_logged_in() && TopupGate::currentUserCan( get_current_user_id() );
	}

	/** @param array $items My Account menu. */
	public function menu_item( $items ) {
		if ( ! $this->allowed() ) {
			return $items;
		}
		$new = array();
		foreach ( $items as $k => $label ) {
			if ( 'customer-logout' === $k ) {
				$new[ self::ENDPOINT ] = __( 'Wallet top-up', 'dr-wallet' );
			}
			$new[ $k ] = $label;
		}
		if ( ! isset( $new[ self::ENDPOINT ] ) ) {
			$new[ self::ENDPOINT ] = __( 'Wallet top-up', 'dr-wallet' );
		}
		return $new;
	}

	public function render(): void {
		if ( ! $this->allowed() ) {
			echo '<p>' . esc_html__( 'Wallet top-up is not available for your account.', 'dr-wallet' ) . '</p>';
			return;
		}
		$max = Settings::topup_max();
		echo '<form method="post" class="dr-wallet-topup-form">';
		wp_nonce_field( self::ACTION, self::NONCE );
		echo '<input type="hidden" name="dr_wallet_topup_action" value="1" />';
		echo '<p class="form-row"><label for="dr_wallet_topup_currency">' . esc_html__( 'Currency', 'dr-wallet' ) . '</label> ';
		echo '<select name="currency" id="dr_wallet_topup_currency">';
		foreach ( Currency::all() as $c ) {
			echo '<option value="' . esc_attr( $c ) . '">' . esc_html( $c ) . '</option>';
		}
		echo '</select></p>';
		echo '<p class="form-row"><label for="dr_wallet_topup_amount">' . esc_html__( 'Amount', 'dr-wallet' ) . '</label> ';
		echo '<input type="text" inputmode="decimal" name="amount" id="dr_wallet_topup_amount" required /></p>';
		/* translators: %s: maximum top-up amount. */
		echo '<p class="description">' . esc_html( sprintf( __( 'Maximum per top-up: %s', 'dr-wallet' ), $max ) ) . '</p>';
		echo '<p><button type="submit" class="button">' . esc_html__( 'Continue to payment', 'dr-wallet' ) . '</button></p></form>';
	}

	/**
	 * Pure-ish validation of the submitted amount.
	 *
	 * @return array{amount:?Money,error:string}
	 */
	public static function validateAmount( string $raw, string $max ): array {
		$m = SettingsValidator::decimal( $raw );
		if ( null === $m || ! $m->isPositive() ) {
			return array( 'amount' => null, 'error' => 'invalid' );
		}
		if ( ! $m->equals( Money::fromDecimalString( $m->toDecimalString( 2 ) ) ) ) {
			return array( 'amount' => null, 'error' => 'invalid' ); // The order fee has 2 decimals; never round the credit.
		}
		$limit = SettingsValidator::decimal( $max );
		if ( null === $limit || $m->compare( $limit ) > 0 ) { // Unreadable maximum fails closed.

			return array( 'amount' => null, 'error' => 'too_large' );
		}
		return array( 'amount' => $m, 'error' => '' );
	}

	public function handle_submit(): void {
		if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) || empty( $_POST['dr_wallet_topup_action'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		if ( ! $this->allowed() ) { // Feature off or gate closed: refuse, create nothing.
			wc_add_notice( __( 'Wallet top-up is not available for your account.', 'dr-wallet' ), 'error' );
			return;
		}
		$nonce = isset( $_POST[ self::NONCE ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE ] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::ACTION ) ) {
			wc_add_notice( __( 'Security check failed, please try again.', 'dr-wallet' ), 'error' );
			return;
		}
		$currency = isset( $_POST['currency'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_POST['currency'] ) ) ) : '';
		$rawAmt   = isset( $_POST['amount'] ) ? sanitize_text_field( wp_unslash( $_POST['amount'] ) ) : '';
		$check    = self::validateAmount( $rawAmt, Settings::topup_max() );
		if ( ! Currency::isSupported( $currency ) || null === $check['amount'] ) {
			wc_add_notice(
				'too_large' === $check['error']
					/* translators: %s: maximum amount. */
					? sprintf( __( 'The amount exceeds the maximum of %s.', 'dr-wallet' ), Settings::topup_max() )
					: __( 'Enter a valid currency and an amount greater than zero.', 'dr-wallet' ),
				'error'
			);
			return;
		}
		try {
			$order = wc_create_order(
				array(
					'customer_id' => get_current_user_id(),
					'status'      => 'pending',
				)
			);
			if ( is_wp_error( $order ) ) {
				throw new \RuntimeException( $order->get_error_message() );
			}
			$order->set_currency( $currency );
			$fee = new \WC_Order_Item_Fee();
			$fee->set_name( 'شحن المحفظة / Wallet top-up' );
			$fee->set_amount( $check['amount']->toDecimalString( 2 ) );
			$fee->set_total( $check['amount']->toDecimalString( 2 ) );
			$fee->set_tax_status( 'none' );
			$order->add_item( $fee );
			$order->update_meta_data(
				self::META,
				array(
					'currency' => $currency,
					'amount'   => $check['amount']->toDecimalString( 2 ),
					'user_id'  => get_current_user_id(),
				)
			);
			$order->calculate_totals( false );
			$order->save();
			wp_safe_redirect( $order->get_checkout_payment_url() );
			exit;
		} catch ( \Throwable $e ) {
			error_log( 'Dr Wallet: top-up order failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			wc_add_notice( __( 'Could not start the top-up. Please try again.', 'dr-wallet' ), 'error' );
		}
	}

	/**
	 * Credit the wallet for a paid top-up order. Idempotent (key order:{id}:topup).
	 * A payment that already happened is credited even if the gate was closed in the meantime.
	 *
	 * @param int $orderId Order id.
	 */
	public function credit_for_order( $orderId ): void {
		$order = wc_get_order( $orderId );
		if ( ! $order ) {
			return;
		}
		$meta = $order->get_meta( self::META );
		if ( ! is_array( $meta ) || empty( $meta['amount'] ) || empty( $meta['currency'] ) ) {
			return;
		}
		try {
			$amount   = Money::fromDecimalString( (string) $meta['amount'] );
			$currency = Currency::normalize( (string) $meta['currency'] );
			$total    = Money::fromNumeric( (string) $order->get_total() );
			$userId   = (int) $order->get_user_id();
			if ( $userId <= 0 || (int) $meta['user_id'] !== $userId || ! $total->equals( $amount ) || strtoupper( (string) $order->get_currency() ) !== $currency ) {
				$order->add_order_note( __( 'Wallet top-up NOT credited: order data does not match the requested top-up. Review manually.', 'dr-wallet' ) );
				return;
			}
			$now = gmdate( 'Y-m-d H:i:s' );
			$this->ledger->credit(
				$userId,
				$currency,
				$amount,
				'topup',
				array(
					'idempotency_key' => 'order:' . (int) $orderId . ':topup',
					'expires_at'      => Expiry::expiresAt( $now, Settings::topup_expiry_days() ),
					'details'         => 'Wallet top-up for order #' . (int) $orderId,
					'order_id'        => (int) $orderId,
					'actor_id'        => $userId,
				)
			);
			if ( 'yes' !== $order->get_meta( '_dr_wallet_topup_credited' ) ) {
				$order->update_meta_data( '_dr_wallet_topup_credited', 'yes' );
				$order->add_order_note( __( 'Wallet credited for this top-up.', 'dr-wallet' ) );
				$order->save();
			}
		} catch ( \Throwable $e ) {
			error_log( 'Dr Wallet: top-up credit failed for order ' . (int) $orderId . ': ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			$order->add_order_note( __( 'Wallet top-up could NOT be credited automatically. Credit it manually.', 'dr-wallet' ) );
		}
	}
}
