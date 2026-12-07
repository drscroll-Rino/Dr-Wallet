<?php
/**
 * Exchange rates of the wallet currencies, all relative to one base currency: rate(code) = units of `code` for 1 base.
 * Pure; built once per operation ("the rate at the moment of the operation").
 *
 * @package DrWallet
 */

namespace DrWallet;

use DrWallet\Rates\RateMath;

final class RateTable {

	/** @var string */
	private $base;

	/** @var array<string,Money> code => units per 1 base (the base itself is 1). */
	private $rates = array();

	/** @param array<string,Money|string> $rates code => units per 1 base; non-positive / unreadable ones are left out. */
	public function __construct( string $base, array $rates ) {
		$this->base                 = strtoupper( $base );
		$this->rates[ $this->base ] = Money::from( '1' );
		foreach ( $rates as $code => $rate ) {
			$code = strtoupper( (string) $code );
			$m    = $rate instanceof Money ? $rate : RateMath::parse( $rate );
			if ( $code !== $this->base && null !== $m && $m->isPositive() ) {
				$this->rates[ $code ] = $m;
			}
		}
	}

	/** The historic pair: USD base, EGP per 1 USD (null rate = no EGP). */
	public static function usdEgp( ?Money $egpPerUsd ): self {
		return new self( Currency::USD, null === $egpPerUsd ? array() : array( Currency::EGP => $egpPerUsd ) );
	}

	public function base(): string {
		return $this->base;
	}

	public function has( string $code ): bool {
		return isset( $this->rates[ strtoupper( $code ) ] );
	}

	/** Units of `code` for 1 base, or null. */
	public function rate( string $code ): ?Money {
		$code = strtoupper( $code );
		return isset( $this->rates[ $code ] ) ? $this->rates[ $code ] : null;
	}

	/** @return string[] Codes with a rate (the base included). */
	public function codes(): array {
		return array_keys( $this->rates );
	}

	/**
	 * Factor from -> to (8 decimals), or null when either rate is missing.
	 *
	 * @param bool $floor Truncate instead of rounding half-up (a conversion that must never be worth more than its source).
	 */
	public function cross( string $from, string $to, bool $floor = false ): ?Money {
		$f = $this->rate( $from );
		$t = $this->rate( $to );
		if ( null === $f || null === $t ) {
			return null;
		}
		return RateMath::ratio( $t, $f, $floor );
	}

	/**
	 * The rate recorded for a conversion between two currencies (ledger `original_rate`): the non-base currency's rate
	 * when one side is the base (for USD/EGP that is always "EGP per 1 USD", as before), else the cross factor: units of
	 * `$b` per 1 `$a` (the Allocator passes order currency, batch currency).
	 */
	public function pairRate( string $a, string $b ): string {
		$a = strtoupper( $a );
		$b = strtoupper( $b );
		if ( $a === $b ) {
			return '1';
		}
		if ( $a === $this->base || $b === $this->base ) {
			$r = $this->rate( $a === $this->base ? $b : $a );
		} else {
			$r = $this->cross( $a, $b );
		}
		return null === $r ? '' : $r->toPlainString();
	}
}
