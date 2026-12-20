<?php
/**
 * One offer per order (feature `one_offer`, off by default). The customer chooses ONE discount (a Dr Wallet discount
 * code, a discount rule or a WooCommerce coupon) and ONE cashback (the discount code's cashback, the cashback rules or
 * the general cashback). Offers of the same kind never add up. A discount and a cashback can go together.
 *
 * - Until the customer chooses, the offer worth the most is used. Applying a discount code or a coupon chooses it.
 * - A coupon is taken off the cart when the customer chooses another discount (it can be applied again later); the
 *   discount code stays saved but is not used on this order (no use is taken).
 * - The chosen cashback is stored on the order (`_dr_wallet_cashback_pick`); on completion only that part is paid.
 * - Classic checkout (before the payment methods) and the Checkout block (order summary, Store API namespace
 *   `dr-wallet-offers`).
 *
 * Off: nothing here is hooked and the order keeps every offer, as before.
 *
 * @package DrWallet
 */

namespace DrWallet;

final class OneOffer {

	const META_PICK        = '_dr_wallet_cashback_pick';
	const SESSION_DISCOUNT = 'dr_wallet_offer_discount'; // The customer's choice of discount.
	const SESSION_CASHBACK = 'dr_wallet_offer_cashback'; // The customer's choice of cashback.
	const SESSION_OFFERS   = 'dr_wallet_offers';         // What the last cart calculation offered.
	const FIELD_DISCOUNT   = 'dr_wallet_offer_discount';
	const FIELD_CASHBACK   = 'dr_wallet_offer_cashback';
	const NS               = 'dr-wallet-offers';
	const CODE_FEE         = 'drw-code';
	const RULE_FEE         = 'drw-rule-';

	public static function enabled(): bool {
		return Features::enabled( 'one_offer' );
	}

