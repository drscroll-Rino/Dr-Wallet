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
	const ORDER_ISSUING_AT = '_dr_wallet_gift_issuing_at'; // When issuing started (a crash leaves 'issuing' behind).
	const STUCK_AFTER      = 600;                         // Seconds after which an 'issuing' order may be retried.
	const ORDER_REFUSED = '_dr_wallet_gift_refused';   // 'yes' once the "not issued" note was written.
	const ORDER_REVOKED = '_dr_wallet_gift_revoked';   // 'yes' once the unused codes were disabled.
	const ORDER_CONFIRMED = '_dr_wallet_gift_confirmed'; // Admin user id who confirmed the payment (feature `gift_pay_later`).
	const ORDER_WAITING   = '_dr_wallet_gift_waiting';   // 'yes' once the "waiting for your confirmation" note was written.
	/** On a RECIPIENT order: the buyer order it came from. Such orders earn no cashback and cannot be paid. */
	const RECIPIENT_META = '_dr_wallet_gift_from_order';
	const MAX_UNITS      = GiftPolicy::MAX_UNITS;

	const ADD_ACTION = 'dr_wallet_gift_add';
	const ADD_NONCE  = 'dr_wallet_gift_add_nonce';
	const ADD_FLAG   = 'dr_wallet_gift_add';

	const RETRY_ACTION   = 'dr_wallet_gift_retry';
	const CONFIRM_ACTION = 'dr_wallet_gift_confirm';

	/** @var array<int,int> Orders whose status an admin changed by hand in this request (order id => user id). */
	private static $confirmedNow = array();

	const MODE_SHOW = 'show';
	const MODE_SEND = 'send';

	/* ---------------- pure helpers ---------------- */

	/** Digits stored next to `billing_phone` (digits only), so a lookup ignores how the number was typed. */
	const PHONE_DIGITS_META = '_dr_wallet_phone_digits';

	/**
	 * The trailing digits that identify a phone number: the country code and a leading 0 are ignored, so +20 10..., 0020 10...
	 * and 010... are the same number. `$digits` is the setting "Digits that identify a phone number" (default 10, which
	 * fits Egypt; 9 fits Saudi Arabia and the UAE). '' when the number is shorter than that.
	 */
	public static function phoneKey( string $raw, int $digits = 10 ): string {
		$digits = max( 6, min( 15, $digits ) );
		$all    = GiftPolicy::phoneDigits( $raw );
		return strlen( $all ) >= $digits ? substr( $all, -$digits ) : '';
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

	/**
	 * Registered customer whose account phone ends with this key. 0 when none or more than one.
	 * Two lookups: the digits-only copy (any formatting), then accounts saved before that copy existed (their stored
	 * number is compared digit by digit in PHP, so spaces and dashes do not matter).
	 */
	public static function userByPhone( string $key ): int {
		if ( '' === $key ) {
			return 0;
		}
		$found = array();
		$fast  = get_users(
			array(
				'meta_key'     => self::PHONE_DIGITS_META, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'   => $key, // phpcs:ignore WordPress.DB.SlowDBQuery -- WordPress wraps a LIKE value in %...% itself.
				'meta_compare' => 'LIKE',
				'fields'       => 'ID',
				'number'       => 20,
				'orderby'      => 'ID',
			)
		);
		foreach ( $fast as $id ) {
			if ( GiftPolicy::phoneMatches( (string) get_user_meta( (int) $id, self::PHONE_DIGITS_META, true ), $key ) ) {
				$found[ (int) $id ] = true;
			}
		}
		// Every account whose phone ends like this one, page by page, until a second match proves it ambiguous.
		for ( $page = 1; count( $found ) < 2; $page++ ) {
			$slow = get_users(
				array(
					'meta_key'     => 'billing_phone', // phpcs:ignore WordPress.DB.SlowDBQuery
					'meta_value'   => substr( $key, -4 ), // phpcs:ignore WordPress.DB.SlowDBQuery
					'meta_compare' => 'LIKE',
					'fields'       => 'ID',
					'number'       => 500,
					'paged'        => $page,
					'orderby'      => 'ID',
				)
			);
			foreach ( $slow as $id ) {
				if ( GiftPolicy::phoneMatches( (string) get_user_meta( (int) $id, 'billing_phone', true ), $key ) ) {
					$found[ (int) $id ] = true;
				}
			}
			if ( count( $slow ) < 500 ) {
				break;
			}
		}
		return 1 === count( $found ) ? (int) key( $found ) : 0;
	}

	/** `deleted_user_meta`: the phone was removed, so is its digits-only copy. */
	public function drop_phone_digits( $metaIds, $userId, $metaKey ): void {
		if ( 'billing_phone' === $metaKey ) {
			delete_user_meta( (int) $userId, self::PHONE_DIGITS_META );
		}
	}

	/** `added_user_meta` / `updated_user_meta`: keep the digits-only copy of `billing_phone` in step. */
	public function sync_phone_digits( $metaId, $userId, $metaKey, $value ): void {
		if ( 'billing_phone' !== $metaKey || ! Features::enabled( 'buy_as_gift' ) ) {
			return; // Switch off: nothing written (the phone lookup also reads billing_phone itself).
		}
		$d = GiftPolicy::phoneDigits( is_scalar( $value ) ? (string) $value : '' );
		if ( '' === $d ) {
			delete_user_meta( (int) $userId, self::PHONE_DIGITS_META );
		} else {
			update_user_meta( (int) $userId, self::PHONE_DIGITS_META, $d );
		}
	}

	/** True when the order was created for a gift recipient (duck-typed: anything with get_meta()). */
	public static function isRecipientOrder( $order ): bool {
		return is_object( $order ) && method_exists( $order, 'get_meta' ) && '' !== (string) $order->get_meta( self::RECIPIENT_META );
	}

	/** Gateways that collect no money: never offered for a gift, never issued for. */
	public static function unpaidGateways(): array {
		return \DrWallet\Gateways::unpaid();
	}

	/** Gifts are sent by email only, with the responsibility warning and confirmation (needs Buy as a gift). */
	public static function emailOnly(): bool {
		return Features::enabled( 'buy_as_gift' ) && Features::enabled( 'gift_email_only' );
	}

	/** Gift orders may wait for payment and are issued once an admin confirms (needs Buy as a gift). */
	public static function payLater(): bool {
		return Features::enabled( 'buy_as_gift' ) && Features::enabled( 'gift_pay_later' );
	}

	/** True when the order (duck-typed: get_items()) holds at least one gift line. */
	public static function hasGiftLines( $order ): bool {
		return is_object( $order ) && method_exists( $order, 'get_items' ) && ! empty( self::giftLines( $order ) );
	}

	/* ---------------- wiring ---------------- */

	public function register(): void {
		add_action( 'added_user_meta', array( $this, 'sync_phone_digits' ), 10, 4 );
		add_action( 'updated_user_meta', array( $this, 'sync_phone_digits' ), 10, 4 );
		add_action( 'deleted_user_meta', array( $this, 'drop_phone_digits' ), 10, 3 );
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
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'validate_block_checkout' ), 10, 2 );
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
		add_filter( 'woocommerce_cancel_unpaid_order', array( $this, 'keep_unpaid' ), 20, 2 );
		add_filter( 'woocommerce_cod_process_payment_order_status', array( $this, 'cod_status' ), 20, 2 );
		add_action( 'woocommerce_order_edit_status', array( $this, 'note_manual_status' ), 10, 2 );
		add_action( 'woocommerce_order_action_' . self::CONFIRM_ACTION, array( $this, 'confirm_payment' ), 10, 1 );
		add_action( 'woocommerce_after_order_itemmeta', array( $this, 'admin_item_details' ), 10, 2 );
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
		if ( self::emailOnly() ) {
			echo '<p><label>' . esc_html__( 'Their email address', 'dr-wallet' ) . ' <input type="email" name="dr_wallet_gift_to" autocomplete="off" /></label></p>';
			echo '<p class="dr-wallet-gift-warning"><strong>' . esc_html__( 'Important:', 'dr-wallet' ) . '</strong> ' . esc_html__( 'Check the email address carefully. You are responsible for it: a gift sent to a wrong address goes to someone else, and once the gift is sent it cannot be refunded or cancelled.', 'dr-wallet' ) . '</p>';
			echo '<p><label><input type="checkbox" name="dr_wallet_gift_confirm" value="1" /> ' . esc_html__( 'I checked the email address and I accept that a sent gift cannot be refunded or cancelled.', 'dr-wallet' ) . '</label></p>';
		} else {
			echo '<p><label>' . esc_html__( 'Their email, or the phone number on their account', 'dr-wallet' ) . ' <input type="text" name="dr_wallet_gift_to" autocomplete="off" /></label></p>';
		}
		if ( Features::enabled( 'no_refund_consent' ) ) {
			// Said before the cart and again at checkout (where the customer must tick it before paying).
			echo '<p class="dr-wallet-gift-warning dr-wallet-gift-final"><strong>' . esc_html__( 'Important:', 'dr-wallet' ) . '</strong> ' . esc_html__( 'Once you place the order and receive the code, the gift cannot be refunded or exchanged in any way.', 'dr-wallet' ) . '</p>';
		}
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
		if ( self::MODE_SEND === $mode && self::emailOnly() ) {
			$refusal = GiftPolicy::emailOnlyRefusal( $to, ! empty( $_POST['dr_wallet_gift_confirm'] ) ); // phpcs:ignore WordPress.Security.NonceVerification -- nonce verified above.
			if ( 'not_email' === $refusal ) {
				$fail( __( 'Enter the email address of the person who receives the gift.', 'dr-wallet' ) );
			}
			if ( 'not_confirmed' === $refusal ) {
				$fail( __( 'Please confirm that you checked the email address: a sent gift cannot be refunded or cancelled.', 'dr-wallet' ) );
			}
		}
		if ( self::MODE_SEND === $mode ) {
			$uid = get_current_user_id();
			$me  = wp_get_current_user();
			// Its own bucket per buyer (the first argument only names the bucket), so guessing phones is slowed down
			// without touching the code-redemption throttle.
			$throttle = new AttemptThrottle( 'get_transient', 'set_transient', 'time', Settings::code_attempts_max(), RateLimiter::DEFAULT_WINDOW );
			$bucket   = 'gift-recipient|' . $uid;
			$allowed  = $throttle->check( $bucket, 0 )['allowed'];
			$found    = $allowed
				? GiftPolicy::recipient( $to, $uid, $me ? (string) $me->user_email : '', array( __CLASS__, 'userByEmail' ), array( __CLASS__, 'userByPhone' ), Settings::phone_digits() )
				: null;
			if ( null === $found ) {
				if ( $allowed ) {
					$throttle->recordFailure( $bucket, 0 );
				}
				// One answer for every refusal: unknown, ambiguous, yourself, badly typed or too many tries.
				$fail(
					self::emailOnly()
						? __( 'We could not use that email address for the gift. Check it, or choose to see the code yourself.', 'dr-wallet' )
						: __( 'We could not use that email or phone number for the gift. Check it, or choose to see the code yourself.', 'dr-wallet' )
				);
			}
			$choice = array( 'mode' => $mode ) + $found + array( 'to_label' => GiftPolicy::recipientLabel( $to ) );
			if ( self::emailOnly() ) {
				$choice['confirmed_at'] = gmdate( 'Y-m-d H:i:s' ); // The buyer accepted the warning (kept on the order line).
			}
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
			$gift = $values[ self::CART_KEY ];
			$item->add_meta_data( self::ITEM_META, $gift, true );
			if ( self::payLater() ) {
				// Visible on the order for the buyer, the admin and the order emails.
				$item->add_meta_data( __( 'Gift', 'dr-wallet' ), self::giftSummary( $gift ), true );
			}
		}
	}

	/** One line describing a gift choice, in the buyer's own words (never whether the recipient has an account). */
	public static function giftSummary( array $gift ): string {
		if ( self::MODE_SEND !== ( isset( $gift['mode'] ) ? $gift['mode'] : '' ) ) {
			return __( 'Code shown to you', 'dr-wallet' );
		}
		$label = isset( $gift['to_label'] ) ? (string) $gift['to_label'] : '';
		if ( '' === $label ) {
			return __( 'Sent to the person you chose', 'dr-wallet' );
		}
		/* translators: %s: email or phone number the buyer typed for the recipient. */
		return sprintf( __( 'Sent to: %s', 'dr-wallet' ), $label );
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

	/** Email-only is on and a "send" gift line in the cart was added without the confirmation (before the switch). */
	private static function cartLacksEmailConfirmation(): bool {
		if ( ! self::emailOnly() || ! function_exists( 'WC' ) || ! WC()->cart ) {
			return false;
		}
		foreach ( WC()->cart->get_cart() as $item ) {
			if ( isset( $item[ self::CART_KEY ] ) && GiftPolicy::lacksEmailConfirmation( $item[ self::CART_KEY ] ) ) {
				return true;
			}
		}
		return false;
	}

	private static function reconfirmMessage(): string {
		return __( 'A gift in your cart must be added again: remove it, then send it to an email address and confirm the warning.', 'dr-wallet' );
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
		if ( self::cartLacksEmailConfirmation() ) {
			$errors->add( 'dr_wallet_gift_confirm', self::reconfirmMessage() );
		}
		$method = is_array( $data ) && isset( $data['payment_method'] ) ? (string) $data['payment_method'] : '';
		if ( '' !== $method && ! self::payLater() && self::cartHasGift() && in_array( $method, self::unpaidGateways(), true ) ) {
			$errors->add( 'dr_wallet_gift_gateway', __( 'A gift must be paid online. Choose another payment method.', 'dr-wallet' ) );
		}
	}

	/**
	 * Checkout block (Store API): the same last check, on the order built from the cart. Throwing stops the checkout and
	 * the block shows the message.
	 *
	 * @param \WC_Order        $order   Draft order.
	 * @param \WP_REST_Request $request Checkout request.
	 */
	public function validate_block_checkout( $order, $request ): void {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_items' ) || ! class_exists( '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException' ) ) {
			return;
		}
		$lines = self::giftLines( $order );
		if ( empty( $lines ) ) {
			return;
		}
		foreach ( $lines as $line ) {
			if ( self::emailOnly() && GiftPolicy::lacksEmailConfirmation( $line['gift'] ) ) {
				throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'dr_wallet_gift_confirm', esc_html( self::reconfirmMessage() ), 400 );
			}
			if ( ! GiftPolicy::qtyAllowed( (int) $line['qty'] ) ) {
				throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'dr_wallet_gift_qty', esc_html( self::capMessage() ), 400 );
			}
		}
		$method = is_object( $request ) && isset( $request['payment_method'] ) ? sanitize_text_field( wp_unslash( (string) $request['payment_method'] ) ) : '';
		if ( '' !== $method && ! self::payLater() && in_array( $method, self::unpaidGateways(), true ) ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'dr_wallet_gift_gateway', esc_html__( 'A gift must be paid online. Choose another payment method.', 'dr-wallet' ), 400 );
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
		if ( self::payLater() ) {
			return $gateways; // Any gateway: an order that collects nothing waits for the admin's confirmation.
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
		$confirmed = self::payLater() && self::confirmedBy( $order ) > 0;
		try {
			$res = GiftIssuer::run(
				array(
					'buyer'  => (int) $order->get_user_id(),
					'paid'   => (bool) $order->is_paid(),
					'method' => (string) $order->get_payment_method(),
					'unpaid'    => self::unpaidGateways(),
					'lines'     => $lines,
					'confirmed' => $confirmed,
					'user_exists' => static function ( int $id ): bool {
						return false !== get_userdata( $id );
					},
				),
				new WcGiftPort( $order, \DrWallet\Plugin::codes(), \DrWallet\Plugin::store() )
			);
		} catch ( \Throwable $e ) {
			error_log( 'Dr Wallet: gift issuing failed for order ' . (int) $orderId . ': ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			return;
		}
		if ( GiftIssuer::ISSUED === $res['status'] && ! empty( $res['codes'] ) && GiftReserve::enabled() ) {
			try {
				GiftReserve::reserve( $order, $res['codes'] ); // Each code's game order is ready at once (dashboard only).
			} catch ( \Throwable $e ) {
				error_log( 'Dr Wallet: gift orders could not be prepared for order ' . (int) $orderId . ': ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			}
		}
		if ( GiftIssuer::UNPAID === $res['status'] && 'unpaid_gateway' === $res['reason'] && self::payLater() ) {
			if ( 'yes' !== $order->get_meta( self::ORDER_WAITING ) ) {
				$order->update_meta_data( self::ORDER_WAITING, 'yes' );
				$order->add_order_note( __( 'Buy as a gift: waiting for you to confirm the payment. Once the money is received, change the status to Processing by hand, or use the order action "Buy as a gift: payment received, issue the gift".', 'dr-wallet' ) );
				$order->save();
			}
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
			GiftReserve::cancel_waiting( $order ); // Prepared gift orders of codes no one redeemed.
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
		if ( is_array( $actions ) && $order && self::retryable( $order ) ) {
			$actions[ self::RETRY_ACTION ] = __( 'Buy as a gift: issue the gift again', 'dr-wallet' );
		}
		if ( is_array( $actions ) && $order && self::canConfirm( $order ) ) {
			$actions[ self::CONFIRM_ACTION ] = __( 'Buy as a gift: payment received, issue the gift', 'dr-wallet' );
		}
		return $actions;
	}

	/** Gift order not issued yet, in a status where money can still arrive. */
	private static function canConfirm( $order ): bool {
		return self::payLater()
			&& (int) $order->get_user_id() > 0 // A guest order never gets a gift.
			&& '' === (string) $order->get_meta( self::ORDER_ISSUED )
			&& in_array( $order->get_status(), array( 'pending', 'on-hold', 'processing', 'completed' ), true )
			&& ! self::isRecipientOrder( $order )
			&& self::hasGiftLines( $order );
	}

	/** Admin user id who confirmed the payment: stored on the order, or a status changed by hand in this request. */
	private static function confirmedBy( $order ): int {
		$id = (int) $order->get_meta( self::ORDER_CONFIRMED );
		if ( $id > 0 ) {
			return $id;
		}
		$now = isset( self::$confirmedNow[ (int) $order->get_id() ] ) ? (int) self::$confirmedNow[ (int) $order->get_id() ] : 0;
		if ( $now > 0 ) {
			self::markConfirmed( $order, $now );
		}
		return $now;
	}

	private static function markConfirmed( $order, int $userId ): void {
		$user = get_userdata( $userId );
		$order->update_meta_data( self::ORDER_CONFIRMED, $userId );
		/* translators: %s: admin user name. */
		$order->add_order_note( sprintf( __( 'Buy as a gift: payment confirmed by %s. The gift is being issued.', 'dr-wallet' ), $user ? $user->display_name : '#' . $userId ) );
		$order->save();
	}

	/**
	 * `woocommerce_order_edit_status`: fires when an admin changes the status BY HAND (order screen, bulk edit). Moving a
	 * gift order to Processing or Completed that way is the admin's confirmation that the money arrived.
	 */
	public function note_manual_status( $orderId, $status ): void {
		if ( ! self::payLater() || ! in_array( (string) $status, array( 'processing', 'completed' ), true ) || ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}
		self::$confirmedNow[ (int) $orderId ] = get_current_user_id();
	}

	/** Order action: the admin received the money. An unpaid order moves to Processing (which issues); a paid one issues now. */
	public function confirm_payment( $order ): void {
		if ( ! $order instanceof \WC_Order || ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}
		$order = wc_get_order( (int) $order->get_id() ); // Fresh copy: the same save may already have issued (status changed by hand).
		if ( ! $order instanceof \WC_Order || ! self::canConfirm( $order ) ) {
			return;
		}
		if ( (int) $order->get_meta( self::ORDER_CONFIRMED ) <= 0 ) {
			self::markConfirmed( $order, get_current_user_id() );
		}
		if ( ! $order->is_paid() ) {
			$order->update_status( 'processing', __( 'Buy as a gift: payment received.', 'dr-wallet' ) ); // The status hook issues.
			return;
		}
		$this->issue( (int) $order->get_id() );
	}

	/** `woocommerce_cancel_unpaid_order`: an unpaid gift order stays pending (it is kept until the admin decides). */
	public function keep_unpaid( $cancel, $order = null ) {
		return GiftPolicy::keepUnpaid( (bool) $cancel, self::payLater(), self::hasGiftLines( $order ) );
	}

	/**
	 * Cash on delivery: a gift order waits On hold (unpaid, awaiting the admin) instead of Processing. On hold, not
	 * Pending: WooCommerce still sends the new-order emails and holds the stock, and the admin confirms by moving it on.
	 */
	public function cod_status( $status, $order = null ) {
		return ( self::payLater() && self::hasGiftLines( $order ) ) ? 'on-hold' : $status;
	}

	/** Admin order screen, under each gift line: who it goes to (the account, when there is one). */
	public function admin_item_details( $itemId, $item ): void {
		if ( ! is_object( $item ) || ! method_exists( $item, 'get_meta' ) ) {
			return;
		}
		$gift = $item->get_meta( self::ITEM_META, true );
		if ( ! ( self::payLater() || self::emailOnly() || ( is_array( $gift ) && ! empty( $gift['confirmed_at'] ) ) ) ) {
			return; // The buyer's confirmation stays visible even after the switches are turned off.
		}
		if ( ! GiftPolicy::isGift( $gift ) || self::MODE_SEND !== $gift['mode'] ) {
			return;
		}
		$to = isset( $gift['to_user'] ) ? (int) $gift['to_user'] : 0;
		if ( $to > 0 ) {
			$user = get_userdata( $to );
			/* translators: 1: user id, 2: name, 3: email. */
			$text = sprintf( __( 'Gift recipient account: #%1$d %2$s (%3$s)', 'dr-wallet' ), $to, $user ? $user->display_name : '-', $user ? $user->user_email : '-' );
		} else {
			/* translators: %s: email. */
			$text = sprintf( __( 'Gift recipient email (no account): %s', 'dr-wallet' ), isset( $gift['to_email'] ) ? (string) $gift['to_email'] : '-' );
		}
		if ( ! empty( $gift['confirmed_at'] ) && is_string( $gift['confirmed_at'] ) ) {
			/* translators: %s: date and time (UTC). */
			$text .= ' - ' . sprintf( __( 'buyer confirmed the email address and the no-refund warning on %s UTC', 'dr-wallet' ), $gift['confirmed_at'] );
		}
		echo '<p class="dr-wallet-gift-admin"><small>' . esc_html( $text ) . '</small></p>';
	}

	/**
	 * Issuing failed (everything rolled back), or it started more than STUCK_AFTER seconds ago and never finished (the
	 * request died: nothing was shown or sent, codes made by it were never revealed, so a new attempt is safe).
	 */
	private static function retryable( $order ): bool {
		$state = (string) $order->get_meta( self::ORDER_ISSUED );
		if ( 'failed' === $state ) {
			return true;
		}
		$at = (int) $order->get_meta( self::ORDER_ISSUING_AT );
		return 'issuing' === $state && $at > 0 && time() - $at > self::STUCK_AFTER;
	}

	/**
	 * Recipient orders a crashed attempt created for this buyer order but never activated or recorded: still pending,
	 * made by this plugin for this buyer order, not in the order's list. They are removed before a new attempt.
	 */
	private static function discardOrphanRecipientOrders( \WC_Order $order ): void {
		$known = $order->get_meta( self::ORDER_ORDERS );
		$known = is_array( $known ) ? array_map( 'intval', $known ) : array();
		$list  = wc_get_orders(
			array(
				'created_via' => 'dr-wallet-gift-send',
				'status'      => array( 'pending' ),
				'limit'       => 100,
				'return'      => 'objects',
			)
		);
		foreach ( (array) $list as $o ) {
			if ( $o instanceof \WC_Order && (int) $o->get_meta( self::RECIPIENT_META ) === (int) $order->get_id() && ! in_array( (int) $o->get_id(), $known, true ) ) {
				$o->delete( true );
			}
		}
	}

	/** @param \WC_Order $order */
	public function retry( $order ): void {
		if ( ! $order instanceof \WC_Order || ! self::retryable( $order ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		if ( 'issuing' === (string) $order->get_meta( self::ORDER_ISSUED ) ) {
			self::discardOrphanRecipientOrders( $order ); // The dead attempt may have left inactive recipient orders.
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
