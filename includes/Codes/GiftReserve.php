<?php
/**
 * Gift order made at payment (feature `gift_order_upfront`, needs `buy_as_gift`).
 *
 * When a gift bought with "Show me the code" is issued, each code gets its game order at once, so the shop can prepare
 * it. Until the code is redeemed the order belongs to no account (customer 0, no billing email), so it shows in no
 * My Account; the dashboard shows it under the buyer's name with notes. Status: Pending payment (total 0).
 * On redemption the order moves to the account that redeemed it and goes to Processing (Redeem::finish_gift). When
 * someone other than the buyer redeems it, the buyer gets a note on the purchase order (emailed by WooCommerce).
 * Stock: the buyer's order already took the stock at payment, so this order never changes stock again.
 *
 * @package DrWallet\Codes
 */

namespace DrWallet\Codes;

use DrWallet\Features;
use DrWallet\Money;

final class GiftReserve {

	const META_FROM  = '_dr_wallet_gift_reserved_from'; // On the reserved order: the buyer's (paid) order id.
	const META_BUYER = '_dr_wallet_gift_buyer';      // On the reserved order: the buyer's user id.
	const ORDER_MAP  = '_dr_wallet_gift_reserved';   // On the buyer's order: code id => reserved order id.
	const OPTION     = 'dr_wallet_gift_reserved_';   // + code id => reserved order id (lookup at redemption).

	public static function enabled(): bool {
		return Features::enabled( 'gift_order_upfront' ) && Features::enabled( 'buy_as_gift' );
	}

	public function register(): void {
		// Never touch stock twice: the purchase order holds it (WC 9.4.0 wc-stock-functions.php filters).
		add_filter( 'woocommerce_can_reduce_order_stock', array( $this, 'no_stock_change' ), 10, 2 );
		add_filter( 'woocommerce_can_restore_order_stock', array( $this, 'no_stock_change' ), 10, 2 );
	}

	/** @param bool $can Default. @param \WC_Order $order Order. */
	public function no_stock_change( $can, $order ) {
		return ( $order instanceof \WC_Order && $order->get_meta( self::META_FROM ) ) ? false : $can;
	}

