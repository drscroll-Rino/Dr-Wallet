<?php
/**
 * Site secret for code hashing: generated once with random_bytes, stored in option `dr_wallet_code_secret`
 * (autoload = no). If this option is lost, existing codes can no longer be matched: back it up with the database.
 *
 * @package DrWallet
 */

namespace DrWallet\Codes;

final class Secret {

	const OPTION = 'dr_wallet_code_secret';

	/**
	 * Preferred source: the constant DR_WALLET_CODE_SECRET in wp-config.php, so a database backup alone
	 * cannot be used to match codes. Changing it breaks every existing code hash, so it must hold the same
	 * value as the option it replaces (copy it once, before defining it). Without it the option is used.
	 */
	public static function get(): string {
		if ( defined( 'DR_WALLET_CODE_SECRET' ) && is_string( DR_WALLET_CODE_SECRET ) && strlen( DR_WALLET_CODE_SECRET ) >= 32 ) {
			return DR_WALLET_CODE_SECRET;
		}
		$v = get_option( self::OPTION, '' );
		if ( is_string( $v ) && strlen( $v ) >= 32 ) {
			return $v;
		}
		$new = CodeHasher::newSecret();
		// add_option is a no-op when another request won the race; then read the winner.
		if ( ! add_option( self::OPTION, $new, '', 'no' ) ) {
			$v = get_option( self::OPTION, '' );
			if ( is_string( $v ) && strlen( $v ) >= 32 ) {
				return $v;
			}
			throw new \RuntimeException( 'Could not store the code secret.' );
		}
		return $new;
	}
}
