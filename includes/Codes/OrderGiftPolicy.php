<?php
/**
 * Pure rules of "send a completed order as a gift" (feature `order_gift`): which orders may be sent, and the ownership
 * history kept on the order.
 *
 * @package DrWallet\Codes
 */

namespace DrWallet\Codes;

final class OrderGiftPolicy {

	/**
	 * Is one order line inside the scope chosen in the settings? Empty scope (no product, no category) = every product.
	 *
	 * @param int[] $lineCats   The product's categories AND their parent categories.
	 * @param int[] $products   Allowed product / variation ids.
	 * @param int[] $categories Allowed category ids.
	 */
	public static function lineInScope( int $productId, int $variationId, array $lineCats, array $products, array $categories ): bool {
		if ( empty( $products ) && empty( $categories ) ) {
			return true;
		}
		$products = array_map( 'intval', $products );
		if ( in_array( $productId, $products, true ) || ( $variationId > 0 && in_array( $variationId, $products, true ) ) ) {
			return true;
		}
		return ! empty( array_intersect( array_map( 'intval', $lineCats ), array_map( 'intval', $categories ) ) );
	}

	/**
	 * May this customer send this order as a gift now?
	 *
	 * @param array $o owner (int), viewer (int), status (string), pending (bool: a code already exists), lines (bool[]: each
	 *                 product line in scope), wait_left (int seconds, optional).
	 */
	public static function eligible( array $o ): bool {
		return self::offered( $o ) && ( ! isset( $o['wait_left'] ) || (int) $o['wait_left'] <= 0 );
	}

	/** Shown to the owner (maybe still waiting): every rule except the waiting period. Same keys as eligible(). */
	public static function offered( array $o ): bool {
		return (int) $o['owner'] > 0
			&& (int) $o['owner'] === (int) $o['viewer']
			&& 'completed' === $o['status']
			&& empty( $o['pending'] )
			&& ! empty( $o['lines'] )
			&& ! in_array( false, $o['lines'], true );
	}

	/**
	 * Seconds still to wait before the order may be sent: counted from when the current owner got it (the purchase, or
	 * the last gift redeemed). 0 = may be sent now (also when the period is 0 or the order is exempted).
	 */
	public static function waitLeft( int $ownedSince, int $days, int $now, bool $exempt ): int {
		if ( $exempt || $days <= 0 || $ownedSince <= 0 ) {
			return 0;
		}
		return max( 0, $ownedSince + $days * 86400 - $now );
	}

	/** Whole days to show for a wait (rounded up: 1 second left = 1 day). */
	public static function daysLeft( int $seconds ): int {
		return $seconds <= 0 ? 0 : (int) ceil( $seconds / 86400 );
	}

	/**
	 * When the current owner got the order: the last entry of the history, else the purchase.
	 *
	 * @param array $chain Stored history.
	 */
	public static function ownedSince( array $chain, int $purchased ): int {
		$last = end( $chain );
		if ( is_array( $last ) && ! empty( $last['at'] ) ) {
			$t = strtotime( (string) $last['at'] . ' UTC' );
			if ( false !== $t ) {
				return $t;
			}
		}
		return $purchased;
	}

	/**
	 * The ownership history after one more transfer. The purchase is written first when the history is still empty.
	 *
	 * @param array  $chain    Stored history (may be empty).
	 * @param array  $buyer    id, name, email of the owner who sends the order (the buyer on the first transfer).
	 * @param array  $to       id, name, email of the new owner.
	 * @param string $bought   When the order was created (UTC "Y-m-d H:i:s").
	 * @param string $now      When the code was redeemed (UTC).
	 * @return array[] Entries: type (purchase|transfer), from (array|null), to (array), at (UTC).
	 */
	public static function append( array $chain, array $buyer, array $to, string $bought, string $now ): array {
		$person = static function ( array $p ): array {
			return array(
				'id'    => (int) ( isset( $p['id'] ) ? $p['id'] : 0 ),
				'name'  => (string) ( isset( $p['name'] ) ? $p['name'] : '' ),
				'email' => (string) ( isset( $p['email'] ) ? $p['email'] : '' ),
			);
		};
		$chain = array_values( array_filter( $chain, 'is_array' ) );
		if ( empty( $chain ) ) {
			$chain[] = array( 'type' => 'purchase', 'from' => null, 'to' => $person( $buyer ), 'at' => $bought );
		}
		$chain[] = array( 'type' => 'transfer', 'from' => $person( $buyer ), 'to' => $person( $to ), 'at' => $now );
		return $chain;
	}
}
