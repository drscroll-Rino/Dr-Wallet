<?php
/**
 * The one product scope every picker writes and every matcher reads. Pure (no WordPress).
 *
 * Canonical shape (parse() always returns the four keys, in this order):
 *   categories  int[]              product_cat term ids.
 *   products    int[]              whole products: a variable product here covers all its variations. A variation id
 *                                  here matches that variation (older pickers stored picked variations in this list).
 *   variations  array<int,int[]>   parent product id => only these variation ids of it.
 *   groups      string[]           group names, resolved against the caller's group definitions (groupDefs()).
 *
 * Example: {"categories":[7],"products":[12],"variations":{"30":[31,33]},"groups":["vip"]}
 *
 * The variation box rule: a product with ticked variations is restricted to them; a product with no tick (an empty or
 * missing `variations` entry) is the whole product. A product never appears in both lists after parse().
 *
 * Old data keeps working without a rewrite: {"products":[..],"categories":[..]} is already this shape, and a group
 * definition stored as a plain id list ("vip" => [1, 2]) reads as {"products":[1,2]}. Junk is dropped and never widens:
 * an id that is not a positive whole number is ignored, and a `variations` entry whose ticks are all junk is ignored
 * instead of becoming the whole product.
 *
 * @package DrWallet
 */

namespace DrWallet;

final class ProductScope {

	/** Longest group name, in characters. */
	const NAME_MAX = 60;

	/** @return array{categories:int[],products:int[],variations:array<int,int[]>,groups:string[]} An empty scope. */
	public static function none(): array {
		return array( 'categories' => array(), 'products' => array(), 'variations' => array(), 'groups' => array() );
	}

	/**
	 * Read any stored or posted scope into the canonical shape.
	 *
	 * @param mixed $raw Array, JSON string, or anything else (= empty).
	 * @return array{categories:int[],products:int[],variations:array<int,int[]>,groups:string[]}
	 */
	public static function parse( $raw ): array {
		if ( is_string( $raw ) ) {
			$raw = '' === trim( $raw ) ? array() : json_decode( $raw, true );
		}
		if ( ! is_array( $raw ) ) {
			return self::none();
		}
		$products = self::ints( isset( $raw['products'] ) ? $raw['products'] : array() );
		$vars     = array();
		if ( isset( $raw['variations'] ) && is_array( $raw['variations'] ) ) {
			foreach ( $raw['variations'] as $pid => $ticks ) {
				$pid = self::int( $pid );
				if ( $pid <= 0 || ! is_array( $ticks ) ) {
					continue; // Junk entry: ignored, never widened.
				}
				$ids = self::ints( $ticks );
				if ( empty( $ids ) ) {
					if ( empty( $ticks ) ) {
						$products[] = $pid; // No tick = the whole product.
					}
					continue;
				}
				$vars[ $pid ] = isset( $vars[ $pid ] ) ? array_values( array_unique( array_merge( $vars[ $pid ], $ids ) ) ) : $ids;
			}
		}
		$whole = array();
		foreach ( $products as $id ) {
			if ( ! isset( $vars[ $id ] ) ) {
				$whole[ $id ] = $id; // A ticked restriction of the same product wins: that is what the box posts.
			}
		}
		return array(
			'categories' => self::ints( isset( $raw['categories'] ) ? $raw['categories'] : array() ),
			'products'   => array_values( $whole ),
			'variations' => $vars,
			'groups'     => self::names( isset( $raw['groups'] ) ? $raw['groups'] : array() ),
		);
	}

	/** Nothing chosen at all (no category, product, variation or group). */
	public static function isEmpty( array $scope ): bool {
		return empty( $scope['categories'] ) && empty( $scope['products'] ) && empty( $scope['variations'] ) && empty( $scope['groups'] );
	}

	/**
	 * Storage form: `products` and `categories` always (old rows look exactly the same), `variations` and `groups` only
	 * when used.
	 *
	 * @param array $scope Canonical scope.
	 */
	public static function compact( array $scope ): array {
		$s   = self::parse( $scope );
		$out = array( 'products' => $s['products'], 'categories' => $s['categories'] );
		if ( ! empty( $s['variations'] ) ) {
			$out['variations'] = $s['variations'];
		}
		if ( ! empty( $s['groups'] ) ) {
			$out['groups'] = $s['groups'];
		}
		return $out;
	}

	/** JSON of compact(); `variations` is an object keyed by product id. */
	public static function encode( array $scope ): string {
		return (string) json_encode( self::compact( $scope ), JSON_UNESCAPED_UNICODE );
	}

