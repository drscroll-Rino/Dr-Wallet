<?php
/**
 * One cart line as the engine sees it. Immutable by convention (public read-only properties).
 *
 * @package DrWallet
 */

namespace DrWallet\Rules;

use DrWallet\Money;

final class CartLine {

	/** @var string */
	public $key;
	/** @var int */
	public $product_id;
	/** @var int */
	public $variation_id;
	/** @var int[] Category ids (include ancestors when "a category" should cover its children). */
	public $category_ids;
	/** @var int */
	public $qty;
	/** @var Money Price of ONE unit (line_total / qty for lines already discounted by WooCommerce). */
	public $unit_price;
	/** @var Money Line total, tax excluded. */
	public $line_total;

	/**
	 * @param array $a key, product_id, variation_id?, category_ids?, qty, unit_price?, line_total.
	 * @throws \InvalidArgumentException On unreadable amounts.
	 */
	public function __construct( array $a ) {
		$this->key          = (string) ( isset( $a['key'] ) ? $a['key'] : '' );
		$this->product_id   = (int) ( isset( $a['product_id'] ) ? $a['product_id'] : 0 );
		$this->variation_id = (int) ( isset( $a['variation_id'] ) ? $a['variation_id'] : 0 );
		$this->category_ids = array_values( array_unique( array_map( 'intval', (array) ( isset( $a['category_ids'] ) ? $a['category_ids'] : array() ) ) ) );
		$this->qty          = max( 0, (int) ( isset( $a['qty'] ) ? $a['qty'] : 0 ) );
		$this->line_total   = Money::fromNumeric( (string) ( isset( $a['line_total'] ) ? $a['line_total'] : '0' ) );
		if ( isset( $a['unit_price'] ) && '' !== (string) $a['unit_price'] ) {
			$this->unit_price = Money::fromNumeric( (string) $a['unit_price'] );
		} else {
			$this->unit_price = $this->qty > 0 ? Money::fromUnits( intdiv( $this->line_total->units(), $this->qty ) ) : Money::zero();
		}
	}
}
