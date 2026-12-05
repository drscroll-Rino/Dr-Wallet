<?php
/**
 * Turns the posted "Restrict to" picker of the "Create codes" form into the rule values. Pure.
 *
 * The form uses the shared product picker with the prefix `ids` (see PickerInput): `ids_categories[]`,
 * `ids_products[]` + `ids_var[pid][]` (variation boxes), and group blocks `ids_gname[i]`, `ids_gcategories[i][]`,
 * `ids_gproducts[i][]`, `ids_gvar[i][pid][]`. Older posts are still read and merged: the previous group blocks
 * (`group_name[i]` + `group_products[i][]`), a comma separated `ids` text and a `groups` textarea ("vip: 1, 2").
 *
 * @package DrWallet
 */

namespace DrWallet\Admin;

use DrWallet\Codes\CodeRules;
use DrWallet\ProductScope;

final class CodeScopeInput {

	const MAX_GROUPS = PickerInput::MAX_GROUPS;

	const PREFIX = 'ids';

	/** @return int[] Positive unique ids from an array of values or a "1, 2; 3" string. */
	public static function ints( $raw ): array {
		return PickerInput::ints( $raw );
	}

	/**
	 * Groups as name => canonical scope. Picker blocks first, then the older blocks and the legacy textarea (the same
	 * name there merges, as it did). A repeated name among the picker blocks is refused by groupErrors().
	 *
	 * @param array $raw Posted input.
	 * @return array<string,array>
	 */
	public static function groups( array $raw ): array {
		$out = PickerInput::groups( $raw, self::PREFIX )['groups'];
		$add = static function ( string $name, array $ids ) use ( &$out ) {
			$name = ProductScope::name( $name );
			if ( '' === $name || empty( $ids ) ) {
				return;
			}
			$had          = isset( $out[ $name ] ) ? $out[ $name ] : ProductScope::none();
			$had['products'] = array_values( array_unique( array_merge( $had['products'], $ids ) ) );
			$out[ $name ] = ProductScope::groupDefs( array( $name => $had ) )[ $name ];
		};
		$names = isset( $raw['group_name'] ) && is_array( $raw['group_name'] ) ? $raw['group_name'] : array();
		$prods = isset( $raw['group_products'] ) && is_array( $raw['group_products'] ) ? $raw['group_products'] : array();
		foreach ( array_slice( $names, 0, self::MAX_GROUPS, true ) as $i => $name ) {
			$add( is_scalar( $name ) ? (string) $name : '', self::ints( isset( $prods[ $i ] ) ? $prods[ $i ] : array() ) );
		}
		if ( isset( $raw['groups'] ) && is_string( $raw['groups'] ) ) {
			foreach ( CodeRules::parseGroups( $raw['groups'] ) as $name => $ids ) {
				$add( (string) $name, $ids );
			}
		}
		return $out;
	}

	/**
	 * The `ids` rule for the chosen restriction. Only the list that matches $applyTo is read.
	 *
	 * @return array<int,int|string> Ids (for `products`: products and variable products with ticked variations, see
	 *                               variations()), or group names for `groups`; empty for `all`.
	 */
	public static function ids( string $applyTo, array $raw ): array {
		$legacy = isset( $raw['ids'] ) && is_string( $raw['ids'] ) ? $raw['ids'] : '';
		$scope  = PickerInput::scope( $raw, self::PREFIX );
		switch ( $applyTo ) {
			case 'products':
				return self::merge( array_merge( $scope['products'], array_keys( $scope['variations'] ) ), self::ints( $legacy ) );
			case 'categories':
				return self::merge( $scope['categories'], self::ints( $legacy ) );
			case 'groups':
				$names = array_map( 'strval', array_keys( self::groups( $raw ) ) );
				return array_values( array_unique( array_merge( $names, CodeRules::parseList( $legacy ) ) ) );
		}
		return array();
	}

	/**
	 * Ticked variations for `products` (parent id => variation ids). A product with no tick is the whole product.
	 *
	 * @return array<int,int[]>
	 */
	public static function variations( string $applyTo, array $raw ): array {
		return 'products' === $applyTo ? PickerInput::scope( $raw, self::PREFIX )['variations'] : array();
	}

	/**
	 * Problems of the group blocks (English literals): a group with members but no name, or a name used twice. Dropping
	 * or merging such a group silently could widen an "exclude" code, so the form refuses it.
	 *
	 * @param array $raw Posted input.
	 * @return string[]
	 */
	public static function groupErrors( array $raw ): array {
		$e = PickerInput::groups( $raw, self::PREFIX )['errors'];
		if ( self::hasUnnamedGroup( $raw ) ) {
			$e[] = 'Give each product group a name.';
		}
		return array_values( array_unique( $e ) );
	}

	/**
	 * A group (older blocks or picker blocks) that has members but no name.
	 *
	 * @param array $raw Posted input.
	 */
	public static function hasUnnamedGroup( array $raw ): bool {
		if ( in_array( 'Give each product group a name.', PickerInput::groups( $raw, self::PREFIX )['errors'], true ) ) {
			return true;
		}
		$names = isset( $raw['group_name'] ) && is_array( $raw['group_name'] ) ? $raw['group_name'] : array();
		$prods = isset( $raw['group_products'] ) && is_array( $raw['group_products'] ) ? $raw['group_products'] : array();
		foreach ( array_slice( $prods, 0, self::MAX_GROUPS, true ) as $i => $ids ) {
			if ( ! empty( self::ints( $ids ) ) && '' === ProductScope::name( isset( $names[ $i ] ) ? $names[ $i ] : '' ) ) {
				return true;
			}
		}
		return false;
	}

	/** @return int[] */
	private static function merge( array $a, array $b ): array {
		return array_values( array_unique( array_merge( $a, $b ) ) );
	}
}
