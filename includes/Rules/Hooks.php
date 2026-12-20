<?php
/**
 * WooCommerce glue for discount rules. NOT unit-tested (needs WooCommerce); every decision is made by the pure Engine.
 *
 * How the discount reaches the WooCommerce totals (one approach for every rule type): each applied rule becomes ONE
 * negative, non-taxable cart fee named "Discount: <rule name>" whose amount is exactly the engine's rule total (2 decimals).
 * Unit prices and line totals are never touched, so the cart total = items + shipping + fees and the fees add up to
 * Result::total() by construction. The fees are rebuilt on every `woocommerce_cart_calculate_fees` pass.
 *
 * Fee priorities in that hook: 10 = Phase 3 discount code, 12 = THESE RULES, 20 = Phase 1 wallet balance.
 *
 * @package DrWallet
 */

namespace DrWallet\Rules;

use DrWallet\Codes\Redeem;
use DrWallet\Features;
use DrWallet\Ledger;
use DrWallet\Money;

class Hooks {

	/** @var string Payment method of the Checkout block POST being handled ('' when none). */
	private $storeApiMethod = '';


	const SESSION_RESULT = 'dr_wallet_rules_result';
	const META           = '_dr_wallet_rules';

	/** @var RuleStore */
	private $store;
	/** @var Ledger */
	private $ledger;
	/** @var Rule[]|null */
	private $rules = null;
	/** @var array<string,Result> */
	private $shipCache = array();

	public function __construct( RuleStore $store, Ledger $ledger ) {
		$this->store  = $store;
		$this->ledger = $ledger;
	}

