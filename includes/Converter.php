<?php
/**
 * USD <-> EGP conversion at a fixed rate (EGP per 1 USD).
 *
 * The rate is captured when the Converter is built, i.e. "the rate at the moment
 * of the operation". Results are rounded half-up to 2 decimals in the target currency.
 *
 * @package DrWallet
 */

namespace DrWallet;

final class Converter {

	/** @var Money|null */
	private $rate;

	public function __construct( ?Money $rate ) {
		$this->rate = ( null !== $rate && $rate->isPositive() ) ? $rate : null;
	}

	public function rate(): ?Money {
		return $this->rate;
	}

	/** Rate as a decimal string, or '1' for same-currency records. */
	public function rateString(): string {
		return null === $this->rate ? '' : $this->rate->toPlainString();
	}

	public function canConvert( string $from, string $to ): bool {
		return $from === $to || null !== $this->rate;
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
		if ( null === $this->rate ) {
			throw new RateNotConfigured( 'The USD/EGP rate is not configured.' );
		}
		if ( Currency::USD === $from ) {
			return $amount->multiplyRounded( $this->rate, 1, $floor );
		}
		return $amount->divideRounded( $this->rate, $floor );
	}
}