	/**
	 * Does a cart / order line fall inside the scope? An empty scope matches nothing (callers decide what "no scope"
	 * means). A line matches when its variation is listed, when its product is listed whole, when one of its categories
	 * is listed, or when it is inside one of the listed groups.
	 *
	 * @param array $scope       Canonical scope (parse() output).
	 * @param int   $productId   The line's product (for a variation: its parent).
	 * @param int   $variationId The line's variation, 0 for a simple product.
	 * @param int[] $categoryIds The product's categories (add ancestors before calling when parents should cover children).
	 * @param array $groupDefs   name => canonical scope (groupDefs() output). Groups never nest.
	 */
	public static function matches( array $scope, int $productId, int $variationId, array $categoryIds, array $groupDefs = array() ): bool {
		$products = isset( $scope['products'] ) ? (array) $scope['products'] : array();
		if ( $productId > 0 && in_array( $productId, $products, true ) ) {
			return true;
		}
		if ( $variationId > 0 && in_array( $variationId, $products, true ) ) {
			return true;
		}
		$vars = isset( $scope['variations'] ) ? (array) $scope['variations'] : array();
		if ( $variationId > 0 && isset( $vars[ $productId ] ) && in_array( $variationId, (array) $vars[ $productId ], true ) ) {
			return true;
		}
		$cats = isset( $scope['categories'] ) ? (array) $scope['categories'] : array();
		if ( ! empty( $cats ) && array_intersect( $cats, array_map( 'intval', $categoryIds ) ) ) {
			return true;
		}
		foreach ( isset( $scope['groups'] ) ? (array) $scope['groups'] : array() as $name ) {
			$name = (string) $name;
			if ( isset( $groupDefs[ $name ] ) && is_array( $groupDefs[ $name ] ) ) {
				$def           = $groupDefs[ $name ];
				$def['groups'] = array();
				if ( self::matches( $def, $productId, $variationId, $categoryIds ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Group definitions: name => canonical scope without groups. Accepts the old form (name => product ids) and the new
	 * one (name => {categories, products, variations}). Groups with no member and nameless groups are dropped.
	 *
	 * @param mixed $raw name => definition.
	 * @return array<string,array>
	 */
	public static function groupDefs( $raw ): array {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $name => $def ) {
			$name = self::name( $name );
			if ( '' === $name ) {
				continue;
			}
			$s = self::parse( self::isScopeArray( $def ) ? $def : array( 'products' => $def ) );
			$s['groups'] = array();
			if ( ! self::isEmpty( $s ) ) {
				$out[ $name ] = $s;
			}
		}
		return $out;
	}

	/** Group name: control characters removed, trimmed, at most NAME_MAX characters (multibyte safe). */
	public static function name( $name ): string {
		if ( ! is_scalar( $name ) ) {
			return '';
		}
		$name = trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', (string) $name ) );
		return function_exists( 'mb_substr' ) ? trim( mb_substr( $name, 0, self::NAME_MAX, 'UTF-8' ) ) : trim( substr( $name, 0, self::NAME_MAX ) );
	}

	/**
	 * Wallet scope containment ("deduct by scope"): every category, product and variation of $inner is covered by $outer.
	 * A variation is covered by itself, or by its parent listed whole. An empty $inner is never contained.
	 */
	public static function containedIn( array $inner, array $outer ): bool {
		$in = self::parse( $inner );
		$ou = self::parse( $outer );
		if ( self::isEmpty( $in ) ) {
			return false;
		}
		if ( array() !== array_diff( $in['categories'], $ou['categories'] ) || array() !== array_diff( $in['products'], $ou['products'] ) ) {
			return false;
		}
		foreach ( $in['variations'] as $pid => $vids ) {
			if ( in_array( $pid, $ou['products'], true ) ) {
				continue;
			}
			foreach ( $vids as $vid ) {
				if ( ! in_array( $vid, $ou['products'], true ) && ! ( isset( $ou['variations'][ $pid ] ) && in_array( $vid, $ou['variations'][ $pid ], true ) ) ) {
					return false;
				}
			}
		}
		return array() === array_diff( $in['groups'], $ou['groups'] );
	}

	/** @return int[] Positive whole numbers only (ints or digit strings), unique, in order. */
	public static function ints( $list ): array {
		$out = array();
		foreach ( is_array( $list ) ? $list : array() as $v ) {
			$i = self::int( $v );
			if ( $i > 0 ) {
				$out[ $i ] = $i;
			}
		}
		return array_values( $out );
	}

	/** @return string[] Clean, unique, non-empty group names. */
	private static function names( $list ): array {
		$out = array();
		foreach ( is_array( $list ) ? $list : array() as $v ) {
			$n = self::name( $v );
			if ( '' !== $n ) {
				$out[ $n ] = $n;
			}
		}
		return array_values( $out );
	}

	/** A positive whole number from an int or a digit string; 0 otherwise ("12abc", "1e3", 1.5 and -3 are junk). */
	private static function int( $v ): int {
		if ( is_int( $v ) ) {
			return $v > 0 ? $v : 0;
		}
		if ( is_string( $v ) ) {
			$v = trim( $v );
			return ( '' !== $v && ctype_digit( $v ) && strlen( $v ) <= 18 ) ? (int) $v : 0;
		}
		return 0;
	}

	private static function isScopeArray( $def ): bool {
		return is_array( $def ) && ( array_key_exists( 'categories', $def ) || array_key_exists( 'products', $def ) || array_key_exists( 'variations', $def ) || array_key_exists( 'groups', $def ) );
	}
}
