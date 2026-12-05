<?php
/**
 * Posted values of the shared product picker (ProductPicker) <-> the canonical ProductScope. Pure (no WordPress).
 *
 * Field names for a picker with prefix P (e.g. "sel", "ids", "scope"):
 *   P_categories[]          category ids (search select)
 *   P_products[]            product and variation ids (search select)
 *   P_var[<product id>][]   ticked variations in the box under a variable product (no tick = the whole product)
 *   P_gname[i]              group i: name (unique)
 *   P_gcategories[i][]      group i: categories
 *   P_gproducts[i][]        group i: products and variations
 *   P_gvar[i][<pid>][]      group i: ticked variations
 * A box only counts for a product that is still selected: removing a product removes its box.
 *
 * @package DrWallet
 */

namespace DrWallet\Admin;

use DrWallet\ProductScope;

final class PickerInput {

	const MAX_GROUPS = 10;

	/** @return int[] Positive unique ids from an array of values or a "1, 2; 3" string. Junk is dropped. */
	public static function ints( $raw ): array {
		if ( is_string( $raw ) ) {
			$raw = preg_split( '/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY );
		}
		return ProductScope::ints( is_array( $raw ) ? array_map( static function ( $x ) {
			return is_string( $x ) ? trim( $x ) : $x;
		}, $raw ) : array() );
	}

	/**
	 * Categories, products and variation boxes of one picker as a canonical scope (no groups).
	 *
	 * @param array  $raw Posted input.
	 * @param string $p   Field prefix.
	 */
	public static function scope( array $raw, string $p ): array {
		return self::build(
			isset( $raw[ $p . '_categories' ] ) ? $raw[ $p . '_categories' ] : array(),
			isset( $raw[ $p . '_products' ] ) ? $raw[ $p . '_products' ] : array(),
			isset( $raw[ $p . '_var' ] ) ? $raw[ $p . '_var' ] : array()
		);
	}

	/**
	 * The group blocks of one picker. A block with members but no name, or a name used twice, is an error (a group is
	 * stored by its name, so dropping or merging it silently could widen an "exclude" restriction). Empty blocks are
	 * ignored. Messages are English literals.
	 *
	 * @param array  $raw Posted input.
	 * @param string $p   Field prefix.
	 * @return array{groups:array<string,array>,errors:string[]}
	 */
	public static function groups( array $raw, string $p ): array {
		$names = self::arr( $raw, $p . '_gname' );
		$cats  = self::arr( $raw, $p . '_gcategories' );
		$prods = self::arr( $raw, $p . '_gproducts' );
		$vars  = self::arr( $raw, $p . '_gvar' );
		$keys  = array_unique( array_merge( array_keys( $names ), array_keys( $cats ), array_keys( $prods ) ) );
		sort( $keys );
		$out    = array();
		$errors = array();
		foreach ( array_slice( $keys, 0, self::MAX_GROUPS ) as $i ) {
			$name = ProductScope::name( isset( $names[ $i ] ) ? $names[ $i ] : '' );
			$def  = self::build( isset( $cats[ $i ] ) ? $cats[ $i ] : array(), isset( $prods[ $i ] ) ? $prods[ $i ] : array(), isset( $vars[ $i ] ) ? $vars[ $i ] : array() );
			if ( ProductScope::isEmpty( $def ) ) {
				continue;
			}
			if ( '' === $name ) {
				$errors[] = 'Give each product group a name.';
				continue;
			}
			if ( isset( $out[ $name ] ) ) {
				$errors[] = 'Each product group needs a different name.';
				continue;
			}
			$out[ $name ] = $def;
		}
		return array( 'groups' => $out, 'errors' => array_values( array_unique( $errors ) ) );
	}

	/**
	 * Inverse of scope() + groups(): the form values that show a stored scope and its groups again.
	 *
	 * @param array $scope     Canonical scope (its groups are ignored).
	 * @param array $groupDefs name => canonical scope.
	 * @return array<string,mixed>
	 */
	public static function flat( string $p, array $scope, array $groupDefs = array() ): array {
		$s   = ProductScope::parse( $scope );
		$out = array(
			$p . '_categories' => $s['categories'],
			$p . '_products'   => array_values( array_unique( array_merge( $s['products'], array_keys( $s['variations'] ) ) ) ),
			$p . '_var'        => $s['variations'],
			$p . '_gname'      => array(),
			$p . '_gcategories' => array(),
			$p . '_gproducts'  => array(),
			$p . '_gvar'       => array(),
		);
		$i = 0;
		foreach ( ProductScope::groupDefs( $groupDefs ) as $name => $def ) {
			$out[ $p . '_gname' ][ $i ]       = $name;
			$out[ $p . '_gcategories' ][ $i ] = $def['categories'];
			$out[ $p . '_gproducts' ][ $i ]   = array_values( array_unique( array_merge( $def['products'], array_keys( $def['variations'] ) ) ) );
			$out[ $p . '_gvar' ][ $i ]        = $def['variations'];
			++$i;
		}
		return $out;
	}

	/**
	 * What the form shows for one picker, read from posted (or flat) values: the scope and the group blocks in order.
	 *
	 * @return array{scope:array,groups:array<int,array{0:string,1:array}>}
	 */
	public static function state( array $v, string $p ): array {
		$names  = self::arr( $v, $p . '_gname' );
		$cats   = self::arr( $v, $p . '_gcategories' );
		$prods  = self::arr( $v, $p . '_gproducts' );
		$vars   = self::arr( $v, $p . '_gvar' );
		$keys   = array_unique( array_merge( array_keys( $names ), array_keys( $cats ), array_keys( $prods ) ) );
		sort( $keys );
		$groups = array();
		foreach ( array_slice( $keys, 0, self::MAX_GROUPS ) as $i ) {
			$def = self::build( isset( $cats[ $i ] ) ? $cats[ $i ] : array(), isset( $prods[ $i ] ) ? $prods[ $i ] : array(), isset( $vars[ $i ] ) ? $vars[ $i ] : array() );
			$nm  = ProductScope::name( isset( $names[ $i ] ) ? $names[ $i ] : '' );
			if ( '' !== $nm || ! ProductScope::isEmpty( $def ) ) {
				$groups[] = array( $nm, $def );
			}
		}
		return array( 'scope' => self::scope( $v, $p ), 'groups' => $groups );
	}

	/**
	 * One row of a variation box (also the AJAX answer): only what the admin needs to choose.
	 *
	 * @return array{id:int,label:string,sku:string,out_of_stock:bool,attributes:string}
	 */
	public static function variationItem( int $id, string $attributes, string $sku, bool $outOfStock ): array {
		$attributes = trim( $attributes );
		return array(
			'id'           => $id,
			'label'        => '' !== $attributes ? $attributes : '#' . $id,
			'sku'          => trim( $sku ),
			'out_of_stock' => $outOfStock,
			'attributes'   => $attributes,
		);
	}

	/** @param mixed $cats @param mixed $prods @param mixed $vars Box ticks; only for products still selected. */
	private static function build( $cats, $prods, $vars ): array {
		$products = self::ints( $prods );
		$boxes    = array();
		foreach ( is_array( $vars ) ? $vars : array() as $pid => $ticks ) {
			if ( in_array( (int) $pid, $products, true ) && is_array( $ticks ) ) {
				$boxes[ $pid ] = $ticks;
			}
		}
		return ProductScope::parse( array( 'categories' => self::ints( $cats ), 'products' => $products, 'variations' => $boxes ) );
	}

	/** @return array */
	private static function arr( array $raw, string $k ): array {
		return isset( $raw[ $k ] ) && is_array( $raw[ $k ] ) ? $raw[ $k ] : array();
	}
}
