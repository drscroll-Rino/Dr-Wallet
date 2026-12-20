<?php
/**
 * Send a completed order as a gift (feature `order_gift`, off by default).
 *
 * The owner of a completed order (products / categories chosen in Settings; none chosen = every product) gets
 * "Send as a gift" on the order. After a warning and a required tick, a code is shown ONCE (only a hash is kept).
 * While nobody redeems it, the order stays with its owner. Redeeming the code on My Account > Redeem Code moves the
 * order, with all its details and its original date, to the redeeming account: customer, billing and shipping
 * details become the new customer's, download permissions follow, and the order disappears from the old account.
 * The code can be neither cancelled nor refunded by the customer (an administrator can cancel an unused code).
 * Every transfer is written to the ownership history shown on the order (full in the dashboard, anonymised for
 * the customer).
 *
 * @package DrWallet\Codes
 */

namespace DrWallet\Codes;

use DrWallet\Features;

final class OrderGift {

	const OPT_PRODUCTS   = 'dr_wallet_order_gift_products';
	const OPT_CATEGORIES = 'dr_wallet_order_gift_categories';
	const OPT_DAYS       = 'dr_wallet_order_gift_days';   // Waiting period before an order may be sent (default 10).
	const META_NOWAIT    = '_dr_wallet_ogift_no_wait';   // 'yes': this order is exempted from the waiting period.
	const META_HASH      = '_dr_wallet_ogift_hash';     // Hash of the unused code.
	const META_AT        = '_dr_wallet_ogift_at';       // When it was created (UTC).
	const META_CHAIN     = '_dr_wallet_ownership';      // OrderGiftPolicy::append() history.
	const META_MOVED     = '_dr_wallet_transferred';    // 'yes' once the order changed owner.
	const INDEX          = 'dr_wallet_ogift_';          // + hash => order id.
	const USED           = 'dr_wallet_ogift_used_';     // + hash => order id: the code was redeemed (it works once only).
	const ACTION         = 'dr_wallet_order_gift';
	const NONCE          = 'dr_wallet_order_gift_nonce';
	const REVOKE_ACTION  = 'dr_wallet_order_gift_revoke';
	const NOWAIT_ACTION  = 'dr_wallet_order_gift_nowait';

	/** @var array<int,string> Order id => code made in this request (printed once, never stored). */
	private static $made = array();

	public static function enabled(): bool {
		return Features::enabled( 'order_gift' ) && \DrWallet\FeatureGate::codesAllowed( Features::all() ); // Its code is redeemed on Redeem Code.
	}

