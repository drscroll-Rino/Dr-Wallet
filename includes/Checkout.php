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
	const META_ATTEMPT  = '_dr_wallet_spend_attempt'; // Bumped after the wallet part was returned: the next payment debits again.
	const META_REVERSE_PLAN = '_dr_wallet_reverse_plan'; // The split of a reversal in progress (restore to batch / refund), reused on a retry.
	const FIELD         = 'dr_wallet_use';
	const FEE_ID        = 'dr-wallet-balance';
	const META_PARTIAL  = '_dr_wallet_partial';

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
		add_filter( 'woocommerce_cart_totals_get_fees_from_cart_taxes', array( $this, 'untax_wallet_fee' ), 10, 2 );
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
		foreach ( array( 'refunded', 'cancelled' ) as $status ) {
			add_action( 'woocommerce_order_status_' . $status, array( $this, 'note_kept_credit' ), 30, 1 );
		}
	}

	/* ---------------- cart / checkout ---------------- */

	/** Partial payment (the "use my balance" toggle and its fee): needs `wallet_payment` and `partial_payment`. */
	private function partial_allowed(): bool {
		return FeatureGate::partialPaymentAllowed( Features::all() ) && ! WalletFreeze::isFrozen( get_current_user_id() );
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
		// Own fee id, so its tax can be removed below: WooCommerce splits a tax onto every negative fee (a discount), but
		// paying with the wallet is a payment, not a discount, and must not lower the tax due.
		$cart->fees_api()->add_fee(
			array(
				'id'      => self::FEE_ID,
				'name'    => __( 'Wallet balance', 'dr-wallet' ),
				'amount'  => -1 * (float) $alloc->total()->toDecimalString( 2 ),
				'taxable' => false,
			)
		);
		WC()->session->set( self::SESSION_ALLOC, $alloc->toArray() );
	}

	/**
	 * `woocommerce_cart_totals_get_fees_from_cart_taxes` (WC_Cart_Totals::get_fees_from_cart): no tax on the wallet fee.
	 *
	 * @param array  $taxes Taxes WooCommerce computed for the fee.
	 * @param object $fee   Fee wrapper (->object is the fee as added).
	 */
	public function untax_wallet_fee( $taxes, $fee = null ) {
		return ( is_object( $fee ) && isset( $fee->object->id ) && self::FEE_ID === $fee->object->id ) ? array() : $taxes;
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
			$order->update_meta_data( self::META_PARTIAL, 'yes' ); // The wallet pays part of it as a discount line.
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
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_wc_endpoint_url( 'order-pay' ) || is_wc_endpoint_url( 'order-received' ) || ! $this->partial_allowed() || ! is_user_logged_in() ) {
			return;
		}
		// Not gated on has_block(): block themes place the Checkout block in a template, not in the page content. On a
		// classic checkout page the script loads but draws nothing (no checkout plugin area there).
		wp_enqueue_script( 'dr-wallet-blocks-toggle', plugins_url( 'assets/blocks-wallet-toggle.js', DR_WALLET_FILE ), array( 'wc-blocks-checkout', 'wp-plugins', 'wp-element' ), \DrWallet\Plugin::assetVersion( 'assets/blocks-wallet-toggle.js' ), true );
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
		if ( 'yes' !== $order->get_meta( self::META_SPENT ) && ! $this->wallet_pays( $order ) ) {
			// Started as a wallet payment that did not go through, then paid another way: the wallet takes nothing.
			$order->delete_meta_data( self::META_ALLOC );
			$order->save();
			return;
		}
		if ( 'yes' === $order->get_meta( self::META_SPENT ) ) {
			if ( 'yes' === $order->get_meta( self::META_REVERSED ) ) {
				// Returned before this version tracked payment attempts: it cannot be re-debited automatically.
				$order->add_order_note( __( 'Wallet amount of this order was already returned to the customer. Deduct it manually before shipping.', 'dr-wallet' ) );
			}
			return; // Already debited for this payment attempt.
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
	 * Whether the wallet pays this order: the wallet payment method, or a wallet discount line (partial payment). An order
	 * placed before the partial marker existed counts when it has a negative fee line.
	 *
	 * @param \WC_Order $order Order.
	 */
	private function wallet_pays( $order ): bool {
		if ( 'dr_wallet' === (string) $order->get_payment_method() || 'yes' === $order->get_meta( self::META_PARTIAL ) ) {
			return true;
		}
		foreach ( $order->get_items( 'fee' ) as $fee ) {
			if ( (float) $fee->get_total() < 0 ) {
				return true;
			}
		}
		return false;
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
		$attempt = (int) $order->get_meta( self::META_ATTEMPT );
		if ( $attempt > 0 && (int) $order->get_meta( '_dr_wallet_alloc_attempt' ) !== $attempt ) {
			// Paid again after the wallet part was returned: the returned money sits in new batches, so the same amount is
			// allocated again from the wallet as it is now (never more than the order's original wallet part).
			$alloc = $this->reallocate( $order, $alloc );
			$order->update_meta_data( '_dr_wallet_alloc_attempt', $attempt ); // Saved BEFORE the debit: a replay reuses it.
			$order->save();
		}
		$opts = $attempt > 0 ? array( 'idempotency_key' => 'order:' . (int) $order->get_id() . ':spend:a' . $attempt ) : array();
		try {
			try {
				$this->ledger->spendForOrder( $order, $alloc, $opts );
			} catch ( InsufficientBalance $first ) {
				if ( $attempt > 0 ) {
					throw $first;
				}
				// The stored split went stale before payment (a batch spent by another order, expired, or debited by an
				// admin): the same amount is taken from the wallet as it is now, or the order stays on hold.
				$alloc = $this->reallocate( $order, $alloc );
				$order->save();
				$this->ledger->spendForOrder( $order, $alloc, $opts );
			}
		} catch ( \Throwable $e ) {
			if ( $attempt > 0 && '' !== (string) $order->get_meta( '_dr_wallet_alloc_attempt' ) ) {
				// Nothing was debited: the next try allocates again from the wallet as it is then (a frozen wallet, a
				// batch spent meanwhile...). The idempotency key still prevents a second debit.
				$order->delete_meta_data( '_dr_wallet_alloc_attempt' );
				$order->save();
			}
			throw $e;
		}
		$order->update_meta_data( self::META_SPENT, 'yes' );
		$order->save();
	}

	/**
	 * A new split of the order's wallet part from the wallet as it is now, never more than the original part; stored on
	 * the order (not saved). Throws when the wallet no longer covers it.
	 *
	 * @param \WC_Order $order Order.
	 */
	private function reallocate( $order, array $alloc ): array {
		$orig          = Allocation::fromArray( $alloc );
		list( $lines ) = $this->lines_from_order( $order );
		$items         = Money::zero();
		foreach ( $lines as $l ) {
			$items = $items->add( $l['amount'] );
		}
		// Non-product part the wallet may pay (shipping, other fees): the order total without the wallet part, minus items.
		$base  = 'dr_wallet' === (string) $order->get_payment_method() && 'yes' !== $order->get_meta( self::META_PARTIAL ) ? Money::fromNumeric( (string) $order->get_total() ) : Money::fromNumeric( (string) $order->get_total() )->add( $orig->total() );
		$extra = Money::max( Money::zero(), $base->sub( $items ) );
		$fresh = $this->allocate( (int) $order->get_user_id(), $orig->orderCurrency(), $lines, $extra, $orig->total() );
		if ( $fresh->total()->compare( $orig->total() ) < 0 ) {
			throw new InsufficientBalance( 'The wallet no longer covers the wallet part of this order.' );
		}
		$out = $fresh->toArray();
		$order->update_meta_data( self::META_ALLOC, wp_json_encode( $out ) );
		return $out;
	}

	/** @param Money $m Amount. */
	public static function decimal( Money $m ): string {
		return $m->toDecimalString();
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
		if ( 'yes' === $order->get_meta( Codes\OrderGift::META_MOVED ) && 'yes' !== $order->get_meta( '_dr_wallet_moved_noted' ) ) {
			// The order now belongs to someone else (sent as a gift): the wallet money is never returned to the new owner
			// automatically. Refunds of such orders are made by hand.
			$order->update_meta_data( '_dr_wallet_moved_noted', 'yes' );
			$order->save();
			$order->add_order_note( __( 'Wallet part NOT returned automatically: this order was sent as a gift to another account. Refund it by hand if needed.', 'dr-wallet' ) );
			return;
		}
		if ( 'yes' === $order->get_meta( Codes\OrderGift::META_MOVED ) ) {
			return;
		}
		try {
			$attempt = (int) $order->get_meta( self::META_ATTEMPT );
			$plan    = json_decode( (string) $order->get_meta( self::META_REVERSE_PLAN ), true );
			if ( is_array( $plan ) && isset( $plan['attempt'], $plan['restore'], $plan['refund'] ) && (int) $plan['attempt'] === $attempt ) {
				// A retry of a reversal that failed half way: the same split as the first try (its keys are already used).
				$restore     = array_map( array( Money::class, 'fromDecimalString' ), (array) $plan['restore'] );
				$perCurrency = array_map( array( Money::class, 'fromDecimalString' ), (array) $plan['refund'] );
			} else {
				$perCurrency = array();
				$restore     = array(); // batch id => Money: cashback that goes back to its own batch (source, reference, expiry kept).
				$keep        = $this->ledger->restoredSources();
				foreach ( Allocation::fromArray( $alloc )->lines() as $line ) {
					$batch = $this->ledger->batch( (int) $line['batch_id'] );
					// Purchase-only cashback, and any credit with an expiry date or limited to some products, goes back to
					// its own batch: returned as open money it would lose its date or its limit.
					if ( null !== $batch && ( in_array( (string) $batch['source'], $keep, true ) || ! empty( $batch['expires_at'] ) || ! empty( $batch['scope'] ) ) ) {
						$id             = (int) $line['batch_id'];
						$restore[ $id ] = isset( $restore[ $id ] ) ? $restore[ $id ]->add( $line['batch_amount'] ) : $line['batch_amount'];
						continue;
					}
					$c                 = $line['currency'];
					$perCurrency[ $c ] = isset( $perCurrency[ $c ] ) ? $perCurrency[ $c ]->add( $line['batch_amount'] ) : $line['batch_amount'];
				}
				// Saved BEFORE the first ledger call, so a switch changed before a retry cannot pay a share twice
				// (removed again once the reversal is done).
				$order->update_meta_data(
					self::META_REVERSE_PLAN,
					wp_json_encode(
						array(
							'attempt' => $attempt,
							'restore' => array_map( array( __CLASS__, 'decimal' ), $restore ),
							'refund'  => array_map( array( __CLASS__, 'decimal' ), $perCurrency ),
						)
					)
				);
				$order->save();
			}
			foreach ( $restore as $batchId => $amount ) {
				$this->ledger->restoreToBatch( $order, $batchId, $amount, $attempt > 0 ? array( 'attempt' => $attempt ) : array() );
			}
			foreach ( $perCurrency as $currency => $amount ) {
				$this->ledger->refundToWallet( $order, $amount, $currency, $attempt > 0 ? array( 'attempt' => $attempt ) : array() );
			}
			// Returned: if the order is paid again later (failed -> processing), the next payment debits the wallet part
			// again under a new key, instead of the order going out with that part unpaid.
			$order->update_meta_data( self::META_ATTEMPT, $attempt + 1 );
			$order->delete_meta_data( self::META_REVERSE_PLAN );
			$order->delete_meta_data( self::META_SPENT );
			$order->delete_meta_data( self::META_REVERSED );
			$order->save();
			$order->add_order_note( __( 'Wallet balance returned to the customer.', 'dr-wallet' ) );
		} catch ( \Throwable $e ) {
			error_log( 'Dr Wallet: reversal failed for order ' . (int) $orderId . ': ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			$order->add_order_note( __( 'Wallet refund could NOT be issued automatically (refunds are off, or an error). Set the order status again to retry. Do not credit it by hand, or it is paid twice.', 'dr-wallet' ) );
		}
	}

	/**
	 * A refunded / cancelled order whose top-up credit or cashback was already given: the credit is NOT taken back
	 * automatically (it may be spent already). The admin is told, once, so it can be deducted by hand if needed.
	 */
	public function note_kept_credit( $orderId ): void {
		$order = wc_get_order( (int) $orderId );
		if ( ! $order || 'yes' === $order->get_meta( '_dr_wallet_kept_credit_noted' ) ) {
			return;
		}
		$notes = array();
		if ( 'yes' === $order->get_meta( '_dr_wallet_topup_credited' ) ) {
			$notes[] = __( 'This top-up order was refunded or cancelled after the wallet was credited. The credit stays in the customer wallet: deduct it in Dr Wallet > Customers if needed.', 'dr-wallet' );
		}
		$cb = (string) $order->get_meta( '_dr_wallet_cashback_amount' );
		if ( '' !== $cb ) {
			/* translators: %s: cashback amount and currency. */
			$notes[] = sprintf( __( 'Cashback of %s was given for this order and stays in the customer wallet: deduct it in Dr Wallet > Customers if needed.', 'dr-wallet' ), $cb );
		}
		if ( empty( $notes ) ) {
			return;
		}
		foreach ( $notes as $n ) {
			$order->add_order_note( $n );
		}
		$order->update_meta_data( '_dr_wallet_kept_credit_noted', 'yes' );
		$order->save();
	}

	/**
	 * Cashback with the rules for chosen products / categories on (feature `cashback_rules`): each line gets the rule that
	 * pays the most for it; the general cashback of Settings (when on) pays on the rest. Each rule part ends at the earlier
	 * of its days after the order and its last day. Once per order and part.
	 */
	private function award_rule_cashback( $orderId, bool $general = true ): void {
		$order = wc_get_order( $orderId );
		if ( ! $order || ! self::earnsCashback( $order ) || '' !== (string) $order->get_meta( '_dr_wallet_cashback_amount' ) ) {
			return; // Once per order: completing it again after the rules changed never pays a line twice.
		}
		$currency = strtoupper( (string) $order->get_currency() );
		if ( ! Currency::isSupported( $currency ) ) {
			return;
		}
		$lines = array();
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$pid     = (int) $item->get_product_id();
			$lines[] = array(
				'product_id'   => $pid,
				'variation_id' => (int) $item->get_variation_id(),
				'category_ids' => self::categoriesWithParents( $pid ),
				'qty'          => (int) $item->get_quantity(),
				'total'        => Money::fromNumeric( (string) $item->get_total() )->add( Money::fromNumeric( (string) $item->get_total_tax() ) )->toDecimalString( 8 ), // With its tax, like the order total.
			);
		}
		$paid = 'dr_wallet' === $order->get_payment_method() ? Money::zero() : Money::fromNumeric( (string) $order->get_total() );
		// What the order cost before the wallet part AND the discount fees (a discount code, a discount rule): the lines
		// earn cashback only on the share that was really paid.
		$minus = Money::zero();
		foreach ( $order->get_fees() as $fee ) {
			$t = Money::fromNumeric( (string) $fee->get_total() )->add( Money::fromNumeric( (string) $fee->get_total_tax() ) );
			if ( $t->isNegative() ) {
				$minus = $minus->add( $t->negate() );
			}
		}
		$gross = $paid->add( Money::max( self::walletPart( $order ), $minus ) );
		$cfg      = Settings::cashback();
		$created  = $order->get_date_created();
		$orderUtc = $created ? gmdate( 'Y-m-d H:i:s', $created->getTimestamp() ) : $this->ledger->now();
		$rules    = array();
		$ends     = array();
		foreach ( CashbackRules::all() as $r ) {
			// A rule past its end for this order is left out: the line falls to the next best rule or the general cashback.
			$until   = '' === $r['until'] ? null : get_gmt_from_date( $r['until'] . ' 23:59:59' );
			$expires = CashbackRules::expiresAt( $orderUtc, (int) $r['days'], $until );
			if ( null === $expires || strcmp( $expires, $this->ledger->now() ) > 0 ) {
				$rules[]                 = $r;
				$ends[ (int) $r['id'] ] = $expires;
			}
		}
		$uid  = (int) $order->get_user_id();
		$ctx  = array(
			'user_id'          => $uid,
			'completed_orders' => self::paidOrdersBefore( $order ), // Its place among the customer's orders (first, Nth...).
			'blocked'          => CashbackRuleUses::blocked( $rules, $uid, time() ),
		);
		$plan = CashbackRules::plan( $lines, $rules, $cfg + array( 'on' => $general && Features::enabled( 'cashback' ) ), $paid->toDecimalString( 8 ), $gross->toDecimalString( 8 ), $ctx );
		$given = Money::zero();
		$whole = true; // Every part credited: only then is the order marked done (the ledger keys make a retry safe).
		try {
			if ( $plan['general']->isPositive() ) {
				$this->ledger->cashback( $order, $plan['general'], $currency, $cfg['expiry_days'] );
				$given = $given->add( $plan['general'] );
			}
			foreach ( $rules as $r ) {
				$id = (int) $r['id'];
				if ( ! isset( $plan['rules'][ $id ] ) ) {
					continue;
				}
				$expires = $ends[ $id ];
				$this->ledger->orderCashback( $order, 'rule:' . $id, $plan['rules'][ $id ], $currency, $expires, 'Cashback for order #' . (int) $order->get_id() . ' (' . $r['name'] . ')' );
				$given = $given->add( $plan['rules'][ $id ] );
				if ( '' === (string) $order->get_meta( '_dr_wallet_cbrule_counted_' . $id ) ) { // Counted once per order.
					CashbackRuleUses::record( $id, $uid, time() );
					$order->update_meta_data( '_dr_wallet_cbrule_counted_' . $id, 'yes' );
				}
			}
		} catch ( \Throwable $e ) {
			$whole = false;
			error_log( 'Dr Wallet: cashback failed for order ' . (int) $orderId . ': ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}
		if ( ! $whole ) {
			$order->save(); // Keeps the "counted" marks; the order is completed again later to credit the rest.
			return;
		}
		if ( $given->isPositive() ) {
			$order->update_meta_data( '_dr_wallet_cashback_amount', $given->toDecimalString( 2 ) . ' ' . $currency );
			$order->save();
		}
	}

	/** The part of an order the wallet paid (the partial payment), in the order currency. */
	public static function walletPart( $order ): Money {
		$alloc = json_decode( (string) $order->get_meta( self::META_ALLOC ), true );
		if ( ! is_array( $alloc ) ) {
			return Money::zero();
		}
		try {
			return Allocation::fromArray( $alloc )->total();
		} catch ( \Throwable $e ) {
			return Money::zero();
		}
	}

	/** $amount scaled to the part of the order paid outside the wallet (nothing when the wallet paid it all). */
	public static function paidShare( $order, Money $amount ): Money {
		if ( 'dr_wallet' === $order->get_payment_method() ) {
			return Money::zero();
		}
		$paid   = Money::fromNumeric( (string) $order->get_total() );
		$wallet = self::walletPart( $order );
		if ( ! $paid->isPositive() ) {
			return Money::zero();
		}
		if ( ! $wallet->isPositive() ) {
			return $amount;
		}
		$ratio = Money::fromDecimalString( sprintf( '%.8F', $paid->units() / ( $paid->units() + $wallet->units() ) ) );
		return $amount->multiplyRounded( $ratio, 1 );
	}

	/** How many paid orders the customer placed before this one (processing, on hold or completed; any storage). */
	public static function paidOrdersBefore( $order ): int {
		$created = $order->get_date_created();
		$ids     = wc_get_orders(
			array(
				'customer_id'  => (int) $order->get_user_id(),
				// Refunded counts too: a refund does not make a customer new again.
				'status'       => array( 'processing', 'on-hold', 'completed', 'refunded' ),
				'date_created' => '<' . ( $created ? $created->getTimestamp() : time() ),
				'exclude'      => array( (int) $order->get_id() ),
				'limit'        => 200,
				'return'       => 'objects',
			)
		);
		$n = 0;
		foreach ( (array) $ids as $o ) {
			// A wallet top-up or a gift received is not a purchase by the customer.
			if ( is_object( $o ) && ! $o->get_meta( Topup::META ) && ! \DrWallet\Codes\BuyAsGift::isRecipientOrder( $o ) ) {
				++$n;
			}
		}
		return $n;
	}

	/** @return int[] The product's categories and all their parents. */
	private static function categoriesWithParents( int $productId ): array {
		$out = array();
		foreach ( (array) wc_get_product_cat_ids( $productId ) as $id ) {
			$out[] = (int) $id;
			foreach ( get_ancestors( (int) $id, 'product_cat', 'taxonomy' ) as $parent ) {
				$out[] = (int) $parent;
			}
		}
		return array_values( array_unique( $out ) );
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
		$check = wc_get_order( $orderId );
		if ( $check && ( ! $check->has_status( 'completed' ) || ( '' !== (string) $check->get_meta( self::META_ALLOC ) && 'yes' !== $check->get_meta( self::META_SPENT ) ) ) ) {
			return; // The wallet part was not debited (the order went on hold): no cashback until it is.
		}
		// One offer per order: only the cashback the customer chose (no choice stored: every part, as before).
		$parts = OfferChoice::cashbackParts( $check ? (string) $check->get_meta( OneOffer::META_PICK ) : '' );
		if ( CashbackRules::active() && $parts['rules'] ) { // Rules work as soon as one is enabled (none: the general cashback only, as before).
			$this->award_rule_cashback( $orderId, $parts['general'] ); // Rules for chosen products, the general cashback for the rest.
			return;
		}
		if ( ! $parts['general'] || ! Features::enabled( 'cashback' ) ) {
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
			$order->update_meta_data( '_dr_wallet_cashback_amount', $amount->toDecimalString( 2 ) . ' ' . $currency );
			$order->save();
		} catch ( \Throwable $e ) {
			error_log( 'Dr Wallet: cashback failed for order ' . (int) $orderId . ': ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}
	}
}
