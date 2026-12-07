<?php
/**
 * WooCommerce glue: partial-payment toggle + fee, spend on payment, reversal on
 * cancel/refund, cashback on completion.
 *
 * The WooCommerce flow is NOT covered by unit tests; all money rules live in
 * Allocator/Ledger which are.
 *
 * @package DrWallet
 */

namespace DrWallet;

class Checkout {

	const SESSION_FLAG  = 'dr_wallet_use';
	const SESSION_ALLOC = 'dr_wallet_allocation';
	const META_ALLOC    = '_dr_wallet_allocation';
	const META_SPENT    = '_dr_wallet_spent';
	const META_REVERSED = '_dr_wallet_reversed';
	const FIELD         = 'dr_wallet_use';

	/** @var Ledger */
	private $ledger;
	/** @var BatchStore */
	private $store;

	public function __construct( Ledger $ledger, BatchStore $store ) {
		$this->ledger = $ledger;
		$this->store  = $store;
	}

	public function register(): void {
		add_action( 'woocommerce_review_order_before_payment', array( $this, 'render_toggle' ) );
		add_action( 'wp_footer', array( $this, 'print_js' ) );
		add_action( 'woocommerce_checkout_update_order_review', array( $this, 'capture_choice' ) );
		add_action( 'woocommerce_cart_calculate_fees', array( $this, 'apply_fee' ), 20 );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'attach_allocation' ), 10, 1 );
		// Checkout block (Store API): same allocation on the order, the toggle as a cart extension.
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( $this, 'attach_allocation' ), 10, 1 );
		add_action( 'init', array( $this, 'register_store_api' ), 20 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_block_toggle' ) );
		add_action( 'woocommerce_blocks_payment_method_type_registration', array( $this, 'register_block_method' ) );
		foreach ( array( 'processing', 'on-hold', 'completed' ) as $status ) {
			add_action( 'woocommerce_order_status_' . $status, array( $this, 'spend_for_order' ), 10, 1 );
		}
		foreach ( array( 'cancelled', 'refunded', 'failed' ) as $status ) {
			add_action( 'woocommerce_order_status_' . $status, array( $this, 'reverse_for_order' ), 10, 1 );
		}
		add_action( 'woocommerce_order_status_completed', array( $this, 'award_cashback' ), 20, 1 );
	}

	/* ---------------- cart / checkout ---------------- */

	/** Partial payment (the "use my balance" toggle and its fee): needs `wallet_payment` and `partial_payment`. */
	private function partial_allowed(): bool {
		return FeatureGate::partialPaymentAllowed( Features::all() );
	}

	/** Checkbox shown above the payment methods (inside the checkout form). */
	public function render_toggle(): void {
		if ( ! $this->partial_allowed() || ! is_user_logged_in() ) {
			return;
		}
		$balances = array();
		foreach ( $this->ledger->balances( get_current_user_id() ) as $cur => $money ) {
			if ( $money->isPositive() ) {
				$balances[] = $money->toDecimalString( 2 ) . ' ' . $cur;
			}
		}
		if ( empty( $balances ) ) {
			return;
		}
		$checked = WC()->session && WC()->session->get( self::SESSION_FLAG );
		echo '<p class="form-row dr-wallet-toggle"><label class="checkbox"><input type="checkbox" id="' . esc_attr( self::FIELD ) . '" name="' . esc_attr( self::FIELD ) . '" value="1" ' . checked( (bool) $checked, true, false ) . ' /> ';
		/* translators: %s: wallet balance list, e.g. "10.00 USD, 250.00 EGP". */
		echo esc_html( sprintf( __( 'Use my wallet balance (%s)', 'dr-wallet' ), implode( ', ', $balances ) ) ) . '</label></p>';
	}

	/** Re-calculate the cart when the checkbox changes (delegated, registered once). */
	public function print_js(): void {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || ! $this->partial_allowed() ) {
			return;
		}
		echo '<script>jQuery(function($){$(document.body).on("change","#' . esc_js( self::FIELD ) . '",function(){$(document.body).trigger("update_checkout");});});</script>';
	}

	/**
	 * Runs inside WC's update_order_review AJAX before totals are recalculated.
	 *
	 * @param string $post_data Serialised checkout form.
	 */
	public function capture_choice( $post_data ): void {
		if ( ! WC()->session ) {
			return;
		}
		if ( ! $this->partial_allowed() ) {
			WC()->session->set( self::SESSION_FLAG, 0 ); // Off: forget any earlier choice.
			return;
		}
		$data = array();
		parse_str( (string) $post_data, $data );
		WC()->session->set( self::SESSION_FLAG, ! empty( $data[ self::FIELD ] ) ? 1 : 0 );
	}

	/**
	 * Add the negative fee for the amount the wallet can cover.
	 * Taxes are not part of the base (fee is non-taxable): see README "Known limitations".
	 *
	 * @param \WC_Cart $cart Cart.
	 */
	public function apply_fee( $cart ): void {
		if ( WC()->session ) {
			WC()->session->set( self::SESSION_ALLOC, null );
		}
		if ( ( is_admin() && ! wp_doing_ajax() ) || ! WC()->session || ! WC()->session->get( self::SESSION_FLAG ) ) {
			return;
		}
		$userId = get_current_user_id();
		if ( $userId <= 0 || ! $this->partial_allowed() ) {
			return;
		}
		$currency = strtoupper( (string) get_woocommerce_currency() );
		if ( ! Currency::isSupported( $currency ) ) {
			return;
		}
		$lines = array();
		$lineTotal = Money::zero();
		foreach ( $cart->get_cart() as $item ) {
			$amount = Money::fromNumeric( (string) ( isset( $item['line_total'] ) ? $item['line_total'] : 0 ) );
			if ( ! $amount->isPositive() ) {
				continue;
			}
			$lines[]   = array(
				'product_id'   => (int) $item['product_id'],
				'variation_id' => (int) ( isset( $item['variation_id'] ) ? $item['variation_id'] : 0 ),
				'category_ids' => wc_get_product_term_ids( (int) $item['product_id'], 'product_cat' ),
				'amount'       => $amount,
			);
			$lineTotal = $lineTotal->add( $amount );
		}
		// $cart->get_fee_total() is stale inside this hook (it still holds the previous pass, including our own
		// negative fee), so sum the fees added so far in this pass instead.
		$fees = Money::zero();
		foreach ( $cart->fees_api()->get_fees() as $fee ) {
			$fees = $fees->add( Money::fromNumeric( (string) ( isset( $fee->amount ) ? $fee->amount : 0 ) ) );
		}
		$unassigned = Money::fromNumeric( (string) $cart->get_shipping_total() )->add( $fees );
		$total      = $lineTotal->add( $unassigned );
		if ( ! $total->isPositive() ) {
			return;
		}
		$alloc = $this->allocate( $userId, $currency, $lines, $unassigned, $total );
		if ( $alloc->isEmpty() || ! $alloc->total()->isPositive() ) {
			return;
		}
		$cart->add_fee( __( 'Wallet balance', 'dr-wallet' ), -1 * (float) $alloc->total()->toDecimalString( 2 ), false );
		WC()->session->set( self::SESSION_ALLOC, $alloc->toArray() );
	}

	/**
	 * Store the allocation on the order so the later debit is exact and retry-safe.
	 *
	 * @param \WC_Order $order Order being created.
	 */
	public function attach_allocation( $order ): void {
		if ( ! WC()->session ) {
			return;
		}
		$alloc = WC()->session->get( self::SESSION_ALLOC );
		if ( is_array( $alloc ) && ! empty( $alloc['lines'] ) && get_current_user_id() > 0 ) {
			$order->update_meta_data( self::META_ALLOC, wp_json_encode( $alloc ) );
		} elseif ( 'yes' !== $order->get_meta( self::META_SPENT ) ) {
			// A reused order (resumed / Checkout block draft) must not keep an allocation the cart no longer has.
			$order->delete_meta_data( self::META_ALLOC );
		}
	}

	/* ---------------- Checkout block (Store API) ---------------- */

	/** Wallet info on the Store API cart, and the toggle as an extension update (`extensionCartUpdate`, namespace dr-wallet). */
	public function register_store_api(): void {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) || ! function_exists( 'woocommerce_store_api_register_update_callback' ) ) {
			return;
		}
		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => 'cart',
				'namespace'       => 'dr-wallet',
				'data_callback'   => array( $this, 'store_api_cart_data' ),
				'schema_callback' => array( $this, 'store_api_cart_schema' ),
				'schema_type'     => ARRAY_A,
			)
		);
		woocommerce_store_api_register_update_callback(
			array(
				'namespace' => 'dr-wallet',
				'callback'  => array( $this, 'store_api_update' ),
			)
		);
	}

	/** @return array{allowed:bool,use:bool,label:string} */
	public function store_api_cart_data(): array {
		$out = array( 'allowed' => false, 'use' => false, 'label' => '' );
		if ( ! $this->partial_allowed() || ! is_user_logged_in() ) {
			return $out;
		}
		$balances = array();
		foreach ( $this->ledger->balances( get_current_user_id() ) as $cur => $money ) {
			if ( $money->isPositive() ) {
				$balances[] = $money->toDecimalString( 2 ) . ' ' . $cur;
			}
		}
		if ( empty( $balances ) ) {
			return $out;
		}
		/* translators: %s: wallet balance list, e.g. "10.00 USD, 250.00 EGP". */
		$out['label']   = sprintf( __( 'Use my wallet balance (%s)', 'dr-wallet' ), implode( ', ', $balances ) );
		$out['allowed'] = true;
		$out['use']     = WC()->session && (bool) WC()->session->get( self::SESSION_FLAG );
		return $out;
	}

	public function store_api_cart_schema(): array {
		return array(
			'allowed' => array( 'type' => 'boolean', 'context' => array( 'view', 'edit' ), 'readonly' => true ),
			'use'     => array( 'type' => 'boolean', 'context' => array( 'view', 'edit' ), 'readonly' => true ),
			'label'   => array( 'type' => 'string', 'context' => array( 'view', 'edit' ), 'readonly' => true ),
		);
	}

	/** @param array $data { use: bool } from the block. The cart is recalculated by the Store API afterwards. */
	public function store_api_update( $data ): void {
		if ( ! WC()->session ) {
			return;
		}
		$use = $this->partial_allowed() && is_user_logged_in() && is_array( $data ) && ! empty( $data['use'] );
		WC()->session->set( self::SESSION_FLAG, $use ? 1 : 0 );
	}

	/** The toggle script on the checkout page; it only draws something inside the Checkout block. */
	public function enqueue_block_toggle(): void {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || ! $this->partial_allowed() || ! is_user_logged_in() ) {
			return;
		}
		if ( function_exists( 'has_block' ) && function_exists( 'wc_get_page_id' ) && ! has_block( 'woocommerce/checkout', (int) wc_get_page_id( 'checkout' ) ) ) {
			return; // Classic checkout page: the classic toggle is already there.
		}
		wp_enqueue_script( 'dr-wallet-blocks-toggle', plugins_url( 'assets/blocks-wallet-toggle.js', DR_WALLET_FILE ), array( 'wc-blocks-checkout', 'wp-plugins', 'wp-element' ), DR_WALLET_VERSION, true );
	}

	/** @param object $registry Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry. */
	public function register_block_method( $registry ): void {
		if ( is_object( $registry ) && method_exists( $registry, 'register' ) && class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
			$registry->register( new BlocksWalletMethod() );
		}
	}

	/**
	 * Allocate the user's wallet to an order-like set of lines.
	 *
	 * @param array[] $lines      Line definitions (see LineItems).
	 * @param Money   $unassigned Non-product amount.
	 * @param Money   $total      Maximum to cover.
	 */
	public function allocate( int $userId, string $currency, array $lines, Money $unassigned, Money $total ): Allocation {
		$now       = $this->ledger->now();
		$batches   = $this->store->activeBatches( $userId, null, $now );
		$allocator = new Allocator( Settings::converter() );
		return $allocator->allocate( $batches, $currency, $total, new LineItems( $lines, $unassigned ), $now );
	}

	/**
	 * Lines/unassigned for a placed order (used by the full-payment gateway).
	 *
	 * @param \WC_Order $order Order.
	 * @return array{0:array[],1:Money}
	 */
	public function lines_from_order( $order ): array {
		$lines  = array();
		$sum    = Money::zero();
		foreach ( $order->get_items() as $item ) {
			$amount = Money::fromNumeric( (string) $item->get_total() )->add( Money::fromNumeric( (string) $item->get_total_tax() ) );
			if ( ! $amount->isPositive() ) {
				continue;
			}
			$lines[] = array(
				'product_id'   => (int) $item->get_product_id(),
				'variation_id' => (int) $item->get_variation_id(),
				'category_ids' => wc_get_product_term_ids( (int) $item->get_product_id(), 'product_cat' ),
				'amount'       => $amount,
			);
			$sum     = $sum->add( $amount );
		}
		$total = Money::fromNumeric( (string) $order->get_total() );
		return array( $lines, Money::max( Money::zero(), $total->sub( $sum ) ) );
	}

	/* ---------------- order lifecycle ---------------- */

	/** @param int $orderId Order id. */
	public function spend_for_order( $orderId ): void {
		$order = wc_get_order( $orderId );
		if ( ! $order || '' === (string) $order->get_meta( self::META_ALLOC ) ) {
			return;
		}
		if ( 'yes' === $order->get_meta( self::META_SPENT ) ) {
			if ( 'yes' === $order->get_meta( self::META_REVERSED ) ) {
				// Re-opened after the wallet part was returned: the key order:{id}:spend is used, so it cannot be re-debited automatically.
				$order->add_order_note( __( 'Wallet amount of this order was already returned to the customer. Deduct it manually before shipping.', 'dr-wallet' ) );
			}
			return;
		}
		try {
			$this->spend_now( $order );
			$order->add_order_note( __( 'Wallet balance deducted for this order.', 'dr-wallet' ) );
		} catch ( \Throwable $e ) {
			error_log( 'Dr Wallet: spend failed for order ' . (int) $orderId . ': ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			$note = __( 'Wallet deduction FAILED - check the customer wallet before shipping.', 'dr-wallet' );
			if ( 'on-hold' !== $order->get_status() ) {
				$order->update_status( 'on-hold', $note );
			} else {
				$order->add_order_note( $note );
			}
		}
	}

	/**
	 * Debit the stored allocation (idempotent: key order:{id}:spend). Throws on failure.
	 *
	 * @param \WC_Order $order Order.
	 */
	public function spend_now( $order ): void {
		$alloc = json_decode( (string) $order->get_meta( self::META_ALLOC ), true );
		if ( ! is_array( $alloc ) ) {
			throw new InvalidOperation( 'Order has no wallet allocation.' );
		}
		$this->ledger->spendForOrder( $order, $alloc );
		$order->update_meta_data( self::META_SPENT, 'yes' );
		$order->save();
	}

	/** Give back what the order took from the wallet (idempotent per order and amount). */
	public function reverse_for_order( $orderId ): void {
		$order = wc_get_order( $orderId );
		if ( ! $order || 'yes' !== $order->get_meta( self::META_SPENT ) || 'yes' === $order->get_meta( self::META_REVERSED ) ) {
			return;
		}
		$alloc = json_decode( (string) $order->get_meta( self::META_ALLOC ), true );
		if ( ! is_array( $alloc ) ) {
			return;
		}
		try {
			$perCurrency = array();
			foreach ( Allocation::fromArray( $alloc )->lines() as $line ) {
				$c                 = $line['currency'];
				$perCurrency[ $c ] = isset( $perCurrency[ $c ] ) ? $perCurrency[ $c ]->add( $line['batch_amount'] ) : $line['batch_amount'];
			}
			foreach ( $perCurrency as $currency => $amount ) {
				$this->ledger->refundToWallet( $order, $amount, $currency );
			}
			$order->update_meta_data( self::META_REVERSED, 'yes' );
			$order->save();
			$order->add_order_note( __( 'Wallet balance returned to the customer.', 'dr-wallet' ) );
		} catch ( \Throwable $e ) {
			error_log( 'Dr Wallet: reversal failed for order ' . (int) $orderId . ': ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			$order->add_order_note( __( 'Wallet refund could NOT be issued automatically (refunds disabled or error). Credit it manually.', 'dr-wallet' ) );
		}
	}

	/**
	 * May this order earn cashback at all? Only an order of a registered customer who paid for it: not a wallet
	 * top-up (loading the wallet earns nothing) and not a gift RECIPIENT order (the buyer paid, on the buyer's own
	 * order, and earns the cashback there).
	 *
	 * @param object $order Needs get_user_id() and get_meta().
	 */
	public static function earnsCashback( $order ): bool {
		if ( (int) $order->get_user_id() <= 0 || $order->get_meta( Topup::META ) ) {
			return false;
		}
		return ! Codes\BuyAsGift::isRecipientOrder( $order );
	}

	/**
	 * Cashback on completion, once per order. The base excludes anything paid from
	 * the wallet: partial payments are already excluded from the order total (negative fee);
	 * full wallet payments (gateway dr_wallet) are subtracted here.
	 */
	public function award_cashback( $orderId ): void {
		if ( ! Features::enabled( 'cashback' ) ) {
			return;
		}
		$order = wc_get_order( $orderId );
		if ( ! $order || ! self::earnsCashback( $order ) ) {
			return;
		}
		$currency = strtoupper( (string) $order->get_currency() );
		if ( ! Currency::isSupported( $currency ) ) {
			return;
		}
		$base = Money::fromNumeric( (string) $order->get_total() );
		if ( 'dr_wallet' === $order->get_payment_method() ) {
			$base = Money::zero();
		}
		$cfg    = Settings::cashback();
		$amount = Cashback::compute( $base, $cfg['type'], $cfg['value'], $cfg['max'] );
		if ( ! $amount->isPositive() ) {
			return;
		}
		try {
			$this->ledger->cashback( $order, $amount, $currency, $cfg['expiry_days'] );
		} catch ( \Throwable $e ) {
			error_log( 'Dr Wallet: cashback failed for order ' . (int) $orderId . ': ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}
	}
}