	/**
	 * An atomic lock (INSERT IGNORE; add_option() is not atomic). A lock older than 5 minutes is left behind by a crash
	 * and is taken over.
	 */
	private static function lock( string $name ): bool {
		global $wpdb;
		$take = static function () use ( $wpdb, $name ): bool {
			return 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, (string) time() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		};
		if ( $take() ) {
			return true;
		}
		$at = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( $at > 0 && $at < time() - 300 && 1 === (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, (string) $at ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return $take();
		}
		return false;
	}

	private static function unlock( string $name ): void {
		global $wpdb;
		$wpdb->delete( $wpdb->options, array( 'option_name' => $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		wp_cache_delete( $name, 'options' );
	}

	public function register(): void {
		add_filter( 'woocommerce_my_account_my_orders_actions', array( $this, 'list_action' ), 20, 2 );
		add_action( 'woocommerce_order_details_after_order_table', array( $this, 'render' ), 30, 1 );
		add_action( 'template_redirect', array( $this, 'handle' ), 20 );
		add_action( 'wp_enqueue_scripts', array( $this, 'assets' ) );
		foreach ( array( 'cancelled', 'refunded', 'failed' ) as $st ) {
			add_action( 'woocommerce_order_status_' . $st, array( $this, 'drop_code' ), 10, 1 );
		}
		add_action( 'woocommerce_admin_order_data_after_order_details', array( $this, 'admin_panel' ), 30, 1 );
		add_filter( 'woocommerce_order_actions', array( $this, 'admin_actions' ), 10, 2 );
		add_action( 'woocommerce_order_action_' . self::REVOKE_ACTION, array( $this, 'admin_revoke' ), 10, 1 );
		add_action( 'woocommerce_order_action_' . self::NOWAIT_ACTION, array( $this, 'admin_toggle_wait' ), 10, 1 );
	}

	/* ------------------------------------------------------------------ */
	/* Eligibility                                                        */
	/* ------------------------------------------------------------------ */

	/** @return int[] */
	private static function ids( string $option ): array {
		$v = get_option( $option, array() );
		return is_array( $v ) ? array_values( array_filter( array_map( 'intval', $v ) ) ) : array();
	}

	/** @return int[] The product's categories and all their parents. */
	private static function categories( int $productId ): array {
		$ids = wc_get_product_cat_ids( $productId );
		$out = array();
		foreach ( (array) $ids as $id ) {
			$out[] = (int) $id;
			foreach ( get_ancestors( (int) $id, 'product_cat', 'taxonomy' ) as $parent ) {
				$out[] = (int) $parent;
			}
		}
		return array_values( array_unique( $out ) );
	}

	public static function days(): int {
		return max( 0, min( 3650, (int) get_option( self::OPT_DAYS, 10 ) ) );
	}

	/** Seconds the current owner still has to wait (0 = may send now). */
	public static function wait_left( \WC_Order $order ): int {
		$chain   = $order->get_meta( self::META_CHAIN );
		$created = $order->get_date_paid() ? $order->get_date_paid() : $order->get_date_created();
		$since   = OrderGiftPolicy::ownedSince( is_array( $chain ) ? $chain : array(), $created ? (int) $created->getTimestamp() : 0 );
		return OrderGiftPolicy::waitLeft( $since, self::days(), time(), 'yes' === $order->get_meta( self::META_NOWAIT ) );
	}

	public static function can_send( \WC_Order $order, int $uid ): bool {
		return self::state( $order, $uid )['eligible'];
	}

	/** @return array{offered:bool,eligible:bool,wait:int} */
	public static function state( \WC_Order $order, int $uid ): array {
		if ( ! self::enabled() || $order->get_meta( \DrWallet\Topup::META ) ) {
			return array( 'offered' => false, 'eligible' => false, 'wait' => 0 );
		}
		foreach ( $order->get_items() as $item ) {
			// A gift purchase: its codes are already in the buyer's hands; moving the order would show them to someone else.
			if ( ! empty( $item->get_meta( BuyAsGift::ITEM_META, true ) ) ) {
				return array( 'offered' => false, 'eligible' => false, 'wait' => 0 );
			}
		}
		$products   = self::ids( self::OPT_PRODUCTS );
		$categories = self::ids( self::OPT_CATEGORIES );
		$lines      = array();
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$pid     = (int) $item->get_product_id();
			$lines[] = OrderGiftPolicy::lineInScope( $pid, (int) $item->get_variation_id(), self::categories( $pid ), $products, $categories );
		}
		$o = array(
			'owner'   => (int) $order->get_user_id(),
			'viewer'  => $uid,
			'status'  => (string) $order->get_status(),
			'pending' => '' !== (string) $order->get_meta( self::META_HASH ),
			'lines'   => $lines,
		);
		$offered = OrderGiftPolicy::offered( $o );
		$wait    = $offered ? self::wait_left( $order ) : 0;
		return array(
			'offered'  => $offered,
			'eligible' => OrderGiftPolicy::eligible( $o + array( 'wait_left' => $wait ) ),
			'wait'     => $wait,
		);
	}

	/* ------------------------------------------------------------------ */
	/* Customer side                                                      */
	/* ------------------------------------------------------------------ */

	/** My Account > Orders: "Send as a gift" next to the eligible completed orders. */
	public function list_action( $actions, $order ) {
		if ( $order instanceof \WC_Order && is_user_logged_in() && self::state( $order, get_current_user_id() )['offered'] ) {
			$actions['drw-gift'] = array(
				'url'  => $order->get_view_order_url() . '#drw-order-gift',
				'name' => __( 'Send as a gift', 'dr-wallet' ),
			);
		}
		return $actions;
	}

	public function assets(): void {
		if ( self::enabled() && function_exists( 'is_account_page' ) && is_account_page() ) {
			wp_enqueue_style( 'dr-wallet-account', plugins_url( 'assets/account.css', DR_WALLET_FILE ), array(), \DrWallet\Plugin::assetVersion( 'assets/account.css' ) );
			wp_enqueue_script( 'dr-wallet-account', plugins_url( 'assets/account.js', DR_WALLET_FILE ), array(), \DrWallet\Plugin::assetVersion( 'assets/account.js' ), true );
		}
	}

	/** Create the code (POST on the order page). The code is printed in this same response only. */
	public function handle(): void {
		if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) || empty( $_POST[ self::ACTION ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$orderId = absint( wp_unslash( $_POST[ self::ACTION ] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$nonce   = isset( $_POST[ self::NONCE ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! is_user_logged_in() || ! wp_verify_nonce( $nonce, self::ACTION . '_' . $orderId ) ) {
			wc_add_notice( __( 'Security check failed, please try again.', 'dr-wallet' ), 'error' );
			return;
		}
		if ( empty( $_POST['dr_wallet_order_gift_accept'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- verified above.
			wc_add_notice( __( 'Please tick the box to confirm that you understand the gift code cannot be cancelled or refunded.', 'dr-wallet' ), 'error' );
			return;
		}
		$res = self::make_code( $orderId, get_current_user_id() );
		if ( $res['ok'] ) {
			self::$made[ $orderId ] = $res['code'];
		} elseif ( 'internal_error' === $res['error'] ) {
			wc_add_notice( __( 'Could not create the gift code. Please try again.', 'dr-wallet' ), 'error' );
		} else {
			wc_add_notice( __( 'This order cannot be sent as a gift.', 'dr-wallet' ), 'error' );
		}
	}

	/**
	 * Create the one-time gift code of an order for its owner (the order page and the connector). The customer must
	 * already have accepted the warning. The code is returned here only and never stored (only its hash).
	 *
	 * @return array{ok:bool,code?:string,error?:string} error: not_allowed | internal_error.
	 */
	public static function make_code( int $orderId, int $uid ): array {
		$order = wc_get_order( $orderId );
		$lock  = 'dr_wallet_ogift_lock_' . $orderId;
		if ( ! $order || $uid <= 0 || ! self::lock( $lock ) ) {
			return array( 'ok' => false, 'error' => 'not_allowed' );
		}
		try {
			$order = wc_get_order( $orderId ); // Fresh, inside the lock.
			if ( ! $order || ! self::can_send( $order, $uid ) ) {
				return array( 'ok' => false, 'error' => 'not_allowed' );
			}
			$plain = CodeHasher::generate();
			$hash  = CodeHasher::hash( $plain, Secret::get() );
			if ( ! add_option( self::INDEX . $hash, $orderId, '', false ) ) {
				throw new \RuntimeException( 'Gift code collision.' );
			}
			$order->update_meta_data( self::META_HASH, $hash );
			$order->update_meta_data( self::META_AT, gmdate( 'Y-m-d H:i:s' ) );
			$order->save();
			$order->add_order_note( __( 'Order gift: the customer created a gift code for this order (not redeemed yet).', 'dr-wallet' ) );
			\DrWallet\Connector\Events::raise( 'order_gift.code_created', array( 'order_id' => $orderId, 'user_id' => $uid ) );
			return array( 'ok' => true, 'code' => $plain );
		} catch ( \Throwable $e ) {
			error_log( 'Dr Wallet: order gift code failed for order ' . $orderId . ': ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			return array( 'ok' => false, 'error' => 'internal_error' );
		} finally {
			self::unlock( $lock );
		}
	}

	/** The gift box and the ownership history under the order details (view-order page of its owner). */
	public function render( $order ): void {
		if ( ! $order instanceof \WC_Order || ! is_user_logged_in() || ! function_exists( 'is_wc_endpoint_url' ) || ! is_wc_endpoint_url( 'view-order' ) ) {
			return;
		}
		$uid = get_current_user_id();
		if ( (int) $order->get_user_id() !== $uid ) {
			return;
		}
		$id = (int) $order->get_id();
		if ( isset( self::$made[ $id ] ) ) {
			$code = self::$made[ $id ];
			echo '<section id="drw-order-gift" class="drw-ui drw-ogift"><div class="drw-card drw-ogift-made">';
			echo '<h3 class="drw-card-title">' . esc_html__( 'Your gift code', 'dr-wallet' ) . '</h3>';
			echo '<div class="drw-ogift-code"><input type="text" readonly class="drw-code-input" value="' . esc_attr( $code ) . '" onfocus="this.select()" aria-label="' . esc_attr__( 'Gift code', 'dr-wallet' ) . '" />';
			echo '<button type="button" class="drw-btn drw-btn-primary" data-drw-copy="' . esc_attr( $code ) . '" data-drw-copied="' . esc_attr__( 'Copied', 'dr-wallet' ) . '">' . esc_html__( 'Copy', 'dr-wallet' ) . '</button></div>';
			echo '<p class="drw-ogift-warn">' . esc_html__( 'This code is shown only once and only you know it. Whoever redeems it gets this order, and it leaves your account. It cannot be cancelled or refunded.', 'dr-wallet' ) . '</p>';
			echo '</div></section>';
		} elseif ( '' !== (string) $order->get_meta( self::META_HASH ) && self::enabled() ) {
			/* translators: %s: date and time. */
			echo '<section id="drw-order-gift" class="drw-ui drw-ogift"><div class="drw-card"><p class="drw-ogift-pending">' . esc_html( sprintf( __( 'A gift code was created for this order on %s. The order stays in your account until the code is redeemed. The code cannot be cancelled.', 'dr-wallet' ), self::local( (string) $order->get_meta( self::META_AT ) ) ) ) . '</p></div></section>';
		} elseif ( ( $st = self::state( $order, $uid ) ) && $st['offered'] && ! $st['eligible'] ) {
			// Still in the waiting period: the button only explains how long is left.
			$left  = OrderGiftPolicy::daysLeft( $st['wait'] );
			$when  = self::local( gmdate( 'Y-m-d H:i:s', time() + $st['wait'] ) );
			echo '<section id="drw-order-gift" class="drw-ui drw-ogift"><div class="drw-card">';
			echo '<h3 class="drw-card-title">' . esc_html__( 'Send as a gift', 'dr-wallet' ) . '</h3>';
			echo '<details class="drw-ogift-details"><summary class="drw-btn drw-btn-primary">' . esc_html__( 'Send this order to a friend', 'dr-wallet' ) . '</summary>';
			/* translators: 1: waiting period in days, 2: days left, 3: date and time. */
			echo '<div class="drw-ogift-warning" role="status">' . esc_html( sprintf( __( 'An order can be sent as a gift only %1$d days after you got it. %2$d day(s) left: available from %3$s.', 'dr-wallet' ), self::days(), $left, $when ) ) . '</div>';
			echo '</details></div></section>';
		} elseif ( self::can_send( $order, $uid ) ) {
			echo '<section id="drw-order-gift" class="drw-ui drw-ogift"><div class="drw-card">';
			echo '<h3 class="drw-card-title">' . esc_html__( 'Send as a gift', 'dr-wallet' ) . '</h3>';
			echo '<details class="drw-ogift-details"><summary class="drw-btn drw-btn-primary">' . esc_html__( 'Send this order to a friend', 'dr-wallet' ) . '</summary>';
			echo '<div class="drw-ogift-warning" role="alert"><strong>' . esc_html__( 'Important:', 'dr-wallet' ) . '</strong> ' . esc_html__( 'You will get a gift code that only you know. Whoever redeems it on their account gets this order: it moves to their account with all its details and disappears from yours, and you lose any access to it. The code cannot be cancelled and the order cannot be refunded.', 'dr-wallet' ) . '</div>';
			echo '<form method="post" class="drw-ogift-form">';
			wp_nonce_field( self::ACTION . '_' . (int) $id, self::NONCE );
			echo '<input type="hidden" name="' . esc_attr( self::ACTION ) . '" value="' . (int) $id . '" />';
			echo '<label class="drw-ogift-accept"><input type="checkbox" name="dr_wallet_order_gift_accept" value="1" required /> ' . esc_html__( 'I understand: the code cannot be cancelled or refunded, and I lose this order once the code is redeemed.', 'dr-wallet' ) . '</label>';
			echo '<button type="submit" class="drw-btn drw-btn-primary">' . esc_html__( 'Create gift code', 'dr-wallet' ) . '</button></form></details></div></section>';
		}
		$this->customer_history( $order );
	}

	/** Ownership history for the current owner: dates only, no other customer's name or email. */
	private function customer_history( \WC_Order $order ): void {
		$chain = $order->get_meta( self::META_CHAIN );
		if ( ! is_array( $chain ) || empty( $chain ) ) {
			return;
		}
		echo '<section class="drw-ui drw-ogift-history"><div class="drw-card"><h3 class="drw-card-title">' . esc_html__( 'Ownership history', 'dr-wallet' ) . '</h3><ul class="drw-list">';
		foreach ( $chain as $e ) {
			$label = 'purchase' === ( isset( $e['type'] ) ? $e['type'] : '' ) ? __( 'Purchased', 'dr-wallet' ) : __( 'Sent as a gift to a new owner', 'dr-wallet' );
			echo '<li class="drw-row"><span class="drw-row-main"><span class="drw-row-title">' . esc_html( $label ) . '</span></span><span class="drw-row-sub">' . esc_html( self::local( (string) ( isset( $e['at'] ) ? $e['at'] : '' ) ) ) . '</span></li>';
		}
		echo '</ul></div></section>';
	}

	/* ------------------------------------------------------------------ */
	/* Redemption (called by Redeem before the ordinary code lookup)      */
	/* ------------------------------------------------------------------ */

	/**
	 * @return array{ok:bool,message:string,order:int}|null Null when the text is not an order gift code.
	 */
	public static function redeem( string $code, int $uid, bool $sayUsed = false ): ?array {
		if ( '' === trim( $code ) || ! self::enabled() ) {
			return null; // Switch off: no order moves (the text is then tried as any other code).
		}
		try {
			$hash = CodeHasher::hash( $code, Secret::get() );
		} catch ( \Throwable $e ) {
			return null;
		}
		$orderId = (int) get_option( self::INDEX . $hash, 0 );
		if ( $orderId <= 0 ) {
			$used = (int) get_option( self::USED . $hash, 0 );
			if ( $used > 0 && ( $sayUsed || Features::enabled( 'code_used_notice' ) ) ) { // The connector is always told.
				return array( 'ok' => false, 'used' => true, 'message' => __( 'This code has already been redeemed.', 'dr-wallet' ), 'order' => $used );
			}
			return null; // Unknown here (or a disabled code): the other code kinds are tried, then "Invalid code".
		}
		$fail = static function ( string $m ) use ( $orderId ): array {
			return array( 'ok' => false, 'message' => $m, 'order' => $orderId );
		};
		$lock = 'dr_wallet_ogift_lock_' . $orderId;
		if ( ! self::lock( $lock ) ) {
			return $fail( __( 'This gift is being redeemed right now. Please try again in a moment.', 'dr-wallet' ) );
		}
		try {
			$order = wc_get_order( $orderId );
			if ( ! $order instanceof \WC_Order || ! CodeHasher::equals( (string) $order->get_meta( self::META_HASH ), $hash ) || ! $order->has_status( 'completed' ) ) {
				return $fail( __( 'This gift can no longer be redeemed.', 'dr-wallet' ) );
			}
			$from = (int) $order->get_user_id();
			if ( $from === $uid ) {
				return $fail( __( 'This order is already in your account.', 'dr-wallet' ) );
			}
			$old    = get_userdata( $from );
			$new    = get_userdata( $uid );
			$buyer  = array(
				'id'    => $from,
				'name'  => $old ? $old->display_name : trim( $order->get_formatted_billing_full_name() ),
				'email' => $old ? $old->user_email : $order->get_billing_email(),
			);
			$to     = array(
				'id'    => $uid,
				'name'  => $new ? $new->display_name : '#' . $uid,
				'email' => $new ? $new->user_email : '',
			);
			$created = $order->get_date_created();
			$chain   = OrderGiftPolicy::append(
				is_array( $order->get_meta( self::META_CHAIN ) ) ? $order->get_meta( self::META_CHAIN ) : array(),
				$buyer,
				$to,
				$created ? gmdate( 'Y-m-d H:i:s', $created->getTimestamp() ) : '',
				gmdate( 'Y-m-d H:i:s' )
			);
			self::move( $order, $uid );
			$order->update_meta_data( self::META_CHAIN, $chain );
			$order->update_meta_data( self::META_MOVED, 'yes' );
			$order->delete_meta_data( self::META_HASH );
			$order->delete_meta_data( self::META_AT );
			$order->delete_meta_data( self::META_NOWAIT ); // An exception was for the previous owner; the new one waits.
			$order->save();
			delete_option( self::INDEX . $hash );
			add_option( self::USED . $hash, $orderId, '', false ); // A second try says "already redeemed" (code_used_notice).
			/* translators: 1: previous owner, 2: new owner. */
			$order->add_order_note( sprintf( __( 'Order gift: ownership moved from %1$s to %2$s (gift code redeemed).', 'dr-wallet' ), $buyer['name'] . ' (#' . $from . ')', $to['name'] . ' (#' . $uid . ')' ) );
			if ( ! \DrWallet\Settings::mute_customer_emails() ) {
				self::tell_old_owner( $buyer, $order );
			}
			\DrWallet\Connector\Events::raise( 'order_gift.transferred', array( 'order_id' => $orderId, 'from_user_id' => $from, 'to_user_id' => $uid ) );
			return array( 'ok' => true, 'message' => '', 'order' => $orderId );
		} catch ( \Throwable $e ) {
			error_log( 'Dr Wallet: order gift redemption failed for order ' . $orderId . ': ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			return $fail( __( 'Could not process the code. Please try again.', 'dr-wallet' ) );
		} finally {
			self::unlock( $lock );
		}
	}

	/** The order becomes the new customer's: account, billing and shipping details, download permissions. Date kept. */
	private static function move( \WC_Order $order, int $uid ): void {
		$c = new \WC_Customer( $uid );
		$u = get_userdata( $uid );
		$order->set_customer_id( $uid );
		foreach ( array( 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'email', 'phone' ) as $k ) {
			$get = 'get_billing_' . $k;
			$set = 'set_billing_' . $k;
			if ( is_callable( array( $c, $get ) ) && is_callable( array( $order, $set ) ) ) {
				$order->{$set}( (string) $c->{$get}() );
			}
			$get = 'get_shipping_' . $k;
			$set = 'set_shipping_' . $k;
			if ( 'email' !== $k && is_callable( array( $c, $get ) ) && is_callable( array( $order, $set ) ) ) {
				$order->{$set}( (string) $c->{$get}() );
			}
		}
		if ( '' === $order->get_billing_email() && $u ) {
			$order->set_billing_email( $u->user_email );
		}
		if ( '' === trim( $order->get_billing_first_name() . $order->get_billing_last_name() ) && $u ) {
			$order->set_billing_first_name( $u->first_name ? $u->first_name : $u->display_name );
			$order->set_billing_last_name( $u->last_name );
		}
		$order->save();
		// Downloadable files follow the order (WC_Customer_Download_Data_Store::update_user_by_order_id).
		try {
			$store = \WC_Data_Store::load( 'customer-download' );
			if ( is_callable( array( $store, 'update_user_by_order_id' ) ) ) {
				$store->update_user_by_order_id( (int) $order->get_id(), $uid, (string) $order->get_billing_email() );
			}
		} catch ( \Throwable $e ) {
			error_log( 'Dr Wallet: download permissions not moved for order ' . (int) $order->get_id() . ': ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}
	}

	/** @param array $old id, name, email of the previous owner. */
	private static function tell_old_owner( array $old, \WC_Order $order ): void {
		if ( empty( $old['email'] ) || ! is_email( $old['email'] ) ) {
			return;
		}
		\DrWallet\Translations::pushUser( (int) ( $old['id'] ?? 0 ) );
		/* translators: %s: order number. */
		$subject = sprintf( __( 'Your gift (order #%s) was redeemed', 'dr-wallet' ), $order->get_order_number() );
		/* translators: 1: customer name, 2: order number, 3: site name. */
		$body = sprintf( __( "Hello %1\$s,\n\nThe gift code of order #%2\$s was redeemed. The order is now in the new owner's account and no longer in yours.\n\n%3\$s", 'dr-wallet' ), $old['name'], $order->get_order_number(), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
		\DrWallet\Translations::pop();
		wp_mail( $old['email'], $subject, $body );
	}

	/** A cancelled, refunded or failed order: its unused gift code stops working. */
	public function drop_code( $orderId ): void {
		self::disable_code( (int) $orderId );
	}

	/** Disable the unused gift code of an order. @return bool True when there was one. */
	public static function disable_code( int $orderId ): bool {
		$order = wc_get_order( $orderId );
		if ( ! $order ) {
			return false;
		}
		$hash = (string) $order->get_meta( self::META_HASH );
		if ( '' === $hash ) {
			return false;
		}
		delete_option( self::INDEX . $hash );
		$order->delete_meta_data( self::META_HASH );
		$order->delete_meta_data( self::META_AT );
		$order->save();
		$order->add_order_note( __( 'Order gift: the unused gift code was disabled.', 'dr-wallet' ) );
		\DrWallet\Connector\Events::raise( 'order_gift.code_disabled', array( 'order_id' => $orderId, 'user_id' => (int) $order->get_user_id() ) );
		return true;
	}

	/** Exempt one order from the waiting period (true) or apply it again (false). */
	public static function set_no_wait( \WC_Order $order, bool $on ): void {
		if ( $on ) {
			$order->update_meta_data( self::META_NOWAIT, 'yes' );
		} else {
			$order->delete_meta_data( self::META_NOWAIT );
		}
		$order->save();
		$order->add_order_note( $on ? __( 'Order gift: this order may be sent as a gift now (waiting period skipped).', 'dr-wallet' ) : __( 'Order gift: the waiting period applies to this order again.', 'dr-wallet' ) );
	}

	/**
	 * Gift state of an order for the connector: offer, waiting time, pending code, exception, ownership history.
	 *
	 * @return array
	 */
	public static function info( \WC_Order $order ): array {
		$uid   = (int) $order->get_user_id();
		$st    = self::state( $order, $uid );
		$chain = $order->get_meta( self::META_CHAIN );
		$iso   = static function ( $utc ): ?string {
			return \DrWallet\Connector\Input::iso( $utc );
		};
		$history = array();
		foreach ( is_array( $chain ) ? $chain : array() as $e ) {
			$history[] = array(
				'type' => isset( $e['type'] ) ? (string) $e['type'] : '',
				'at'   => $iso( isset( $e['at'] ) ? $e['at'] : null ),
				'from' => isset( $e['from'] ) && is_array( $e['from'] ) ? $e['from'] : null,
				'to'   => isset( $e['to'] ) && is_array( $e['to'] ) ? $e['to'] : null,
			);
		}
		return array(
			'order_id'        => (int) $order->get_id(),
			'number'          => (string) $order->get_order_number(),
			'owner_id'        => $uid,
			'status'          => (string) $order->get_status(),
			'offered'         => $st['offered'],
			'eligible'        => $st['eligible'],
			'wait_seconds'    => (int) $st['wait'],
			'wait_days'       => OrderGiftPolicy::daysLeft( (int) $st['wait'] ),
			'code_pending'    => '' !== (string) $order->get_meta( self::META_HASH ),
			'code_created_at' => $iso( (string) $order->get_meta( self::META_AT ) ),
			'no_wait'         => 'yes' === $order->get_meta( self::META_NOWAIT ),
			'transferred'     => 'yes' === $order->get_meta( self::META_MOVED ),
			'history'         => $history,
		);
	}

	/* ------------------------------------------------------------------ */
	/* Dashboard                                                          */
	/* ------------------------------------------------------------------ */

	/** Gift code state and the full ownership history on the order screen. */
	public function admin_panel( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$pending = '' !== (string) $order->get_meta( self::META_HASH );
		$chain   = $order->get_meta( self::META_CHAIN );
		$nowait  = 'yes' === $order->get_meta( self::META_NOWAIT );
		if ( ! $pending && ! $nowait && ( ! is_array( $chain ) || empty( $chain ) ) ) {
			return;
		}
		echo '<div class="form-field form-field-wide dr-wallet-ownership"><h3>' . esc_html__( 'Ownership history', 'dr-wallet' ) . '</h3>';
		if ( $nowait ) {
			echo '<p>' . esc_html__( 'Exception: this order may be sent as a gift without the waiting period.', 'dr-wallet' ) . '</p>';
		}
		if ( $pending ) {
			/* translators: %s: date and time. */
			echo '<p><strong>' . esc_html( sprintf( __( 'Gift code created on %s, not redeemed yet.', 'dr-wallet' ), self::local( (string) $order->get_meta( self::META_AT ) ) ) ) . '</strong></p>';
		}
		if ( is_array( $chain ) && ! empty( $chain ) ) {
			$who = static function ( $p ): string {
				if ( ! is_array( $p ) ) {
					return '';
				}
				return trim( (string) $p['name'] ) . ( ! empty( $p['email'] ) ? ' <' . $p['email'] . '>' : '' ) . ' #' . (int) $p['id'];
			};
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Date', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Event', 'dr-wallet' ) . '</th><th>' . esc_html__( 'From', 'dr-wallet' ) . '</th><th>' . esc_html__( 'To', 'dr-wallet' ) . '</th></tr></thead><tbody>';
			foreach ( $chain as $e ) {
				$purchase = 'purchase' === ( isset( $e['type'] ) ? $e['type'] : '' );
				echo '<tr><td>' . esc_html( self::local( (string) ( isset( $e['at'] ) ? $e['at'] : '' ) ) ) . '</td><td>' . esc_html( $purchase ? __( 'Purchased', 'dr-wallet' ) : __( 'Gift redeemed', 'dr-wallet' ) ) . '</td><td>' . esc_html( $purchase ? '—' : $who( isset( $e['from'] ) ? $e['from'] : null ) ) . '</td><td>' . esc_html( $who( isset( $e['to'] ) ? $e['to'] : null ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '</div>';
	}

	public function admin_actions( $actions, $order = null ) {
		if ( ! $order instanceof \WC_Order ) {
			return $actions;
		}
		if ( '' !== (string) $order->get_meta( self::META_HASH ) ) {
			$actions[ self::REVOKE_ACTION ] = __( 'Order gift: disable the unused gift code', 'dr-wallet' );
		}
		if ( self::enabled() && self::days() > 0 ) {
			$actions[ self::NOWAIT_ACTION ] = 'yes' === $order->get_meta( self::META_NOWAIT )
				? __( 'Order gift: apply the waiting period again', 'dr-wallet' )
				: __( 'Order gift: allow sending now (skip the waiting period)', 'dr-wallet' );
		}
		return $actions;
	}

	/** Exception for one order, set from the order itself. */
	public function admin_toggle_wait( $order ): void {
		if ( ! $order instanceof \WC_Order || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		self::set_no_wait( $order, 'yes' !== $order->get_meta( self::META_NOWAIT ) );
	}

	/** Manual only: an administrator disables a code nobody redeemed (the customer cannot). */
	public function admin_revoke( $order ): void {
		if ( $order instanceof \WC_Order && current_user_can( 'manage_woocommerce' ) ) {
			$this->drop_code( (int) $order->get_id() );
		}
	}

	private static function local( string $utc ): string {
		if ( '' === $utc ) {
			return '';
		}
		return get_date_from_gmt( $utc, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );
	}
}
