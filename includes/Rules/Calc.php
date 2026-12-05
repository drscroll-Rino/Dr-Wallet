<?php
/**
 * Discount math of each rule type. Pure. Every method takes the working lines (`key => array(line, rem)` where `rem` is
 * what is still discountable on the line after earlier rules) and returns either `array<key,Money>` line discounts or a
 * skip reason string.
 *
 * Common guarantees: each line discount is whole cents, never above the line's remaining amount, and the rule total is
 * the sum of its line discounts (so nothing is created or lost between the breakdown and the total). Percentages round
 * half-up to cents per line; fixed amounts are spread proportionally in whole cents (Spread).
 *
 * @package DrWallet
 */

namespace DrWallet\Rules;

use DrWallet\Money;

final class Calc {

	/** Percent / fixed discount on a selection. @return array|string */
	public static function discount( array $cfg, array $work ) {
		$elig = self::eligible( $cfg['selector'], $work );
		if ( empty( $elig ) ) {
			return 'no_match';
		}
		$value = Money::fromDecimalString( $cfg['value'] );
		if ( 'percent' === $cfg['kind'] ) {
			$lines = self::percentOf( $elig, $value );
		} else {
			$lines = Spread::proportional( self::rems( $elig ), $value->round2() );
		}
		return self::finish( $lines, $cfg['max_discount'], $work );
	}

	/** Quantity tiers on the TOTAL quantity of the matching lines. @return array|string */
	public static function qtyTiers( array $cfg, array $work ) {
		$elig = self::eligible( $cfg['selector'], $work );
		if ( empty( $elig ) ) {
			return 'no_match';
		}
		$qty = 0;
		foreach ( $elig as $row ) {
			$qty += $row['line']->qty;
		}
		$tier = null;
		foreach ( $cfg['tiers'] as $t ) {
			if ( (int) $t['min_qty'] <= $qty ) {
				$tier = $t; // Tiers are strictly increasing: the last one reached is the highest.
			}
		}
		if ( null === $tier ) {
			return 'below_min_tier';
		}
		$value = Money::fromDecimalString( $tier['value'] );
		if ( 'percent' === $cfg['kind'] ) {
			return self::finish( self::percentOf( $elig, $value ), '0', $work );
		}
		$lines = array();
		foreach ( $elig as $k => $row ) {
			$lines[ $k ] = Money::min( Util::times( $value->round2(), $row['line']->qty ), $row['rem'] );
		}
		return self::finish( $lines, '0', $work );
	}

	/** Cart tiers by subtotal, distinct items or total quantity. @return array|string */
	public static function cartTiers( array $cfg, array $work ) {
		if ( empty( $work ) ) {
			return 'no_match';
		}
		$key = RuleConfig::tierKey( $cfg['basis'] );
		$sub = Money::zero();
		$qty = 0;
		$ids = array();
		foreach ( $work as $row ) {
			$sub                           = $sub->add( $row['line']->line_total );
			$qty                          += $row['line']->qty;
			$ids[ $row['line']->product_id ] = true;
		}
		$tier = null;
		foreach ( $cfg['tiers'] as $t ) {
			if ( 'subtotal' === $cfg['basis'] ? $sub->compare( Money::fromDecimalString( $t[ $key ] ) ) >= 0 : ( 'items' === $cfg['basis'] ? count( $ids ) : $qty ) >= (int) $t[ $key ] ) {
				$tier = $t;
			}
		}
		if ( null === $tier ) {
			return 'below_min_tier';
		}
		$value = Money::fromDecimalString( $tier['value'] );
		$lines = 'percent' === $cfg['kind'] ? self::percentOf( $work, $value ) : Spread::proportional( self::rems( $work ), $value->round2() );
		return self::finish( $lines, $cfg['max_discount'], $work );
	}

