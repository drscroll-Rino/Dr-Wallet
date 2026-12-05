<?php
/**
 * A source of exchange rates.
 *
 * @package DrWallet
 */

namespace DrWallet\Rates;

interface RateProvider {

	/**
	 * Units of $to per 1 unit of $from as a positive decimal string, or null when not available.
	 *
	 * @param string $from ISO code, e.g. USD.
	 * @param string $to   ISO code, e.g. EGP.
	 */
	public function rate( string $from, string $to ): ?string;
}
