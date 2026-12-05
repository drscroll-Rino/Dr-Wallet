<?php
/**
 * Referral rules and cookie format (pure).
 *
 * Link: `?dr_ref=<user id or referral code>`. The cookie `dr_wallet_ref` holds `{referrer id}.{hmac}` (30 days);
 * the HMAC (SHA-256, truncated to 16 hex chars, keyed with a site secret) only guards against a mangled or hand-edited value.
 *
 * @package DrWallet
 */

namespace DrWallet;

final class Referrals {

	const QUERY_VAR = 'dr_ref';
	const COOKIE    = 'dr_wallet_ref';
	const DAYS      = 30;
	const ALPHABET  = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
	const CODE_LEN  = 8;

	/**
	 * May the referral pay? $referrerId <= 0 means the referrer does not exist (the caller resolves and checks it).
	 */
	public static function eligible( int $referrerId, int $refereeId, bool $alreadyCredited ): bool {
		return 'ok' === self::reason( $referrerId, $refereeId, $alreadyCredited );
	}

	/** @return string ok|missing_referrer|invalid_referee|self|already_credited */
	public static function reason( int $referrerId, int $refereeId, bool $alreadyCredited ): string {
		if ( $referrerId <= 0 ) {
			return 'missing_referrer';
		}
		if ( $refereeId <= 0 ) {
			return 'invalid_referee';
		}
		if ( $referrerId === $refereeId ) {
			return 'self';
		}
		return $alreadyCredited ? 'already_credited' : 'ok';
	}

	public static function encodeCookie( int $referrerId, string $secret ): string {
		return $referrerId . '.' . self::sig( $referrerId, $secret );
	}

	/** @return int Referrer id, 0 for anything malformed or with a wrong signature. */
	public static function decodeCookie( string $value, string $secret ): int {
		if ( ! preg_match( '/^(\d{1,12})\.([0-9a-f]{16})$/D', $value, $m ) ) {
			return 0;
		}
		$id = (int) $m[1];
		return $id > 0 && hash_equals( self::sig( $id, $secret ), $m[2] ) ? $id : 0;
	}

	/**
	 * Classify the `dr_ref` query value.
	 *
	 * @return array{type:string,value:string} type id|code|none.
	 */
	public static function parseRef( string $raw ): array {
		$raw = strtoupper( trim( $raw ) );
		if ( preg_match( '/^[A-HJ-NP-Z2-9]{' . self::CODE_LEN . '}$/D', $raw ) && preg_match( '/[A-HJ-NP-Z]/', $raw ) ) {
			return array( 'type' => 'code', 'value' => $raw );
		}
		if ( preg_match( '/^\d{1,12}$/D', $raw ) && (int) $raw > 0 ) {
			return array( 'type' => 'id', 'value' => (string) (int) $raw );
		}
		return array( 'type' => 'none', 'value' => '' );
	}

	/** Random referral code (always contains a letter, so it cannot be mistaken for a user id). */
	public static function generateCode(): string {
		do {
			$code = '';
			for ( $i = 0; $i < self::CODE_LEN; $i++ ) {
				$code .= self::ALPHABET[ random_int( 0, strlen( self::ALPHABET ) - 1 ) ];
			}
		} while ( ! preg_match( '/[A-HJ-NP-Z]/', $code ) );
		return $code;
	}

	private static function sig( int $id, string $secret ): string {
		return substr( hash_hmac( 'sha256', 'dr_ref:' . $id, $secret ), 0, 16 );
	}
}