	/**
	 * One order per issued code that has none yet. Safe to run again (the map on the purchase order is checked).
	 *
	 * @param \WC_Order $buyerOrder Paid purchase order.
	 * @param array[]   $codes      id, product_id, variation_id (no plaintext).
	 */
	public static function reserve( \WC_Order $buyerOrder, array $codes ): void {
		$map = $buyerOrder->get_meta( self::ORDER_MAP );
		$map = is_array( $map ) ? $map : array();
		$buyer = (int) $buyerOrder->get_user_id();
		$made  = array();
		foreach ( $codes as $c ) {
			$codeId = (int) $c['id'];
			if ( $codeId <= 0 || isset( $map[ $codeId ] ) ) {
				continue;
			}
			$pid     = (int) ( ! empty( $c['variation_id'] ) ? $c['variation_id'] : $c['product_id'] );
			$product = $pid > 0 ? wc_get_product( $pid ) : null;
			if ( ! $product ) {
				continue; // The code still works: its order is then made at redemption, as without this feature.
			}
			$order = wc_create_order( array( 'customer_id' => 0, 'status' => 'pending', 'created_via' => 'dr-wallet-gift' ) );
			if ( is_wp_error( $order ) ) {
				continue;
			}
			try {
				$order->add_product( $product, 1 );
				// Names only (no email): the dashboard shows who bought it, and no account can claim it by email.
				$order->set_billing_first_name( $buyerOrder->get_billing_first_name() );
				$order->set_billing_last_name( $buyerOrder->get_billing_last_name() );
				$order->update_meta_data( Redeem::META_GIFT, $codeId );
				$order->update_meta_data( self::META_FROM, (int) $buyerOrder->get_id() );
				$order->update_meta_data( self::META_BUYER, $buyer );
				$order->set_payment_method( Redeem::VOUCHER_METHOD );
				$order->set_payment_method_title( Redeem::voucherTitle() );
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
				/* translators: 1: purchase order number, 2: buyer name. */
				$order->add_order_note( sprintf( __( 'Gift bought in order #%1$s by %2$s. Waiting for the code to be redeemed; it moves to the account that redeems it.', 'dr-wallet' ), $buyerOrder->get_order_number(), trim( $buyerOrder->get_formatted_billing_full_name() ) ) );
			} catch ( \Throwable $e ) {
				$order->delete( true );
				error_log( 'Dr Wallet: gift order could not be prepared for code ' . $codeId . ': ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
				continue;
			}
			$map[ $codeId ] = (int) $order->get_id();
			$made[]         = (int) $order->get_id();
			update_option( self::OPTION . $codeId, (int) $order->get_id(), false );
		}
		if ( ! empty( $made ) ) {
			$buyerOrder->update_meta_data( self::ORDER_MAP, $map );
			/* translators: %s: order numbers. */
			$buyerOrder->add_order_note( sprintf( __( 'Buy as a gift: gift order(s) %s prepared, waiting for the code to be redeemed.', 'dr-wallet' ), '#' . implode( ', #', $made ) ) );
			$buyerOrder->save();
		}
	}

	/**
	 * The reserved order of a code, moved to the account that redeems it; null when the code has none (old codes, or
	 * the feature was off when it was issued). Billing comes from the redeemer.
	 */
	public static function claim( int $codeId, int $uid ): ?\WC_Order {
		$order = self::reserved( $codeId );
		if ( null === $order ) {
			return null;
		}
		$owner = (int) $order->get_user_id();
		if ( ! self::takeClaim( $codeId, $uid ) || ( 0 !== $owner && $uid !== $owner ) ) {
			// Being claimed by another account right now: refuse rather than make a second order for the same code.
			throw new \RuntimeException( 'The gift order of this code is being redeemed by another account.' );
		}
		$order->set_customer_id( $uid );
		$order->set_billing_first_name( (string) get_user_meta( $uid, 'billing_first_name', true ) );
		$order->set_billing_last_name( (string) get_user_meta( $uid, 'billing_last_name', true ) );
		$order->set_billing_phone( (string) get_user_meta( $uid, 'billing_phone', true ) );
		$user = get_userdata( $uid );
		if ( $user ) {
			$order->set_billing_email( (string) $user->user_email );
		}
		$order->save();
		return $order;
	}

	/**
	 * One account at a time may claim a code's prepared order: an atomic row (INSERT IGNORE) holding that account. The
	 * same account may go on; another account is refused until the claim is done, dropped, or 5 minutes old.
	 */
	private static function takeClaim( int $codeId, int $uid ): bool {
		global $wpdb;
		$name = 'drw_gift_claim_' . $codeId;
		$take = static function () use ( $wpdb, $name, $uid ): bool {
			return 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $uid . ':' . time() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		};
		if ( $take() ) {
			return true;
		}
		$val = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$at  = explode( ':', $val );
		if ( (int) $at[0] === $uid ) {
			return true;
		}
		if ( isset( $at[1] ) && (int) $at[1] < time() - 300 && 1 === (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $val ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return $take();
		}
		return false;
	}

	private static function dropClaim( int $codeId ): void {
		global $wpdb;
		$wpdb->delete( $wpdb->options, array( 'option_name' => 'drw_gift_claim_' . $codeId ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		wp_cache_delete( 'drw_gift_claim_' . $codeId, 'options' );
	}

	/**
	 * The prepared order of a code still waiting to be redeemed, whatever status the shop gave it while preparing it
	 * (pending, on hold, processing...); null when there is none or it was cancelled / refunded.
	 */
	public static function reserved( int $codeId ): ?\WC_Order {
		$id    = (int) get_option( self::OPTION . $codeId, 0 );
		$order = $id > 0 ? wc_get_order( $id ) : null;
		if ( ! $order instanceof \WC_Order || $order->has_status( array( 'cancelled', 'refunded', 'failed', 'trash' ) ) || (int) $order->get_meta( Redeem::META_GIFT ) !== $codeId || ! $order->get_meta( self::META_FROM ) || $order->get_meta( Redeem::META_GIFT_DONE ) ) {
			return null;
		}
		return $order;
	}

	/** A claim that could not be finished: back to no account, still waiting. */
	public static function unclaim( \WC_Order $order ): void {
		if ( ! $order->get_meta( self::META_FROM ) ) {
			return;
		}
		self::dropClaim( (int) $order->get_meta( Redeem::META_GIFT ) );
		$buyer = wc_get_order( (int) $order->get_meta( self::META_FROM ) ); // The prepared order carried the buyer's names.
		$order->set_customer_id( 0 );
		$order->set_billing_first_name( $buyer ? $buyer->get_billing_first_name() : '' );
		$order->set_billing_last_name( $buyer ? $buyer->get_billing_last_name() : '' );
		$order->set_billing_email( '' );
		$order->set_billing_phone( '' );
		$order->save();
	}

	/** Redeemed: the lookup goes; the buyer is told when someone else redeemed it. */
	public static function done( \WC_Order $order, int $uid ): void {
		$codeId = (int) $order->get_meta( Redeem::META_GIFT );
		$from   = (int) $order->get_meta( self::META_FROM );
		if ( $from <= 0 ) {
			return;
		}
		delete_option( self::OPTION . $codeId );
		self::dropClaim( $codeId );
		$buyer = (int) $order->get_meta( self::META_BUYER );
		$user  = get_userdata( $uid );
		$name  = $user ? $user->display_name : '#' . $uid;
		/* translators: %s: customer name. */
		$order->add_order_note( sprintf( __( 'Gift code redeemed by %s.', 'dr-wallet' ), $name ) );
		$purchase = wc_get_order( $from );
		if ( ! $purchase ) {
			return;
		}
		if ( $uid !== $buyer ) {
			// A customer note: shown on the buyer's order and emailed by WooCommerce in the site language. While Social
			// sends the customer messages it stays a private note (no email).
			$purchase->add_order_note( __( 'Your gift was redeemed. Thank you!', 'dr-wallet' ), \DrWallet\Settings::mute_customer_emails() ? 0 : 1 );
		}
		\DrWallet\Connector\Events::raise( 'gift.redeemed', array( 'order_id' => (int) $order->get_id(), 'purchase_order_id' => (int) $from, 'buyer_id' => $buyer, 'user_id' => $uid ) );
		/* translators: 1: gift order number, 2: customer name. */
		$purchase->add_order_note( sprintf( __( 'Buy as a gift: gift order #%1$s was redeemed by %2$s.', 'dr-wallet' ), $order->get_order_number(), $name ) );
	}

	/** The purchase was refunded or cancelled: its gift orders still waiting are cancelled (stock is left to the purchase). */
	public static function cancel_waiting( \WC_Order $buyerOrder ): void {
		$map = $buyerOrder->get_meta( self::ORDER_MAP );
		foreach ( is_array( $map ) ? $map : array() as $codeId => $orderId ) {
			$o = wc_get_order( (int) $orderId );
			if ( $o && 0 === (int) $o->get_user_id() && null !== self::reserved( (int) $codeId ) ) {
				$o->update_status( 'cancelled', __( 'The gift purchase was refunded or cancelled; the code was disabled.', 'dr-wallet' ) );
				delete_option( self::OPTION . (int) $codeId );
			}
		}
	}
}
