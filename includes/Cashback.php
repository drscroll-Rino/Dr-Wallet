<?php
/**
 * Cashback maths (pure). Wiring to WooCommerce hooks lives in Checkout.
 *
 * @package DrWallet
 */

namespace DrWallet;

final class Cashback {

	/**
	 * @param Money|string $orderTotal Paid amount the cashback is based on.
	 * @param string       $type       'percent' or 'fixed'.
	 * @param Money|string $value      Percent (e.g. "5") or fixed amount.
	 * @param Money|string $max        Cap; zero or negative = no cap.
	 * @return Money Rounded half-up to 2 decimals; zero for anything invalid.
	 */
	public static function compute( $orderTotal, string $type, $value, $max = '0' ): Money {
		try {
			$total = Money::from( $orderTotal );
			$value = Money::from( $value );
			$max   = Money::from( $max );
		} catch ( \InvalidArgumentException $e ) {
			return Money::zero();
		}
		if ( ! $total->isPositive() || ! $value->isPositive() ) {
			return Money::zero();
		}
		if ( 'percent' === $type ) {
			$result = $total->multiplyRounded( $value, 100 );
		} elseif ( 'fixed' === $type ) {
			$result = $value->round2();
		} else {
			return Money::zero();
		}
		// Never pay back more than was paid.
		$result = Money::min( $result, $total );
		if ( $max->isPositive() ) {
			$result = Money::min( $result, $max );
		}
		return $result;
	}
}
