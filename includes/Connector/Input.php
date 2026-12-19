<?php
/**
 * Input checks shared by the connector functions. Pure.
 *
 * @package DrWallet
 */

namespace DrWallet\Connector;

final class Input {

	const MAX_LIMIT     = 100;
	const DEFAULT_LIMIT = 20;

	/**
	 * The person in Social who acted: {platform, id, name}. Returns the audit label "social:12 Mohamed Kassem", or null
	 * when it is missing or malformed.
	 *
	 * @param mixed $actor Raw.
	 */
	public static function actor( $actor ): ?string {
		if ( ! is_array( $actor ) ) {
			return null;
		}
		$platform = isset( $actor['platform'] ) && is_string( $actor['platform'] ) ? strtolower( trim( $actor['platform'] ) ) : '';
		$id       = isset( $actor['id'] ) && ( is_string( $actor['id'] ) || is_int( $actor['id'] ) ) ? trim( (string) $actor['id'] ) : '';
		$name     = isset( $actor['name'] ) && is_string( $actor['name'] ) ? trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $actor['name'] ) ) : '';
		if ( ! preg_match( '/^[a-z0-9_-]{1,20}$/D', $platform ) || ! preg_match( '/^[A-Za-z0-9_.:@-]{1,64}$/D', $id ) ) {
			return null;
		}
		$name = function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 100, 'UTF-8' ) : substr( $name, 0, 100 );
		return $platform . ':' . $id . ( '' === $name ? '' : ' ' . $name );
	}

	/** A caller reference: 1-100 printable ASCII characters without spaces; null when invalid. */
	public static function ref( $ref ): ?string {
		if ( is_int( $ref ) && $ref > 0 ) {
			$ref = (string) $ref;
		}
		return is_string( $ref ) && preg_match( '/^[\x21-\x7E]{1,100}$/D', $ref ) ? $ref : null;
	}

	/** Page size: 1-100, default 20. */
	public static function limit( $v ): int {
		$n = is_numeric( $v ) ? (int) $v : self::DEFAULT_LIMIT;
		return max( 1, min( self::MAX_LIMIT, $n ) );
	}

	/** Cursor (a row id; the next page holds older rows): 0 = from the newest. */
	public static function cursor( $v ): int {
		return is_numeric( $v ) && (int) $v > 0 ? (int) $v : 0;
	}

	/** Page number, 1 or more. */
	public static function page( $v ): int {
		return is_numeric( $v ) && (int) $v > 1 ? (int) $v : 1;
	}

	/** 'Y-m-d H:i:s' UTC -> '2026-12-12T10:00:00Z'; null/'' stay null. */
	public static function iso( $utc ): ?string {
		if ( null === $utc || '' === (string) $utc || 0 === strpos( (string) $utc, '0000-00-00' ) ) {
			return null;
		}
		return str_replace( ' ', 'T', substr( (string) $utc, 0, 19 ) ) . 'Z';
	}

	/**
	 * An ISO 8601 date-time WITH its zone (Z or +02:00) -> 'Y-m-d H:i:s' UTC; null when invalid. A date-time without a
	 * zone is refused: the connector always sends the zone.
	 */
	public static function utc( $v ): ?string {
		if ( ! is_string( $v ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})$/D', $v ) ) {
			return null;
		}
		try {
			$d = new \DateTimeImmutable( $v );
		} catch ( \Exception $e ) {
			return null;
		}
		if ( $d->format( 'Y-m-d H:i' ) !== str_replace( 'T', ' ', substr( $v, 0, 16 ) ) ) {
			return null; // A day or time that does not exist (2026-02-31, 25:00) is refused, not rolled over.
		}
		return $d->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/** Bool from true/false, 1/0, "1"/"0", "yes"/"no". */
	public static function flag( $v ): bool {
		if ( is_bool( $v ) ) {
			return $v;
		}
		return is_scalar( $v ) && in_array( strtolower( (string) $v ), array( '1', 'true', 'yes', 'on' ), true );
	}

	/** Money string with at most 2 decimals, > 0; null when invalid. */
	public static function amount( $v ): ?string {
		if ( is_int( $v ) ) {
			$v = (string) $v;
		}
		if ( ! is_string( $v ) || ! preg_match( '/^\d{1,8}(\.\d{1,2})?$/D', trim( $v ) ) ) {
			return null;
		}
		$v = trim( $v );
		return (float) $v > 0 ? $v : null;
	}

	/** Note text: control characters dropped, at most $max characters. */
	public static function text( $v, int $max = 500 ): string {
		if ( ! is_string( $v ) ) {
			return '';
		}
		$v = trim( (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', '', $v ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $v, 0, $max, 'UTF-8' ) : substr( $v, 0, $max );
	}
}
