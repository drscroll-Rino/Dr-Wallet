<?php
/**
 * Issues what a PAID "Buy as a gift" order bought, exactly once.
 *
 *  1. Nothing happens without a gift line, a registered buyer, a paid order and a gateway that collects money.
 *  2. The port's lock is taken BEFORE anything is created; a second call (double hook, two requests) stops there.
 *  3. Everything is created first (recipient orders still inactive, codes); any failure discards all of it and marks
 *     the order failed, so no orphan recipient order or live code is left behind.
 *  4. Only after the outcome is saved are recipient orders activated and emails sent.
 *
 * @package DrWallet
 */

namespace DrWallet\Codes;

final class GiftIssuer {

	const NONE   = 'none';   // No gift line (or a guest order): untouched, no note.
	const UNPAID = 'unpaid'; // Not paid, or paid through a gateway that collects no money: nothing issued.
	const LOCKED = 'locked'; // Already issued / being issued.
	const ISSUED = 'issued';
	const FAILED = 'failed'; // Rolled back and marked.

	/**
	 * @param array $order buyer (int), paid (bool), method (string), unpaid (string[]),
	 *                     lines (array[]: product_id, variation_id, qty, gift).
	 * @return array status, reason?, orders (array[]), codes (array[] WITHOUT plaintext).
	 */
	public static function run( array $order, GiftPort $port ): array {
		$lines = array();
		foreach ( isset( $order['lines'] ) && is_array( $order['lines'] ) ? $order['lines'] : array() as $line ) {
			if ( is_array( $line ) && isset( $line['gift'] ) && GiftPolicy::isGift( $line['gift'] ) ) {
				$lines[] = $line;
			}
		}
		$order['lines'] = $lines;
		$refusal        = GiftPolicy::refusal( $order );
		if ( null !== $refusal ) {
			$status = in_array( $refusal, array( 'unpaid', 'unpaid_gateway' ), true ) ? self::UNPAID : self::NONE;
			return array( 'status' => $status, 'reason' => $refusal, 'orders' => array(), 'codes' => array() );
		}
		if ( ! $port->lock() ) {
			return array( 'status' => self::LOCKED, 'orders' => array(), 'codes' => array() );
		}
		$buyer  = (int) $order['buyer'];
		$orders = array();
		$codes  = array();
		try {
			$perRecipient = array();
			$codeLines    = array();
			foreach ( $lines as $line ) {
				$line['qty'] = GiftPolicy::clampQty( isset( $line['qty'] ) ? $line['qty'] : 1 );
				$action      = GiftPolicy::action( $line['gift'], $buyer );
				if ( GiftPolicy::ACTION_ORDER === $action && isset( $order['user_exists'] ) && is_callable( $order['user_exists'] ) && ! call_user_func( $order['user_exists'], (int) $line['gift']['to_user'] ) ) {
					$action = GiftPolicy::ACTION_SHOW; // The chosen account was deleted: the buyer gets the code instead.
				}
				if ( GiftPolicy::ACTION_ORDER === $action ) {
					$perRecipient[ (int) $line['gift']['to_user'] ][] = $line;
				} else {
					$line['email'] = GiftPolicy::ACTION_EMAIL === $action ? (string) $line['gift']['to_email'] : '';
					$codeLines[]   = $line;
				}
			}
			foreach ( $perRecipient as $recipient => $theirs ) {
				$id       = $port->createRecipientOrder( (int) $recipient, $theirs );
				$orders[] = array( 'id' => $id, 'recipient' => (int) $recipient, 'lines' => $theirs );
			}
			foreach ( $codeLines as $line ) {
				for ( $i = 0; $i < $line['qty']; $i++ ) {
					$made    = $port->createCode( $line );
					$codes[] = array(
						'id'           => (int) $made['id'],
						'plain'        => (string) $made['plain'],
						'email'        => $line['email'],
						'product_id'   => (int) ( isset( $line['product_id'] ) ? $line['product_id'] : 0 ),
						'variation_id' => (int) ( isset( $line['variation_id'] ) ? $line['variation_id'] : 0 ),
					);
				}
			}
			$port->commit( array( 'orders' => $orders, 'codes' => $codes ) );
		} catch ( \Throwable $e ) {
			foreach ( $orders as $o ) {
				try {
					$port->discardRecipientOrder( (int) $o['id'] );
				} catch ( \Throwable $ignored ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
					// Keep rolling back the rest; fail() below tells a person to check.
				}
			}
			foreach ( $codes as $c ) {
				try {
					$port->disableCode( (int) $c['id'] );
				} catch ( \Throwable $ignored ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
					// Same.
				}
			}
			$port->fail( get_class( $e ) . ': ' . $e->getMessage() );
			return array( 'status' => self::FAILED, 'reason' => 'error', 'orders' => array(), 'codes' => array() );
		}
		$port->activate( array( 'orders' => $orders, 'codes' => $codes ) );
		$safe = array();
		foreach ( $codes as $c ) {
			unset( $c['plain'] );
			$safe[] = $c;
		}
		return array( 'status' => self::ISSUED, 'orders' => $orders, 'codes' => $safe );
	}
}
