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

	/**
	 * Rates of every wallet currency against the base. Per currency: FOX first (source `fox`), else the manual value.
	 * A currency with no usable rate is left out of the table (it cannot be converted; never a silent default).
	 *
	 * @param array<string,mixed> $manual Manual values: code => units per 1 base.
	 * @param string[]            $codes  Wallet currencies.
	 * @return array{table:\DrWallet\RateTable,sources:array<string,?string>}
	 */
	public static function table( string $requested, ?RateProvider $fox, array $manual, array $codes, string $base ): array {
		$rates   = array();
		$sources = array();
		foreach ( $codes as $code ) {
			$code = strtoupper( (string) $code );
			if ( $code === $base ) {
				continue;
			}
			$r = null;
			if ( self::FOX === $requested && null !== $fox ) {
				$r = RateMath::parse( $fox->rate( $base, $code ) );
				if ( null !== $r ) {
					$sources[ $code ] = self::FOX;
				}
			}
			if ( null === $r && isset( $manual[ $code ] ) ) {
				$r = RateMath::parse( $manual[ $code ] );
				if ( null !== $r ) {
					$sources[ $code ] = self::MANUAL;
				}
			}
			if ( null === $r ) {
				$sources[ $code ] = null;
				continue;
			}
			$rates[ $code ] = $r;
		}
		return array( 'table' => new \DrWallet\RateTable( $base, $rates ), 'sources' => $sources );
	}

	/** Requested source when the option is unset/invalid: fox if it can supply a rate, else manual. */
	public static function defaultSource( $stored, bool $foxAvailable ): string {
		if ( self::FOX === $stored || self::MANUAL === $stored ) {
			return $stored;
		}
		return $foxAvailable ? self::FOX : self::MANUAL;
	}
}