	/**
	 * Buy X of set A, get Y of set B free / at a percent off. The Y cheapest eligible units of B are rewarded.
	 * One application: reserve the X MOST expensive unused units of A (the buy), then reward the Y CHEAPEST unused
	 * units of B. Repeat while both can be filled (max_applications = 0: no limit). Units are ordered by
	 * (price, cart order, unit number), so the result is deterministic. With A = B this is "the cheapest are free".
	 *
	 * @return array|string
	 */
	public static function bogo( array $cfg, array $work ) {
		$units = array();
		foreach ( $work as $k => $row ) {
			$inA = Selector::matches( $cfg['buy'], $row['line'] );
			$inB = Selector::matches( $cfg['get'], $row['line'] );
			if ( ! $inA && ! $inB ) {
				continue;
			}
			for ( $u = 0; $u < $row['line']->qty; $u++ ) {
				$units[] = array( 'k' => $k, 'p' => $row['line']->unit_price, 'a' => $inA, 'b' => $inB, 'o' => count( $units ), 'used' => false );
			}
		}
		usort(
			$units,
			static function ( $x, $y ) {
				return array( $x['p']->units(), $x['o'] ) <=> array( $y['p']->units(), $y['o'] );
			}
		);
		$idxA = array();
		$idxB = array();
		foreach ( $units as $i => $u ) {
			if ( $u['a'] ) {
				$idxA[] = $i;
			}
			if ( $u['b'] ) {
				$idxB[] = $i;
			}
		}
		$pct   = Money::fromDecimalString( $cfg['percent'] );
		$lines = array();
		$apps  = 0;
		$max   = (int) $cfg['max_applications'];
		while ( 0 === $max || $apps < $max ) {
			$buy = array();
			for ( $j = count( $idxA ) - 1; $j >= 0 && count( $buy ) < $cfg['buy_qty']; $j-- ) {
				if ( ! $units[ $idxA[ $j ] ]['used'] ) {
					$buy[] = $idxA[ $j ];
				}
			}
			if ( count( $buy ) < $cfg['buy_qty'] ) {
				break;
			}
			$get = array();
			foreach ( $idxB as $i ) {
				if ( count( $get ) >= $cfg['get_qty'] ) {
					break;
				}
				if ( ! $units[ $i ]['used'] && ! in_array( $i, $buy, true ) ) {
					$get[] = $i;
				}
			}
			if ( count( $get ) < $cfg['get_qty'] ) {
				break;
			}
			foreach ( $buy as $i ) {
				$units[ $i ]['used'] = true;
			}
			foreach ( $get as $i ) {
				$units[ $i ]['used'] = true;
				$d                   = 'free' === $cfg['reward'] ? $units[ $i ]['p'] : $units[ $i ]['p']->multiplyRounded( $pct, 100 );
				$k                   = $units[ $i ]['k'];
				$lines[ $k ]         = isset( $lines[ $k ] ) ? $lines[ $k ]->add( $d ) : $d;
			}
			++$apps;
		}
		if ( 0 === $apps ) {
			return 'bogo_not_met';
		}
		return self::finish( $lines, '0', $work );
	}

	/**
	 * Bundle at a fixed price, applied as many times as the cart allows. The CHEAPEST matching units are consumed
	 * (products mode: qty of each listed product per bundle; set mode: `count` units of the set per bundle). The
	 * discount is (value of the consumed units - bundle price x times); units left over are not discounted.
	 *
	 * @return array|string
	 */
	public static function bundle( array $cfg, array $work ) {
		$consumed = array(); // key => value of consumed units on that line.
		$value    = Money::zero();
		if ( 'products' === $cfg['mode'] ) {
			$pools = array();
			$times = null;
			foreach ( $cfg['products'] as $p ) {
				$pool = self::sortedUnits(
					$work,
					static function ( CartLine $l ) use ( $p ) {
						return $l->product_id === $p['product_id'] || ( $l->variation_id > 0 && $l->variation_id === $p['product_id'] );
					}
				);
				$n     = intdiv( count( $pool ), $p['qty'] );
				$times = null === $times ? $n : min( $times, $n );
				$pools[] = array( $pool, $p['qty'] );
			}
			// Pools can overlap (a parent id and one of its variation ids both listed): a unit is consumed at most once,
			// so lower the count of bundles until every pool can be filled from units not taken by an earlier pool.
			for ( $times = (int) $times; $times >= 1; $times-- ) {
				$taken = array();
				$picks = array();
				foreach ( $pools as $pq ) {
					$pick = array();
					foreach ( $pq[0] as $unit ) {
						if ( count( $pick ) >= $pq[1] * $times ) {
							break;
						}
						if ( ! isset( $taken[ $unit['id'] ] ) ) {
							$taken[ $unit['id'] ] = true;
							$pick[]               = $unit;
						}
					}
					if ( count( $pick ) < $pq[1] * $times ) {
						continue 2;
					}
					$picks[] = $pick;
				}
				break;
			}
			if ( $times < 1 ) {
				return 'bundle_incomplete';
			}
			foreach ( $picks as $pick ) {
				self::consume( $pick, count( $pick ), $consumed, $value );
			}
		} else {
			$pool  = self::sortedUnits(
				$work,
				static function ( CartLine $l ) use ( $cfg ) {
					return Selector::matches( $cfg['set'], $l );
				}
			);
			$times = intdiv( count( $pool ), max( 1, (int) $cfg['count'] ) );
			if ( $times < 1 ) {
				return 'bundle_incomplete';
			}
			self::consume( $pool, (int) $cfg['count'] * $times, $consumed, $value );
		}
		$discount = $value->sub( Util::times( Money::fromDecimalString( $cfg['price'] )->round2(), $times ) );
		if ( ! $discount->isPositive() ) {
			return 'bundle_not_cheaper';
		}
		$weights = array();
		foreach ( $consumed as $k => $v ) {
			$weights[ $k ] = Money::min( $v, $work[ $k ]['rem'] );
		}
		return self::finish( Spread::proportional( $weights, $discount ), '0', $work );
	}

