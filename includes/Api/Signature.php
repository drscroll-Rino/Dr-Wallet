<?php
/**
 * Request signing for the server-to-server API (HMAC-SHA256). Pure: clock, key lookup and replay cache are injected.
 *
 * Canonical string (exact, no trailing newline):
 *   METHOD "\n" PATH_WITH_QUERY "\n" TIMESTAMP "\n" sha256_hex(BODY)
 * where METHOD is upper-case, PATH_WITH_QUERY is the REST route (no `/wp-json` prefix, no trailing slash,
 * e.g. `/dr-wallet/v1/me/balance`) followed by `?` and the canonical query string when there is one, and
 * BODY is the raw request body ("" for GET). The HMAC key is the API secret string exactly as shown to the admin.
 *
 * @package DrWallet
 */

namespace DrWallet\Api;

final class Signature {

	const TOLERANCE = 300; // Seconds, both directions.
	const NONCE_TTL = 600; // Replay cache lifetime: 10 minutes (a signature is refused as stale after 5).

	/** Hex sha256 of the raw body. */
	public static function bodyHash( string $body ): string {
		return hash( 'sha256', $body );
	}

	/**
	 * Canonical query string: scalar params, names sorted bytewise, names and values rawurlencoded, `a=1&b=2`.
	 * The API takes scalar parameters only; array-valued parameters are ignored.
	 *
	 * @param array $params Query parameters (already URL-decoded).
	 */
	public static function canonicalQuery( array $params ): string {
		$flat = array();
		foreach ( $params as $k => $v ) {
			if ( is_scalar( $v ) ) {
				$flat[ (string) $k ] = is_bool( $v ) ? ( $v ? '1' : '0' ) : (string) $v;
			}
		}
		ksort( $flat, SORT_STRING );
		$parts = array();
		foreach ( $flat as $k => $v ) {
			$parts[] = rawurlencode( (string) $k ) . '=' . rawurlencode( $v );
		}
		return implode( '&', $parts );
	}

	/** Route plus canonical query ("" query adds nothing). */
	public static function pathWithQuery( string $route, array $query ): string {
		$route = '/' . trim( $route, '/' );
		$q     = self::canonicalQuery( $query );
		return '' === $q ? $route : $route . '?' . $q;
	}

	public static function canonical( string $method, string $pathWithQuery, string $timestamp, string $body ): string {
		return strtoupper( $method ) . "\n" . $pathWithQuery . "\n" . $timestamp . "\n" . self::bodyHash( $body );
	}

	public static function sign( string $secret, string $method, string $pathWithQuery, string $timestamp, string $body ): string {
		return hash_hmac( 'sha256', self::canonical( $method, $pathWithQuery, $timestamp, $body ), $secret );
	}

	/**
	 * Verify one request.
	 *
	 * @param array    $req       method, path (path with query, see class doc), body, key_id, timestamp, signature
	 *                            (header values; null/'' when missing).
	 * @param callable $lookup    function(string $keyId): ?array{secret:string,status:string,scopes:string[]}.
	 * @param callable $replaySeen function(string $nonceId): bool  true if the signature was already used; the
	 *                            callee records it otherwise (called only after the signature is valid).
	 * @param int      $now       Unix time.
	 * @return array{ok:bool,reason:string,key:?array} `reason` is for logs/tests only and must never reach the client.
	 */
	public static function verify( array $req, callable $lookup, callable $replaySeen, int $now ): array {
		$fail = static function ( string $reason ): array {
			return array( 'ok' => false, 'reason' => $reason, 'key' => null );
		};
		$keyId = isset( $req['key_id'] ) && is_string( $req['key_id'] ) ? $req['key_id'] : '';
		$ts    = isset( $req['timestamp'] ) && is_string( $req['timestamp'] ) ? $req['timestamp'] : '';
		$sig   = isset( $req['signature'] ) && is_string( $req['signature'] ) ? strtolower( $req['signature'] ) : '';
		if ( '' === $keyId || '' === $ts || '' === $sig ) {
			return $fail( 'missing_headers' );
		}
		if ( ! preg_match( '/^[0-9a-f]{32}$/D', $keyId ) || ! preg_match( '/^\d{1,12}$/D', $ts ) || ! preg_match( '/^[0-9a-f]{64}$/D', $sig ) ) {
			return $fail( 'malformed_headers' );
		}
		$key = call_user_func( $lookup, $keyId );
		// Always compute a signature (dummy secret for unknown keys) so timing does not reveal key existence.
		$secret   = is_array( $key ) && isset( $key['secret'] ) ? (string) $key['secret'] : str_repeat( '0', 64 );
		$expected = self::sign(
			$secret,
			isset( $req['method'] ) ? (string) $req['method'] : '',
			isset( $req['path'] ) ? (string) $req['path'] : '',
			$ts,
			isset( $req['body'] ) ? (string) $req['body'] : ''
		);
		$match = hash_equals( $expected, $sig );
		if ( ! is_array( $key ) ) {
			return $fail( 'unknown_key' );
		}
		if ( ! isset( $key['status'] ) || 'active' !== $key['status'] ) {
			return $fail( 'revoked' );
		}
		$t = (int) $ts;
		if ( $t < $now - self::TOLERANCE ) {
			return $fail( 'stale' );
		}
		if ( $t > $now + self::TOLERANCE ) {
			return $fail( 'future' );
		}
		if ( ! $match ) {
			return $fail( 'bad_signature' );
		}
		if ( call_user_func( $replaySeen, hash( 'sha256', $keyId . '|' . $sig ) ) ) {
			return $fail( 'replay' );
		}
		return array( 'ok' => true, 'reason' => 'ok', 'key' => $key );
	}
}
