<?php
/**
 * "Buy as a gift" on a game product. The buyer pays the normal price with a gateway that really collects the money
 * (never cash on delivery). Once the order is PAID the shop issues the gift exactly once (see GiftIssuer):
 *  - "show": one single-use gift code per unit, shown to the buyer on the order page until it is used; never emailed.
 *  - "send" to a REGISTERED customer (account email, or the phone on the account): a paid order on the recipient's
 *    account and an email telling them about it. No code exists in this case.
 *  - "send" to an email WITHOUT an account: the code is emailed to that address and also shown to the buyer on the
 *    order page until it is used.
 *
 * Plaintext codes are never stored (not in notes, logs, audit rows or meta); the shown ones are sealed with SecretBox.
 * A refunded, cancelled or failed order disables its unused codes. Feature `buy_as_gift` (off by default).
 *
 * The rules live in GiftPolicy / GiftIssuer (unit-tested); this class and WcGiftPort are the WooCommerce glue.
 *
 * @package DrWallet
 */

namespace DrWallet\Codes;

use DrWallet\Features;
use DrWallet\FeatureGate;
use DrWallet\Settings;

final class BuyAsGift {

	const PRODUCT_META  = '_dr_wallet_buy_as_gift';
	const CART_KEY      = 'dr_wallet_gift';
	const ITEM_META     = '_dr_wallet_gift';
	const ORDER_CODES   = '_dr_wallet_gift_codes';     // [ ['id'=>int,'sealed'=>string,'sent'=>0|1], ... ] still unused.
	const ORDER_CODE_ID = '_dr_wallet_gift_code_ids';  // int[]: every code issued for the order.
	const ORDER_ORDERS  = '_dr_wallet_gift_orders';    // int[]: recipient orders created from the order.
	const ORDER_ISSUED  = '_dr_wallet_gift_issued';    // '' | 'issuing' | 'done' | 'failed' (older orders: a count).
	const ORDER_ATTEMPT = '_dr_wallet_gift_attempt';   // Bumped by the admin retry: part of the lock key.
	const ORDER_REFUSED = '_dr_wallet_gift_refused';   // 'yes' once the "not issued" note was written.
	const ORDER_REVOKED = '_dr_wallet_gift_revoked';   // 'yes' once the unused codes were disabled.
	/** On a RECIPIENT order: the buyer order it came from. Such orders earn no cashback and cannot be paid. */
	const RECIPIENT_META = '_dr_wallet_gift_from_order';
	const MAX_UNITS      = GiftPolicy::MAX_UNITS;

	const ADD_ACTION = 'dr_wallet_gift_add';
	const ADD_NONCE  = 'dr_wallet_gift_add_nonce';
	const ADD_FLAG   = 'dr_wallet_gift_add';

	const RETRY_ACTION = 'dr_wallet_gift_retry';

	const MODE_SHOW = 'show';
	const MODE_SEND = 'send';

	/* ---------------- pure helpers ---------------- */

	/** Last 10 digits of a phone number (Egyptian mobile numbers, with or without +20 / 0). '' when too short. */
	public static function phoneKey( string $raw ): string {
		$digits = (string) preg_replace( '/\D+/', '', $raw );
		return strlen( $digits ) >= 10 ? substr( $digits, -10 ) : '';
	}

	/** Input checked before anything is written: 'show' or 'send'. */
	public static function validMode( string $mode ): bool {
		return self::MODE_SHOW === $mode || self::MODE_SEND === $mode;
	}

	/* ---------------- eligibility ---------------- */

	/** Feature on, the game (or its parent product) flagged, and gift codes for games switched on. */
	public static function eligible( int $productId ): bool {
		if ( $productId <= 0 || ! Features::enabled( 'buy_as_gift' ) || ! FeatureGate::codesAllowed( Features::all(), 'gift_card_game' ) ) {
			return false;
		}
		$product = wc_get_product( $productId );
		if ( ! $product ) {
			return false;
		}
		$ids = array( $productId );
		if ( $product->get_parent_id() > 0 ) {
			$ids[] = (int) $product->get_parent_id();
		}
		foreach ( $ids as $id ) {
			if ( 'yes' === get_post_meta( $id, self::PRODUCT_META, true ) ) {
				return true;
			}
		}
		return false;
	}

