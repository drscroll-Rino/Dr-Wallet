<?php
/**
 * Eligibility backed by cart/order line items.
 *
 * Each line: product_id, variation_id (optional), category_ids (int[]), amount.
 * "unassigned" is everything not tied to a product (shipping, fees, tax): only
 * unrestricted batches may pay for it.
 *
 * @package DrWallet
 */

namespace DrWallet;

final class LineItems implements Eligibility {

	/** @var array[] Each: product_id, variation_id, category_ids, left(Money). */
	private $lines = array();

	/** @var Money */
	private $unassigned;

	/**
	 * @param array[] $lines      Line definitions.
	 * @param Money   $unassigned Non-product amount.
	 */
	public function __construct( array $lines, Money $unassigned ) {
		foreach ( $lines as $l ) {
			$amount = Money::from( $l['amount'] );
			if ( ! $amount->isPositive() ) {
				continue;
			}
			$this->lines[] = array(
				'product_id'   => (int) $l['product_id'],
				'variation_id' => isset( $l['variation_id'] ) ? (int) $l['variation_id'] : 0,
				'category_ids' => isset( $l['category_ids'] ) ? array_map( 'intval', (array) $l['category_ids'] ) : array(),
				'left'         => $amount,
			);
		}
		$this->unassigned = $unassigned->isPositive() ? $unassigned : Money::zero();
	}

	public function total(): Money {
		$t = $this->unassigned;
		foreach ( $this->lines as $l ) {
			$t = $t->add( $l['left'] );
		}
		return $t;
	}

	public function eligible( ?array $scope ): Money {
		$sum = null === $scope ? $this->unassigned : Money::zero();
		foreach ( $this->lines as $l ) {
			if ( $this->lineMatches( $scope, $l ) ) {
				$sum = $sum->add( $l['left'] );
			}
		}
		return $sum;
	}

	public function consume( ?array $scope, Money $amount ): void {
		$left = $amount;
		if ( null === $scope && $left->isPositive() ) {
			$take             = Money::min( $left, $this->unassigned );
			$this->unassigned = $this->unassigned->sub( $take );
			$left             = $left->sub( $take );
		}
		foreach ( $this->lines as $i => $l ) {
			if ( ! $left->isPositive() ) {
				break;
			}
			if ( ! $this->lineMatches( $scope, $l ) ) {
				continue;
			}
			$take                   = Money::min( $left, $l['left'] );
			$this->lines[ $i ]['left'] = $l['left']->sub( $take );
			$left                   = $left->sub( $take );
		}
	}

	private function lineMatches( ?array $scope, array $line ): bool {
		return Scope::matches( $scope, $line['product_id'], $line['variation_id'], $line['category_ids'] );
	}
}
