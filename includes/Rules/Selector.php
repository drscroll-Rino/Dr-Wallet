<?php
/**
 * "Which products does this apply to": the whole cart, categories, products (with optional variation restriction), or
 * named product groups. Pure. Matching is ProductScope::matches(), the same as codes and wallet scopes.
 *
 * Normalised shape: target (all|category|product|group), ids (int[] ; group NAMES for `group`), variations (parent id =>
 * variation ids, `product` only; a product in `ids` is the whole product), groups (name => canonical ProductScope without
 * groups). Older rules stored a group as a plain product id list; it is read as {"products":[ids]}.
 * A category id matches the product's categories (the caller adds ancestors).
 *
 * @package DrWallet
 */

namespace DrWallet\Rules;

use DrWallet\ProductScope;

final class Selector {

	const TARGETS = array( 'all', 'category', 'product', 'group' );

	/** @return array{target:string,ids:array,variations:array,groups:array} */
	public static function make( string $target, array $ids = array(), array $variations = array(), array $groups = array() ): array {
		return array( 'target' => $target, 'ids' => $ids, 'variations' => $variations, 'groups' => $groups );
	}

	/**
	 * @param mixed    $raw      Raw selector (array).
	 * @param string[] $e        Errors (by reference).
	 * @return array{target:string,ids:array,variations:array,groups:array}
	 */
	public static function parse( $raw, bool $allowAll, array &$e ): array {
		$raw    = is_array( $raw ) ? $raw : array();
		$target = isset( $raw['target'] ) ? (string) $raw['target'] : '';
		$ok     = in_array( $target, self::TARGETS, true ) && ( $allowAll || 'all' !== $target );
		if ( ! $ok ) {
			$e[] = 'Choose what the rule applies to.';
			return self::make( $allowAll ? 'all' : 'product' );
		}
		if ( 'all' === $target ) {
			return self::make( 'all' );
		}
		if ( 'group' === $target ) {
			$groups = ProductScope::groupDefs( isset( $raw['groups'] ) ? $raw['groups'] : array() );
			$names  = ProductScope::parse( array( 'groups' => (array) ( isset( $raw['ids'] ) ? $raw['ids'] : array() ) ) )['groups'];
			$bad    = empty( $names ) || empty( $groups );
			foreach ( $names as $n ) {
				if ( ! isset( $groups[ $n ] ) ) {
					$bad = true;
				}
			}
			if ( $bad ) {
				$e[] = 'Choose product groups and define them.';
			}
			return self::make( 'group', $names, array(), $groups );
		}
		if ( 'category' === $target ) {
			$ids = Util::ints( isset( $raw['ids'] ) ? $raw['ids'] : array() );
			if ( empty( $ids ) ) {
				$e[] = 'List at least one valid ID for the chosen target.';
			}
			return self::make( 'category', $ids );
		}
		$s = ProductScope::parse(
			array(
				'products'   => Util::ints( isset( $raw['ids'] ) ? $raw['ids'] : array() ),
				'variations' => isset( $raw['variations'] ) ? $raw['variations'] : array(),
			)
		);
		if ( empty( $s['products'] ) && empty( $s['variations'] ) ) {
			$e[] = 'List at least one valid ID for the chosen target.';
		}
		return self::make( 'product', $s['products'], $s['variations'] );
	}

	/**
	 * The selector as a canonical ProductScope (null for the whole cart).
	 *
	 * @param array $sel Normalised selector.
	 */
	public static function scope( array $sel ): ?array {
		$s   = ProductScope::none();
		$ids = isset( $sel['ids'] ) ? (array) $sel['ids'] : array();
		switch ( isset( $sel['target'] ) ? $sel['target'] : '' ) {
			case 'all':
				return null;
			case 'category':
				$s['categories'] = $ids;
				break;
			case 'product':
				$s['products']   = $ids;
				$s['variations'] = isset( $sel['variations'] ) ? (array) $sel['variations'] : array();
				break;
			case 'group':
				$s['groups'] = array_map( 'strval', $ids );
				break;
		}
		return $s;
	}

	/** @param array $sel Normalised selector. */
	public static function matches( array $sel, CartLine $l ): bool {
		$scope = self::scope( $sel );
		if ( null === $scope ) {
			return true;
		}
		return ProductScope::matches( $scope, $l->product_id, $l->variation_id, $l->category_ids, isset( $sel['groups'] ) ? (array) $sel['groups'] : array() );
	}
}
