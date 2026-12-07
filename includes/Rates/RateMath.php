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
	public static function ratio( Money $num, Money $den, bool $floor = false ): ?Money {
		if ( ! $num->isPositive() || ! $den->isPositive() ) {
			return null;
		}
		$n = $num->units();
		$d = $den->units();
		if ( $d > 900000000000000 ) {
			return null; // Keeps rem * 10000 below PHP_INT_MAX below.
		}
		// Long division, 8 decimals in two 4-digit steps (no overflow for any rate Money can hold), plus one guard
		// digit for the half-up rounding.
		$int = intdiv( $n, $d );
		$rem = $n % $d;
		if ( $int > intdiv( PHP_INT_MAX, Money::UNIT ) - 1 ) {
			return null;
		}
		$rem *= 10000;
		$d1   = intdiv( $rem, $d );
		$rem %= $d;
		$rem *= 10000;
		$d2   = intdiv( $rem, $d );
		$rem %= $d;
		$q    = $int * Money::UNIT + $d1 * 10000 + $d2;
		if ( ! $floor && $rem * 2 >= $d ) {
			++$q;
		}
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
