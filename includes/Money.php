<?php
/**
 * Integer money value object.
 *
 * Amounts are held as integers in units of 1e-8 (matching DECIMAL(16,8)).
 * No floats are used for stored or compared amounts. Floats are only
 * tolerated at the ingest boundary (fromNumeric / from) and are immediately
 * converted to a fixed-scale decimal string.
 *
 * @package DrWallet
 */

namespace DrWallet;

final class Money {

	const SCALE = 8;
	const UNIT  = 100000000; // 1e8 units == 1.00.
	const CENT  = 1000000;   // 1e6 units == 0.01.

	/** @var int */
	private $units;

	private function __construct( int $units ) {
		$this->units = $units;
	}

	public static function zero(): self {
		return new self( 0 );
	}

	public static function fromUnits( int $units ): self {
		return new self( $units );
	}

	/**
	 * Strict parser: optional minus, up to 10 integer digits, up to 8 decimals.
	 */
	public static function fromDecimalString( string $value ): self {
		$value = trim( $value );
		if ( ! preg_match( '/^(-?)(\d{1,10})(?:\.(\d{1,8}))?$/', $value, $m ) ) {
			throw new \InvalidArgumentException( 'Invalid decimal amount: ' . $value );
		}
		$frac  = isset( $m[3] ) ? str_pad( $m[3], 8, '0' ) : '00000000';
		$units = ( (int) $m[2] ) * self::UNIT + (int) $frac;
		return new self( '-' === $m[1] ? -$units : $units );
	}

	/**
	 * Lenient parser for legacy data (legacy wallet meta may hold "12.5", "1.0E-5", "7").
	 * Rounds to 8 decimals.
	 */
	public static function fromNumeric( string $value ): self {
		$value = trim( $value );
		if ( ! is_numeric( $value ) ) {
			throw new \InvalidArgumentException( 'Not a numeric amount: ' . $value );
		}
		if ( preg_match( '/^-?\d{1,10}(\.\d{1,8})?$/', $value ) ) {
			return self::fromDecimalString( $value );
		}
		return self::fromDecimalString( sprintf( '%.8F', (float) $value ) );
	}

	/**
	 * Coerce Money|int|float|string into Money.
	 *
	 * @param Money|int|float|string $value Input.
	 */
	public static function from( $value ): self {
		if ( $value instanceof self ) {
			return $value;
		}
		if ( is_int( $value ) ) {
			return self::fromDecimalString( (string) $value );
		}
		if ( is_float( $value ) ) {
			return self::fromDecimalString( sprintf( '%.8F', $value ) );
		}
		if ( is_string( $value ) ) {
			return self::fromDecimalString( $value );
		}
		throw new \InvalidArgumentException( 'Unsupported amount type.' );
	}

	public function units(): int {
		return $this->units;
	}

	public function add( Money $o ): self {
		$s = $this->units + $o->units;
		if ( is_float( $s ) ) {
			throw new \OverflowException( 'Money overflow.' );
		}
		return new self( $s );
	}

	public function sub( Money $o ): self {
		$s = $this->units - $o->units;
		if ( is_float( $s ) ) {
			throw new \OverflowException( 'Money overflow.' );
		}
		return new self( $s );
	}

	public function negate(): self {
		return new self( -$this->units );
	}

	public function compare( Money $o ): int {
		return $this->units <=> $o->units;
	}

	public function equals( Money $o ): bool {
		return $this->units === $o->units;
	}

	public function isZero(): bool {
		return 0 === $this->units;
	}

	public function isPositive(): bool {
		return $this->units > 0;
	}

	public function isNegative(): bool {
		return $this->units < 0;
	}

	public static function min( Money $a, Money $b ): self {
		return $a->units <= $b->units ? $a : $b;
	}

	public static function max( Money $a, Money $b ): self {
		return $a->units >= $b->units ? $a : $b;
	}

	/**
	 * Fixed-scale decimal string. Scales below 8 round half-up (away from zero).
	 */
	public function toDecimalString( int $decimals = 8 ): string {
		if ( $decimals < 0 || $decimals > 8 ) {
			throw new \InvalidArgumentException( 'Decimals must be between 0 and 8.' );
		}
		$neg = $this->units < 0;
		$abs = abs( $this->units );
		if ( $decimals < 8 ) {
			$f   = 10 ** ( 8 - $decimals );
			$q   = intdiv( $abs, $f );
			$q  += ( $abs % $f ) >= intdiv( $f, 2 ) ? 1 : 0;
			$abs = $q * $f;
		}
		$int  = intdiv( $abs, self::UNIT );
		$frac = str_pad( (string) ( $abs % self::UNIT ), 8, '0', STR_PAD_LEFT );
		$out  = (string) $int . ( $decimals > 0 ? '.' . substr( $frac, 0, $decimals ) : '' );
		return ( $neg && $abs > 0 ) ? '-' . $out : $out;
	}