	/* ---------------- helpers ---------------- */

	/** @return array The rows of $work the selector matches. */
	private static function eligible( array $sel, array $work ): array {
		$out = array();
		foreach ( $work as $k => $row ) {
			if ( $row['rem']->isPositive() && Selector::matches( $sel, $row['line'] ) ) {
				$out[ $k ] = $row;
			}
		}
		return $out;
	}

	/** @return array<string,Money> */
	private static function rems( array $rows ): array {
		$o = array();
		foreach ( $rows as $k => $row ) {
			$o[ $k ] = $row['rem'];
		}
		return $o;
	}

	/** @return array<string,Money> percent of each row's remaining amount, half-up to cents. */
	private static function percentOf( array $rows, Money $pct ): array {
		$o = array();
		foreach ( $rows as $k => $row ) {
			$o[ $k ] = $row['rem']->multiplyRounded( $pct, 100 );
		}
		return $o;
	}

	/**
	 * @param callable $match fn(CartLine): bool
	 * @return array[] Units (k, p) ascending by (price, cart order).
	 */
	private static function sortedUnits( array $work, callable $match ): array {
		$units = array();
		foreach ( $work as $k => $row ) {
			if ( ! $match( $row['line'] ) ) {
				continue;
			}
			for ( $u = 0; $u < $row['line']->qty; $u++ ) {
				$units[] = array( 'k' => $k, 'p' => $row['line']->unit_price, 'o' => count( $units ), 'id' => $k . '#' . $u );
			}
		}
		usort(
			$units,
			static function ( $x, $y ) {
				return array( $x['p']->units(), $x['o'] ) <=> array( $y['p']->units(), $y['o'] );
			}
		);
		return $units;
	}

	/** Take the first $n units (cheapest) of a sorted pool. */
	private static function consume( array $pool, int $n, array &$consumed, Money &$value ): void {
		for ( $i = 0; $i < $n; $i++ ) {
			$k              = $pool[ $i ]['k'];
			$consumed[ $k ] = isset( $consumed[ $k ] ) ? $consumed[ $k ]->add( $pool[ $i ]['p'] ) : $pool[ $i ]['p'];
			$value          = $value->add( $pool[ $i ]['p'] );
		}
	}

	/**
	 * Cap every line at its remaining amount, apply the optional rule cap (proportionally), drop empty lines.
	 *
	 * @param array<string,Money> $lines
	 * @return array|string
	 */
	private static function finish( array $lines, string $maxDiscount, array $work ) {
		$out = array();
		$sum = Money::zero();
		foreach ( $lines as $k => $m ) {
			// Whole cents only: a remaining amount with sub-cent digits is capped at its cents (never rounded up).
			$m = Money::min( $m->round2(), $work[ $k ]['rem']->floor2() );
			if ( $m->isPositive() ) {
				$out[ $k ] = $m;
				$sum       = $sum->add( $m );
			}
		}
		$max = Money::fromDecimalString( $maxDiscount );
		if ( $max->isPositive() && $sum->compare( $max ) > 0 ) {
			$max = $max->floor2(); // A cap is never exceeded by rounding up.
			$out = array_filter( Spread::proportional( $out, $max ), static function ( Money $m ) {
				return $m->isPositive();
			} );
		}
		return empty( $out ) ? 'zero_discount' : $out;
	}
}
