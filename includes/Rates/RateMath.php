<?php
/**
 * Integer rate arithmetic (no floats).
 *
 * @package DrWallet
 */

namespace DrWallet\Rates;

use DrWallet\Money;

final class RateMath {

	/**
	 * $num / $den rounded half-up to 8 decimals; null when the result is not positive or would overflow.
	 */
	public static function ratio( Money $num, Money $den ): ?Money {
		if ( ! $num->isPositive() || ! $den->isPositive() ) {
			return null;
		}
		if ( $num->units() > intdiv( PHP_INT_MAX, Money::UNIT ) - 1 ) {
			return null;
		}
		$scaled = $num->units() * Money::UNIT;
		$q      = intdiv( $scaled + intdiv( $den->units(), 2 ), $den->units() );
		return $q > 0 ? Money::fromUnits( $q ) : null;
	}

	/** Parse a positive decimal-ish string into Money, or null. @param mixed $raw */
	public static function parse( $raw ): ?Money {
		if ( ! is_string( $raw ) && ! is_int( $raw ) && ! is_float( $raw ) ) {
			return null;
		}
		try {
			$m = Money::fromNumeric( (string) $raw );
		} catch ( \InvalidArgumentException $e ) {
			return null;
		}
		return $m->isPositive() ? $m : null;
	}
}
