<?php
/**
 * "Buy as a gift" on a game product. The buyer pays the normal price; once the order is paid the shop issues one
 * single-use gift code per unit (the same kind as a game code sold through Codes). The buyer then either:
 *  - "show": sees the code on the order page (kept encrypted until the code is used), or
 *  - "send": the code is emailed to a REGISTERED customer, found by account email or by the phone number on the account.
 *
 * Plaintext codes are never stored; the shown ones are sealed with SecretBox. Feature `buy_as_gift` (off by default).
 *
 * @package DrWallet
 */

namespace DrWallet\Codes;

use DrWallet\Currency;
use DrWallet\Features;
use DrWallet\FeatureGate;

final class BuyAsGift {

	const PRODUCT_META = '_dr_wallet_buy_as_gift';
	const CART_KEY     = 'dr_wallet_gift';
	const ITEM_META    = '_dr_wallet_gift';
	const ORDER_CODES  = '_dr_wallet_gift_codes';   // [ ['id'=>int,'sealed'=>string], ... ] (shown mode only)
	const ORDER_ISSUED = '_dr_wallet_gift_issued';
	const MAX_UNITS    = 10;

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

	/** Registered customer for a "send" recipient typed as an email or a phone number. 0 when none or ambiguous. */
	public static function resolveRecipient( string $raw ): int {
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return 0;
		}
		if ( false !== strpos( $raw, '@' ) ) {
			$user = get_user_by( 'email', sanitize_email( $raw ) );
			return $user ? (int) $user->ID : 0;
		}
		$key = self::phoneKey( $raw );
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

	/* ---------------- wiring ---------------- */

