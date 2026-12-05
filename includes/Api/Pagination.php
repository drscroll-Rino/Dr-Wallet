<?php
/**
 * `page` / `per_page` parsing. Pure.
 *
 * @package DrWallet
 */

namespace DrWallet\Api;

final class Pagination {

	const DEFAULT_PER_PAGE = 20;
	const MAX_PER_PAGE     = 100;

	/**
	 * @param mixed $page    Raw page (null = 1).
	 * @param mixed $perPage Raw per_page (null = 20; 1..100 allowed).
	 * @return array{page:int,per_page:int}|null null when invalid (the caller answers 400).
	 */
	public static function parse( $page, $perPage ): ?array {
		$p  = self::int( $page, 1 );
		$pp = self::int( $perPage, self::DEFAULT_PER_PAGE );
		if ( null === $p || null === $pp || $p < 1 || $p > 1000000 || $pp < 1 || $pp > self::MAX_PER_PAGE ) {
			return null;
		}
		return array( 'page' => $p, 'per_page' => $pp );
	}

	/** @param mixed $v @return int|null */
	private static function int( $v, int $default ): ?int {
		if ( null === $v || '' === $v ) {
			return $default;
		}
		if ( is_int( $v ) ) {
			return $v;
		}
		return is_string( $v ) && preg_match( '/^\d{1,9}$/D', $v ) ? (int) $v : null;
	}
}