	/** Registered customer with this account email, 0 when none. */
	public static function userByEmail( string $email ): int {
		$user = get_user_by( 'email', sanitize_email( $email ) );
		return $user ? (int) $user->ID : 0;
	}

	/** Registered customer whose account phone ends with these 10 digits. 0 when none or more than one. */
	public static function userByPhone( string $key ): int {
		if ( '' === $key ) {
			return 0;
		}
		$ids = get_users(
			array(
				'meta_key'     => 'billing_phone', // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'   => $key, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_compare' => 'LIKE',
				'fields'       => 'ID',
				'number'       => 2,
			)
		);
		return 1 === count( $ids ) ? (int) $ids[0] : 0;
	}

	/** True when the order was created for a gift recipient (duck-typed: anything with get_meta()). */
	public static function isRecipientOrder( $order ): bool {
		return is_object( $order ) && method_exists( $order, 'get_meta' ) && '' !== (string) $order->get_meta( self::RECIPIENT_META );
	}

	/** Gateways that collect no money: never offered for a gift, never issued for. */
	public static function unpaidGateways(): array {
		return \DrWallet\TopupPolicy::idList( apply_filters( 'dr_wallet_gift_unpaid_gateways', GiftPolicy::UNPAID_GATEWAYS ), GiftPolicy::UNPAID_GATEWAYS, false ); // A deny-list: a site may list dr_wallet here.
	}

	/* ---------------- wiring ---------------- */

