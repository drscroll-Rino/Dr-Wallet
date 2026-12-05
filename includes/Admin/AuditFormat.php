<?php
/**
 * Short, readable summary of an audit payload (JSON) for the admin table. Pure.
 *
 * @package DrWallet
 */

namespace DrWallet\Admin;

final class AuditFormat {

	/** "currency=USD, amount=5.00000000, reason=gift" (nested values as compact JSON), cut to $max chars. */
	public static function summary( ?string $json, int $max = 160 ): string {
		if ( null === $json || '' === trim( $json ) ) {
			return '';
		}
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) ) {
			return self::cut( $json, $max );
		}
		$parts = array();
		foreach ( $data as $k => $v ) {
			if ( null === $v || '' === $v ) {
				continue;
			}
			$parts[] = $k . '=' . ( is_scalar( $v ) ? (string) $v : json_encode( $v, JSON_UNESCAPED_UNICODE ) );
		}
		return self::cut( implode( ', ', $parts ), $max );
	}

	private static function cut( string $s, int $max ): string {
		if ( function_exists( 'mb_strlen' ) ) {
			return mb_strlen( $s ) > $max ? mb_substr( $s, 0, $max - 1 ) . '…' : $s;
		}
		return strlen( $s ) > $max ? substr( $s, 0, $max - 1 ) . '…' : $s;
	}
}
