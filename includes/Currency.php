<?php
/**
 * Supported currencies.
 *
 * @package DrWallet
 */

namespace DrWallet;

final class Currency {

	const USD = 'USD';
	const EGP = 'EGP';

	/** @return string[] */
	public static function all(): array {
		return array( self::USD, self::EGP );
	}

	public static function isSupported( string $code ): bool {
		return in_array( strtoupper( trim( $code ) ), self::all(), true );
	}

	/**
	 * Uppercase + validate.
	 */
	public static function normalize( string $code ): string {
		$code = strtoupper( trim( $code ) );
		if ( ! in_array( $code, self::all(), true ) ) {
			throw new \InvalidArgumentException( 'Unsupported currency: ' . $code );
		}
		return $code;
	}
}
