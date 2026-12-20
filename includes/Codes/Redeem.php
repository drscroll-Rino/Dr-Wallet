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
	const ACTION        = 'dr_wallet_redeem';
	const NONCE         = 'dr_wallet_redeem_nonce';
	const GIFT_NONCE    = 'dr_wallet_gift_nonce';

	const SESSION_CODE     = 'dr_wallet_code_id';
	const SESSION_DISCOUNT = 'dr_wallet_code_discount';

	const SESSION_HELD   = 'dr_wallet_code_order'; // Unpaid order of this customer holding the current code's use.
	const META           = '_dr_wallet_code';
	const META_APPLIED   = '_dr_wallet_code_applied';
	const META_RELEASED  = '_dr_wallet_code_released';
	const META_GIFT      = '_dr_wallet_gift_code';
	const META_GIFT_DONE = '_dr_wallet_gift_done';
	/** Payment method id written on an order paid by a gift card code (no real gateway; shown by its title). */
	const VOUCHER_METHOD = 'dr_wallet_code_voucher';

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
		add_action( 'template_redirect', array( $this, 'handle_redeem' ) );
		// Priority 10: before the Phase 1 wallet fee (20), so the wallet only covers what is left after the discount.
		add_action( 'woocommerce_cart_calculate_fees', array( $this, 'apply_discount_fee' ), 10 );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'attach_to_order' ), 10, 1 );
		// Cashback promised by a discount code: shown under the cart / checkout total, credited on completion.
		add_action( 'woocommerce_cart_totals_after_order_total', array( $this, 'show_code_cashback' ) );
		add_action( 'woocommerce_review_order_after_order_total', array( $this, 'show_code_cashback' ) );
		add_action( 'woocommerce_order_status_completed', array( $this, 'award_code_cashback' ), 25, 1 );
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'consume_for_order' ), 10, 3 );
		// Checkout block (Store API): the same code use on the order, consumed before payment.
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( $this, 'attach_to_order' ), 10, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'consume_for_block_order' ), 10, 1 );
		foreach ( array( 'cancelled', 'refunded' ) as $status ) {
			add_action( 'woocommerce_order_status_' . $status, array( $this, 'release_for_order' ), 10, 1 );
		}
		add_filter( 'woocommerce_cancel_unpaid_order', array( $this, 'cancel_unpaid_code_orders' ), 9, 2 );
		// An unpaid order trashed or deleted without being cancelled gives its code use back too.
		add_action( 'woocommerce_before_trash_order', array( $this, 'release_unpaid_on_removal' ), 10, 2 );
		add_action( 'woocommerce_before_delete_order', array( $this, 'release_unpaid_on_removal' ), 10, 2 );
		add_filter( 'woocommerce_cancel_unpaid_order', array( $this, 'keep_gift_orders' ), 10, 2 );
		add_action( 'woocommerce_payment_complete', array( $this, 'forget_paid_code' ), 10, 1 );
		add_action( 'woocommerce_thankyou', array( $this, 'forget_paid_code' ), 10, 1 );
		// Gift card orders made before the payment method was written show it too (display only, nothing is saved).
		add_filter( 'woocommerce_order_get_payment_method_title', array( $this, 'voucher_method_title' ), 10, 2 );
		// A gift order leaves `pending` only through handle_redeem() (which consumes the code), never via a payment path.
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
		if ( '1' !== get_option( 'dr_wallet_rewrite_flushed_codes', '' ) ) {
			flush_rewrite_rules( false ); // Once, so the new endpoints resolve without visiting Permalinks.
			update_option( 'dr_wallet_rewrite_flushed_codes', '1' );
		}
	}

	/** @param array $vars Query vars. */
	public function query_vars( $vars ) {
		$vars[] = self::ENDPOINT;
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

	private function throttle(): Throttle {
		return Throttles::forCodes();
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
		if ( \DrWallet\Features::enabled( 'code_guard' ) ) { // A stopped or frozen account sees why, before it types anything.
			$gate = $this->throttle()->check( Util::client_ip(), get_current_user_id() );
			if ( ! $gate['allowed'] && in_array( isset( $gate['reason'] ) ? $gate['reason'] : '', array( 'account', 'group', 'frozen' ), true ) ) {
				echo '<div class="woocommerce-error" role="alert">' . esc_html( Throttles::message( $gate ) ) . '</div>';
				if ( 'frozen' === $gate['reason'] ) {
					return;
				}
			}
		}
		if ( \DrWallet\Features::enabled( 'account_design' ) ) {
			$this->render_redeem_modern();
			return;
		}
		echo '<form method="post" class="dr-wallet-redeem-form">';
		wp_nonce_field( self::ACTION, self::NONCE );
		echo '<input type="hidden" name="dr_wallet_redeem_action" value="1" />';
		echo '<p class="form-row"><label for="dr_wallet_code">' . esc_html__( 'Code', 'dr-wallet' ) . '</label> ';
		echo '<input type="text" name="code" id="dr_wallet_code" autocomplete="off" maxlength="64" required /></p>';
		echo '<p><button type="submit" class="button">' . esc_html__( 'Redeem', 'dr-wallet' ) . '</button></p></form>';
		if ( function_exists( 'WC' ) && WC()->session && WC()->session->get( self::SESSION_CODE ) ) {
			echo '<p>' . esc_html__( 'A discount code is saved for your next checkout.', 'dr-wallet' ) . '</p>';
		}
	}

	/** Designed redeem page (feature `account_design`): same form fields and handler as the plain one. */
	private function render_redeem_modern(): void {
		$icon = \DrWallet\AccountWallet::icon( 'ticket' );
		echo '<div class="drw-ui drw-redeem"><section class="drw-redeem-card">';
		echo '<div class="drw-redeem-head"><span class="drw-redeem-badge">' . $icon . '</span><div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- fixed SVG.
		echo '<h2 class="drw-redeem-title">' . esc_html__( 'Redeem a code', 'dr-wallet' ) . '</h2>';
		echo '<p class="drw-redeem-sub">' . esc_html__( 'Enter a gift card, wallet credit or discount code. Wallet credit is added to your balance at once; a discount code is kept for your next checkout.', 'dr-wallet' ) . '</p></div></div>';
		echo '<form method="post" class="dr-wallet-redeem-form drw-redeem-form">';
		wp_nonce_field( self::ACTION, self::NONCE );
		echo '<input type="hidden" name="dr_wallet_redeem_action" value="1" />';
		echo '<label class="screen-reader-text" for="dr_wallet_code">' . esc_html__( 'Code', 'dr-wallet' ) . '</label>';
		echo '<input type="text" name="code" id="dr_wallet_code" class="drw-code-input" autocomplete="off" autocapitalize="characters" spellcheck="false" maxlength="64" required placeholder="' . esc_attr__( 'XXXX-XXXX-XXXX', 'dr-wallet' ) . '" />';
		echo '<button type="submit" class="drw-btn drw-btn-primary">' . esc_html__( 'Redeem', 'dr-wallet' ) . '</button></form>';
		if ( function_exists( 'WC' ) && WC()->session && WC()->session->get( self::SESSION_CODE ) ) {
			echo '<p class="drw-redeem-note">' . esc_html__( 'A discount code is saved for your next checkout.', 'dr-wallet' ) . '</p>';
		}
		echo '<p class="drw-redeem-tip">' . esc_html__( 'Codes are not case-sensitive; spaces and dashes are fine.', 'dr-wallet' ) . '</p>';
		echo '</section></div>';
	}

	/**
	 * Redeem a code for a customer from the connector (Social), with the website's rules: the same attempt throttle,
	 * order-gift codes first, then wallet-credit and gift-card codes. Cart-discount codes only work in the website cart.
	 * App-only codes are accepted here (Social is the app). Never throws.
	 *
	 * @return array{ok:bool,error?:string,kind?:string,amount?:string,currency?:string,order_id?:int,retry_after?:int}
	 */
	public function redeem_for( string $code, int $uid ): array {
		if ( ! $this->allowed() ) {
			return array( 'ok' => false, 'error' => 'codes_disabled' );
		}
		$throttle = $this->throttle();
		$gate     = $throttle->check( null, $uid );
		if ( ! $gate['allowed'] ) {
			if ( 'frozen' === ( isset( $gate['reason'] ) ? $gate['reason'] : '' ) ) {
				return array( 'ok' => false, 'error' => 'wallet_frozen' );
			}
			return array( 'ok' => false, 'error' => 'too_many_attempts', 'retry_after' => (int) $gate['retry_after'], 'reason' => isset( $gate['reason'] ) ? (string) $gate['reason'] : '' );
		}
		$invalid = static function () use ( $throttle, $uid ): array {
			$throttle->recordFailure( null, $uid );
			return array( 'ok' => false, 'error' => 'invalid_code' );
		};
		$gift = OrderGift::redeem( $code, $uid, true );
		if ( null !== $gift && ! empty( $gift['used'] ) ) {
			return array( 'ok' => false, 'error' => 'already_redeemed', 'order_id' => (int) $gift['order'] );
		}
		if ( null !== $gift ) {
			return $gift['ok']
				? array( 'ok' => true, 'kind' => 'order_gift', 'order_id' => (int) $gift['order'] )
				: array( 'ok' => false, 'error' => 'gift_not_redeemable', 'order_id' => (int) $gift['order'] );
		}
		try {
			$look = $this->svc->lookupReason( $code, $uid );
			$row  = null === $look['reason'] ? $look['row'] : null;
			if ( null === $row && null !== $look['row'] && $this->allowed( (string) $look['row']['type'] ) ) {
				if ( 'period_limit' === $look['reason'] ) {
					return array( 'ok' => false, 'error' => 'period_limit', 'available_at' => \DrWallet\Connector\Input::iso( $this->svc->periodEnd( $look['row'] ) ) );
				}
				if ( in_array( $look['reason'], array( 'used_up', 'already_used', 'user_limit' ), true ) ) {
					return array( 'ok' => false, 'error' => 'already_redeemed' );
				}
			}
			if ( null === $row || ! $this->allowed( (string) $row['type'] ) ) {
				return $invalid();
			}
			switch ( $row['type'] ) {
				case 'wallet_credit':
					$res = $this->svc->redeemWallet( (int) $row['id'], $uid );
					return array( 'ok' => true, 'kind' => 'wallet_credit', 'amount' => Money::fromDecimalString( (string) $res['amount'] )->toDecimalString( 2 ), 'currency' => (string) $res['currency'] );
				case 'gift_card_game':
					$orderId = $this->create_gift_order( $row, $uid );
					$order   = wc_get_order( $orderId );
					if ( ! $order ) {
						throw new \RuntimeException( 'Gift order missing.' );
					}
					$this->finish_gift( $order, (int) $row['id'] );
					return array( 'ok' => true, 'kind' => 'gift_card', 'order_id' => (int) $orderId );
				case 'cart_discount':
					return array( 'ok' => false, 'error' => 'checkout_only' );
			}
			return $invalid();
		} catch ( CodeRejected $e ) {
			if ( 'period_limit' === $e->reason ) {
				return array( 'ok' => false, 'error' => 'period_limit', 'available_at' => \DrWallet\Connector\Input::iso( $this->svc->periodEnd( $row ) ) );
			}
			if ( in_array( $e->reason, array( 'used_up', 'already_used', 'user_limit' ), true ) ) {
				return array( 'ok' => false, 'error' => 'already_redeemed' );
			}
			return $invalid();
		} catch ( \Throwable $e ) {
			error_log( 'Dr Wallet: connector code redemption failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			return array( 'ok' => false, 'error' => 'internal_error' );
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
			wc_add_notice( Throttles::message( $gate ), 'error' ); // Says why: account stop, block with a warning, frozen wallet...
			return;
		}
		$invalid = static function () use ( $throttle, $ip, $uid ) {
			$throttle->recordFailure( $ip, $uid ); // Unknown, expired, used up, locked...: one generic message, one counted failure.
			wc_add_notice( __( 'Invalid code', 'dr-wallet' ), 'error' );
		};
		// A code made by "send a completed order as a gift" (OrderGift): the order moves to this account.
		$gift = OrderGift::redeem( $this->post( 'code' ), $uid );
		if ( null !== $gift ) {
			if ( ! $gift['ok'] ) {
				wc_add_notice( $gift['message'], 'error' );
				return;
			}
			$moved = wc_get_order( (int) $gift['order'] );
			/* translators: %s: order number. */
			wc_add_notice( sprintf( __( 'Gift received: order #%s is now in your account.', 'dr-wallet' ), $moved ? $moved->get_order_number() : (string) $gift['order'] ), 'success' );
			wp_safe_redirect( $moved ? $moved->get_view_order_url() : wc_get_account_endpoint_url( 'orders' ) );
			exit;
		}
		try {
			$look = $this->svc->lookupReason( $this->post( 'code' ), $uid );
		} catch ( \Throwable $e ) {
			error_log( 'Dr Wallet: code lookup failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			wc_add_notice( __( 'Could not process the code. Please try again.', 'dr-wallet' ), 'error' );
			return;
		}
		$row = null === $look['reason'] ? $look['row'] : null;
		if ( null === $row && null !== $look['row'] && $this->allowed( (string) $look['row']['type'] ) ) {
			$why = $this->refusal( $look['row'], (string) $look['reason'] );
			if ( null !== $why ) {
				wc_add_notice( $why, 'error' ); // A real code that is used up or full for now: say so (not a failed guess).
				return;
			}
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
						\DrWallet\OneOffer::code_applied(); // One offer per order: the code is the customer's discount.
					}
					wc_add_notice( __( 'The discount code was saved. It is applied at checkout when your cart qualifies.', 'dr-wallet' ), 'success' );
					break;
				case 'gift_card_game':
					$orderId = $this->create_gift_order( $row, $uid );
					$order   = wc_get_order( $orderId );
					if ( ! $order ) {
						throw new \RuntimeException( 'Gift order missing.' );
					}
					$this->finish_gift( $order, (int) $row['id'] );
					wc_add_notice( __( 'Your code was accepted. Your order is being processed.', 'dr-wallet' ), 'success' );
					wp_safe_redirect( $order->get_view_order_url() );
					exit;
				default:
					$invalid();
			}
		} catch ( CodeRejected $e ) {
			$why = $this->refusal( $row, (string) $e->reason );
			if ( null !== $why ) {
				wc_add_notice( $why, 'error' );
			} else {
				$invalid();
			}
		} catch ( \Throwable $e ) {
			error_log( 'Dr Wallet: code redemption failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			wc_add_notice( __( 'Could not process the code. Please try again.', 'dr-wallet' ), 'error' );
		}
	}

	/** The customer's own words for a used code or a full period, or null to answer "Invalid code" as before. */
	private function refusal( array $row, string $reason ): ?string {
		if ( 'period_limit' === $reason ) {
			$end = $this->svc->periodEnd( $row );
			/* translators: %s: date and time the code works again. */
			return null === $end ? null : sprintf( __( 'This code has reached its limit for now. It works again from %s.', 'dr-wallet' ), get_date_from_gmt( $end, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) );
		}
		if ( in_array( $reason, array( 'used_up', 'already_used', 'user_limit' ), true ) && Features::enabled( 'code_used_notice' ) ) {
			return __( 'This code has already been redeemed.', 'dr-wallet' );
		}
		return null;
	}

	/* ---------------- cart discount ---------------- */

	private function completed_orders( int $uid ): int {
		$q = wc_get_orders(
			array(
				'customer_id' => $uid,
				'status'      => array( 'processing', 'on-hold', 'completed' ), // Paid orders, not only completed: "first order" means first.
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
		if ( \DrWallet\WalletFreeze::isFrozen( $uid ) ) {
			return; // A frozen wallet uses no code until an admin's review (the saved code stays saved).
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
			$heldOrder = $this->held_order_id( $codeId, $uid );
			$res       = $this->svc->evaluateDiscount( $code, $uid, $lines, $currency, Settings::converter(), $completed, $heldOrder );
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
		if ( $res['amount']->isPositive() ) { // A code that only gives cashback adds no fee line.
			$cart->fees_api()->add_fee(
				array(
					'id'      => \DrWallet\OneOffer::CODE_FEE, // Found by "One offer per order".
					'name'    => __( 'Discount code', 'dr-wallet' ),
					'amount'  => -1 * (float) $res['amount']->toDecimalString( 2 ),
					'taxable' => false,
				)
			);
		}
		$saved = array(
			'code_id'    => $codeId,
			'amount'     => $res['amount']->toDecimalString( 2 ),
			'currency'   => $currency,
			'held_order' => $heldOrder, // Copied onto the order: consume_for_order moves the use from it.
		);
		if ( ! empty( $res['cashback'] ) ) {
			$saved['cashback'] = $res['cashback']; // Promised on this order; credited when it is completed.
		}
		WC()->session->set( self::SESSION_DISCOUNT, $saved );
	}

	/**
	 * The customer's own unpaid order that already holds a use of this code and that the checkout would reuse
	 * (classic: `order_awaiting_payment`; Checkout block: `store_api_draft_order`). 0 when there is none.
	 */
	private function held_order_id( int $codeId, int $uid ): int {
		if ( ! WC()->session ) {
			return 0;
		}
		// Our own key first: WooCommerce replaces its keys (a Checkout block page load makes a new draft when the cart
		// changed; emptying the cart clears order_awaiting_payment). holds_code_use() re-validates whatever is found.
		foreach ( array( self::SESSION_HELD, 'order_awaiting_payment', 'store_api_draft_order' ) as $key ) {
			$id    = absint( WC()->session->get( $key ) );
			$order = $id > 0 ? wc_get_order( $id ) : null;
			if ( $order && $this->holds_code_use( $order, $codeId, $uid ) ) {
				return $id;
			}
		}
		return 0;
	}

	/** An unpaid order of this customer that consumed this code and was not released (never a gift order). */
	private function holds_code_use( $order, int $codeId, int $uid ): bool {
		if ( ! $order instanceof \WC_Order || (int) $order->get_user_id() !== $uid || $uid <= 0 ) {
			return false;
		}
		if ( ! in_array( $order->get_status(), array( 'pending', 'failed', 'checkout-draft' ), true ) ) {
			return false;
		}
		if ( 'yes' !== $order->get_meta( self::META_APPLIED ) || 'yes' === $order->get_meta( self::META_RELEASED ) || $order->get_meta( self::META_GIFT ) ) {
			return false;
		}
		$d = json_decode( (string) $order->get_meta( self::META ), true );
		return is_array( $d ) && isset( $d['code_id'] ) && (int) $d['code_id'] === $codeId && $this->svc->holdsUse( $codeId, $uid, (int) $order->get_id() );
	}

	/** @param \WC_Order $order Order being created. */
	public function attach_to_order( $order ): void {
		if ( ! WC()->session || get_current_user_id() <= 0 ) {
			return;
		}
		$d = WC()->session->get( self::SESSION_DISCOUNT );
		if ( is_array( $d ) && ! empty( $d['code_id'] ) ) {
			$order->update_meta_data( self::META, wp_json_encode( $d ) );
		} elseif ( 'yes' !== $order->get_meta( self::META_APPLIED ) ) {
			$order->delete_meta_data( self::META ); // A reused order must not keep a code the cart no longer has.
		}
	}

	/**
	 * `woocommerce_store_api_checkout_order_processed`: consume the code use for a Checkout block order. A refusal
	 * stops the checkout with a message the block can show.
	 *
	 * @param \WC_Order $order Order.
	 */
	public function consume_for_block_order( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		try {
			$this->consume_for_order( (int) $order->get_id(), array(), $order );
		} catch ( \Exception $e ) {
			if ( class_exists( '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException' ) ) {
				// 409: the Store API then sends the refreshed cart, so the block stops showing the discount.
				throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'dr_wallet_code_invalid', esc_html( $e->getMessage() ), 409 );
			}
			throw $e;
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
			// A retry that made a NEW order (the cart changed): the old unpaid order gives its use back first. It is
			// cancelled, not only released, so it can never be paid later with a discount it no longer holds.
			$held = isset( $d['held_order'] ) ? absint( $d['held_order'] ) : 0;
			if ( $held > 0 && $held !== (int) $orderId ) {
				$old = wc_get_order( $held );
				if ( $old && $this->holds_code_use( $old, (int) $d['code_id'], (int) $order->get_user_id() ) ) {
					/* translators: %d: new order number. */
					$old->update_status( 'cancelled', sprintf( __( 'Replaced by order #%d, which now uses the discount code.', 'dr-wallet' ), (int) $orderId ) ); // Releases the use (release_for_order).
				}
			}
			$this->svc->applyDiscount( (int) $d['code_id'], (int) $order->get_user_id(), (int) $orderId, Money::fromDecimalString( (string) $d['amount'] ), (string) $d['currency'] );
			$order->update_meta_data( self::META_APPLIED, 'yes' );
			$order->save();
			if ( WC()->session ) {
				WC()->session->set( self::SESSION_HELD, (int) $orderId ); // The order holding the use, until it is paid.
			}
			// The code stays in the session until the order is paid: a declined payment retried by the customer keeps
			// the same discount, so the same order (already holding the use) is reused instead of a full-price one.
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

	/* ---------------- cashback of a discount code ---------------- */

	/** Cart and classic checkout: one line under the total with the cashback the code gives. */
	public function show_code_cashback(): void {
		if ( ! WC()->session ) {
			return;
		}
		$d = WC()->session->get( self::SESSION_DISCOUNT );
		if ( ! is_array( $d ) || empty( $d['cashback']['amount'] ) ) {
			return;
		}
		$amount = wc_price( (float) $d['cashback']['amount'], array( 'currency' => (string) $d['cashback']['currency'] ) );
		echo '<tr class="dr-wallet-code-cashback"><th>' . esc_html__( 'Cashback to your wallet', 'dr-wallet' ) . '</th><td>' . wp_kses_post( $amount ) . '<br /><small>' . esc_html__( 'Added when the order is completed.', 'dr-wallet' ) . '</small></td></tr>';
	}

	/**
	 * The order is completed: credit the cashback its discount code promised (once per order), for the part paid outside
	 * the wallet. It ends at the earlier of "days after the order" and the code's last day; past that day nothing is given.
	 */
	public function award_code_cashback( $orderId ): void {
		if ( ! Features::enabled( 'code_cashback' ) ) {
			return; // Switch off: no code cashback, even for an order placed while it was on.
		}
		$order = wc_get_order( $orderId );
		if ( ! $order || 'yes' !== $order->get_meta( self::META_APPLIED ) || 'yes' === $order->get_meta( self::META_RELEASED ) ) {
			return;
		}
		$d = json_decode( (string) $order->get_meta( self::META ), true );
		if ( ! is_array( $d ) || empty( $d['cashback']['amount'] ) || 'yes' === $order->get_meta( '_dr_wallet_code_cashback_done' ) || ! \DrWallet\Checkout::earnsCashback( $order ) ) {
			return;
		}
		if ( ! \DrWallet\OfferChoice::cashbackParts( (string) $order->get_meta( \DrWallet\OneOffer::META_PICK ) )['code'] ) {
			return; // The customer chose another cashback for this order (one offer per order).
		}
		$cb       = $d['cashback'];
		$currency = strtoupper( (string) $cb['currency'] );
		try {
			$promised = Money::fromDecimalString( (string) $cb['amount'] );
			$amount   = \DrWallet\Checkout::paidShare( $order, $promised );
			$created  = $order->get_date_created();
			$orderUtc = $created ? gmdate( 'Y-m-d H:i:s', $created->getTimestamp() ) : gmdate( 'Y-m-d H:i:s' );
			$untilUtc = '' === (string) $cb['until'] ? null : get_gmt_from_date( (string) $cb['until'] . ' 23:59:59' );
			$expires  = \DrWallet\CashbackRules::expiresAt( $orderUtc, (int) $cb['days'], $untilUtc );
			if ( ! $amount->isPositive() || ! \DrWallet\Currency::isSupported( $currency ) ) {
				return;
			}
			if ( null !== $expires && strcmp( $expires, gmdate( 'Y-m-d H:i:s' ) ) <= 0 ) {
				$order->add_order_note( __( 'Discount code cashback not given: its last day has passed.', 'dr-wallet' ) );
				return;
			}
			\DrWallet\Plugin::ledger()->orderCashback( $order, 'code', $amount, $currency, $expires, 'Cashback for order #' . (int) $order->get_id() . ' (discount code)' );
			$order->update_meta_data( '_dr_wallet_code_cashback_done', 'yes' );
			$order->save();
			/* translators: %s: amount with currency. */
			$order->add_order_note( sprintf( __( 'Discount code cashback added to the wallet: %s.', 'dr-wallet' ), $amount->toDecimalString( 2 ) . ' ' . $currency ) );
		} catch ( \Throwable $e ) {
			error_log( 'Dr Wallet: discount code cashback failed for order ' . (int) $orderId . ': ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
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
		// A gift bought with the order already prepared (GiftReserve): that order moves to this account.
		$claimed = GiftReserve::claim( (int) $code['id'], $uid );
		if ( null !== $claimed ) {
			try {
				$this->svc->recordGiftOrder( (int) $code['id'], $uid, (int) $claimed->get_id() );
			} catch ( \Throwable $e ) {
				GiftReserve::unclaim( $claimed ); // Back to no account: the code is still unused and can be redeemed again.
				throw $e;
			}
			return (int) $claimed->get_id();
		}
		// The legacy (posts) order storage ignores `meta_query` in wc_get_orders(): filter on `created_via` (supported by
		// both storages) and check the code on each order, so an unrelated pending order is never picked up.
		$existing = wc_get_orders(
			array(
				'customer_id' => $uid,
				'status'      => array( 'pending' ),
				'created_via' => 'dr-wallet-gift',
				'limit'       => 20,
				'return'      => 'objects',
			)
		);
		foreach ( (array) $existing as $o ) {
			if ( self::isGiftOrderFor( $o, (int) $code['id'], $uid ) ) {
				return (int) $o->get_id();
			}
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
			$order->set_billing_first_name( (string) get_user_meta( $uid, 'billing_first_name', true ) );
			$order->set_billing_last_name( (string) get_user_meta( $uid, 'billing_last_name', true ) );
			$order->set_billing_phone( (string) get_user_meta( $uid, 'billing_phone', true ) );
			$order->update_meta_data( self::META_GIFT, (int) $code['id'] );
			$order->set_payment_method( self::VOUCHER_METHOD );
			$order->set_payment_method_title( self::voucherTitle() );
			if ( ! empty( $code['rules']['paid_by_order'] ) && method_exists( $order, 'set_order_stock_reduced' ) ) {
				$order->set_order_stock_reduced( true ); // A bought gift: the buyer's order already took the stock.
			}
			$order->calculate_totals( false );
			$total = Money::fromNumeric( (string) $order->get_total() );
			if ( $total->isPositive() ) {
				$fee = new \WC_Order_Item_Fee();
				$fee->set_name( __( 'Gift card', 'dr-wallet' ) );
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

	/** Payment method shown on gift card orders. */
	public static function voucherTitle(): string {
		return __( 'Code Voucher (DR Wallet)', 'dr-wallet' );
	}

	/**
	 * `woocommerce_order_get_payment_method_title`: an order this plugin made for a gift card code, with no title stored
	 * (made before the title was written), reads as "Code Voucher (DR Wallet)".
	 *
	 * @param mixed     $title Stored title.
	 * @param \WC_Order $order Order.
	 */
	public function voucher_method_title( $title, $order ) {
		if ( '' !== trim( (string) $title ) || ! $order instanceof \WC_Order || 'dr-wallet-gift' !== $order->get_created_via() || ! $order->get_meta( self::META_GIFT ) ) {
			return $title;
		}
		return self::voucherTitle();
	}

	/**
	 * `woocommerce_cancel_unpaid_order`: WooCommerce only cancels unpaid orders created by the classic checkout. A Checkout
	 * block order (`store-api`) that holds a code use is cancelled the same way, so the use is released.
	 */
	public function cancel_unpaid_code_orders( $cancel, $order ) {
		if ( ! $cancel && $order instanceof \WC_Order && 'store-api' === $order->get_created_via() && 'yes' === $order->get_meta( self::META_APPLIED ) && ! $order->get_meta( self::META_GIFT ) ) {
			return true;
		}
		return $cancel;
	}

	/** The order holding the code use is paid: the code leaves the customer's session (it cannot be used again). */
	public function forget_paid_code( $orderId ): void {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}
		$order = wc_get_order( (int) $orderId );
		if ( ! $order || 'yes' !== $order->get_meta( self::META_APPLIED ) || (int) $order->get_user_id() !== get_current_user_id() ) {
			return;
		}
		$used = json_decode( (string) $order->get_meta( self::META ), true );
		$cur  = (int) WC()->session->get( self::SESSION_CODE ); // The code id (the computed discount may be empty).
		if ( is_array( $used ) && isset( $used['code_id'] ) && $cur > 0 && (int) $used['code_id'] === $cur ) {
			WC()->session->set( self::SESSION_CODE, null );
			WC()->session->set( self::SESSION_DISCOUNT, null );
			WC()->session->set( self::SESSION_HELD, null );
		}
	}

	/** @param int $orderId Order id. @param \WC_Order|null $order Order (both order storages pass it). */
	public function release_unpaid_on_removal( $orderId, $order = null ): void {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( (int) $orderId );
		if ( $order && in_array( $order->get_status(), array( 'pending', 'failed', 'checkout-draft', 'on-hold' ), true ) && ! $order->is_paid() ) {
			$this->release_for_order( (int) $order->get_id() );
		}
	}

	/** Gift orders wait for the customer's details: WooCommerce must not auto-cancel them as unpaid. */
	public function keep_gift_orders( $cancel, $order ) {
		return ( $order && $order->get_meta( self::META_GIFT ) ) ? false : $cancel;
	}

	/**
	 * Consume the gift code (once per order) and move the order from pending to processing: the customer's order is
	 * normal from here on. The code is consumed FIRST, so a crash afterwards leaves a pending order, never a free order.
	 * When the code cannot be consumed, the pending order is cancelled before the error goes up.
	 */
	/** An order this plugin created for this gift code and customer (never any other order). */
	private static function isGiftOrderFor( $order, int $codeId, int $uid ): bool {
		return $order instanceof \WC_Order
			&& 'dr-wallet-gift' === $order->get_created_via()
			&& (int) $order->get_meta( self::META_GIFT ) === $codeId
			&& (int) $order->get_user_id() === $uid;
	}

	private function finish_gift( \WC_Order $order, int $codeId ): void {
		if ( ! self::isGiftOrderFor( $order, $codeId, (int) $order->get_user_id() ) ) {
			throw new \RuntimeException( 'Not the gift order of this code.' ); // Never move an unrelated order to processing.
		}
		try {
			$this->svc->completeGift( $codeId, (int) $order->get_user_id(), (int) $order->get_id() );
		} catch ( \Throwable $e ) {
			// The code was NOT consumed (refused, or the transaction rolled back): the order made for it must not stay
			// open on the customer's account. Cancelled, not deleted: the code's usage log points at it.
			try {
				if ( $order->get_meta( GiftReserve::META_FROM ) ) {
					GiftReserve::unclaim( $order ); // A prepared gift order stays prepared for the next try.
				} elseif ( $order->has_status( 'pending' ) ) {
					$order->update_status( 'cancelled', __( 'The gift code could not be used, order cancelled.', 'dr-wallet' ) );
				}
			} catch ( \Throwable $inner ) {
				error_log( 'Dr Wallet: could not cancel gift order ' . (int) $order->get_id() . ': ' . $inner->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			}
			throw $e;
		}
		$next = GiftCardFlow::nextStatus( true, $order->get_status() );
		if ( $next !== $order->get_status() ) {
			$order->update_status( $next, __( 'Gift code redeemed by the customer.', 'dr-wallet' ) );
		}
		$order->update_meta_data( self::META_GIFT_DONE, 'yes' );
		$order->save();
		GiftReserve::done( $order, (int) $order->get_user_id() );
	}
}
