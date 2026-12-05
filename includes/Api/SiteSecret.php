<?php
/**
 * Site secret used to derive API signing secrets: random, created at runtime, stored in option
 * `dr_wallet_api_secret` (autoload = no). Never committed. If it is lost every API key stops verifying
 * (create new keys); back it up with the database.
 *
 * @package DrWallet
 */

namespace DrWallet\Api;

final class SiteSecret {

	const OPTION = 'dr_wallet_api_secret';

	public static function get(): string {
		$v = get_option( self::OPTION, '' );
		if ( is_string( $v ) && strlen( $v ) >= 32 ) {
			return $v;
		}
		$new = bin2hex( random_bytes( 32 ) );
		if ( ! add_option( self::OPTION, $new, '', 'no' ) ) {
			$v = get_option( self::OPTION, '' );
			if ( is_string( $v ) && strlen( $v ) >= 32 ) {
				return $v;
			}
			throw new \RuntimeException( 'Could not store the API site secret.' );
		}
		return $new;
	}
}
