<?php
/**
 * Gateway charge added to a top-up order (pure).
 *
 * @package DrWallet
 */

namespace DrWallet;

final class TopupFees {

	/**
	 * Fee = amount * percent / 100 (rounded half-up to 2 decimals) + fixed (rounded half-up to 2 decimals), in the top-up
	 * currency. The admin sets the percentage/fixed part to match the gateway's real fee; there is no per-gateway table.
	 * Anything that is not a non-negative number counts as zero; a non-positive amount has no fee.
	 *
	 * @param Money|string $amount  Amount the customer entered (what the wallet will be credited with).
	 * @param Money|string $percent 0-100.
	 * @param Money|string $fixed   0 or more.
	 */
	public static function compute( $amount, $percent, $fixed ): Money {
		try {
			$amount  = Money::from( $amount );
			$percent = Money::from( $percent );
			$fixed   = Money::from( $fixed );
		} catch ( \InvalidArgumentException $e ) {
			return Money::zero();
		}
		if ( ! $amount->isPositive() ) {
			return Money::zero();
		}
		$fee = Money::zero();
		if ( $percent->isPositive() ) {
			$fee = $fee->add( $amount->multiplyRounded( Money::min( $percent, Money::from( '100' ) ), 100 ) );
		}
		if ( $fixed->isPositive() ) {
			$fee = $fee->add( $fixed->round2() );
		}
		return $fee;
	}
}
