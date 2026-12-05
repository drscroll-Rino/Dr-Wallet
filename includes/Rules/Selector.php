<?php
/**
 * "Which products does this apply to": the whole store, a category, products, or named product groups. Pure.
 *
 * Normalised shape: target (all|category|product|group), ids (int[] ; group NAMES for `group`), groups (name => product ids).
 * A product id also matches its variations; a category id matches the product's categories (the caller adds ancestors).
 *
 * @package DrWallet
 */

namespace DrWallet\Rules;

final class Selector {

	const TARGETS = array( 'all', 'category', 'product', 'group' );

	/**
	 * @param mixed    $raw      Raw selector (array).
	 * @param string[] $e        Errors (by reference).
	 * @return array{target:string,ids:array,groups:array}
	 */
	public static function parse( $raw, bool $allowAll, array &$e ): array {
		$raw    = is_array( $raw ) ? $raw : array();
		$target = isset( $raw['target'] ) ? (string) $raw['target'] : '';
		$ok     = in_array( $target, self::TARGETS, true ) && ( $allowAll || 'all' !== $target );
		$groups = array();
		foreach ( (array) ( isset( $raw['groups'] ) ? $raw['groups'] : array() ) as $name => $ids ) {
			$name = trim( (string) $name );
			$ids  = Util::ints( $ids );
			if ( '' !== $name && ! empty( $ids ) ) {
				$groups[ substr( $name, 0, 60 ) ] = $ids;
			}
		}
		if ( ! $ok ) {
			$e[] = 'Choose what the rule applies to.';
			return array( 'target' => $allowAll ? 'all' : 'product', 'ids' => array(), 'groups' => array() );
		}
		if ( 'all' === $target ) {
			return array( 'target' => 'all', 'ids' => array(), 'groups' => array() );
		}
		if ( 'group' === $target ) {
			$names = array_values( array_unique( array_filter( array_map( 'trim', array_map( 'strval', (array) ( isset( $raw['ids'] ) ? $raw['ids'] : array() ) ) ), 'strlen' ) ) );
			$bad   = empty( $names ) || empty( $groups );
			foreach ( $names as $n ) {
				if ( ! isset( $groups[ $n ] ) ) {
					$bad = true;
				}
			}
			if ( $bad ) {
				$e[] = 'Choose product groups and define them.';
			}
			return array( 'target' => 'group', 'ids' => $names, 'groups' => $groups );
		}
		$ids = Util::ints( isset( $raw['ids'] ) ? $raw['ids'] : array() );
		if ( empty( $ids ) ) {
			$e[] = 'List at least one valid ID for the chosen target.';
		}
		return array( 'target' => $target, 'ids' => $ids, 'groups' => array() );
	}

	/** @param array $sel Normalised selector. */
	public static function matches( array $sel, CartLine $l ): bool {
		switch ( $sel['target'] ) {
			case 'all':
				return true;
			case 'product':
				return in_array( $l->product_id, $sel['ids'], true ) || ( $l->variation_id > 0 && in_array( $l->variation_id, $sel['ids'], true ) );
			case 'category':
				return (bool) array_intersect( $sel['ids'], $l->category_ids );
			case 'group':
				foreach ( $sel['ids'] as $name ) {
					$members = isset( $sel['groups'][ $name ] ) ? $sel['groups'][ $name ] : array();
					if ( in_array( $l->product_id, $members, true ) || ( $l->variation_id > 0 && in_array( $l->variation_id, $members, true ) ) ) {
						return true;
					}
				}
				return false;
		}
		return false;
	}
}
