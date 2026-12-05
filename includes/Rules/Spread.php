<?php
/**
 * Proportional split of an amount over weighted lines in whole cents. Pure.
 *
 * The shares always add up to min(amount, total weight): no cent is created or lost, and no share exceeds its weight.
 * Leftover cents go to the first lines that still have room.
 *
 * @package DrWallet
 */

namespace DrWallet\Rules;

use DrWallet\Money;

final class Spread {

	/**
	 * @param array<string,Money> $weights Non-negative caps per line key (also the proportions).
	 * @return array<string,Money> Shares per key (zero shares are kept).
	 */
	public static function proportional( array $weights, Money $amount ): array {
		$cents = array();
		$sum   = 0;
		foreach ( $weights as $k => $w ) {
			$c            = $w->isPositive() ? intdiv( $w->units(), Money::CENT ) : 0;
			$cents[ $k ]  = $c;
			$sum         += $c;
		}
		$total = $amount->isPositive() ? intdiv( $amount->round2()->units(), Money::CENT ) : 0;
		$total = min( $total, $sum );
		$shares   = array();
		$assigned = 0;
		foreach ( $cents as $k => $c ) {
			$share = 0;
			if ( $sum > 0 && $total > 0 ) {
				$prod  = $total * $c;
				$share = is_float( $prod ) ? (int) floor( $total * ( $c / $sum ) ) : intdiv( $prod, $sum );
			}
			$share         = max( 0, min( $share, $c, $total - $assigned ) ); // The float fallback must never overshoot.
			$shares[ $k ]  = $share;
			$assigned     += $share;
		}
		$left = $total - $assigned;
		foreach ( $cents as $k => $c ) {
			if ( $left <= 0 ) {
				break;
			}
			$add            = min( $c - $shares[ $k ], $left );
			$shares[ $k ]  += $add;
			$left          -= $add;
		}
		$out = array();
		foreach ( $shares as $k => $c ) {
			$out[ $k ] = Money::fromUnits( $c * Money::CENT );
		}
		return $out;
	}
}
