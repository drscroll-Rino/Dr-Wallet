<?php
/**
 * Turns the posted product / category / group pickers of the "Create codes" form into the rule values. Pure.
 *
 * New form: `ids_products[]`, `ids_categories[]`, `group_name[i]` + `group_products[i][]` (searchable selects).
 * Older form / scripted posts: a comma separated `ids` text and a `groups` textarea ("vip: 1, 2"). Both are still
 * accepted and merged, and the stored rules keep the same structure (ids list, groups name => product ids), so codes
 * created before are untouched.
 *
 * @package DrWallet
 */

namespace DrWallet\Admin;

use DrWallet\Codes\CodeRules;

final class CodeScopeInput {

	const MAX_GROUPS = 10;

	/** @return int[] Positive unique ids from an array of values or a "1, 2; 3" string. */
	public static function ints( $raw ): array {
		if ( is_string( $raw ) ) {
			$raw = preg_split( '/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY );
		}
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $x ) {
			if ( is_scalar( $x ) && ctype_digit( trim( (string) $x ) ) && (int) $x > 0 ) {
				$out[ (int) $x ] = (int) $x;
			}
		}
		return array_values( $out );
	}

	/**
	 * Groups as name => product ids. Picker blocks first, then the legacy textarea; the same name merges.
	 *
	 * @param array $raw Posted input.
	 * @return array<string,int[]>
	 */
	public static function groups( array $raw ): array {
		$out   = array();
		$names = isset( $raw['group_name'] ) && is_array( $raw['group_name'] ) ? $raw['group_name'] : array();
		$prods = isset( $raw['group_products'] ) && is_array( $raw['group_products'] ) ? $raw['group_products'] : array();
		foreach ( array_slice( $names, 0, self::MAX_GROUPS, true ) as $i => $name ) {
			$name = self::name( $name );
			$ids  = self::ints( isset( $prods[ $i ] ) ? $prods[ $i ] : array() );
			if ( '' !== $name && ! empty( $ids ) ) {
				$out[ $name ] = self::merge( isset( $out[ $name ] ) ? $out[ $name ] : array(), $ids );
			}
		}
		if ( isset( $raw['groups'] ) && is_string( $raw['groups'] ) ) {
			foreach ( CodeRules::parseGroups( $raw['groups'] ) as $name => $ids ) {
				$out[ $name ] = self::merge( isset( $out[ $name ] ) ? $out[ $name ] : array(), $ids );
			}
		}
		return $out;
	}

	/**
	 * The `ids` rule for the chosen restriction. Only the list that matches $applyTo is read.
	 *
	 * @return array<int,int|string> Ids, or group names for `groups`; empty for `all`.
	 */
	public static function ids( string $applyTo, array $raw ): array {
		$legacy = isset( $raw['ids'] ) && is_string( $raw['ids'] ) ? $raw['ids'] : '';
		switch ( $applyTo ) {
			case 'products':
				return self::merge( self::ints( isset( $raw['ids_products'] ) ? $raw['ids_products'] : array() ), self::ints( $legacy ) );
			case 'categories':
				return self::merge( self::ints( isset( $raw['ids_categories'] ) ? $raw['ids_categories'] : array() ), self::ints( $legacy ) );
			case 'groups':
				$names = array_map( 'strval', array_keys( self::groups( $raw ) ) );
				return array_values( array_unique( array_merge( $names, CodeRules::parseList( $legacy ) ) ) );
		}
		return array();
	}

	/**
	 * A picker group that has products but no name. It cannot be stored (groups are keyed by name), and dropping it
	 * silently would widen an "exclude" code, so the form refuses it.
	 *
	 * @param array $raw Posted input.
	 */
	public static function hasUnnamedGroup( array $raw ): bool {
		$names = isset( $raw['group_name'] ) && is_array( $raw['group_name'] ) ? $raw['group_name'] : array();
		$prods = isset( $raw['group_products'] ) && is_array( $raw['group_products'] ) ? $raw['group_products'] : array();
		foreach ( array_slice( $prods, 0, self::MAX_GROUPS, true ) as $i => $ids ) {
			if ( ! empty( self::ints( $ids ) ) && '' === self::name( isset( $names[ $i ] ) ? $names[ $i ] : '' ) ) {
				return true;
			}
		}
		return false;
	}

	/** Group name: control characters removed, trimmed, at most 60 characters (multibyte safe). */
	private static function name( $name ): string {
		$name = is_scalar( $name ) ? trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', (string) $name ) ) : '';
		return function_exists( 'mb_substr' ) ? trim( mb_substr( $name, 0, 60, 'UTF-8' ) ) : trim( substr( $name, 0, 60 ) );
	}

	/** @return int[] */
	private static function merge( array $a, array $b ): array {
		return array_values( array_unique( array_merge( $a, $b ) ) );
	}
}