	public function register(): void {
		if ( ! self::enabled() ) {
			return;
		}
		// After the discount code (10) and the discount rules (12), before the wallet's partial payment (20).
		add_action( 'woocommerce_cart_calculate_fees', array( $this, 'keep_one_discount' ), 15 );
		add_action( 'woocommerce_after_calculate_totals', array( $this, 'cashback_offers' ), 20 );
		add_action( 'woocommerce_applied_coupon', array( $this, 'coupon_applied' ), 10, 1 );
		add_action( 'woocommerce_review_order_before_payment', array( $this, 'render_classic' ), 5 );
		add_action( 'woocommerce_checkout_update_order_review', array( $this, 'capture_classic' ), 5 );
		add_action( 'wp_footer', array( $this, 'print_js' ) );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'save_pick' ), 10, 1 );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( $this, 'save_pick' ), 10, 1 );
		add_action( 'woocommerce_blocks_loaded', array( $this, 'register_store_api' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_block' ) );
	}

	/* ---------------- the customer's choices ---------------- */

	private static function session( string $key ): ?string {
		$v = function_exists( 'WC' ) && WC()->session ? WC()->session->get( $key ) : null;
		return is_string( $v ) && '' !== $v ? $v : null;
	}

	private static function setSession( string $key, ?string $value ): void {
		if ( function_exists( 'WC' ) && WC()->session ) {
			WC()->session->set( $key, $value );
		}
	}

	/** The customer applied the discount code: it is their discount (coupons leave the cart). */
	public static function code_applied(): void {
		if ( ! self::enabled() ) {
			return;
		}
		self::setSession( self::SESSION_DISCOUNT, 'code' );
		self::dropCoupons( null );
	}

	/** A coupon was applied: it is the customer's discount; other coupons leave the cart. */
	public function coupon_applied( $code ): void {
		$code = wc_format_coupon_code( (string) $code );
		self::setSession( self::SESSION_DISCOUNT, 'coupon:' . $code );
		self::dropCoupons( $code );
	}

	/** Take every coupon except $keep off the cart, with a notice. Never called while totals are being calculated. */
	private static function dropCoupons( ?string $keep ): void {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return;
		}
		$gone = false;
		foreach ( WC()->cart->get_applied_coupons() as $c ) {
			if ( $c !== $keep ) {
				WC()->cart->remove_coupon( $c );
				$gone = true;
			}
		}
		if ( $gone && function_exists( 'wc_add_notice' ) ) {
			wc_add_notice( __( 'Only one discount per order: the coupon was removed. You can choose it again at checkout.', 'dr-wallet' ), 'notice' );
		}
	}

	/** A choice made at checkout. A discount other than a coupon takes the coupons off the cart. */
	private static function choose( ?string $discount, ?string $cashback ): void {
		$offers = self::offers();
		if ( null !== $discount && in_array( $discount, array_column( $offers['discount'], 'key' ), true ) ) {
			self::setSession( self::SESSION_DISCOUNT, $discount );
			if ( ! OfferChoice::isCoupon( $discount ) ) {
				self::dropCoupons( null );
			}
		}
		if ( null !== $cashback && in_array( $cashback, array_column( $offers['cashback'], 'key' ), true ) ) {
			self::setSession( self::SESSION_CASHBACK, $cashback );
		}
	}

	/** @return array{discount:array[],cashback:array[],discount_pick:?string,cashback_pick:?string} */
	public static function offers(): array {
		$v   = function_exists( 'WC' ) && WC()->session ? WC()->session->get( self::SESSION_OFFERS ) : null;
		$v   = is_array( $v ) ? $v : array();
		$out = array(
			'discount' => isset( $v['discount'] ) && is_array( $v['discount'] ) ? $v['discount'] : array(),
			'cashback' => isset( $v['cashback'] ) && is_array( $v['cashback'] ) ? $v['cashback'] : array(),
		);
		$out['discount_pick'] = OfferChoice::pick( $out['discount'], self::session( self::SESSION_DISCOUNT ) );
		$out['cashback_pick'] = OfferChoice::pick( $out['cashback'], self::session( self::SESSION_CASHBACK ) );
		return $out;
	}

	private static function saveOffers( string $kind, array $list ): void {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}
		$v          = WC()->session->get( self::SESSION_OFFERS );
		$v          = is_array( $v ) ? $v : array();
		$v[ $kind ] = OfferChoice::worth( $list );
		WC()->session->set( self::SESSION_OFFERS, $v );
	}

	/* ---------------- discount ---------------- */

	/**
	 * `woocommerce_cart_calculate_fees` (15): list the discounts on offer and keep only the chosen one. The coupons'
	 * discount is already in the cart at this point (it cannot be taken out here): a coupon in the cart is the choice.
	 *
	 * @param \WC_Cart $cart Cart.
	 */
	public function keep_one_discount( $cart ): void {
		if ( ! is_object( $cart ) || ! method_exists( $cart, 'fees_api' ) || ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}
		$list    = array();
		$coupons = array();
		foreach ( $cart->get_applied_coupons() as $c ) {
			$coupons[] = 'coupon:' . $c;
			/* translators: %s: coupon code. */
			$list[] = array( 'key' => 'coupon:' . $c, 'label' => sprintf( __( 'Coupon %s', 'dr-wallet' ), strtoupper( $c ) ), 'amount' => (string) $cart->get_coupon_discount_amount( $c, false ) );
		}
		$fees = $cart->fees_api()->get_fees();
		foreach ( $fees as $id => $fee ) {
			if ( self::CODE_FEE === $id ) {
				$list[] = array( 'key' => 'code', 'label' => (string) $fee->name, 'amount' => (string) ( -1 * (float) $fee->amount ) );
			} elseif ( 0 === strpos( (string) $id, self::RULE_FEE ) ) {
				$list[] = array( 'key' => 'rule:' . (int) substr( (string) $id, strlen( self::RULE_FEE ) ), 'label' => (string) $fee->name, 'amount' => (string) ( -1 * (float) $fee->amount ) );
			}
		}
		self::saveOffers( 'discount', $list );
		$wanted = self::session( self::SESSION_DISCOUNT );
		if ( ! empty( $coupons ) ) {
			$wanted = in_array( (string) $wanted, $coupons, true ) ? $wanted : end( $coupons ); // The coupon in the cart.
		}
		$pick = OfferChoice::pick( $list, $wanted );
		$keep = array();
		foreach ( $fees as $id => $fee ) {
			$ours = self::CODE_FEE === $id ? 'code' : ( 0 === strpos( (string) $id, self::RULE_FEE ) ? 'rule:' . (int) substr( (string) $id, strlen( self::RULE_FEE ) ) : null );
			if ( null === $ours || $ours === $pick ) {
				$keep[] = (array) $fee;
			}
		}
		if ( count( $keep ) !== count( $fees ) ) {
			$cart->fees_api()->set_fees( $keep );
		}
		if ( ! WC()->session ) {
			return;
		}
		if ( 'code' !== $pick ) {
			$d = WC()->session->get( Codes\Redeem::SESSION_DISCOUNT );
			// The discount code is not used on this order (no use is taken). A code that only gives cashback stays.
			if ( is_array( $d ) && Money::fromNumeric( (string) ( $d['amount'] ?? '0' ) )->isPositive() ) {
				WC()->session->set( Codes\Redeem::SESSION_DISCOUNT, null );
			}
		}
		$rec = WC()->session->get( Rules\Hooks::SESSION_RESULT );
		if ( is_array( $rec ) && ! empty( $rec['rules'] ) ) { // Only the chosen rule is recorded on the order.
			$total        = Money::zero();
			$rec['rules'] = array_values(
				array_filter(
					$rec['rules'],
					static function ( $r ) use ( $pick ) {
						return 'rule:' . (int) $r['id'] === $pick;
					}
				)
			);
			foreach ( $rec['rules'] as $r ) {
				$total = $total->add( Money::fromNumeric( (string) $r['amount'] ) );
			}
			$rec['total'] = $total->toDecimalString( 2 );
			WC()->session->set( Rules\Hooks::SESSION_RESULT, $rec );
		}
	}

	/* ---------------- cashback ---------------- */

	/**
	 * `woocommerce_after_calculate_totals`: what each cashback would give on this cart (an estimate: the order is
	 * counted again when it is completed).
	 *
	 * @param \WC_Cart $cart Cart.
	 */
	public function cashback_offers( $cart ): void {
		if ( ! is_object( $cart ) || ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}
		$uid  = get_current_user_id();
		$list = array();
		if ( $uid <= 0 || Topup::cartHoldsTopup( $cart ) ) {
			self::saveOffers( 'cashback', $list );
			return;
		}
		$d = WC()->session->get( Codes\Redeem::SESSION_DISCOUNT );
		if ( is_array( $d ) && ! empty( $d['cashback']['amount'] ) ) {
			$list[] = array( 'key' => OfferChoice::CASHBACK_CODE, 'label' => __( 'Cashback of the discount code', 'dr-wallet' ), 'amount' => (string) $d['cashback']['amount'] );
		}
		$paid  = Money::max( Money::zero(), Money::fromNumeric( (string) $cart->get_total( 'edit' ) ) );
		$minus = Money::zero();
		foreach ( $cart->get_fees() as $fee ) {
			$t = Money::fromNumeric( (string) $fee->total )->add( Money::fromNumeric( (string) $fee->tax ) );
			if ( $t->isNegative() ) {
				$minus = $minus->add( $t->negate() );
			}
		}
		if ( CashbackRules::active() ) {
			$lines = array();
			foreach ( $cart->get_cart() as $item ) {
				$pid     = (int) $item['product_id'];
				$cats    = array();
				foreach ( (array) wc_get_product_cat_ids( $pid ) as $c ) {
					$cats[] = (int) $c;
					foreach ( get_ancestors( (int) $c, 'product_cat', 'taxonomy' ) as $p ) {
						$cats[] = (int) $p;
					}
				}
				$lines[] = array(
					'product_id'   => $pid,
					'variation_id' => (int) ( $item['variation_id'] ?? 0 ),
					'category_ids' => array_values( array_unique( $cats ) ),
					'qty'          => (int) $item['quantity'],
					'total'        => Money::fromNumeric( (string) ( $item['line_total'] ?? 0 ) )->add( Money::fromNumeric( (string) ( $item['line_tax'] ?? 0 ) ) )->toDecimalString( 8 ),
				);
			}
			$rules = CashbackRules::all();
			$ctx   = array(
				'user_id'          => $uid,
				'completed_orders' => self::paidOrders( $uid ),
				'blocked'          => CashbackRuleUses::blocked( $rules, $uid, time() ),
			);
			try {
				$plan = CashbackRules::plan( $lines, $rules, Settings::cashback() + array( 'on' => false ), $paid->toDecimalString( 8 ), $paid->add( $minus )->toDecimalString( 8 ), $ctx );
				$sum  = Money::zero();
				foreach ( $plan['rules'] as $m ) {
					$sum = $sum->add( $m );
				}
				$list[] = array( 'key' => OfferChoice::CASHBACK_RULES, 'label' => __( 'Cashback on these products', 'dr-wallet' ), 'amount' => $sum->toDecimalString( 2 ) );
			} catch ( \Throwable $e ) {
				error_log( 'Dr Wallet: cashback estimate failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			}
		}
		if ( Features::enabled( 'cashback' ) ) {
			$cfg    = Settings::cashback();
			$list[] = array( 'key' => OfferChoice::CASHBACK_GENERAL, 'label' => __( 'Cashback on the order', 'dr-wallet' ), 'amount' => Cashback::compute( $paid, $cfg['type'], $cfg['value'], $cfg['max'] )->toDecimalString( 2 ) );
		}
		self::saveOffers( 'cashback', $list );
	}

	/** Paid orders the customer placed so far (for "first order" / "Nth order" cashback rules). */
	private static function paidOrders( int $uid ): int {
		static $seen = array(); // Counted once per request (the cart is calculated several times).
		if ( isset( $seen[ $uid ] ) ) {
			return $seen[ $uid ];
		}
		$q = wc_get_orders(
			array(
				'customer_id' => $uid,
				'status'      => array( 'processing', 'on-hold', 'completed', 'refunded' ),
				'limit'       => 1,
				'paginate'    => true,
				'return'      => 'ids',
			)
		);
		return $seen[ $uid ] = is_object( $q ) && isset( $q->total ) ? (int) $q->total : 0;
	}

	/** The chosen cashback goes on the order (classic and block checkout). Nothing on offer: nothing stored. */
	public function save_pick( $order ): void {
		if ( ! is_object( $order ) || ! method_exists( $order, 'update_meta_data' ) ) {
			return;
		}
		$pick = self::offers()['cashback_pick'];
		if ( null !== $pick ) {
			$order->update_meta_data( self::META_PICK, $pick );
		} else {
			$order->delete_meta_data( self::META_PICK );
		}
	}

	/* ---------------- classic checkout ---------------- */

	public function render_classic(): void {
		$o = self::offers();
		if ( count( $o['discount'] ) < 2 && count( $o['cashback'] ) < 2 ) {
			return;
		}
		echo '<div class="dr-wallet-offers">';
		$group = static function ( string $field, string $title, array $list, ?string $pick ): void {
			if ( count( $list ) < 2 ) {
				return;
			}
			echo '<fieldset class="form-row"><legend><strong>' . esc_html( $title ) . '</strong></legend>';
			foreach ( $list as $x ) {
				echo '<label style="display:block"><input type="radio" name="' . esc_attr( $field ) . '" value="' . esc_attr( $x['key'] ) . '"' . checked( $x['key'], $pick, false ) . ' /> ' . esc_html( $x['label'] ) . ': ' . wp_kses_post( wc_price( (float) $x['amount'] ) ) . '</label>';
			}
			echo '</fieldset>';
		};
		$group( self::FIELD_DISCOUNT, __( 'Choose one discount', 'dr-wallet' ), $o['discount'], $o['discount_pick'] );
		$group( self::FIELD_CASHBACK, __( 'Choose one cashback', 'dr-wallet' ), $o['cashback'], $o['cashback_pick'] );
		echo '<p class="description"><small>' . esc_html__( 'Only one discount and one cashback per order. Cashback amounts are estimates; they are counted again when the order is completed.', 'dr-wallet' ) . '</small></p>';
		echo '</div>';
	}

	/** @param string $post Serialised checkout form (update_order_review, before the totals are calculated). */
	public function capture_classic( $post ): void {
		$data = array();
		parse_str( (string) $post, $data );
		self::choose(
			isset( $data[ self::FIELD_DISCOUNT ] ) ? sanitize_text_field( (string) $data[ self::FIELD_DISCOUNT ] ) : null,
			isset( $data[ self::FIELD_CASHBACK ] ) ? sanitize_text_field( (string) $data[ self::FIELD_CASHBACK ] ) : null
		);
	}

	public function print_js(): void {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
			return;
		}
		echo '<script>jQuery(function($){$(document.body).on("change",".dr-wallet-offers input[type=radio]",function(){$(document.body).trigger("update_checkout");});});</script>';
	}

	/* ---------------- Checkout block ---------------- */

	public function register_store_api(): void {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) || ! function_exists( 'woocommerce_store_api_register_update_callback' ) ) {
			return;
		}
		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => 'cart',
				'namespace'       => self::NS,
				'data_callback'   => array( $this, 'store_api_data' ),
				'schema_callback' => array( $this, 'store_api_schema' ),
				'schema_type'     => ARRAY_A,
			)
		);
		woocommerce_store_api_register_update_callback(
			array(
				'namespace' => self::NS,
				'callback'  => array( $this, 'store_api_update' ),
			)
		);
	}

	public function store_api_data(): array {
		$o     = self::offers();
		$money = static function ( array $list ): array {
			foreach ( $list as $i => $x ) {
				$list[ $i ]['price'] = wp_strip_all_tags( html_entity_decode( wc_price( (float) $x['amount'] ) ) );
			}
			return $list;
		};
		return array(
			'discount'       => $money( $o['discount'] ),
			'cashback'       => $money( $o['cashback'] ),
			'discount_pick'  => (string) $o['discount_pick'],
			'cashback_pick'  => (string) $o['cashback_pick'],
			'discount_title' => __( 'Choose one discount', 'dr-wallet' ),
			'cashback_title' => __( 'Choose one cashback', 'dr-wallet' ),
			'note'           => __( 'Only one discount and one cashback per order. Cashback amounts are estimates; they are counted again when the order is completed.', 'dr-wallet' ),
		);
	}

	public function store_api_schema(): array {
		$ro = array( 'context' => array( 'view', 'edit' ), 'readonly' => true );
		return array(
			'discount'       => array( 'type' => 'array' ) + $ro,
			'cashback'       => array( 'type' => 'array' ) + $ro,
			'discount_pick'  => array( 'type' => 'string' ) + $ro,
			'cashback_pick'  => array( 'type' => 'string' ) + $ro,
			'discount_title' => array( 'type' => 'string' ) + $ro,
			'cashback_title' => array( 'type' => 'string' ) + $ro,
			'note'           => array( 'type' => 'string' ) + $ro,
		);
	}

	/** @param array $data { discount?: string, cashback?: string } from the block; the cart is calculated afterwards. */
	public function store_api_update( $data ): void {
		$data = is_array( $data ) ? $data : array();
		self::choose(
			isset( $data['discount'] ) && is_string( $data['discount'] ) ? sanitize_text_field( $data['discount'] ) : null,
			isset( $data['cashback'] ) && is_string( $data['cashback'] ) ? sanitize_text_field( $data['cashback'] ) : null
		);
	}

	public function enqueue_block(): void {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_wc_endpoint_url( 'order-pay' ) || is_wc_endpoint_url( 'order-received' ) ) {
			return;
		}
		wp_enqueue_script( 'dr-wallet-blocks-offers', plugins_url( 'assets/blocks-offers.js', DR_WALLET_FILE ), array( 'wc-blocks-checkout', 'wp-plugins', 'wp-element' ), Plugin::assetVersion( 'assets/blocks-offers.js' ), true );
	}
}