	public function register(): void {
		if ( ! Features::enabled( 'discount_rules' ) ) {
			return; // Kill switch: nothing is hooked, nothing is discounted.
		}
		add_action( 'woocommerce_cart_calculate_fees', array( $this, 'apply_fees' ), 12 );
		add_filter( 'woocommerce_cart_shipping_packages', array( $this, 'stamp_packages' ), 100 );
		add_filter( 'woocommerce_package_rates', array( $this, 'free_shipping' ), 100, 2 );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'attach_to_order' ), 20, 1 );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( $this, 'attach_to_order' ), 20, 1 ); // Checkout block.
		add_filter( 'rest_request_before_callbacks', array( $this, 'store_api_payment_method' ), 10, 3 );
		add_filter( 'woocommerce_available_payment_gateways', array( $this, 'lock_order_pay_gateway' ), 100, 1 );
		add_action( 'init', array( $this, 'register_payment_sync' ), 20 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_payment_sync' ) );
		add_action( 'woocommerce_single_product_summary', array( $this, 'render_tiers' ), 25 );
		add_action( 'wp_footer', array( $this, 'print_js' ) );
	}

	/** @return Rule[] Enabled rules of enabled types (read once per request). */
	private function rules(): array {
		if ( null === $this->rules ) {
			$types       = RuleTypes::enabledMap();
			$this->rules = array();
			foreach ( $this->store->enabled() as $row ) {
				$r = new Rule( $row );
				if ( ! empty( $types[ $r->type ] ) ) {
					$this->rules[] = $r;
				}
			}
		}
		return $this->rules;
	}

	private function now(): \DateTimeImmutable {
		return new \DateTimeImmutable( 'now', wp_timezone() );
	}

	/** @param \WC_Cart $cart */
	private function snapshot( $cart ): CartSnapshot {
		$lines = array();
		foreach ( $cart->get_cart() as $key => $item ) {
			$pid  = (int) $item['product_id'];
			$cats = array();
			foreach ( wc_get_product_term_ids( $pid, 'product_cat' ) as $tid ) {
				$cats[] = (int) $tid;
				foreach ( get_ancestors( (int) $tid, 'product_cat', 'taxonomy' ) as $anc ) {
					$cats[] = (int) $anc; // A rule on "Shoes" covers "Shoes > Sneakers".
				}
			}
			$lines[] = array(
				'key'          => (string) $key,
				'product_id'   => $pid,
				'variation_id' => (int) ( isset( $item['variation_id'] ) ? $item['variation_id'] : 0 ),
				'category_ids' => $cats,
				'qty'          => (int) $item['quantity'],
				'line_total'   => (string) ( isset( $item['line_total'] ) ? $item['line_total'] : 0 ),
			);
		}
		return new CartSnapshot( $lines ); // unit_price = line_total / qty.
	}

	/** @return array{0:Result,1:string} Result and store currency. */
	private function evaluate( $cart, string $country, string $city ): array {
		$currency = strtoupper( (string) get_woocommerce_currency() );
		$rules    = $this->rules();
		$session  = function_exists( 'WC' ) && WC()->session ? WC()->session : null;
		$code     = $session ? $session->get( Redeem::SESSION_DISCOUNT ) : null;
		$applied  = is_array( $code ) && ! empty( $code['amount'] );
		try {
			$codeAmount = $applied ? Money::fromDecimalString( (string) $code['amount'] ) : Money::zero();
		} catch ( \InvalidArgumentException $e ) {
			$codeAmount = Money::zero();
		}
		$ctx      = new Context(
			$rules,
			$this->now(),
			array(
				'payment_method'   => $session ? (string) $session->get( 'chosen_payment_method' ) : '',
				'shipping_country' => $country,
				'shipping_city'    => $city,
				'code_applied'     => $applied,
				'code_discount'    => $codeAmount,
			)
		);
		$customer = CustomerData::load( $this->ledger, get_current_user_id(), Conditions::needs( $rules ), $currency );
		return array( Engine::evaluate( $this->snapshot( $cart ), $customer, $ctx ), $currency );
	}

	/** @param \WC_Cart $cart */
	public function apply_fees( $cart ): void {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}
		WC()->session->set( self::SESSION_RESULT, null );
		if ( ( is_admin() && ! wp_doing_ajax() ) || empty( $this->rules() ) ) {
			return;
		}
		try {
			$cust = WC()->customer;
			list( $res, $currency ) = $this->evaluate( $cart, $cust ? (string) $cust->get_shipping_country() : '', $cust ? (string) $cust->get_shipping_city() : '' );
		} catch ( \Throwable $e ) {
			error_log( 'Dr Wallet: rule evaluation failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			return; // No discount rather than a wrong one.
		}
		$used = array();
		foreach ( $res->applied() as $a ) {
			if ( ! $a['amount']->isPositive() ) {
				continue;
			}
			/* translators: %s: discount rule name. */
			$label = sprintf( __( 'Discount: %s', 'dr-wallet' ), $a['name'] );
			if ( isset( $used[ sanitize_title( $label ) ] ) ) {
				$label .= ' (#' . (int) $a['rule_id'] . ')'; // WooCommerce keys fees by sanitize_title( name ) and drops duplicates.
			}
			$used[ sanitize_title( $label ) ] = true;
			$cart->fees_api()->add_fee(
				array(
					'id'      => \DrWallet\OneOffer::RULE_FEE . (int) $a['rule_id'], // One fee per rule, found by "One offer per order".
					'name'    => $label,
					'amount'  => -1 * (float) $a['amount']->toDecimalString( 2 ),
					'taxable' => false,
				)
			);
		}
		$rec = $res->orderRecord( $currency );
		// Remember when the discount depended on the payment method: paying the order later must use the same method.
		$ids  = array_merge( wp_list_pluck( $rec['rules'], 'id' ), $rec['free_shipping_rules'] );
		$used = array_filter(
			$this->rules(),
			static function ( $r ) use ( $ids ) {
				return in_array( (int) $r->id, array_map( 'intval', $ids ), true );
			}
		);
		$rec['payment_bound'] = ! empty( $used ) && Conditions::needs( array_values( $used ) )['payment'];
		WC()->session->set( self::SESSION_RESULT, $rec );
	}

	/** Checkout block: the chosen payment method reaches the session as soon as it changes (cart extension update). */
	public function register_payment_sync(): void {
		if ( ! function_exists( 'woocommerce_store_api_register_update_callback' ) ) {
			return;
		}
		woocommerce_store_api_register_update_callback(
			array(
				'namespace' => 'dr-wallet-payment',
				'callback'  => function ( $data ) {
					$method = is_array( $data ) && isset( $data['method'] ) && is_string( $data['method'] ) ? sanitize_text_field( $data['method'] ) : '';
					$all    = function_exists( 'WC' ) && WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
					if ( '' !== $method && isset( $all[ $method ] ) && WC()->session ) {
						WC()->session->set( 'chosen_payment_method', $method );
					}
				},
			)
		);
	}

	/** Only where payment-method rules exist; it draws nothing and does nothing outside the Checkout block. */
	public function enqueue_payment_sync(): void {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_wc_endpoint_url( 'order-pay' ) || is_wc_endpoint_url( 'order-received' ) || ! Conditions::needs( $this->rules() )['payment'] ) {
			return;
		}
		wp_enqueue_script( 'dr-wallet-blocks-payment-sync', plugins_url( 'assets/blocks-payment-sync.js', DR_WALLET_FILE ), array( 'wc-blocks-checkout', 'wp-data' ), \DrWallet\Plugin::assetVersion( 'assets/blocks-payment-sync.js' ), true );
	}

	/**
	 * Pay-for-order page: an order whose rule discount depended on the payment method can only be paid with the method
	 * it was priced for (WooCommerce would otherwise offer every gateway without recalculating).
	 *
	 * @param array $gateways Available gateways keyed by id.
	 */
	public function lock_order_pay_gateway( $gateways ) {
		if ( ! is_array( $gateways ) || ! function_exists( 'is_wc_endpoint_url' ) || ! is_wc_endpoint_url( 'order-pay' ) ) {
			return $gateways;
		}
		$order = wc_get_order( absint( get_query_var( 'order-pay' ) ) );
		if ( ! $order ) {
			return $gateways;
		}
		$rec    = json_decode( (string) $order->get_meta( self::META ), true );
		$method = (string) $order->get_payment_method();
		if ( ! is_array( $rec ) || empty( $rec['payment_bound'] ) || '' === $method ) {
			return $gateways;
		}
		return isset( $gateways[ $method ] ) ? array( $method => $gateways[ $method ] ) : array();
	}

	/** The order keeps what was calculated at checkout; it is NOT evaluated again. @param \WC_Order $order */
	public function attach_to_order( $order ): void {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}
		$rec = WC()->session->get( self::SESSION_RESULT );
		if ( is_array( $rec ) && ( ! empty( $rec['rules'] ) || ! empty( $rec['free_shipping_rules'] ) ) ) {
			$order->update_meta_data( self::META, wp_json_encode( $rec ) );
		} else {
			$order->delete_meta_data( self::META ); // Reused order (Checkout block draft): no stale record.
		}
	}

	/* ---------------- free shipping ---------------- */

	/** Result for one shipping package (whole cart, destination of the package). */
	private function shippingResult( array $package ): Result {
		if ( ! function_exists( 'WC' ) || ! WC()->cart || empty( $this->rules() ) ) {
			return new Result();
		}
		$dest = isset( $package['destination'] ) && is_array( $package['destination'] ) ? $package['destination'] : array();
		$cc   = isset( $dest['country'] ) ? (string) $dest['country'] : '';
		$city = isset( $dest['city'] ) ? (string) $dest['city'] : '';
		$sess = WC()->session;
		$key  = md5( wp_json_encode( array( $cc, $city, WC()->cart->get_cart_hash(), $sess ? $sess->get( 'chosen_payment_method' ) : '', $sess ? $sess->get( Redeem::SESSION_DISCOUNT ) : '', get_current_user_id() ) ) );
		if ( ! isset( $this->shipCache[ $key ] ) ) {
			try {
				$this->shipCache[ $key ] = $this->evaluate( WC()->cart, $cc, $city )[0];
			} catch ( \Throwable $e ) {
				error_log( 'Dr Wallet: shipping rule evaluation failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
				$this->shipCache[ $key ] = new Result();
			}
		}
		return $this->shipCache[ $key ];
	}

	/**
	 * WooCommerce caches shipping rates per package hash. The free-shipping outcome is stamped into the package so that a
	 * change of outcome (window opened, gateway changed, threshold crossed) changes the hash and the rates are rebuilt.
	 *
	 * @param array[] $packages
	 * @return array[]
	 */
	public function stamp_packages( $packages ) {
		foreach ( (array) $packages as $i => $p ) {
			$res = $this->shippingResult( (array) $p );
			if ( $res->freeShipping() ) {
				$packages[ $i ]['dr_wallet_free_shipping'] = wp_json_encode( $res->shippingRules() );
			}
		}
		return $packages;
	}

	/**
	 * Cost 0 (and no shipping tax) for the rates a matching free-shipping rule covers: every rate when the rule lists no
	 * methods, otherwise only the listed method ids (flat_rate, free_shipping, local_pickup, plugin methods...).
	 *
	 * @param \WC_Shipping_Rate[] $rates
	 * @param array               $package
	 * @return \WC_Shipping_Rate[]
	 */
	public function free_shipping( $rates, $package ) {
		$res = $this->shippingResult( (array) $package );
		if ( ! $res->freeShipping() ) {
			return $rates;
		}
		foreach ( (array) $rates as $rate ) {
			if ( $res->freeForMethod( (string) $rate->get_method_id() ) ) {
				$rate->set_cost( 0 );
				$rate->set_taxes( array() );
			}
		}
		return $rates;
	}

	/**
	 * Checkout block: the Store API never writes `chosen_payment_method` to the session (the classic checkout does), so
	 * payment-method rules would read an old value. On the checkout POST the chosen method is put in the session before
	 * WooCommerce recalculates the cart, so the order is priced with the method really used.
	 *
	 * @param mixed            $response Response so far (returned unchanged).
	 * @param array            $handler  Route handler.
	 * @param \WP_REST_Request $request  Request.
	 */
	public function store_api_payment_method( $response, $handler, $request ) {
		if ( ! $request instanceof \WP_REST_Request || 'POST' !== $request->get_method() || ! preg_match( '#^/wc/store(/v\d+)?/checkout/?$#', (string) $request->get_route() ) ) {
			return $response;
		}
		$method = sanitize_text_field( wp_unslash( (string) $request->get_param( 'payment_method' ) ) );
		if ( '' === $method ) {
			return $response;
		}
		// The session does not exist yet here (the Store API route loads it inside its callback): write the method as
		// soon as the cart is read from the session, which happens before the route recalculates the totals.
		$this->storeApiMethod = $method;
		if ( function_exists( 'WC' ) && WC()->session ) {
			WC()->session->set( 'chosen_payment_method', $method );
		} elseif ( ! has_action( 'woocommerce_load_cart_from_session', array( $this, 'write_store_api_method' ) ) ) {
			add_action( 'woocommerce_load_cart_from_session', array( $this, 'write_store_api_method' ) );
		}
		return $response;
	}

	/** `woocommerce_load_cart_from_session`: the Checkout block's chosen payment method into the session (see above). */
	public function write_store_api_method(): void {
		if ( '' !== $this->storeApiMethod && function_exists( 'WC' ) && WC()->session ) {
			WC()->session->set( 'chosen_payment_method', $this->storeApiMethod );
		}
	}

	/* ---------------- storefront ---------------- */

	/** Re-run the checkout calculation when the customer picks another gateway (payment-based rules). */
	public function print_js(): void {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || ! Conditions::needs( $this->rules() )['payment'] ) {
			return;
		}
		echo '<script>jQuery(function($){$(document.body).on("change","input[name=payment_method]",function(){$(document.body).trigger("update_checkout");});});</script>';
	}

	/** Read-only quantity tier table(s) on the product page, computed from the stored rules (nothing comes from the client). */
	public function render_tiers(): void {
		global $product;
		if ( ! $product || ! is_a( $product, 'WC_Product' ) ) {
			return;
		}
		$pid  = $product->get_parent_id() ? (int) $product->get_parent_id() : (int) $product->get_id();
		$cats = array();
		foreach ( wc_get_product_term_ids( $pid, 'product_cat' ) as $tid ) {
			$cats[] = (int) $tid;
			foreach ( get_ancestors( (int) $tid, 'product_cat', 'taxonomy' ) as $anc ) {
				$cats[] = (int) $anc;
			}
		}
		$lines = array( new CartLine( array( 'key' => 'p', 'product_id' => $pid, 'variation_id' => $product->get_parent_id() ? (int) $product->get_id() : 0, 'category_ids' => $cats, 'qty' => 1, 'line_total' => '1' ) ) );
		if ( ! $product->get_parent_id() && $product->is_type( 'variable' ) ) {
			// A rule limited to some variations of this product still shows its table on the product page.
			foreach ( $product->get_children() as $vid ) {
				$lines[] = new CartLine( array( 'key' => 'v' . (int) $vid, 'product_id' => $pid, 'variation_id' => (int) $vid, 'category_ids' => $cats, 'qty' => 1, 'line_total' => '1' ) );
			}
		}
		$now      = $this->now();
		$ctx      = new Context( array(), $now );
		$user     = get_userdata( get_current_user_id() );
		$customer = new Customer( get_current_user_id(), $user && is_array( $user->roles ) ? array_values( $user->roles ) : array() );
		foreach ( $this->rules() as $rule ) {
			$hit = false;
			foreach ( $lines as $line ) {
				$hit = $hit || ( 'qty_tiers' === $rule->type && $rule->valid && Selector::matches( $rule->config['selector'], $line ) );
			}
			if ( ! $hit || ! Windows::isActive( $rule, $now ) ) {
				continue;
			}
			if ( null !== Conditions::check( $rule->conditions(), $customer, $ctx, true ) ) {
				continue;
			}
			echo '<div class="dr-wallet-tiers"><h3>' . esc_html( $rule->name ) . '</h3><table class="shop_table"><thead><tr><th>' . esc_html__( 'Quantity', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Discount', 'dr-wallet' ) . '</th></tr></thead><tbody>';
			foreach ( $rule->config['tiers'] as $t ) {
				/* translators: %d: minimum quantity. */
				$qty = sprintf( __( '%d or more', 'dr-wallet' ), (int) $t['min_qty'] );
				$val = Money::fromDecimalString( $t['value'] );
				if ( 'percent' === $rule->config['kind'] ) {
					/* translators: %s: percentage. */
					$off = sprintf( __( '%s%% off', 'dr-wallet' ), $val->toPlainString() );
				} else {
					/* translators: %s: amount off each unit. */
					$off = sprintf( __( '%s off each', 'dr-wallet' ), wp_strip_all_tags( wc_price( (float) $val->toDecimalString( 2 ) ) ) );
				}
				echo '<tr><td>' . esc_html( $qty ) . '</td><td>' . esc_html( $off ) . '</td></tr>';
			}
			echo '</tbody></table><p class="description">' . esc_html__( 'The discount is calculated in your cart from the total quantity.', 'dr-wallet' ) . '</p></div>';
		}
	}
}
