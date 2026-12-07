<?php
/**
 * WooCommerce glue for codes: My Account endpoints, cart discount fee, order hooks, gift-card order + details step.
 *
 * NOT unit-tested (needs WordPress/WooCommerce). Decisions live in CodeService, DiscountMath, GiftCardFlow, RateLimiter.
 * The client never decides anything: the session only remembers WHICH code id the customer entered; amount, eligibility
 * and limits are recomputed from server state at every cart calculation and again before the order consumes a use.
 *
 * @package DrWallet
 */

namespace DrWallet\Codes;

use DrWallet\FeatureGate;
use DrWallet\Features;
use DrWallet\Money;
use DrWallet\Settings;
use DrWallet\Util;

class Redeem {

	const ENDPOINT      = 'dr-wallet-redeem';
	const GIFT_ENDPOINT = 'dr-wallet-gift';
	const ACTION        = 'dr_wallet_redeem';
	const NONCE         = 'dr_wallet_redeem_nonce';
	const GIFT_NONCE    = 'dr_wallet_gift_nonce';

	const SESSION_CODE     = 'dr_wallet_code_id';
	const SESSION_DISCOUNT = 'dr_wallet_code_discount';

	const META           = '_dr_wallet_code';
	const META_APPLIED   = '_dr_wallet_code_applied';
	const META_RELEASED  = '_dr_wallet_code_released';
	const META_GIFT      = '_dr_wallet_gift_code';
	const META_GIFT_DONE = '_dr_wallet_gift_done';
	const META_GAME      = '_dr_wallet_game_account';

	/** Reasons that make a remembered code useless for good (the session forgets it). */
	const PERMANENT = array( 'status', 'expired', 'used_up', 'locked', 'user_limit', 'type' );

	/** @var CodeService */
	private $svc;

	public function __construct( CodeService $svc ) {
		$this->svc = $svc;
	}