	/**
	 * Decimal string without trailing zeros ("100", "0.5"). Used for the legacy mirror and keys.
	 */
	public function toPlainString(): string {
		$s = $this->toDecimalString( 8 );
		$s = rtrim( $s, '0' );
		return rtrim( $s, '.' );
	}

	public function __toString(): string {
		return $this->toDecimalString( 8 );
	}

	/**
	 * Round half-up (away from zero) to 2 decimals.
	 */
	public function round2(): self {
		$abs = abs( $this->units );
		return new self( ( $this->units < 0 ? -1 : 1 ) * self::roundUnitsToCents( $abs ) );
	}

	/**
	 * (this * rate / divisor) rounded half-up to 2 decimals (or truncated when $floor). Overflow-safe for
	 * realistic amounts via limb decomposition (no bcmath/gmp needed).
	 */
	public function multiplyRounded( Money $rate, int $divisor = 1, bool $floor = false ): self {
		if ( $rate->units < 0 || $divisor < 1 ) {
			throw new \InvalidArgumentException( 'Rate must be >= 0 and divisor >= 1.' );
		}
		$a  = abs( $this->units );
		$b  = $rate->units;
		$a1 = intdiv( $a, self::UNIT );
		$a0 = $a % self::UNIT;
		$b1 = intdiv( $b, self::UNIT );
		$b0 = $b % self::UNIT;
		// floor(a*b/1e8); the dropped fraction (<1 unit) can never flip a half-cent decision.
		$t = $a1 * $b1 * self::UNIT + $a1 * $b0 + $a0 * $b1 + intdiv( $a0 * $b0, self::UNIT );
		if ( is_float( $t ) ) {
			throw new \OverflowException( 'Money overflow in multiplication.' );
		}
		if ( $divisor > 1 ) {
			$t = intdiv( $t, $divisor );
		}
		return new self( ( $this->units < 0 ? -1 : 1 ) * ( $floor ? self::floorUnitsToCents( $t ) : self::roundUnitsToCents( $t ) ) );
	}

	/**
	 * (this / rate) rounded half-up to 2 decimals (or truncated when $floor). Rate must be > 0.
	 */
	public function divideRounded( Money $rate, bool $floor = false ): self {
		$r = $rate->units;
		if ( $r <= 0 ) {
			throw new \InvalidArgumentException( 'Divisor must be positive.' );
		}
		if ( $r > 900000000000000 ) {
			throw new \OverflowException( 'Rate too large.' );
		}
		$a   = abs( $this->units );
		$q1  = intdiv( $a, $r );
		$rem = $a % $r;
		$t   = $q1 * self::UNIT;
		// Eight more digits in two safe 4-digit steps.
		$rem *= 10000;
		$d1   = intdiv( $rem, $r );
		$rem %= $r;
		$rem *= 10000;
		$d2   = intdiv( $rem, $r );
		$t   += $d1 * 10000 + $d2;
		if ( is_float( $t ) ) {
			throw new \OverflowException( 'Money overflow in division.' );
		}
		return new self( ( $this->units < 0 ? -1 : 1 ) * ( $floor ? self::floorUnitsToCents( $t ) : self::roundUnitsToCents( $t ) ) );
	}

	/**
	 * Truncate toward zero to whole cents (used where rounding up would create money).
	 */
	public function floor2(): self {
		$abs = abs( $this->units );
		return new self( ( $this->units < 0 ? -1 : 1 ) * self::floorUnitsToCents( $abs ) );
	}

	private static function floorUnitsToCents( int $t ): int {
		return intdiv( $t, self::CENT ) * self::CENT;
	}

	private static function roundUnitsToCents( int $t ): int {
		$q = intdiv( $t, self::CENT );
		if ( ( $t % self::CENT ) >= intdiv( self::CENT, 2 ) ) {
			++$q;
		}
		return $q * self::CENT;
	}
}