	public function register(): void {
		add_action( 'woocommerce_product_options_general_product_data', array( $this, 'product_field' ) );
		add_action( 'woocommerce_process_product_meta', array( $this, 'save_product_field' ) );
		add_action( 'woocommerce_after_add_to_cart_form', array( $this, 'product_form' ) );
		add_action( 'template_redirect', array( $this, 'handle_add' ) );
		add_filter( 'woocommerce_get_item_data', array( $this, 'show_item_data' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'save_line' ), 10, 4 );
		// Quantity cap, enforced on the server wherever a quantity can change.
		add_filter( 'woocommerce_update_cart_validation', array( $this, 'limit_cart_update' ), 10, 4 );
		add_action( 'woocommerce_check_cart_items', array( $this, 'clamp_cart' ) );
		add_filter( 'woocommerce_store_api_product_quantity_maximum', array( $this, 'store_api_maximum' ), 10, 3 );
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'validate_checkout' ), 10, 2 );
		// A gift is paid for real: no cash on delivery (or other gateway that collects nothing).
		add_filter( 'woocommerce_available_payment_gateways', array( $this, 'filter_gateways' ), 95, 1 );
		add_action( 'woocommerce_order_status_processing', array( $this, 'issue' ), 20, 1 );
		add_action( 'woocommerce_order_status_completed', array( $this, 'issue' ), 20, 1 );
		add_action( 'woocommerce_payment_complete', array( $this, 'issue' ), 20, 1 );
		foreach ( array( 'cancelled', 'refunded', 'failed' ) as $status ) {
			add_action( 'woocommerce_order_status_' . $status, array( $this, 'revoke' ), 20, 1 );
		}
		add_action( 'woocommerce_order_details_after_order_table', array( $this, 'show_codes' ), 10, 1 );
		add_filter( 'woocommerce_order_actions', array( $this, 'order_actions' ), 10, 2 );
		add_action( 'woocommerce_order_action_' . self::RETRY_ACTION, array( $this, 'retry' ), 10, 1 );
		// A recipient order is paid by the buyer's order, never through a payment page.
		add_filter( 'woocommerce_valid_order_statuses_for_payment', array( $this, 'block_recipient_payment' ), 99, 2 );
		add_filter( 'woocommerce_valid_order_statuses_for_payment_complete', array( $this, 'block_recipient_payment' ), 99, 2 );
	}

	public function product_field(): void {
		woocommerce_wp_checkbox(
			array(
				'id'          => self::PRODUCT_META,
				'label'       => __( 'Buy as a gift', 'dr-wallet' ),
				'description' => __( 'Show the "Buy as a gift" option on this game. Needs the Buy as a gift switch in Dr Wallet settings.', 'dr-wallet' ),
			)
		);
	}

	public function save_product_field( $productId ): void {
		update_post_meta( (int) $productId, self::PRODUCT_META, isset( $_POST[ self::PRODUCT_META ] ) ? 'yes' : 'no' ); // phpcs:ignore WordPress.Security.NonceVerification -- WooCommerce verifies its product nonce.
	}

	/**
	 * Gift box under the add-to-cart form (its own form, never nested inside WooCommerce's one). A variable game needs
	 * at least one variation; each chosen variation (with its quantity) becomes its own cart line with the same gift choice.
	 */
	public function product_form(): void {
		$pid = (int) get_the_ID();
		if ( ! is_user_logged_in() || ! self::eligible( $pid ) ) {
			return;
		}
		$product = wc_get_product( $pid );
		if ( ! $product ) {
			return;
		}
		echo '<div class="dr-wallet-gift-box"><h3>' . esc_html__( 'Buy as a gift', 'dr-wallet' ) . '</h3>';
		echo '<form method="post" action="' . esc_url( get_permalink( $pid ) ) . '">';
		wp_nonce_field( self::ADD_ACTION, self::ADD_NONCE );
		echo '<input type="hidden" name="' . esc_attr( self::ADD_FLAG ) . '" value="1" />';
		echo '<input type="hidden" name="dr_wallet_gift_product" value="' . (int) $pid . '" />';
		if ( $product->is_type( 'variable' ) ) {
			echo '<p>' . esc_html__( 'Choose one or more variations, and the quantity of each.', 'dr-wallet' ) . '</p>';
			foreach ( $product->get_children() as $vid ) {
				$v = wc_get_product( (int) $vid );
				if ( ! $v || ! $v->is_purchasable() || ! $v->is_in_stock() ) {
					continue;
				}
				$label = wc_get_formatted_variation( $v, true, false );
				$label = '' !== $label ? $label : $v->get_name();
				printf(
					'<p><label><input type="checkbox" name="gift_variations[%1$d]" value="1" /> %2$s</label> <input type="number" name="gift_qty[%1$d]" min="1" max="%3$d" value="1" style="width:4.5em" /></p>',
					(int) $vid,
					esc_html( $label ),
					(int) self::MAX_UNITS
				);
			}
		} else {
			printf(
				'<p><label>%1$s <input type="number" name="gift_qty[%2$d]" min="1" max="%3$d" value="1" style="width:4.5em" /></label></p>',
				esc_html__( 'Quantity', 'dr-wallet' ),
				(int) $pid,
				(int) self::MAX_UNITS
			);
		}
		echo '<p><label><input type="radio" name="dr_wallet_gift_mode" value="' . esc_attr( self::MODE_SHOW ) . '" checked /> ' . esc_html__( 'Show me the code', 'dr-wallet' ) . '</label><br />';
		echo '<label><input type="radio" name="dr_wallet_gift_mode" value="' . esc_attr( self::MODE_SEND ) . '" /> ' . esc_html__( 'Send it to someone else', 'dr-wallet' ) . '</label></p>';
		echo '<p><label>' . esc_html__( 'Their email, or the phone number on their account', 'dr-wallet' ) . ' <input type="text" name="dr_wallet_gift_to" autocomplete="off" /></label></p>';
		echo '<p><button type="submit" class="button">' . esc_html__( 'Add gift to cart', 'dr-wallet' ) . '</button></p></form></div>';
	}

	/** Handles the gift box: one cart line per chosen variation (or the simple product), all with the same gift choice. */
	public function handle_add(): void {
		if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) || empty( $_POST[ self::ADD_FLAG ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$pid  = isset( $_POST['dr_wallet_gift_product'] ) ? absint( wp_unslash( $_POST['dr_wallet_gift_product'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$back = $pid > 0 ? get_permalink( $pid ) : wc_get_page_permalink( 'shop' );
		$fail = static function ( string $msg ) use ( $back ) {
			wc_add_notice( $msg, 'error' );
			wp_safe_redirect( $back );
			exit;
		};
		$nonce = isset( $_POST[ self::ADD_NONCE ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::ADD_NONCE ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! wp_verify_nonce( $nonce, self::ADD_ACTION ) ) {
			$fail( __( 'Security check failed, please try again.', 'dr-wallet' ) );
		}
		if ( ! is_user_logged_in() || ! self::eligible( $pid ) || ! function_exists( 'WC' ) || ! WC()->cart ) {
			$fail( __( 'Buy as a gift is not available for this product or your account.', 'dr-wallet' ) );
		}
		$product = wc_get_product( $pid );
		$mode    = isset( $_POST['dr_wallet_gift_mode'] ) ? sanitize_key( wp_unslash( $_POST['dr_wallet_gift_mode'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! $product || ! self::validMode( $mode ) ) {
			$fail( __( 'Choose how the gift is delivered.', 'dr-wallet' ) );
		}
		$to     = isset( $_POST['dr_wallet_gift_to'] ) ? sanitize_text_field( wp_unslash( $_POST['dr_wallet_gift_to'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$choice = array( 'mode' => $mode, 'to_user' => 0, 'to_email' => '' );
		if ( self::MODE_SEND === $mode ) {
			$uid = get_current_user_id();
			$me  = wp_get_current_user();
			// Its own bucket per buyer (the first argument only names the bucket), so guessing phones is slowed down
			// without touching the code-redemption throttle.
			$throttle = new AttemptThrottle( 'get_transient', 'set_transient', 'time', Settings::code_attempts_max(), RateLimiter::DEFAULT_WINDOW );
			$bucket   = 'gift-recipient|' . $uid;
			$allowed  = $throttle->check( $bucket, 0 )['allowed'];
			$found    = $allowed
				? GiftPolicy::recipient( $to, $uid, $me ? (string) $me->user_email : '', array( __CLASS__, 'userByEmail' ), array( __CLASS__, 'userByPhone' ) )
				: null;
			if ( null === $found ) {
				if ( $allowed ) {
					$throttle->recordFailure( $bucket, 0 );
				}
				// One answer for every refusal: unknown, ambiguous, yourself, badly typed or too many tries.
				$fail( __( 'We could not use that email or phone number for the gift. Check it, or choose to see the code yourself.', 'dr-wallet' ) );
			}
			$choice = array( 'mode' => $mode ) + $found;
		}
		$qtys = isset( $_POST['gift_qty'] ) && is_array( $_POST['gift_qty'] ) ? wp_unslash( $_POST['gift_qty'] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification
		$lines = array(); // [product id, variation id, qty, attributes]
		if ( $product->is_type( 'variable' ) ) {
			$chosen = isset( $_POST['gift_variations'] ) && is_array( $_POST['gift_variations'] ) ? array_keys( wp_unslash( $_POST['gift_variations'] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification
			foreach ( $chosen as $vidRaw ) {
				$vid = absint( $vidRaw );
				$v   = $vid > 0 ? wc_get_product( $vid ) : null;
				if ( ! $v || (int) $v->get_parent_id() !== $pid || ! $v->is_purchasable() || ! $v->is_in_stock() ) {
					continue;
				}
				$lines[] = array( $pid, $vid, self::qty( isset( $qtys[ $vid ] ) ? $qtys[ $vid ] : 1 ), $v->get_variation_attributes() );
			}
			if ( empty( $lines ) ) {
				$fail( __( 'Choose at least one variation of this game for the gift.', 'dr-wallet' ) );
			}
		} else {
			$lines[] = array( $pid, 0, self::qty( isset( $qtys[ $pid ] ) ? $qtys[ $pid ] : 1 ), array() );
		}
		$added = 0;
		foreach ( $lines as $line ) {
			$data = array(
				self::CART_KEY => $choice,
				'unique_key'   => md5( uniqid( '', true ) ), // Gift lines never merge with normal lines.
			);
			if ( false !== WC()->cart->add_to_cart( $line[0], $line[2], $line[1], $line[3], $data ) ) {
				++$added;
			}
		}
		if ( 0 === $added ) {
			$fail( __( 'Could not add the gift to your cart. Please try again.', 'dr-wallet' ) );
		}
		/* translators: %d: number of gift lines added to the cart. */
		wc_add_notice( sprintf( __( '%d gift line(s) added to your cart.', 'dr-wallet' ), $added ), 'success' );
		wp_safe_redirect( wc_get_cart_url() );
		exit;
	}

	/** Quantity clamped to 1..MAX_UNITS. */
	private static function qty( $raw ): int {
		return GiftPolicy::clampQty( absint( $raw ) );
	}

	public function show_item_data( $items, $cartItem ) {
		if ( isset( $cartItem[ self::CART_KEY ] ) && GiftPolicy::isGift( $cartItem[ self::CART_KEY ] ) ) {
			// The same words whether or not the recipient has an account.
			$value   = self::MODE_SEND === $cartItem[ self::CART_KEY ]['mode'] ? __( 'Sent to the person you chose', 'dr-wallet' ) : __( 'Code shown to you', 'dr-wallet' );
			$items[] = array( 'name' => __( 'Buy as a gift', 'dr-wallet' ), 'value' => $value );
		}
		return $items;
	}

	/** @param \WC_Order_Item_Product $item */
	public function save_line( $item, $cartKey, $values, $order ): void {
		if ( isset( $values[ self::CART_KEY ] ) && GiftPolicy::isGift( $values[ self::CART_KEY ] ) ) {
			$item->add_meta_data( self::ITEM_META, $values[ self::CART_KEY ], true );
		}
	}

	/* ---------------- quantity cap ---------------- */

	private static function capMessage(): string {
		/* translators: %d: the most units one gift line may hold. */
		return sprintf( __( 'A gift line can hold at most %d units.', 'dr-wallet' ), self::MAX_UNITS );
	}

	/** @return array[] Cart items as GiftPolicy::overLimit() wants them. */
	private static function cartItems(): array {
		$items = array();
		if ( function_exists( 'WC' ) && WC()->cart ) {
			foreach ( WC()->cart->get_cart() as $key => $item ) {
				$items[ $key ] = array(
					'gift'     => isset( $item[ self::CART_KEY ] ) && GiftPolicy::isGift( $item[ self::CART_KEY ] ),
					'quantity' => (int) $item['quantity'],
				);
			}
		}
		return $items;
	}

	private static function cartHasGift(): bool {
		foreach ( self::cartItems() as $item ) {
			if ( $item['gift'] ) {
				return true;
			}
		}
		return false;
	}

	/** Cart page "Update cart": a gift line above the cap is refused (the old quantity stays). */
	public function limit_cart_update( $passed, $cartKey, $values, $quantity ) {
		if ( $passed && isset( $values[ self::CART_KEY ] ) && GiftPolicy::isGift( $values[ self::CART_KEY ] ) && (int) $quantity > 0 && ! GiftPolicy::qtyAllowed( (int) $quantity ) ) {
			wc_add_notice( self::capMessage(), 'error' );
			return false;
		}
		return $passed;
	}

	/** Cart and checkout checks (any other way a quantity got in): a gift line above the cap is brought down to it. */
	public function clamp_cart(): void {
		$over = GiftPolicy::overLimit( self::cartItems() );
		foreach ( $over as $key ) {
			WC()->cart->set_quantity( $key, self::MAX_UNITS, true );
		}
		if ( ! empty( $over ) && function_exists( 'wc_add_notice' ) && ! wc_has_notice( self::capMessage(), 'error' ) ) {
			wc_add_notice( self::capMessage(), 'error' ); // The quantity is already corrected; this only explains it.
		}
	}

	/** Block cart / checkout: the quantity selector of a gift line stops at the cap. */
	public function store_api_maximum( $value, $product = null, $cartItem = null ) {
		if ( is_array( $cartItem ) && isset( $cartItem[ self::CART_KEY ] ) && GiftPolicy::isGift( $cartItem[ self::CART_KEY ] ) ) {
			return (int) $value > 0 ? min( (int) $value, self::MAX_UNITS ) : self::MAX_UNITS;
		}
		return $value;
	}

	/**
	 * Last check before the order is created: the cap, and a gateway that collects the money.
	 *
	 * @param array     $data   Posted checkout data.
	 * @param \WP_Error $errors Errors.
	 */
	public function validate_checkout( $data, $errors ): void {
		if ( ! empty( GiftPolicy::overLimit( self::cartItems() ) ) ) {
			$errors->add( 'dr_wallet_gift_qty', self::capMessage() );
		}
		$method = is_array( $data ) && isset( $data['payment_method'] ) ? (string) $data['payment_method'] : '';
		if ( '' !== $method && self::cartHasGift() && in_array( $method, self::unpaidGateways(), true ) ) {
			$errors->add( 'dr_wallet_gift_gateway', __( 'A gift must be paid online. Choose another payment method.', 'dr-wallet' ) );
		}
	}

	/* ---------------- payment ---------------- */

	/** @param array $gateways Available gateways keyed by id. */
	public function filter_gateways( $gateways ) {
		if ( ! is_array( $gateways ) || empty( $gateways ) || ( is_admin() && ! wp_doing_ajax() ) ) {
			return $gateways;
		}
		$hasGift = false;
		if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-pay' ) ) {
			$order   = wc_get_order( absint( get_query_var( 'order-pay' ) ) ); // Paying for an existing order: its lines decide.
			$hasGift = $order && ! empty( self::giftLines( $order ) );
		} else {
			$hasGift = self::cartHasGift();
		}
		$keep = GiftPolicy::payableGateways( array_keys( $gateways ), $hasGift, self::unpaidGateways() );
		return array_intersect_key( $gateways, array_flip( $keep ) );
	}

	/**
	 * @param string[]       $statuses Statuses.
	 * @param \WC_Order|null $order    Order.
	 */
	public function block_recipient_payment( $statuses, $order = null ) {
		return self::isRecipientOrder( $order ) ? array() : $statuses;
	}

	/* ---------------- issuing ---------------- */

	/**
	 * @param \WC_Order $order
	 * @return array[] Gift lines: product_id, variation_id, qty, gift.
	 */
	public static function giftLines( $order ): array {
		$lines = array();
		foreach ( $order->get_items() as $item ) {
			$gift = $item->get_meta( self::ITEM_META, true );
			if ( GiftPolicy::isGift( $gift ) ) {
				$lines[] = array(
					'product_id'   => (int) $item->get_product_id(),
					'variation_id' => (int) $item->get_variation_id(),
					'qty'          => (int) $item->get_quantity(),
					'gift'         => $gift,
				);
			}
		}
		return $lines;
	}

	/**
	 * A status change of an order: issue the gift once, and only for an order that holds gift lines, is paid
	 * (WC_Order::is_paid()) and was not paid through a gateway that collects nothing. Ordinary orders are untouched.
	 */
	public function issue( $orderId ): void {
		$order = wc_get_order( (int) $orderId );
		if ( ! $order ) {
			return;
		}
		$lines = self::giftLines( $order );
		if ( empty( $lines ) || '' !== (string) $order->get_meta( self::ORDER_ISSUED ) ) { // Orders paid before a switch change still get their gift.
			return;
		}
		try {
			$res = GiftIssuer::run(
				array(
					'buyer'  => (int) $order->get_user_id(),
					'paid'   => (bool) $order->is_paid(),
					'method' => (string) $order->get_payment_method(),
					'unpaid' => self::unpaidGateways(),
					'lines'  => $lines,
				),
				new WcGiftPort( $order, \DrWallet\Plugin::codes(), \DrWallet\Plugin::store() )
			);
		} catch ( \Throwable $e ) {
			error_log( 'Dr Wallet: gift issuing failed for order ' . (int) $orderId . ': ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			return;
		}
		if ( GiftIssuer::UNPAID === $res['status'] && 'unpaid_gateway' === $res['reason'] && 'yes' !== $order->get_meta( self::ORDER_REFUSED ) ) {
			$order->update_meta_data( self::ORDER_REFUSED, 'yes' );
			$order->add_order_note( __( 'Buy as a gift: nothing was issued. A gift needs a real payment, and this order uses a payment method that collects none (such as cash on delivery).', 'dr-wallet' ) );
			$order->save();
		}
	}

	/** Refunded, cancelled or failed: the unused codes this order issued can no longer be redeemed. */
	public function revoke( $orderId ): void {
		$order = wc_get_order( (int) $orderId );
		if ( ! $order || 'yes' === $order->get_meta( self::ORDER_REVOKED ) ) {
			return;
		}
		$ids = $order->get_meta( self::ORDER_CODE_ID );
		$ids = is_array( $ids ) ? array_map( 'intval', $ids ) : array();
		$old = $order->get_meta( self::ORDER_CODES ); // Orders issued before the id list existed.
		foreach ( is_array( $old ) ? $old : array() as $entry ) {
			if ( is_array( $entry ) && isset( $entry['id'] ) ) {
				$ids[] = (int) $entry['id'];
			}
		}
		$orders = $order->get_meta( self::ORDER_ORDERS );
		$orders = is_array( $orders ) ? array_filter( array_map( 'intval', $orders ) ) : array();
		if ( empty( $ids ) && empty( $orders ) ) {
			return;
		}
		try {
			$done = \DrWallet\Plugin::codes()->revokeUnused( (int) $order->get_user_id(), $ids, 'order ' . $order->get_status() );
			$order->update_meta_data( self::ORDER_REVOKED, 'yes' );
			if ( ! empty( $ids ) ) {
				/* translators: 1: number of codes disabled, 2: number of codes issued for the order. */
				$order->add_order_note( sprintf( __( 'Buy as a gift: %1$d unused code(s) of %2$d were disabled. Codes already used are not affected.', 'dr-wallet' ), count( $done ), count( array_unique( $ids ) ) ) );
			}
			if ( ! empty( $orders ) ) {
				/* translators: %s: order numbers. */
				$order->add_order_note( sprintf( __( 'Buy as a gift: this order created gift order(s) %s on other accounts. They were NOT changed automatically; review them.', 'dr-wallet' ), '#' . implode( ', #', $orders ) ) );
			}
			$order->save();
		} catch ( \Throwable $e ) {
			error_log( 'Dr Wallet: disabling gift codes failed for order ' . (int) $orderId . ': ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			$order->add_order_note( __( 'Buy as a gift: the unused codes of this order could NOT be disabled automatically. Disable them in Codes.', 'dr-wallet' ) );
		}
	}

	/** Order actions box: retry, only on an order whose issuing failed (everything was rolled back). */
	public function order_actions( $actions, $order = null ) {
		if ( ! $order instanceof \WC_Order ) {
			global $theorder;
			$order = $theorder instanceof \WC_Order ? $theorder : null;
		}
		if ( is_array( $actions ) && $order && 'failed' === $order->get_meta( self::ORDER_ISSUED ) ) {
			$actions[ self::RETRY_ACTION ] = __( 'Buy as a gift: issue the gift again', 'dr-wallet' );
		}
		return $actions;
	}

	/** @param \WC_Order $order */
	public function retry( $order ): void {
		if ( ! $order instanceof \WC_Order || 'failed' !== $order->get_meta( self::ORDER_ISSUED ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$order->update_meta_data( self::ORDER_ATTEMPT, (int) $order->get_meta( self::ORDER_ATTEMPT ) + 1 ); // A new lock key.
		$order->delete_meta_data( self::ORDER_ISSUED );
		$order->save();
		$this->issue( (int) $order->get_id() );
	}

	/**
	 * Buyer's order page: the codes still unused (sealed ones are opened here only, never stored in clear). A used
	 * code disappears for good; a disabled one (refund) is hidden.
	 */
	public function show_codes( $order ): void {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( (int) $order );
		if ( ! $order || (int) $order->get_user_id() <= 0 || (int) $order->get_user_id() !== get_current_user_id() ) {
			return;
		}
		$list = $order->get_meta( self::ORDER_CODES );
		if ( empty( $list ) || ! is_array( $list ) ) {
			return;
		}
		$keep  = array();
		$show  = array();
		$svc   = \DrWallet\Plugin::codes();
		$key   = SecretBox::key( Secret::get() );
		$sent  = false;
		foreach ( $list as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['id'], $entry['sealed'] ) ) {
				continue;
			}
			$row = $svc->getCode( (int) $entry['id'] );
			if ( null === $row || (int) $row['used_count'] > 0 ) {
				continue; // Used (or gone): nothing to show, and the sealed copy is dropped.
			}
			$keep[] = $entry;
			if ( 'active' !== $row['status'] ) {
				continue;
			}
			$plain = SecretBox::open( (string) $entry['sealed'], $key );
			if ( null !== $plain ) {
				$show[] = $plain;
				$sent   = $sent || ! empty( $entry['sent'] );
			}
		}
		if ( ! empty( $show ) ) {
			echo '<section class="dr-wallet-gift-codes"><h2>' . esc_html__( 'Your gift code', 'dr-wallet' ) . '</h2>';
			foreach ( $show as $plain ) {
				echo '<p><code>' . esc_html( $plain ) . '</code></p>';
			}
			echo '<p>' . esc_html__( 'Give this code to the person who will receive the gift. It works once, on the Redeem Code page. It stays here until it is used.', 'dr-wallet' ) . '</p>';
			if ( $sent ) {
				echo '<p>' . esc_html__( 'We also emailed the code to the person you chose.', 'dr-wallet' ) . '</p>';
			}
			echo '</section>';
		}
		if ( count( $keep ) !== count( $list ) ) {
			$order->update_meta_data( self::ORDER_CODES, $keep );
			$order->save();
		}
	}
}
