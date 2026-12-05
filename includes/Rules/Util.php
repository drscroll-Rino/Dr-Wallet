<?php
/**
 * Small pure helpers shared by the rules classes.
 *
 * @package DrWallet
 */

namespace DrWallet\Rules;

use DrWallet\Money;

final class Util {

	/** @param mixed $v @return int[] Positive, unique, in order. */
	public static function ints( $v ): array {
		if ( is_string( $v ) ) {
			$v = preg_split( '/[\s,;]+/', $v, -1, PREG_SPLIT_NO_EMPTY );
		}
		$out = array();
		foreach ( (array) $v as $x ) {
			if ( ( is_int( $x ) || ( is_string( $x ) && ctype_digit( trim( $x ) ) ) ) && (int) $x > 0 ) {
				$out[ (int) $x ] = (int) $x;
			}
		}
		return array_values( $out );
	}

	/** @param mixed $v @return string[] Trimmed, unique, non-empty. */
	public static function strings( $v ): array {
		if ( is_string( $v ) ) {
			$v = preg_split( '/[\s,;]+/', $v, -1, PREG_SPLIT_NO_EMPTY );
		}
		$out = array();
		foreach ( (array) $v as $x ) {
			$x = trim( (string) $x );
			if ( '' !== $x ) {
				$out[ $x ] = $x;
			}
		}
		return array_values( $out );
	}

	/** @param mixed $v */
	public static function bool( $v ): bool {
		return is_bool( $v ) ? $v : in_array( strtolower( trim( (string) $v ) ), array( '1', 'true', 'on', 'yes' ), true );
	}

	/** Money * whole number (exact; overflow throws). */
	public static function times( Money $m, int $n ): Money {
		$u = $m->units() * $n;
		if ( is_float( $u ) ) {
			throw new \OverflowException( 'Money overflow.' );
		}
		return Money::fromUnits( $u );
	}
}