	public function register(): void {
		add_action( 'init', array( $this, 'add_endpoints' ) );
		add_filter( 'query_vars', array( $this, 'query_vars' ), 0 );
		add_filter( 'woocommerce_account_menu_items', array( $this, 'menu_item' ) );
		add_action( 'woocommerce_account_' . self::ENDPOINT . '_endpoint', array( $this, 'render_redeem' ) );
		add_action( 'woocommerce_account_' . self::GIFT_ENDPOINT . '_endpoint', array( $this, 'render_gift' ) );
		add_action( 'template_redirect', array( $this, 'handle_redeem' ) );
		add_action( 'template_redirect', array( $this, 'handle_gift' ) );
		// Priority 10: before the Phase 1 wallet fee (20), so the wallet only covers what is left after the discount.
		add_action( 'woocommerce_cart_calculate_fees', array( $this, 'apply_discount_fee' ), 10 );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'attach_to_order' ), 10, 1 );
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'consume_for_order' ), 10, 3 );
		foreach ( array( 'cancelled', 'refunded' ) as $status ) {
			add_action( 'woocommerce_order_status_' . $status, array( $this, 'release_for_order' ), 10, 1 );
		}
		add_filter( 'woocommerce_cancel_unpaid_order', array( $this, 'keep_gift_orders' ), 10, 2 );
		// A gift order leaves `pending` only through handle_gift() (which consumes the code), never via a payment path.
		add_filter( 'woocommerce_valid_order_statuses_for_payment', array( $this, 'block_gift_payment' ), 99, 2 );
		add_filter( 'woocommerce_valid_order_statuses_for_payment_complete', array( $this, 'block_gift_payment' ), 99, 2 );
	}

	/**
	 * @param string[]       $statuses Statuses.
	 * @param \WC_Order|null $order    Order.
	 */
	public function block_gift_payment( $statuses, $order = null ) {
		if ( $order && is_object( $order ) && method_exists( $order, 'get_meta' ) && $order->get_meta( self::META_GIFT ) && 'yes' !== $order->get_meta( self::META_GIFT_DONE ) ) {
			return array();
		}
		return $statuses;
	}

	/* ---------------- endpoints ---------------- */

	public function add_endpoints(): void {
		add_rewrite_endpoint( self::ENDPOINT, EP_ROOT | EP_PAGES );
		add_rewrite_endpoint( self::GIFT_ENDPOINT, EP_ROOT | EP_PAGES );
		if ( '1' !== get_option( 'dr_wallet_rewrite_flushed_codes', '' ) ) {
			flush_rewrite_rules( false ); // Once, so the new endpoints resolve without visiting Permalinks.
			update_option( 'dr_wallet_rewrite_flushed_codes', '1' );
		}
	}

	/** @param array $vars Query vars. */
	public function query_vars( $vars ) {
		$vars[] = self::ENDPOINT;
		$vars[] = self::GIFT_ENDPOINT;
		return $vars;
	}

	/** @param array $items My Account menu. */
	public function menu_item( $items ) {
		if ( ! is_user_logged_in() || ! $this->allowed() ) {
			return $items; // Codes off: no "Redeem a code" entry.
		}
		$new = array();
		foreach ( $items as $k => $label ) {
			if ( 'customer-logout' === $k ) {
				$new[ self::ENDPOINT ] = __( 'Redeem Code', 'dr-wallet' );
			}
			$new[ $k ] = $label;
		}
		if ( ! isset( $new[ self::ENDPOINT ] ) ) {
			$new[ self::ENDPOINT ] = __( 'Redeem Code', 'dr-wallet' );
		}
		return $new;
	}

	/**
	 * Is the codes system (or one code type) switched on right now? Read on every call so a changed switch applies at once.
	 *
	 * @param string|null $type wallet_credit|cart_discount|gift_card_game, null = the master switch only.
	 */
	private function allowed( ?string $type = null ): bool {
		return FeatureGate::codesAllowed( Features::all(), $type );
	}

	private function throttle(): AttemptThrottle {
		return new AttemptThrottle(
			'get_transient',
			'set_transient',
			'time',
			Settings::code_attempts_max(),
			RateLimiter::DEFAULT_WINDOW
		);
	}

	private function post( string $key ): string {
		return isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- callers verify the nonce first.
	}

	/* ---------------- redeem form ---------------- */

	public function render_redeem(): void {
		if ( ! is_user_logged_in() ) {
			return;
		}
		if ( ! $this->allowed() ) {
			echo '<p>' . esc_html__( 'Codes are not available right now.', 'dr-wallet' ) . '</p>';
			return;
		}
		echo '<form method="post" class="dr-wallet-redeem-form">';
		wp_nonce_field( self::ACTION, self::NONCE );
		echo '<input type="hidden" name="dr_wallet_redeem_action" value="1" />';
		echo '<p class="form-row"><label for="dr_wallet_code">' . esc_html__( 'Code', 'dr-wallet' ) . '</label> ';
		echo '<input type="text" name="code" id="dr_wallet_code" autocomplete="off" maxlength="64" required /></p>';
		echo '<p class="description">' . esc_html__( 'For a game code, also fill in your details below: the game order is created right away.', 'dr-wallet' ) . '</p>';
		$fields = array(
			'billing_first_name' => __( 'First name', 'dr-wallet' ),
			'billing_last_name'  => __( 'Last name', 'dr-wallet' ),
			'billing_phone'      => __( 'Phone', 'dr-wallet' ),
			'game_account'       => __( 'Game account ID', 'dr-wallet' ),
		);
		foreach ( $fields as $name => $label ) {
			printf( '<p class="form-row"><label for="drr_%1$s">%2$s</label> <input type="text" id="drr_%1$s" name="%1$s" autocomplete="off" /></p>', esc_attr( $name ), esc_html( $label ) );
		}
		echo '<p><button type="submit" class="button">' . esc_html__( 'Redeem', 'dr-wallet' ) . '</button></p></form>';
		if ( function_exists( 'WC' ) && WC()->session && WC()->session->get( self::SESSION_CODE ) ) {
			echo '<p>' . esc_html__( 'A discount code is saved for your next checkout.', 'dr-wallet' ) . '</p>';
		}
	}

	public function handle_redeem(): void {
		if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) || empty( $_POST['dr_wallet_redeem_action'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		if ( ! $this->allowed() ) { // Off: refuse before reading anything else; nothing is looked up or written.
			wc_add_notice( __( 'Codes are not available right now.', 'dr-wallet' ), 'error' );
			return;
		}
		if ( ! is_user_logged_in() ) {
			wc_add_notice( __( 'Please log in to redeem a code.', 'dr-wallet' ), 'error' );
			return;
		}
		if ( ! wp_verify_nonce( $this->post( self::NONCE ), self::ACTION ) ) {
			wc_add_notice( __( 'Security check failed, please try again.', 'dr-wallet' ), 'error' );
			return;
		}
		$uid      = get_current_user_id();
		$ip       = Util::client_ip();
		$throttle = $this->throttle();
		$gate     = $throttle->check( $ip, $uid );
		if ( ! $gate['allowed'] ) {
			/* translators: %d: minutes to wait. */
			wc_add_notice( sprintf( __( 'Too many attempts. Try again in %d minutes.', 'dr-wallet' ), max( 1, (int) ceil( $gate['retry_after'] / 60 ) ) ), 'error' );
			return;
		}
		$invalid = static function () use ( $throttle, $ip, $uid ) {
			$throttle->recordFailure( $ip, $uid ); // Unknown, expired, used up, locked...: one generic message, one counted failure.
			wc_add_notice( __( 'Invalid code', 'dr-wallet' ), 'error' );
		};
		try {
			$row = $this->svc->lookupUsable( $this->post( 'code' ), $uid );
		} catch ( \Throwable $e ) {
			error_log( 'Dr Wallet: code lookup failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			wc_add_notice( __( 'Could not process the code. Please try again.', 'dr-wallet' ), 'error' );
			return;
		}
		if ( null === $row || ! $this->allowed( (string) $row['type'] ) ) {
			$invalid(); // A switched-off code type answers like any unknown code.
			return;
		}
		if ( CodeRules::normalize( $row['rules'] )['app_only'] ) {
			$invalid(); // App-only codes are not accepted on the website: same answer as an unknown code.
			return;
		}
		try {
			switch ( $row['type'] ) {
				case 'wallet_credit':
					$res = $this->svc->redeemWallet( (int) $row['id'], $uid );
					/* translators: %s: amount with currency code. */
					wc_add_notice( sprintf( __( '%s was added to your wallet.', 'dr-wallet' ), Money::fromDecimalString( (string) $res['amount'] )->toDecimalString( 2 ) . ' ' . $res['currency'] ), 'success' );
					break;
				case 'cart_discount':
					if ( WC()->session ) {
						WC()->session->set( self::SESSION_CODE, (int) $row['id'] );
					}
					wc_add_notice( __( 'The discount code was saved. It is applied at checkout when your cart qualifies.', 'dr-wallet' ), 'success' );
					break;
				case 'gift_card_game':
					$details = GiftCardFlow::validateDetails( $this->details_from_post() );
					if ( ! $details['complete'] ) {
						// Missing details: the code is NOT used and no order is created.
						wc_add_notice( __( 'Enter your name, phone and game account ID to receive your game. The code was not used.', 'dr-wallet' ), 'error' );
						return;
					}
					$orderId = $this->create_gift_order( $row, $uid );
					$order   = wc_get_order( $orderId );
					if ( ! $order ) {
						throw new \RuntimeException( 'Gift order missing.' );
					}
					$this->finish_gift( $order, $details['clean'], (int) $row['id'] );
					wc_add_notice( __( 'Your code was accepted. Your game order is being prepared.', 'dr-wallet' ), 'success' );
					wp_safe_redirect( $order->get_view_order_url() );
					exit;
				default:
					$invalid();
			}
		} catch ( CodeRejected $e ) {
			$invalid();
		} catch ( \Throwable $e ) {
			error_log( 'Dr Wallet: code redemption failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			wc_add_notice( __( 'Could not process the code. Please try again.', 'dr-wallet' ), 'error' );
		}
	}

	/* ---------------- cart discount ---------------- */

	private function completed_orders( int $uid ): int {
		$q = wc_get_orders(
			array(
				'customer_id' => $uid,
				'status'      => array( 'completed' ),
				'limit'       => 1,
				'paginate'    => true,
				'return'      => 'ids',
			)
		);
		return (int) $q->total;
	}

	/** @param \WC_Cart $cart Cart. */
	public function apply_discount_fee( $cart ): void {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}
		WC()->session->set( self::SESSION_DISCOUNT, null );
		if ( is_admin() && ! wp_doing_ajax() ) {
			return;
		}
		if ( ! $this->allowed( 'cart_discount' ) ) {
			return; // Off: no discount code is applied (a saved code stays saved).
		}
		$codeId = (int) WC()->session->get( self::SESSION_CODE );
		$uid    = get_current_user_id();
		if ( $codeId <= 0 || $uid <= 0 ) {
			return;
		}
		if ( \DrWallet\Topup::cartHoldsTopup( $cart ) && 'refuse' === \DrWallet\TopupPolicy::coupon( Settings::topup_allow_coupons() ) ) {
			if ( function_exists( 'wc_has_notice' ) && ! wc_has_notice( __( 'Discount codes cannot be used on a wallet top-up.', 'dr-wallet' ), 'error' ) ) {
				wc_add_notice( __( 'Discount codes cannot be used on a wallet top-up.', 'dr-wallet' ), 'error' );
			}
			return; // The code stays saved for a later cart without a top-up.
		}
		try {
			$code = $this->svc->getCode( $codeId );
			if ( null === $code ) {
				WC()->session->set( self::SESSION_CODE, null );
				return;
			}
			$currency = strtoupper( (string) get_woocommerce_currency() );
			$lines    = array();
			foreach ( $cart->get_cart() as $key => $item ) {
				$qty     = max( 1, (int) $item['quantity'] );
				$total   = (string) ( isset( $item['line_total'] ) ? $item['line_total'] : 0 );
				$lines[] = array(
					'key'          => (string) $key,
					'product_id'   => (int) $item['product_id'],
					'variation_id' => (int) ( isset( $item['variation_id'] ) ? $item['variation_id'] : 0 ),
					'category_ids' => wc_get_product_term_ids( (int) $item['product_id'], 'product_cat' ),
					'qty'          => $qty,
					'unit_price'   => Money::fromNumeric( $total )->toDecimalString( 2 ),
					'line_total'   => $total,
				);
			}
			$completed = 'any' === $code['rules']['order_rule'] ? 0 : $this->completed_orders( $uid );
			$res       = $this->svc->evaluateDiscount( $code, $uid, $lines, $currency, Settings::converter(), $completed );
		} catch ( \Throwable $e ) {
			error_log( 'Dr Wallet: discount evaluation failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			return; // No discount rather than a wrong one.
		}
		if ( ! $res['eligible'] ) {
			if ( in_array( $res['reason'], self::PERMANENT, true ) ) {
				WC()->session->set( self::SESSION_CODE, null );
			}
			return;
		}
		$cart->add_fee( __( 'Discount code', 'dr-wallet' ), -1 * (float) $res['amount']->toDecimalString( 2 ), false );
		WC()->session->set(
			self::SESSION_DISCOUNT,
			array(
				'code_id'  => $codeId,
				'amount'   => $res['amount']->toDecimalString( 2 ),
				'currency' => $currency,
			)
		);
	}

	/** @param \WC_Order $order Order being created. */
	public function attach_to_order( $order ): void {
		if ( ! WC()->session || get_current_user_id() <= 0 ) {
			return;
		}
		$d = WC()->session->get( self::SESSION_DISCOUNT );
		if ( is_array( $d ) && ! empty( $d['code_id'] ) ) {
			$order->update_meta_data( self::META, wp_json_encode( $d ) );
		}
	}

	/**
	 * Consume the use now that the order exists (key code:{id}:order:{order}). If the code stopped being usable in
	 * the meantime the order is cancelled and checkout is aborted with a message; the next attempt recalculates.
	 *
	 * @param int       $orderId Order id.
	 * @param array     $posted  Posted data (unused).
	 * @param \WC_Order $order   Order.
	 */
	public function consume_for_order( $orderId, $posted = array(), $order = null ): void {
		$order = $order ? $order : wc_get_order( $orderId );
		if ( ! $order ) {
			return;
		}
		$d = json_decode( (string) $order->get_meta( self::META ), true );
		if ( ! is_array( $d ) || empty( $d['code_id'] ) || 'yes' === $order->get_meta( self::META_APPLIED ) ) {
			return;
		}
		try {
			$this->svc->applyDiscount( (int) $d['code_id'], (int) $order->get_user_id(), (int) $orderId, Money::fromDecimalString( (string) $d['amount'] ), (string) $d['currency'] );
			$order->update_meta_data( self::META_APPLIED, 'yes' );
			$order->save();
			if ( WC()->session ) {
				WC()->session->set( self::SESSION_CODE, null );
				WC()->session->set( self::SESSION_DISCOUNT, null );
			}
		} catch ( \Throwable $e ) {
			if ( ! ( $e instanceof CodeRejected ) ) {
				error_log( 'Dr Wallet: applying discount code failed for order ' . (int) $orderId . ': ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			}
			if ( WC()->session ) {
				WC()->session->set( self::SESSION_CODE, null );
			}
			$order->update_status( 'cancelled', __( 'The discount code could not be applied, order cancelled.', 'dr-wallet' ) );
			throw new \Exception( esc_html__( 'The discount code is no longer valid. Please review your cart and try again.', 'dr-wallet' ) ); // phpcs:ignore WordPress.Exceptions.EscapeOutput
		}
	}

	/** @param int $orderId Order id. */
	public function release_for_order( $orderId ): void {
		$order = wc_get_order( $orderId );
		if ( ! $order || 'yes' !== $order->get_meta( self::META_APPLIED ) || 'yes' === $order->get_meta( self::META_RELEASED ) ) {
			return;
		}
		$d = json_decode( (string) $order->get_meta( self::META ), true );
		if ( ! is_array( $d ) || empty( $d['code_id'] ) ) {
			return;
		}
		try {
			$this->svc->releaseDiscount( (int) $d['code_id'], (int) $order->get_user_id(), (int) $orderId );
			$order->update_meta_data( self::META_RELEASED, 'yes' );
			$order->save();
			$order->add_order_note( __( 'Discount code use released.', 'dr-wallet' ) );
		} catch ( \Throwable $e ) {
			error_log( 'Dr Wallet: releasing discount code failed for order ' . (int) $orderId . ': ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			$order->add_order_note( __( 'The discount code use could NOT be released automatically.', 'dr-wallet' ) );
		}
	}

	/* ---------------- gift cards ---------------- */

	/**
	 * Pending order for the redeeming user holding the code's product. An open pending order of the same user and code
	 * is reused, so repeated submits never pile up orders. The code is NOT consumed here.
	 *
	 * The voucher covers the product: the line keeps the product's own price and a negative "Gift card" fee line brings
	 * the order total to 0, so no payment step is needed.
	 *
	 * @param array $code Code row.
	 * @return int Order id.
	 */
	private function create_gift_order( array $code, int $uid ): int {
		$existing = wc_get_orders(
			array(
				'customer_id' => $uid,
				'status'      => array( 'pending' ),
				'limit'       => 1,
				'return'      => 'ids',
				'meta_query'  => array( // phpcs:ignore WordPress.DB.SlowDBQuery
					array(
						'key'   => self::META_GIFT,
						'value' => (int) $code['id'],
					),
				),
			)
		);
		if ( ! empty( $existing ) ) {
			return (int) $existing[0];
		}
		// A chosen variation wins; older codes only have product_id. Stock is deliberately not checked (the total is 0).
		$product = wc_get_product( GiftProduct::targetId( $code['rules'] ) );
		$parent  = ( $product && $product->get_parent_id() > 0 ) ? wc_get_product( $product->get_parent_id() ) : null;
		if ( ! $product || 'publish' !== $product->get_status() || ( $product->get_parent_id() > 0 && ( ! $parent || 'publish' !== $parent->get_status() ) ) ) {
			throw new \RuntimeException( 'Gift card product is unavailable.' );
		}
		// A stored variation must still be a variation of the stored product.
		if ( ! empty( $code['rules']['variation_id'] ) && ( ! $product->is_type( 'variation' ) || (int) $product->get_parent_id() !== (int) $code['rules']['product_id'] ) ) {
			throw new \RuntimeException( 'Gift card product is unavailable.' );
		}
		$order = wc_create_order( array( 'customer_id' => $uid, 'status' => 'pending', 'created_via' => 'dr-wallet-gift' ) );
		if ( is_wp_error( $order ) ) {
			throw new \RuntimeException( $order->get_error_message() );
		}
		try {
			$order->add_product( $product, 1 );
			$order->update_meta_data( self::META_GIFT, (int) $code['id'] );
			$order->calculate_totals( false );
			$total = Money::fromNumeric( (string) $order->get_total() );
			if ( $total->isPositive() ) {
				$fee = new \WC_Order_Item_Fee();
				$fee->set_name( 'قسيمة هدية / Gift card' );
				$fee->set_total( '-' . $total->toDecimalString( 2 ) );
				$fee->set_tax_status( 'none' );
				$order->add_item( $fee );
				$order->calculate_totals( false );
			}
			$order->save();
			$this->svc->recordGiftOrder( (int) $code['id'], $uid, (int) $order->get_id() );
		} catch ( \Throwable $e ) {
			$order->delete( true );
			throw $e;
		}
		return (int) $order->get_id();
	}

	/** Gift orders wait for the customer's details: WooCommerce must not auto-cancel them as unpaid. */
	public function keep_gift_orders( $cancel, $order ) {
		return ( $order && $order->get_meta( self::META_GIFT ) ) ? false : $cancel;
	}

	/** @return \WC_Order|null The customer's own pending gift order. */
	private function gift_order( int $orderId ) {
		$order = $orderId > 0 ? wc_get_order( $orderId ) : null;
		if ( ! $order || (int) $order->get_user_id() !== get_current_user_id() || ! $order->get_meta( self::META_GIFT ) ) {
			return null;
		}
		return $order;
	}

	/** @param mixed $orderId Endpoint value (order id). */
	public function render_gift( $orderId = 0 ): void {
		if ( ! $this->allowed( 'gift_card_game' ) ) {
			echo '<p>' . esc_html__( 'Gift cards are not available right now.', 'dr-wallet' ) . '</p>';
			return;
		}
		$order = is_user_logged_in() ? $this->gift_order( absint( $orderId ) ) : null;
		if ( ! $order ) {
			echo '<p>' . esc_html__( 'Order not found.', 'dr-wallet' ) . '</p>';
			return;
		}
		if ( 'pending' !== $order->get_status() ) {
			echo '<p>' . esc_html__( 'Your details were received. We are preparing your order.', 'dr-wallet' ) . '</p>';
			return;
		}
		echo '<p>' . esc_html__( 'Complete your details to receive your game. Your gift code is used only when you submit them.', 'dr-wallet' ) . '</p>';
		echo '<form method="post" class="dr-wallet-gift-form">';
		wp_nonce_field( 'dr_wallet_gift_' . $order->get_id(), self::GIFT_NONCE );
		echo '<input type="hidden" name="dr_wallet_gift_action" value="1" /><input type="hidden" name="order_id" value="' . (int) $order->get_id() . '" />';
		$fields = array(
			'billing_first_name' => array( __( 'First name', 'dr-wallet' ), $order->get_billing_first_name() ),
			'billing_last_name'  => array( __( 'Last name', 'dr-wallet' ), $order->get_billing_last_name() ),
			'billing_phone'      => array( __( 'Phone', 'dr-wallet' ), $order->get_billing_phone() ),
			'game_account'       => array( __( 'Game account ID', 'dr-wallet' ), (string) $order->get_meta( self::META_GAME ) ),
		);
		foreach ( $fields as $name => $f ) {
			printf(
				'<p class="form-row"><label for="drg_%1$s">%2$s</label> <input type="text" id="drg_%1$s" name="%1$s" value="%3$s" required /></p>',
				esc_attr( $name ),
				esc_html( $f[0] ),
				esc_attr( $f[1] )
			);
		}
		echo '<p><button type="submit" class="button">' . esc_html__( 'Submit details', 'dr-wallet' ) . '</button></p></form>';
	}

	/** The four detail fields from the redeem form (same names as the gift details page). */
	private function details_from_post(): array {
		return array(
			'billing_first_name' => $this->post( 'billing_first_name' ),
			'billing_last_name'  => $this->post( 'billing_last_name' ),
			'billing_phone'      => $this->post( 'billing_phone' ),
			'game_account'       => $this->post( 'game_account' ),
		);
	}

	/**
	 * Save the customer's details on a pending gift order, consume the code (once per order) and move the order on.
	 * The code is consumed FIRST: a crash afterwards leaves a pending order that can be completed again.
	 *
	 * @param array $c Clean details from GiftCardFlow::validateDetails().
	 */
	private function finish_gift( \WC_Order $order, array $c, int $codeId ): void {
		$next = GiftCardFlow::nextStatus( true, $order->get_status() );
		$order->set_billing_first_name( $c['billing_first_name'] );
		$order->set_billing_last_name( $c['billing_last_name'] );
		$order->set_billing_phone( $c['billing_phone'] );
		$order->update_meta_data( self::META_GAME, $c['game_account'] );
		$order->save();
		$this->svc->completeGift( $codeId, (int) $order->get_user_id(), (int) $order->get_id() );
		if ( $next !== $order->get_status() ) {
			$order->update_status( $next, __( 'Gift card details completed by the customer.', 'dr-wallet' ) );
		}
		$order->update_meta_data( self::META_GIFT_DONE, 'yes' );
		$order->save();
	}

	public function handle_gift(): void {
		if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) || empty( $_POST['dr_wallet_gift_action'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		if ( ! $this->allowed( 'gift_card_game' ) ) { // Off: the code is not consumed and the order is left as it is.
			wc_add_notice( __( 'Gift cards are not available right now.', 'dr-wallet' ), 'error' );
			return;
		}
		if ( ! is_user_logged_in() ) {
			wc_add_notice( __( 'Please log in to continue.', 'dr-wallet' ), 'error' );
			return;
		}
		$orderId = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- the nonce action embeds the order id; verified next.
		if ( ! wp_verify_nonce( $this->post( self::GIFT_NONCE ), 'dr_wallet_gift_' . $orderId ) ) {
			wc_add_notice( __( 'Security check failed, please try again.', 'dr-wallet' ), 'error' );
			return;
		}
		$order = $this->gift_order( $orderId );
		if ( ! $order ) {
			wc_add_notice( __( 'Order not found.', 'dr-wallet' ), 'error' );
			return;
		}
		if ( 'pending' !== $order->get_status() ) {
			// Already completed, or cancelled by the shop: never consume the code or rewrite details for it.
			wc_add_notice( __( 'Your details were received. We are preparing your order.', 'dr-wallet' ), 'notice' );
			return;
		}
		$check = GiftCardFlow::validateDetails(
			array(
				'billing_first_name' => $this->post( 'billing_first_name' ),
				'billing_last_name'  => $this->post( 'billing_last_name' ),
				'billing_phone'      => $this->post( 'billing_phone' ),
				'game_account'       => $this->post( 'game_account' ),
			)
		);
		if ( ! $check['complete'] ) {
			wc_add_notice( __( 'Please fill in all the fields with valid values. Your order stays pending until then.', 'dr-wallet' ), 'error' );
			return;
		}
		try {
			$this->finish_gift( $order, $check['clean'], (int) $order->get_meta( self::META_GIFT ) );
			wc_add_notice( __( 'Thank you. Your details were received.', 'dr-wallet' ), 'success' );
			wp_safe_redirect( $order->get_view_order_url() );
			exit;
		} catch ( CodeRejected $e ) {
			wc_add_notice( __( 'This gift code can no longer be used. Your order was not processed.', 'dr-wallet' ), 'error' );
		} catch ( \Throwable $e ) {
			error_log( 'Dr Wallet: gift completion failed for order ' . (int) $orderId . ': ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			wc_add_notice( __( 'Could not save your details. Please try again.', 'dr-wallet' ), 'error' );
		}
	}
}
