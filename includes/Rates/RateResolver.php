<?php
/**
 * Chooses the USD->EGP rate source. Pure: providers are injected.
 *
 * source `fox`: FOX first, manual value as fallback. source `manual`: manual only.
 * No usable rate => null / RateNotConfigured (never a silent default).
 *
 * @package DrWallet
 */

namespace DrWallet\Rates;

use DrWallet\Money;
use DrWallet\RateNotConfigured;

final class RateResolver {

	const FOX    = 'fox';
	const MANUAL = 'manual';

	/**
	 * @return array{rate:?Money,source:?string}
	 */
	public static function resolve( string $requested, ?RateProvider $fox, RateProvider $manual ): array {
		if ( self::FOX === $requested && null !== $fox ) {
			$r = RateMath::parse( $fox->rate( 'USD', 'EGP' ) );
			if ( null !== $r ) {
				return array( 'rate' => $r, 'source' => self::FOX );
			}
		}
		$r = RateMath::parse( $manual->rate( 'USD', 'EGP' ) );
		if ( null !== $r ) {
			return array( 'rate' => $r, 'source' => self::MANUAL );
		}
		return array( 'rate' => null, 'source' => null );
	}

	/** @throws RateNotConfigured When no source yields a rate. */
	public static function mustResolve( string $requested, ?RateProvider $fox, RateProvider $manual ): Money {
		$res = self::resolve( $requested, $fox, $manual );
		if ( null === $res['rate'] ) {
			throw new RateNotConfigured( 'No USD/EGP rate available from FOX or the manual setting.' );
		}
		return $res['rate'];
	}

	/** Requested source when the option is unset/invalid: fox if it can supply a rate, else manual. */
	public static function defaultSource( $stored, bool $foxAvailable ): string {
		if ( self::FOX === $stored || self::MANUAL === $stored ) {
			return $stored;
		}
		return $foxAvailable ? self::FOX : self::MANUAL;
	}
}
