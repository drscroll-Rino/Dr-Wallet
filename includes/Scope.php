<?php
/**
 * Batch scope helper. Scope JSON: {"products":[ids],"categories":[ids]}; NULL = unrestricted.
 * A scope with both lists empty restricts to nothing (safe default).
 *
 * @package DrWallet
 */

namespace DrWallet;

final class Scope {

	/**
	 * @param array|string|null $raw Raw scope.
	 * @return array|null Normalised {products:int[], categories:int[]} or null.
	 */
	public static function decode( $raw ): ?array {
		if ( is_string( $raw ) ) {
			if ( '' === trim( $raw ) ) {
				return null;
			}
			$raw = json_decode( $raw, true );
			if ( ! is_array( $raw ) ) {
				$raw = array(); // Corrupt stored scope restricts to nothing; it must never widen to "any product".
			}
		}
		if ( ! is_array( $raw ) ) {
			return null;
		}
		return array(
			'products'   => self::ints( isset( $raw['products'] ) ? $raw['products'] : array() ),
			'categories' => self::ints( isset( $raw['categories'] ) ? $raw['categories'] : array() ),
		);
	}

	public static function encode( ?array $scope ): ?string {
		if ( null === $scope ) {
			return null;
		}
		$n = self::decode( $scope );
		return json_encode( $n );
	}

	/**
	 * @param array|null $scope        Normalised scope.
	 * @param int        $productId    Product id.
	 * @param int        $variationId  Variation id (0 if none).
	 * @param int[]      $categoryIds  Category ids of the product.
	 */
	public static function matches( ?array $scope, int $productId, int $variationId, array $categoryIds ): bool {
		if ( null === $scope ) {
			return true;
		}
		if ( in_array( $productId, $scope['products'], true ) || ( $variationId > 0 && in_array( $variationId, $scope['products'], true ) ) ) {
			return true;
		}
		foreach ( $categoryIds as $cid ) {
			if ( in_array( (int) $cid, $scope['categories'], true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Admin "deduct by scope" rule: a batch matches the filter when it HAS a scope and every product and
	 * category of that scope is inside the filter. Unscoped batches never match a filter.
	 *
	 * @param array|null $batchScope Normalised batch scope.
	 * @param array      $filter     Normalised filter scope.
	 */
	public static function containedIn( ?array $batchScope, array $filter ): bool {
		if ( null === $batchScope ) {
			return false;
		}
		if ( empty( $batchScope['products'] ) && empty( $batchScope['categories'] ) ) {
			return false;
		}
		return array() === array_diff( $batchScope['products'], $filter['products'] )
			&& array() === array_diff( $batchScope['categories'], $filter['categories'] );
	}

	/**
	 * Parse admin form input (arrays or comma/space separated strings of ids) into a scope.
	 * Returns null when nothing was selected (= no scope). Non-positive/garbage ids are dropped.
	 *
	 * @param mixed $products   Raw product ids.
	 * @param mixed $categories Raw category ids.
	 */
	public static function fromInput( $products, $categories ): ?array {
		$p = self::ints( self::listify( $products ) );
		$c = self::ints( self::listify( $categories ) );
		if ( empty( $p ) && empty( $c ) ) {
			return null;
		}
		return array(
			'products'   => $p,
			'categories' => $c,
		);
	}

	/**
	 * Human summary for tables, e.g. "Products: 5, 9 | Categories: 2"; empty string for null.
	 *
	 * @param array|null $scope Normalised scope.
	 * @param string[]   $labels Optional id => label map prefixed "p:" / "c:".
	 */
	public static function summary( ?array $scope, array $labels = array(), string $productsWord = 'Products', string $categoriesWord = 'Categories' ): string {
		if ( null === $scope ) {
			return '';
		}
		$parts = array();
		foreach ( array( 'p' => array( 'products', $productsWord ), 'c' => array( 'categories', $categoriesWord ) ) as $pre => $def ) {
			if ( empty( $scope[ $def[0] ] ) ) {
				continue;
			}
			$names = array();
			foreach ( $scope[ $def[0] ] as $id ) {
				$names[] = isset( $labels[ $pre . ':' . $id ] ) ? $labels[ $pre . ':' . $id ] : '#' . $id;
			}
			$parts[] = $def[1] . ': ' . implode( ', ', $names );
		}
		return empty( $parts ) ? '-' : implode( ' | ', $parts );
	}

	/** @param mixed $raw @return array */
	private static function listify( $raw ): array {
		if ( is_string( $raw ) ) {
			return preg_split( '/[\s,]+/', trim( $raw ), -1, PREG_SPLIT_NO_EMPTY );
		}
		return is_array( $raw ) ? $raw : array();
	}

	/** @return int[] */
	private static function ints( $list ): array {
		$out = array();
		foreach ( (array) $list as $v ) {
			$i = (int) $v;
			if ( $i > 0 ) {
				$out[ $i ] = $i;
			}
		}
		return array_values( $out );
	}
}
