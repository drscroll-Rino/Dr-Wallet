<?php
/**
 * The cart as plain data: lines with product id, categories, quantity, unit price and line total.
 *
 * @package DrWallet
 */

namespace DrWallet\Rules;

use DrWallet\Money;

final class CartSnapshot {

	/** @var CartLine[] key => line (lines without a positive total or quantity are dropped: nothing to discount). */
	private $lines = array();

	/** @param array[]|CartLine[] $lines */
	public function __construct( array $lines ) {
		$i = 0;
		foreach ( $lines as $l ) {
			$line = $l instanceof CartLine ? $l : new CartLine( $l );
			++$i;
			if ( '' === $line->key ) {
				$line->key = (string) $i;
			}
			if ( $line->qty > 0 && $line->line_total->isPositive() ) {
				$this->lines[ $line->key ] = $line;
			}
		}
	}

	/** @return CartLine[] key => line. */
	public function lines(): array {
		return $this->lines;
	}

	public function subtotal(): Money {
		$s = Money::zero();
		foreach ( $this->lines as $l ) {
			$s = $s->add( $l->line_total );
		}
		return $s;
	}

	public function totalQty(): int {
		$n = 0;
		foreach ( $this->lines as $l ) {
			$n += $l->qty;
		}
		return $n;
	}

	/** Distinct products (a variation counts as its parent product). */
	public function distinctItems(): int {
		$ids = array();
		foreach ( $this->lines as $l ) {
			$ids[ $l->product_id ] = true;
		}
		return count( $ids );
	}
}