	public function register(): void {
		add_action( 'woocommerce_product_options_general_product_data', array( $this, 'product_field' ) );
		add_action( 'woocommerce_process_product_meta', array( $this, 'save_product_field' ) );
		add_action( 'woocommerce_before_add_to_cart_button', array( $this, 'product_form' ) );
		add_filter( 'woocommerce_add_to_cart_validation', array( $this, 'validate_add' ), 10, 2 );
		add_filter( 'woocommerce_add_cart_item_data', array( $this, 'add_item_data' ), 10, 2 );
		add_filter( 'woocommerce_get_item_data', array( $this, 'show_item_data' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'save_line' ), 10, 4 );
		add_action( 'woocommerce_order_status_processing', array( $this, 'issue' ), 20, 1 );
		add_action( 'woocommerce_order_status_completed', array( $this, 'issue' ), 20, 1 );
		add_action( 'woocommerce_payment_complete', array( $this, 'issue' ), 20, 1 );
		add_action( 'woocommerce_order_details_after_order_table', array( $this, 'show_codes' ), 10, 1 );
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

	public function product_form(): void {
		$pid = get_the_ID();
		if ( ! is_user_logged_in() || ! self::eligible( (int) $pid ) ) {
			return;
		}
		echo '<div class="dr-wallet-gift-option"><label><input type="checkbox" name="' . esc_attr( self::CART_KEY ) . '" value="1" /> ' . esc_html__( 'Buy as a gift', 'dr-wallet' ) . '</label>';
		echo '<p><label><input type="radio" name="dr_wallet_gift_mode" value="' . esc_attr( self::MODE_SHOW ) . '" checked /> ' . esc_html__( 'Show me the code', 'dr-wallet' ) . '</label><br />';
		echo '<label><input type="radio" name="dr_wallet_gift_mode" value="' . esc_attr( self::MODE_SEND ) . '" /> ' . esc_html__( 'Send it to a registered customer', 'dr-wallet' ) . '</label></p>';
		echo '<p><label>' . esc_html__( 'Customer email or phone (the one on their account)', 'dr-wallet' ) . ' <input type="text" name="dr_wallet_gift_to" autocomplete="off" /></label></p></div>';
	}

	/** Checks the gift choice when the item is added (recipient must be a registered customer other than the buyer). */
	public function validate_add( $passed, $productId ) {
		if ( empty( $_POST[ self::CART_KEY ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return $passed;
		}
		$choice = $this->choice( (int) $productId );
		if ( null === $choice ) {
			wc_add_notice( __( 'Buy as a gift is not available for this product or your account.', 'dr-wallet' ), 'error' );
			return false;
		}
		if ( self::MODE_SEND === $choice['mode'] ) {
			if ( 0 === $choice['to_user'] ) {
				wc_add_notice( __( 'We could not find a registered customer with that email or phone number.', 'dr-wallet' ), 'error' );
				return false;
			}
			if ( $choice['to_user'] === get_current_user_id() ) {
				wc_add_notice( __( 'Choose another customer. You cannot send the gift to yourself.', 'dr-wallet' ), 'error' );
				return false;
			}
		}
		return $passed;
	}

	/** @return array{mode:string,to_user:int}|null Null when the gift option is not valid for this add. */
	private function choice( int $productId ): ?array {
		if ( ! is_user_logged_in() || ! self::eligible( $productId ) ) {
			return null;
		}
		$mode = isset( $_POST['dr_wallet_gift_mode'] ) ? sanitize_key( wp_unslash( $_POST['dr_wallet_gift_mode'] ) ) : self::MODE_SHOW; // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! self::validMode( $mode ) ) {
			return null;
		}
		$to = isset( $_POST['dr_wallet_gift_to'] ) ? sanitize_text_field( wp_unslash( $_POST['dr_wallet_gift_to'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		return array(
			'mode'    => $mode,
			'to_user' => self::MODE_SEND === $mode ? self::resolveRecipient( $to ) : 0,
		);
	}

	/** @param array $data Cart item data. */
	public function add_item_data( $data, $productId ) {
		if ( empty( $_POST[ self::CART_KEY ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return $data;
		}
		$choice = $this->choice( (int) $productId );
		if ( null !== $choice ) {
			$data[ self::CART_KEY ] = $choice;
			$data['unique_key']    = md5( uniqid( '', true ) ); // Gift lines never merge with normal lines.
		}
		return $data;
	}

	public function show_item_data( $items, $cartItem ) {
		if ( ! empty( $cartItem[ self::CART_KEY ] ) ) {
			$choice  = $cartItem[ self::CART_KEY ];
			$value   = self::MODE_SEND === $choice['mode'] && $choice['to_user'] ? __( 'Sent to a customer', 'dr-wallet' ) : __( 'Code shown to you', 'dr-wallet' );
			$items[] = array( 'name' => __( 'Buy as a gift', 'dr-wallet' ), 'value' => $value );
		}
		return $items;
	}

	/** @param \WC_Order_Item_Product $item */
	public function save_line( $item, $cartKey, $values, $order ): void {
		if ( ! empty( $values[ self::CART_KEY ] ) ) {
			$item->add_meta_data( self::ITEM_META, $values[ self::CART_KEY ], true );
		}
	}

	/* ---------------- issuing ---------------- */

	/** Paid order: issue the gift codes once (marker on the order). */
	public function issue( $orderId ): void {
		$order = wc_get_order( (int) $orderId );
		if ( ! $order || $order->get_meta( self::ORDER_ISSUED ) ) { // Orders paid before a switch change still get their codes.
			return;
		}
		$buyer = (int) $order->get_user_id();
		if ( $buyer <= 0 ) {
			return;
		}
		$shown = array();
		$now   = gmdate( 'Y-m-d H:i:s' );
		$units = 0;
		foreach ( $order->get_items() as $item ) {
			$gift = $item->get_meta( self::ITEM_META, true );
			if ( empty( $gift ) || ! is_array( $gift ) ) {
				continue;
			}
			$qty = min( max( 1, (int) $item->get_quantity() ), self::MAX_UNITS );
			if ( BuyAsGift::MODE_SEND === $gift['mode'] && ! empty( $gift['to_user'] ) ) {
				$giftOrder = $this->gift_order_for( (int) $gift['to_user'], $order, $item, $qty );
				if ( null !== $giftOrder ) {
					$order->add_order_note( sprintf( /* translators: %d: order number of the gift order. */ __( 'Buy as a gift: gift order #%d was created for the customer.', 'dr-wallet' ), $giftOrder ) );
					++$units;
				} else {
					$order->add_order_note( __( 'Buy as a gift: the recipient order could not be created. Create it manually.', 'dr-wallet' ) );
				}
				continue;
			}
			for ( $i = 0; $i < $qty; $i++ ) {
				$spec = CodeService::validateSpec(
					array(
						'type'     => 'gift_card_game',
						'max_uses' => '1',
						'rules'    => array( 'product_id' => (int) $item->get_product_id(), 'variation_id' => (int) $item->get_variation_id() ),
						'notes'    => 'Buy as a gift, order #' . $order->get_id(),
					),
					$now
				);
				if ( ! empty( $spec['errors'] ) ) {
					$order->add_order_note( __( 'Buy as a gift: the code could not be issued. Create one manually.', 'dr-wallet' ) );
					continue;
				}
				$res   = \DrWallet\Plugin::codes()->create( $buyer, $spec['spec'], 1, true );
				$plain = $res['codes'][0];
				$codeId = (int) $res['ids'][0];
				++$units;
				$shown[] = array( 'id' => $codeId, 'sealed' => SecretBox::seal( $plain, SecretBox::key( Secret::get() ) ) );
			}
		}
		if ( ! empty( $shown ) ) {
			$order->update_meta_data( self::ORDER_CODES, $shown );
		}
		$order->update_meta_data( self::ORDER_ISSUED, (string) $units );
		$order->add_order_note( sprintf( /* translators: %d: number of gift codes issued. */ __( 'Buy as a gift: %d code(s) issued.', 'dr-wallet' ), $units ) );
		$order->save();
	}

	/**
	 * "Send" mode: a PAID order on the recipient's account (status processing, the buyer already paid), and an email
	 * to the recipient saying a gift order was placed for them. No code is created or sent.
	 *
	 * @param \WC_Order_Item_Product $item
	 * @return int|null Gift order id, or null when it could not be created.
	 */
	private function gift_order_for( int $recipient, $buyerOrder, $item, int $qty ): ?int {
		$user    = get_userdata( $recipient );
		$product = wc_get_product( (int) ( $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id() ) );
		if ( ! $user || ! $product || 'publish' !== $product->get_status() ) {
			return null;
		}
		try {
			$order = wc_create_order( array( 'customer_id' => $recipient, 'created_via' => 'dr-wallet-gift-send' ) );
			if ( is_wp_error( $order ) ) {
				return null;
			}
			$order->add_product( $product, $qty );
			$order->set_billing_first_name( (string) get_user_meta( $recipient, 'billing_first_name', true ) );
			$order->set_billing_last_name( (string) get_user_meta( $recipient, 'billing_last_name', true ) );
			$order->set_billing_phone( (string) get_user_meta( $recipient, 'billing_phone', true ) );
			$order->set_billing_email( (string) $user->user_email );
			$order->set_payment_method_title( __( 'Paid as a gift by another customer', 'dr-wallet' ) );
			$order->update_meta_data( '_dr_wallet_gift_from_order', (int) $buyerOrder->get_id() );
			$order->calculate_totals( false );
			$order->save();
			$order->update_status( 'processing', __( 'Gift order: paid by the buyer.', 'dr-wallet' ) );
		} catch ( \Throwable $e ) {
			error_log( 'Dr Wallet: gift order failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			return null;
		}
		$sender  = get_userdata( (int) $buyerOrder->get_user_id() );
		$from    = $sender ? (string) $sender->display_name : '';
		$subject = __( 'A game gift order was placed for you', 'dr-wallet' );
		$body    = sprintf( __( 'Good news! %1$s bought you a gift.', 'dr-wallet' ), $from ) . "\n\n"
			. sprintf( __( 'Gift: %1$s x %2$d', 'dr-wallet' ), $product->get_name(), $qty ) . "\n"
			. sprintf( __( 'Your order #%1$s is now processing, and we are working on it. We will send you the delivery details on this order.', 'dr-wallet' ), $order->get_order_number() ) . "\n\n"
			. sprintf( __( 'You can see it in your account: %1$s', 'dr-wallet' ), $order->get_view_order_url() ) . "\n";
		$order->add_order_note( sprintf( /* translators: %s: sender name. */ __( 'Buy as a gift from %s.', 'dr-wallet' ), $from ) );
		wp_mail( $user->user_email, $subject, $body );
		return (int) $order->get_id();
	}

	/** Buyer's order page: the codes still unused (sealed ones are opened here only, never stored in clear). */
	public function show_codes( $order ): void {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( (int) $order );
		if ( ! $order || (int) $order->get_user_id() !== get_current_user_id() ) {
			return;
		}
		$list = $order->get_meta( self::ORDER_CODES );
		if ( empty( $list ) || ! is_array( $list ) ) {
			return;
		}
		$keep = array();
		$svc  = \DrWallet\Plugin::codes();
		foreach ( $list as $entry ) {
			$row = $svc->getCode( (int) $entry['id'] );
			if ( null === $row || (int) $row['used_count'] > 0 ) {
				continue; // Used (or gone): nothing to show, and the sealed copy is dropped.
			}
			$keep[] = $entry;
			$plain  = SecretBox::open( (string) $entry['sealed'], SecretBox::key( Secret::get() ) );
			if ( null !== $plain ) {
				echo '<section class="dr-wallet-gift-codes"><h2>' . esc_html__( 'Your gift code', 'dr-wallet' ) . '</h2>';
				echo '<p><code>' . esc_html( $plain ) . '</code></p>';
				echo '<p>' . esc_html__( 'Give this code to the person who will receive the gift. It works once, on the Redeem Code page. It stays here until it is used.', 'dr-wallet' ) . '</p></section>';
			}
		}
		if ( count( $keep ) !== count( $list ) ) {
			$order->update_meta_data( self::ORDER_CODES, $keep );
			$order->save();
		}
	}
}
