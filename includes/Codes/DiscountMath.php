<?php
/**
 * Eligibility + discount amount for a `cart_discount` code. Pure: plain arrays in, Money out.
 *
 * Semantics (documented in the README):
 * - apply_to/mode/ids pick the ELIGIBLE lines (all lines when apply_to = all).
 * - target `product`: the discount base is the eligible lines only.
 *   target `cart`: the base is the whole cart; apply_to then acts as a condition (at least one eligible line).
 * - min/max amount and items are checked on the base. Out of range = not eligible (no partial discount).
 * - percent: round half-up to cents of base * pct / 100. fixed: value rounded to cents. Never above the base.
 * - the discount is spread over the base lines proportionally; leftover cents go to the first lines, so the
 *   breakdown always sums to the total.
 *
 * @package DrWallet
 */

namespace DrWallet\Codes;

use DrWallet\Money;
use DrWallet\ProductScope;

final class DiscountMath {

	/**
	 * @param array[] $lines Each: product_id, variation_id?, category_ids int[], group_ids string[]?, qty, unit_price, line_total, key?.
	 * @param array   $rules Normalised CodeRules (amounts already in the cart currency).
	 * @param string  $kind  percent|fixed.
	 * @param string  $value Percent (0-100] or fixed amount in the cart currency (decimal string).
	 * @param array   $ctx   completed_orders (int) - needed by order_rule nth_order/specific_orders.
	 * @return array{eligible:bool,reason:string,amount:Money,lines:array<int|string,Money>,eligible_subtotal:Money}
	 */
	public static function compute( array $lines, array $rules, string $kind, string $value, array $ctx = array() ): array {
		$none = static function ( string $reason, Money $sub ): array {
			return array( 'eligible' => false, 'reason' => $reason, 'amount' => Money::zero(), 'lines' => array(), 'eligible_subtotal' => $sub );
		};
		$rules = CodeRules::normalize( $rules );

		$all = array();
		foreach ( $lines as $i => $l ) {
			$total = Money::fromNumeric( (string) ( isset( $l['line_total'] ) ? $l['line_total'] : '0' ) )->round2();
			$qty   = isset( $l['qty'] ) ? (int) $l['qty'] : 0;
			if ( ! $total->isPositive() || $qty <= 0 ) {
				continue;
			}
			$key         = isset( $l['key'] ) ? $l['key'] : $i;
			$all[ $key ] = array(
				'line'  => $l,
				'qty'   => $qty,
				'total' => $total,
			);
		}

		$orderReason = self::orderRule( $rules, $ctx );
		if ( null !== $orderReason ) {
			return $none( $orderReason, Money::zero() );
		}

		$eligible = array();
		foreach ( $all as $key => $row ) {
			if ( self::lineMatches( $rules, $row['line'] ) ) {
				$eligible[ $key ] = $row;
			}
		}
		if ( empty( $eligible ) ) {
			return $none( 'no_eligible_items', Money::zero() );
		}
		$base = 'product' === $rules['target'] ? $eligible : $all;

		$sub   = Money::zero();
		$items = 0;
		foreach ( $base as $row ) {
			$sub    = $sub->add( $row['total'] );
			$items += $row['qty'];
		}
		$min = Money::fromDecimalString( $rules['min_amount'] );
		$max = Money::fromDecimalString( $rules['max_amount'] );
		if ( $min->isPositive() && $sub->compare( $min ) < 0 ) {
			return $none( 'below_min_amount', $sub );
		}
		if ( $max->isPositive() && $sub->compare( $max ) > 0 ) {
			return $none( 'above_max_amount', $sub );
		}
		if ( $rules['min_items'] > 0 && $items < $rules['min_items'] ) {
			return $none( 'below_min_items', $sub );
		}
		if ( $rules['max_items'] > 0 && $items > $rules['max_items'] ) {
			return $none( 'above_max_items', $sub );
		}

		try {
			$v = Money::fromNumeric( $value );
		} catch ( \InvalidArgumentException $e ) {
			return $none( 'invalid_value', $sub );
		}
		if ( $v->isZero() && ! empty( $ctx['allow_zero'] ) ) {
			// A code that only gives cashback: every rule above still applies, the discount is 0.
			return array( 'eligible' => true, 'reason' => '', 'amount' => Money::zero(), 'lines' => array(), 'eligible_subtotal' => $sub );
		}
		if ( ! $v->isPositive() ) {
			return $none( 'invalid_value', $sub );
		}
		if ( 'percent' === $kind ) {
			if ( $v->compare( Money::fromUnits( 100 * Money::UNIT ) ) > 0 ) {
				return $none( 'invalid_value', $sub );
			}
			$amount = $sub->multiplyRounded( $v, 100 );
		} elseif ( 'fixed' === $kind ) {
			$amount = $v->round2();
		} else {
			return $none( 'invalid_value', $sub );
		}
		$amount = Money::min( $amount, $sub ); // Never above the eligible base.
		if ( ! $amount->isPositive() ) {
			return $none( 'zero_discount', $sub );
		}

		return array(
			'eligible'          => true,
			'reason'            => '',
			'amount'            => $amount,
			'lines'             => self::spread( $base, $amount, $sub ),
			'eligible_subtotal' => $sub,
		);
	}

