<?php
/**
 * Conversion between wallet currencies at the rates captured when the Converter is built ("the rate at the moment of
 * the operation"). Results are rounded half-up to 2 decimals in the target currency (or truncated with $floor).
 *
 * From the base: amount x rate. To the base: amount / rate. Between two other currencies: amount x cross factor
 * (one factor, rounded once to 8 decimals; never two rounded hops). For USD/EGP this is exactly the old behaviour.
 *
 * @package DrWallet
 */

namespace DrWallet;

final class Converter {

	/** @var RateTable */
	private $table;

	/** @param Money|RateTable|null $rates A rate table, or the historic EGP-per-USD rate (null = no rate). */
	public function __construct( $rates ) {
		if ( $rates instanceof RateTable ) {
			$this->table = $rates;
		} else {
			$this->table = RateTable::usdEgp( ( $rates instanceof Money && $rates->isPositive() ) ? $rates : null );
		}
	}

	public function table(): RateTable {
		return $this->table;
	}

	/** Historic accessor: EGP per 1 USD when both are known, else null. */
	public function rate(): ?Money {
		$r = $this->table->cross( Currency::USD, Currency::EGP );
		return ( null !== $r && $r->isPositive() ) ? $r : null;
	}

	/** Historic accessor: rate() as a string, '' when none. */
	public function rateString(): string {
		$r = $this->rate();
		return null === $r ? '' : $r->toPlainString();
	}

	/** The rate recorded for a conversion between these two currencies ('' when there is none). */
	public function pairRate( string $a, string $b ): string {
		return $this->table->pairRate( $a, $b );
	}

	public function canConvert( string $from, string $to ): bool {
		$from = strtoupper( $from );
		$to   = strtoupper( $to );
		if ( $from === $to ) {
			return true;
		}
		if ( ! $this->table->has( $from ) || ! $this->table->has( $to ) ) {
			return false;
		}
		$base = $this->table->base();
		return $from === $base || $to === $base || null !== $this->table->cross( $from, $to );
	}

	/**
	 * @param bool $floor Truncate to cents instead of rounding half-up (never yields more than the exact value).
	 * @throws RateNotConfigured When currencies differ and no usable rate exists.
	 */
	public function convert( Money $amount, string $from, string $to, bool $floor = false ): Money {
		$from = Currency::normalize( $from );
		$to   = Currency::normalize( $to );
		if ( $from === $to ) {
			return $amount;
		}
		if ( ! $this->canConvert( $from, $to ) ) {
			throw new RateNotConfigured( 'No exchange rate for ' . $from . '/' . $to . '.' );
		}
		$base = $this->table->base();
		if ( $base === $from ) {
			return $amount->multiplyRounded( $this->table->rate( $to ), 1, $floor );
		}
		if ( $base === $to ) {
			return $amount->divideRounded( $this->table->rate( $from ), $floor );
		}
		$cross = $this->table->cross( $from, $to, $floor ); // Truncated factor for floor: never over-covers.
		if ( null === $cross ) {
			throw new RateNotConfigured( 'No exchange rate for ' . $from . '/' . $to . '.' );
		}
		return $amount->multiplyRounded( $cross, 1, $floor );
	}
}
