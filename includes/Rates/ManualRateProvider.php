<?php
/**
 * The manually entered USD->EGP rate (option dr_wallet_usd_egp_rate), usable in both directions.
 *
 * @package DrWallet
 */

namespace DrWallet\Rates;

use DrWallet\Money;

final class ManualRateProvider implements RateProvider {

	/** @var mixed */
	private $raw;

	/** @param mixed $usdEgp Raw EGP-per-USD value. */
	public function __construct( $usdEgp ) {
		$this->raw = $usdEgp;
	}

	public function rate( string $from, string $to ): ?string {
		$from = strtoupper( $from );
		$to   = strtoupper( $to );
		if ( $from === $to ) {
			return '1';
		}
		$m = RateMath::parse( $this->raw );
		if ( null === $m ) {
			return null;
		}
		if ( 'USD' === $from && 'EGP' === $to ) {
			return $m->toPlainString();
		}
		if ( 'EGP' === $from && 'USD' === $to ) {
			$r = RateMath::ratio( Money::from( '1' ), $m );
			return null === $r ? null : $r->toPlainString();
		}
		return null;
	}
}
