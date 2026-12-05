<?php
/**
 * The game product (or variation) of a gift card. Pure: WooCommerce objects are only read through describe().
 *
 * Stored in the code rules as `product_id` (the product; for a variation, its parent) plus `variation_id`
 * (0 when no variation). Codes created before variations existed have only `product_id` and keep working.
 *
 * @package DrWallet
 */

namespace DrWallet\Codes;

final class GiftProduct {

	/**
	 * Value of the product search select (a single id; a one-item array is tolerated).
	 *
	 * @param mixed $raw Posted value.
	 * @return int Positive id, or 0 when missing or not a plain positive integer.
	 */
	public static function parsePicker( $raw ): int {
		if ( is_array( $raw ) ) {
			$raw = reset( $raw );
		}
		if ( ! is_scalar( $raw ) ) {
			return 0;
		}
		$raw = trim( (string) $raw );
		return ( '' !== $raw && ctype_digit( $raw ) && strlen( $raw ) <= 12 ) ? (int) $raw : 0;
	}

	/**
	 * Facts about a WooCommerce product or variation object.
	 *
	 * @param object      $p      WC_Product / WC_Product_Variation.
	 * @param object|null $parent The variation's parent product (needed for variations).
	 * @return array{id:int,type:string,status:string,parent_id:int,parent_status:string,stock_status:string}
	 */
	public static function describe( $p, $parent = null ): array {
		return array(
			'id'            => (int) $p->get_id(),
			'type'          => (string) $p->get_type(),
			'status'        => (string) $p->get_status(),
			'parent_id'     => (int) $p->get_parent_id(),
			'parent_status' => $parent ? (string) $parent->get_status() : '',
			'stock_status'  => (string) $p->get_stock_status(),
		);
	}

	/**
	 * Validate the chosen id against what describe() found for it.
	 *
	 * @param int        $chosen Parsed picker value.
	 * @param array|null $info   describe() result, null when no such product exists.
	 * @return array{errors:string[],product_id:int,variation_id:int} Ids are 0 on error. Messages are English literals.
	 */
	public static function resolve( int $chosen, $info ): array {
		$fail = static function ( string $msg ): array {
			return array( 'errors' => array( $msg ), 'product_id' => 0, 'variation_id' => 0 );
		};
		if ( $chosen <= 0 ) {
			return $fail( 'A gift card needs a product.' );
		}
		if ( ! is_array( $info ) || (int) $info['id'] !== $chosen ) {
			return $fail( 'The chosen product was not found.' );
		}
		if ( 'publish' !== $info['status'] ) {
			return $fail( 'The chosen product is not published.' );
		}
		switch ( $info['type'] ) {
			case 'variable':
				return $fail( 'Choose a specific variation of this product.' );
			case 'grouped':
			case 'external':
				return $fail( 'This product type cannot be used for a gift card.' );
			case 'variation':
				if ( (int) $info['parent_id'] <= 0 || 'publish' !== $info['parent_status'] ) {
					return $fail( 'The chosen product is not published.' );
				}
				return array( 'errors' => array(), 'product_id' => (int) $info['parent_id'], 'variation_id' => $chosen );
		}
		return array( 'errors' => array(), 'product_id' => $chosen, 'variation_id' => 0 );
	}

	/** Show the "order is still created, stock is not checked" warning. Backorder counts as in stock. */
	public static function outOfStock( $info ): bool {
		return is_array( $info ) && isset( $info['stock_status'] ) && 'outofstock' === $info['stock_status'];
	}

	/** Id the gift order line is built from: the variation when there is one, else the product (older codes). */
	public static function targetId( array $rules ): int {
		$variation = isset( $rules['variation_id'] ) ? (int) $rules['variation_id'] : 0;
		if ( $variation > 0 ) {
			return $variation;
		}
		return isset( $rules['product_id'] ) ? max( 0, (int) $rules['product_id'] ) : 0;
	}
}
