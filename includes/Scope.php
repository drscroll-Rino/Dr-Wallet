<?php
/**
 * Wallet batch scope helper. Scope JSON is the canonical ProductScope in its compact form:
 * {"products":[ids],"categories":[ids],"variations":{"<parent id>":[variation ids]}} (`variations` only when used);
 * NULL = unrestricted. A scope with every list empty restricts to nothing (safe default).
 *
 * @package DrWallet
 */

namespace DrWallet;

final class Scope {

	/**
	 * @param array|string|null $raw Raw scope.
	 * @return array|null {products:int[], categories:int[], variations?:array<int,int[]>} or null (unrestricted). The
	 *                    `variations` key (parent id => variation ids) is present only when used, so old scopes read
	 *                    exactly as before. Wallet scopes have no groups.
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
		$s = ProductScope::parse( $raw );
		$s['groups'] = array();
		return ProductScope::compact( $s );
	}

	public static function encode( ?array $scope ): ?string {
		if ( null === $scope ) {
			return null;
		}
		$n = self::decode( $scope );
		return json_encode( $n );
	}

	/**
	 * Same matching as every other picker (ProductScope::matches): the variation, its parent listed whole, or a category.
	 *
	 * @param array|null $scope        Normalised scope.
	 * @param int        $productId    Product id.
	 * @param int        $variationId  Variation id (0 if none).
	 * @param int[]      $categoryIds  Category ids of the product.
	 */
	public static function matches( ?array $scope, int $productId, int $variationId, array $categoryIds ): bool {
		if ( null === $scope ) {
			return true;
		}
		return ProductScope::matches( $scope, $productId, $variationId, $categoryIds );
	}

	/**
	 * Admin "deduct by scope" rule: a batch matches the filter when it HAS a scope and every product, variation and
	 * category of that scope is inside the filter (a variation is inside when it, or its parent listed whole, is).
	 * Unscoped batches never match a filter.
	 *
	 * @param array|null $batchScope Normalised batch scope.
	 * @param array      $filter     Normalised filter scope.
	 */
	public static function containedIn( ?array $batchScope, array $filter ): bool {
		if ( null === $batchScope ) {
			return false;
		}
		return ProductScope::containedIn( $batchScope, $filter );
	}

	/**
	 * Parse admin form input (arrays or comma/space separated strings of ids) into a scope.
	 * Returns null when nothing was selected (= no scope). Non-positive/garbage ids are dropped.
	 *
	 * @param mixed $products   Raw product ids.
	 * @param mixed $categories Raw category ids.
	 * @param mixed $variations Parent id => ticked variation ids (the variation boxes); no tick = whole product.
	 */
	public static function fromInput( $products, $categories, $variations = array() ): ?array {
		$s = ProductScope::parse(
			array(
				'products'   => self::ints( self::listify( $products ) ),
				'categories' => self::ints( self::listify( $categories ) ),
				'variations' => is_array( $variations ) ? $variations : array(),
			)
		);
		if ( ProductScope::isEmpty( $s ) ) {
			return null;
		}
		return ProductScope::compact( $s );
	}

	/**
	 * Human summary for tables, e.g. "Products: 5, 9 (#91, #92) | Categories: 2"; empty string for null.
	 *
	 * @param array|null $scope Normalised scope.
	 * @param string[]   $labels Optional id => label map prefixed "p:" / "c:" (variations use "p:" too).
	 */
	public static function summary( ?array $scope, array $labels = array(), string $productsWord = 'Products', string $categoriesWord = 'Categories' ): string {
		if ( null === $scope ) {
			return '';
		}
		$label = static function ( string $pre, int $id ) use ( $labels ): string {
			return isset( $labels[ $pre . ':' . $id ] ) ? $labels[ $pre . ':' . $id ] : '#' . $id;
		};
		$parts = array();
		$names = array();
		foreach ( isset( $scope['products'] ) ? $scope['products'] : array() as $id ) {
			$names[] = $label( 'p', (int) $id );
		}
		foreach ( isset( $scope['variations'] ) ? $scope['variations'] : array() as $pid => $vids ) {
			$names[] = $label( 'p', (int) $pid ) . ' (' . implode( ', ', array_map( static function ( $v ) use ( $label ) {
				return $label( 'p', (int) $v );
			}, (array) $vids ) ) . ')';
		}
		if ( ! empty( $names ) ) {
			$parts[] = $productsWord . ': ' . implode( ', ', $names );
		}
		if ( ! empty( $scope['categories'] ) ) {
			$parts[] = $categoriesWord . ': ' . implode( ', ', array_map( static function ( $id ) use ( $label ) {
				return $label( 'c', (int) $id );
			}, $scope['categories'] ) );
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
		return ProductScope::ints( (array) $list );
	}
}
