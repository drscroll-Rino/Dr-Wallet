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
		add_action( 'woocommerce_order_status_processing', array( $this, 'credit_on_processing' ), 20, 1 );
		add_filter( 'woocommerce_available_payment_gateways', array( $this, 'filter_gateways' ), 90, 1 );
		add_filter( 'woocommerce_coupon_is_valid', array( $this, 'guard_coupon' ), 10, 3 );
	}

	/**
	 * Offer only the allowed gateways on a top-up order's payment page (and only there: the filter does nothing
	 * unless the order being paid carries the top-up meta). Empty allow-list = no gateway at all.
	 *
	 * @param array $gateways id => gateway.
	 */
	public function filter_gateways( $gateways ) {
		if ( ! is_array( $gateways ) || is_admin() && ! wp_doing_ajax() ) {
			return $gateways;
		}
		$orderId = absint( get_query_var( 'order-pay' ) );
		if ( $orderId <= 0 ) {
			return $gateways;
		}
		$order = wc_get_order( $orderId );
		if ( ! $order || ! $order->get_meta( self::META ) ) {
			return $gateways;
		}
		$keep = TopupPolicy::gateways( array_map( 'strval', array_keys( $gateways ) ), Settings::topup_gateways() );
		return array_intersect_key( $gateways, array_flip( $keep ) );
	}

	/** True when the cart holds a top-up line (item data `dr_wallet_topup`). Top-ups normally use their own order, not the cart. */
	public static function cartHoldsTopup( $cart ): bool {
		if ( ! is_object( $cart ) || ! method_exists( $cart, 'get_cart' ) ) {
			return false;
		}
		foreach ( (array) $cart->get_cart() as $item ) {
			if ( is_array( $item ) && ! empty( $item['dr_wallet_topup'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Refuse WooCommerce coupons on a top-up (cart holding one, or the top-up order being paid) unless allowed.
	 *
	 * @param bool           $valid     Current validity.
	 * @param \WC_Coupon     $coupon    Coupon.
	 * @param \WC_Discounts  $discounts Discounts object (cart or order).
	 * @throws \Exception With the customer message when refused.
	 */
	public function guard_coupon( $valid, $coupon = null, $discounts = null ) {
		if ( ! $valid || 'ok' === TopupPolicy::coupon( Settings::topup_allow_coupons() ) ) {
			return $valid;
		}
		$object = is_object( $discounts ) && method_exists( $discounts, 'get_object' ) ? $discounts->get_object() : null;
		$isTop  = ( is_object( $object ) && method_exists( $object, 'get_meta' ) && $object->get_meta( self::META ) )
			|| ( is_object( $object ) && self::cartHoldsTopup( $object ) );
		if ( $isTop ) {
			throw new \Exception( esc_html__( 'Coupons cannot be used on a wallet top-up.', 'dr-wallet' ), 100 );
		}
		return $valid;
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
		$min = Settings::topup_min();
		if ( empty( Settings::topup_gateways() ) ) {
			echo '<p>' . esc_html__( 'Wallet top-up is not available right now: no payment method is enabled for it.', 'dr-wallet' ) . '</p>';
			return;
		}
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
		/* translators: 1: minimum top-up amount, 2: maximum top-up amount. */
		echo '<p class="description">' . esc_html( sprintf( __( 'Minimum per top-up: %1$s. Maximum per top-up: %2$s.', 'dr-wallet' ), $min, $max ) ) . '</p>';
		$fee = Settings::topup_fee();
		if ( $fee['enabled'] ) {
			echo '<p class="description">' . esc_html__( 'A gateway charge is added to the amount you pay. Your wallet is credited with the amount you enter.', 'dr-wallet' ) . '</p>';
		}
		echo '<p><button type="submit" class="button">' . esc_html__( 'Continue to payment', 'dr-wallet' ) . '</button></p></form>';
	}

	/**
	 * Validation of the submitted amount (see TopupPolicy::amount).
	 *
	 * @return array{amount:?Money,error:string}
	 */
	public static function validateAmount( string $raw, string $max, string $min = '0' ): array {
		return TopupPolicy::amount( $raw, $min, $max );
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
		if ( empty( Settings::topup_gateways() ) ) { // Nothing could pay the order: do not create it.
			wc_add_notice( __( 'Wallet top-up is not available right now: no payment method is enabled for it.', 'dr-wallet' ), 'error' );
			return;
		}
		$check = self::validateAmount( $rawAmt, Settings::topup_max(), Settings::topup_min() );
		if ( ! Currency::isSupported( $currency ) || null === $check['amount'] ) {
			if ( 'too_large' === $check['error'] ) {
				/* translators: %s: maximum amount. */
				$msg = sprintf( __( 'The amount exceeds the maximum of %s.', 'dr-wallet' ), Settings::topup_max() );
			} elseif ( 'too_small' === $check['error'] ) {
				/* translators: %s: minimum amount. */
				$msg = sprintf( __( 'The amount is below the minimum of %s.', 'dr-wallet' ), Settings::topup_min() );
			} else {
				$msg = __( 'Enter a valid currency and an amount greater than zero.', 'dr-wallet' );
			}
			wc_add_notice( $msg, 'error' );
			return;
		}
		$feeCfg = Settings::topup_fee();
		$fee    = $feeCfg['enabled'] ? TopupFees::compute( $check['amount'], $feeCfg['percent'], $feeCfg['fixed'] ) : Money::zero();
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
			$feeLine = new \WC_Order_Item_Fee();
			$feeLine->set_name( 'شحن المحفظة / Wallet top-up' );
			$feeLine->set_amount( $check['amount']->toDecimalString( 2 ) );
			$feeLine->set_total( $check['amount']->toDecimalString( 2 ) );
			$feeLine->set_tax_status( 'none' );
			$order->add_item( $feeLine );
			if ( $fee->isPositive() ) {
				$charge = new \WC_Order_Item_Fee();
				$charge->set_name( __( 'Gateway charge', 'dr-wallet' ) );
				$charge->set_amount( $fee->toDecimalString( 2 ) );
				$charge->set_total( $fee->toDecimalString( 2 ) );
				$charge->set_tax_status( 'none' );
				$order->add_item( $charge );
			}
			$order->update_meta_data(
				self::META,
				array(
					'currency' => $currency,
					'amount'   => $check['amount']->toDecimalString( 2 ),
					'fee'      => $fee->toDecimalString( 2 ),
					'coupons'  => Settings::topup_allow_coupons() ? 1 : 0,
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

	/** Offline gateways (nothing collected online). Filter `dr_wallet_offline_gateways`. */
	public static function offlineGateways(): array {
		return TopupPolicy::idList( apply_filters( 'dr_wallet_offline_gateways', TopupPolicy::OFFLINE ), TopupPolicy::OFFLINE );
	}

	/** Gateways whose `processing` status means an admin confirmed the money. Filter `dr_wallet_topup_processing_gateways`. */
	public static function processingGateways(): array {
		return TopupPolicy::idList( apply_filters( 'dr_wallet_topup_processing_gateways', TopupPolicy::PROCESSING_CONFIRMS ), TopupPolicy::PROCESSING_CONFIRMS );
	}

	/**
	 * `woocommerce_order_status_processing`: credits only where processing means "money confirmed by an admin"
	 * (bacs, cheque). Cash on delivery and online gateways are credited at payment_complete / completed.
	 *
	 * @param int $orderId Order id.
	 */
	public function credit_on_processing( $orderId ): void {
		$order = wc_get_order( $orderId );
		if ( $order && TopupPolicy::creditsAt( (string) $order->get_payment_method(), 'processing', self::processingGateways() ) ) {
			$this->credit_for_order( $orderId );
		}
	}

	/**
	 * Credit the wallet for a paid top-up order. Idempotent (key order:{id}:topup).
	 * A payment that already happened is credited even if the gate was closed in the meantime.
	 * The credit is the amount the customer ENTERED: a gateway charge is not credited, a coupon discount is not deducted.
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
			$fee      = Money::fromDecimalString( isset( $meta['fee'] ) ? (string) $meta['fee'] : '0' );
			$currency = Currency::normalize( (string) $meta['currency'] );
			$total    = Money::fromNumeric( (string) $order->get_total() );
			$userId   = (int) $order->get_user_id();
			// A lower total is accepted only when coupons were allowed AND the order really carries a coupon
			// (an order edited down by hand, or a partial payment, is never credited the full amount).
			$coupons  = ! empty( $meta['coupons'] ) && method_exists( $order, 'get_coupon_codes' ) && ! empty( $order->get_coupon_codes() );
			if ( $userId <= 0 || (int) $meta['user_id'] !== $userId || 'ok' !== TopupPolicy::totalCheck( $amount, $fee, $total, $coupons ) || strtoupper( (string) $order->get_currency() ) !== $currency ) {
				$order->add_order_note( __( 'Wallet top-up NOT credited: order data does not match the requested top-up. Review manually.', 'dr-wallet' ) );
				return;
			}
			$amount = TopupPolicy::creditAmount( $amount, $total );
			$now    = gmdate( 'Y-m-d H:i:s' );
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
