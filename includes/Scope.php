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