	/** @return string|null Failure reason or null. */
	public static function orderRule( array $rules, array $ctx ): ?string {
		if ( 'any' === $rules['order_rule'] ) {
			return null;
		}
		if ( ! isset( $ctx['completed_orders'] ) ) {
			return 'order_unknown'; // Fail closed.
		}
		$ordinal = (int) $ctx['completed_orders'] + 1; // The order being placed is the next one.
		if ( 'returning' === $rules['order_rule'] ) {
			return $ordinal > 1 ? null : 'order_not_eligible'; // A customer who already ordered before.
		}
		if ( 'nth_order' === $rules['order_rule'] ) {
			return ( $rules['nth'] > 0 && $ordinal === $rules['nth'] ) ? null : 'order_not_eligible';
		}
		return in_array( $ordinal, $rules['ordinals'], true ) ? null : 'order_not_eligible';
	}

	public static function lineMatches( array $rules, array $line ): bool {
		$scope = CodeRules::scope( $rules );
		if ( null === $scope ) {
			return true;
		}
		$pid  = (int) ( isset( $line['product_id'] ) ? $line['product_id'] : 0 );
		$vid  = (int) ( isset( $line['variation_id'] ) ? $line['variation_id'] : 0 );
		$cats = array_map( 'intval', (array) ( isset( $line['category_ids'] ) ? $line['category_ids'] : array() ) );
		if ( 'groups' === $rules['apply_to'] && isset( $line['group_ids'] ) ) {
			$hit = (bool) array_intersect( array_map( 'strval', $rules['ids'] ), array_map( 'strval', (array) $line['group_ids'] ) );
		} else {
			$hit = ProductScope::matches( $scope, $pid, $vid, $cats, $rules['groups'] );
		}
		return 'exclude' === $rules['mode'] ? ! $hit : $hit;
	}

	/**
	 * Proportional split in whole cents; leftover cents go to the first lines that still have room.
	 *
	 * @param array<int|string,array> $base
	 * @return array<int|string,Money>
	 */
	private static function spread( array $base, Money $amount, Money $sub ): array {
		$totalCents = intdiv( $amount->units(), Money::CENT );
		$subCents   = intdiv( $sub->units(), Money::CENT );
		$shares     = array();
		$assigned   = 0;
		foreach ( $base as $key => $row ) {
			$lineCents = intdiv( $row['total']->units(), Money::CENT );
			$prod      = $totalCents * $lineCents;
			$share     = is_float( $prod )
				? (int) floor( $totalCents * ( $lineCents / $subCents ) )
				: intdiv( $prod, $subCents );
			$share          = min( $share, $lineCents );
			$shares[ $key ] = $share;
			$assigned      += $share;
		}
		$left = $totalCents - $assigned;
		foreach ( $base as $key => $row ) {
			if ( $left <= 0 ) {
				break;
			}
			$room = intdiv( $row['total']->units(), Money::CENT ) - $shares[ $key ];
			$add  = min( $room, $left );
			$shares[ $key ] += $add;
			$left           -= $add;
		}
		$out = array();
		foreach ( $shares as $key => $cents ) {
			$out[ $key ] = Money::fromUnits( $cents * Money::CENT );
		}
		return $out;
	}
}
