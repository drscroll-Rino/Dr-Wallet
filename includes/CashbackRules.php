<?php
/**
 * Cashback rules for chosen products / categories (feature `cashback_rules`). Pure.
 *
 * A rule: name, enabled, products (product or variation ids), categories (a product in a sub-category matches its parent
 * category: the caller passes every ancestor), kind percent|fixed, value (percent of the line, or a fixed amount PER
 * UNIT), max (cap of the rule on one order, 0 = none), days (life from the order date, 0 = none) and until (last day the
 * cashback can be used, site date Y-m-d, '' = none). Both limits apply: the cashback ends at the EARLIER of the two.
 *
 * Filters (all optional, all must pass, like the filters of a code): `rules` holds the code filters of
 * Codes\CodeRules - products / categories / groups to include or exclude, minimum and maximum amount and items (on the
 * matching products or the whole order: target), the customer's order (first, returning, Nth, listed numbers) and chosen
 * customers. `per_customer` caps how many orders of one customer earn the rule (0 = no cap); `period` + `period_uses`
 * cap the orders of everybody per day / week / month. The older `products` / `categories` fields still narrow it too.
 * kind: percent of the line, `fixed` per unit, or `fixed_order` (one amount for the order, shared by its matching lines).
 *
 * On one order each line gets the rule that pays the MOST for it (ties: the older rule). Lines no rule matches stay with
 * the general cashback of Settings (never both).
 *
 * @package DrWallet
 */

namespace DrWallet;

final class CashbackRules {

	const OPTION = 'dr_wallet_cashback_rules';
	const KINDS  = array( 'percent', 'fixed', 'fixed_order' );
	/** The code filters a cashback rule uses (the rest of CodeRules is for codes only). */
	const FILTERS = array( 'target', 'apply_to', 'mode', 'ids', 'variations', 'groups', 'min_amount', 'max_amount', 'min_items', 'max_items', 'order_rule', 'nth', 'ordinals', 'customers' );
	const MAX_RULES = 200;

	/** At least one enabled rule: the Cashback tab's rules are in use. */
	public static function active(): bool {
		foreach ( self::all() as $r ) {
			if ( $r['enabled'] ) {
				return true;
			}
		}
		return false;
	}

	/** @return array[] The saved rules, normalised. */
	public static function all(): array {
		$v   = function_exists( 'get_option' ) ? get_option( self::OPTION, array() ) : array();
		$out = array();
		foreach ( is_array( $v ) ? $v : array() as $r ) {
			$n = self::normalize( $r );
			if ( $n['id'] > 0 ) {
				$out[] = $n;
			}
		}
		return $out;
	}

	/** @return array Rule with every key and safe values. */
	public static function normalize( $raw ): array {
		$raw = is_array( $raw ) ? $raw : array();
		$get = static function ( string $k, $d ) use ( $raw ) {
			return array_key_exists( $k, $raw ) ? $raw[ $k ] : $d;
		};
		return array(
			'id'         => max( 0, (int) $get( 'id', 0 ) ),
			'name'       => self::text( $get( 'name', '' ), 100 ),
			'enabled'    => self::flag( $get( 'enabled', true ) ),
			'products'   => self::ints( $get( 'products', array() ) ),
			'categories' => self::ints( $get( 'categories', array() ) ),
			'kind'       => in_array( $get( 'kind', 'percent' ), self::KINDS, true ) ? $get( 'kind', 'percent' ) : 'percent',
			'value'      => self::amount( $get( 'value', '0' ) ),
			'max'        => self::amount( $get( 'max', '0' ) ),
			'days'       => max( 0, min( 3650, (int) $get( 'days', 0 ) ) ),
			'until'      => self::date( $get( 'until', '' ) ),
			'rules'      => self::filters( $get( 'rules', array() ) ),
			'per_customer' => max( 0, min( 1000000, (int) $get( 'per_customer', 0 ) ) ),
			'period'     => in_array( $get( 'period', '' ), Codes\CodePeriod::PERIODS, true ) ? $get( 'period', '' ) : '',
			'period_uses' => max( 0, min( 1000000, (int) $get( 'period_uses', 0 ) ) ),
		);
	}

	/** The code filters of a rule, normalised (only the keys a cashback rule uses). */
	public static function filters( $raw ): array {
		$all = Codes\CodeRules::normalize( is_array( $raw ) ? $raw : array() );
		return array_intersect_key( $all, array_flip( self::FILTERS ) );
	}

	/**
	 * Check a rule from the form or the connector. Messages are English literals (translated by the screen).
	 *
	 * @param string $today Site date Y-m-d.
	 * @return array{rule:array,errors:string[]}
	 */
	public static function validate( array $in, string $today ): array {
		$r = self::normalize( $in );
		$e = array();
		if ( '' === $r['name'] ) {
			$e[] = 'Give the cashback rule a name.';
		}
		foreach ( Codes\CodeRules::validate( 'cart_discount', Codes\CodeRules::normalize( $r['rules'] ) ) as $m ) {
			$e[] = $m; // The same checks as the filters of a code.
		}
		// A typed filter value that is not understood must not silently turn the filter off.
		$f = isset( $in['rules'] ) && is_array( $in['rules'] ) ? $in['rules'] : array();
		foreach ( array( 'min_amount', 'max_amount' ) as $k ) {
			if ( isset( $f[ $k ] ) && is_scalar( $f[ $k ] ) && '' !== trim( (string) $f[ $k ] ) && null === self::money( (string) $f[ $k ] ) ) {
				$e[] = 'Amounts must be numbers with at most 2 decimals.';
			}
		}
		$counts = array( $in['per_customer'] ?? '', $in['period_uses'] ?? '', $f['min_items'] ?? '', $f['max_items'] ?? '', $f['nth'] ?? '' );
		foreach ( $counts as $c ) {
			if ( is_scalar( $c ) && '' !== trim( (string) $c ) && ! ctype_digit( trim( (string) $c ) ) ) {
				$e[] = 'Counts must be whole numbers (0 or more).';
				break;
			}
		}
		if ( isset( $in['period'] ) && '' !== (string) $in['period'] && '' === $r['period'] ) {
			$e[] = 'Choose a day, a week or a month.';
		}
		if ( '' !== $r['period'] && $r['period_uses'] < 1 ) {
			$e[] = 'Enter how many orders the rule gives cashback to in each period (1 or more).';
		}
		$value = Money::fromDecimalString( $r['value'] );
		if ( ! $value->isPositive() ) {
			$e[] = 'Enter a cashback value greater than 0.';
		} elseif ( 'percent' === $r['kind'] && $value->compare( Money::fromUnits( 100 * Money::UNIT ) ) > 0 ) {
			$e[] = 'A percentage cannot exceed 100.';
		}
		$days = isset( $in['days'] ) ? trim( (string) $in['days'] ) : '0';
		if ( '' !== $days && ( ! ctype_digit( $days ) || (int) $days > 3650 ) ) {
			$e[] = 'Days must be a whole number from 0 to 3650.';
		}
		$until = isset( $in['until'] ) ? trim( (string) $in['until'] ) : '';
		if ( '' !== $until && '' === $r['until'] ) {
			$e[] = 'Enter a valid last day (YYYY-MM-DD).';
		} elseif ( '' !== $r['until'] && strcmp( $r['until'], $today ) < 0 ) {
			$e[] = 'The last day cannot be in the past.';
		}
		foreach ( array( 'value', 'max' ) as $k ) {
			if ( isset( $in[ $k ] ) && '' !== trim( (string) $in[ $k ] ) && null === self::money( (string) $in[ $k ] ) ) {
				$e[] = 'Amounts must be numbers with at most 2 decimals.';
				break;
			}
		}
		return array( 'rule' => $r, 'errors' => array_values( array_unique( $e ) ) );
	}

	/**
	 * Does the rule cover this line (its older products / categories fields, then its code filters)?
	 *
	 * @param int[] $categoryIds The product's categories and all their ancestors.
	 */
	public static function matches( array $rule, int $productId, int $variationId, array $categoryIds ): bool {
		if ( ! empty( $rule['products'] ) || ! empty( $rule['categories'] ) ) {
			$hit = in_array( $productId, $rule['products'], true ) || ( $variationId > 0 && in_array( $variationId, $rule['products'], true ) )
				|| ! empty( array_intersect( array_map( 'intval', $categoryIds ), $rule['categories'] ) );
			if ( ! $hit ) {
				return false;
			}
		}
		$f = isset( $rule['rules'] ) && is_array( $rule['rules'] ) ? Codes\CodeRules::normalize( $rule['rules'] ) : null;
		return null === $f || Codes\DiscountMath::lineMatches( $f, array( 'product_id' => $productId, 'variation_id' => $variationId, 'category_ids' => $categoryIds ) );
	}

	/**
	 * The lines of an order a rule applies to, or null when the order does not pass the rule's filters.
	 *
	 * @param array[] $lines As plan().
	 * @param array   $ctx   completed_orders (the customer's paid orders before this one), user_id, blocked (rule ids
	 *                       whose per-customer or per-period cap is reached).
	 * @return int[]|null Keys of $lines.
	 */
	public static function eligibleLines( array $rule, array $lines, array $ctx ): ?array {
		if ( empty( $rule['enabled'] ) || in_array( (int) $rule['id'], array_map( 'intval', (array) ( $ctx['blocked'] ?? array() ) ), true ) ) {
			return null;
		}
		$f = Codes\CodeRules::normalize( isset( $rule['rules'] ) && is_array( $rule['rules'] ) ? $rule['rules'] : array() );
		if ( ! empty( $f['customers'] ) && ! in_array( (int) ( $ctx['user_id'] ?? 0 ), $f['customers'], true ) ) {
			return null;
		}
		if ( null !== Codes\DiscountMath::orderRule( $f, $ctx ) ) {
			return null;
		}
		$keys  = array();
		$sum   = Money::zero();
		$items = 0;
		foreach ( $lines as $k => $l ) {
			$total = Money::fromNumeric( (string) $l['total'] );
			if ( ! $total->isPositive() || (int) $l['qty'] <= 0 ) {
				continue;
			}
			$in = self::matches( $rule, (int) $l['product_id'], (int) $l['variation_id'], (array) $l['category_ids'] );
			if ( $in ) {
				$keys[] = $k;
			}
			if ( $in || 'product' !== $f['target'] ) { // Minimum / maximum on the matching products, or the whole order.
				$sum    = $sum->add( $total );
				$items += (int) $l['qty'];
			}
		}
		if ( empty( $keys ) ) {
			return null;
		}
		$min = Money::fromDecimalString( $f['min_amount'] );
		$max = Money::fromDecimalString( $f['max_amount'] );
		if ( ( $min->isPositive() && $sum->compare( $min ) < 0 ) || ( $max->isPositive() && $sum->compare( $max ) > 0 )
			|| ( $f['min_items'] > 0 && $items < $f['min_items'] ) || ( $f['max_items'] > 0 && $items > $f['max_items'] ) ) {
			return null;
		}
		return $keys;
	}

	/**
	 * Cashback of one order.
	 *
	 * @param array[] $lines   product_id, variation_id, category_ids (with ancestors), qty, total (line total, decimal string).
	 * @param array[] $rules   Normalised rules (disabled ones are skipped).
	 * @param array   $general type, value, max of Settings, and on (bool: the general cashback is switched on).
	 * @param string  $paid    What the customer paid outside the wallet (the order total; 0 when the wallet paid it all).
	 * @param string  $gross   What the order cost before the wallet part (paid + the wallet's partial payment).
	 * @param array   $ctx     See eligibleLines().
	 * @return array{rules:array<int,Money>,general:Money,covered:Money}
	 */
	public static function plan( array $lines, array $rules, array $general, string $paid, string $gross, array $ctx = array() ): array {
		$paidM  = Money::fromNumeric( $paid );
		$grossM = Money::fromNumeric( $gross );
		$out    = array( 'rules' => array(), 'general' => Money::zero(), 'covered' => Money::zero() );
		if ( ! $paidM->isPositive() || ! $grossM->isPositive() ) {
			return $out;
		}
		$lines  = array_values( $lines );
		$factor = $paidM->compare( $grossM ) >= 0 ? Money::fromUnits( Money::UNIT ) : Money::fromDecimalString( sprintf( '%.8F', $paidM->units() / max( 1, $grossM->units() ) ) );
		$bases  = array();
		foreach ( $lines as $k => $l ) {
			$total       = Money::fromNumeric( (string) $l['total'] );
			$bases[ $k ] = $total->isPositive() && (int) $l['qty'] > 0 ? self::share( $total, $paidM, $grossM ) : null; // Only what was paid outside the wallet (and after discounts) earns cashback.
		}
		$hundred = Money::fromUnits( 100 * Money::UNIT );
		// What each rule would pay on each of its lines (to choose the best rule per line; its own cap counts).
		$offer = array();
		foreach ( $rules as $r ) {
			$keys = self::eligibleLines( $r, $lines, $ctx );
			if ( null === $keys ) {
				continue;
			}
			$v       = Money::fromDecimalString( $r['value'] );
			$max     = Money::fromDecimalString( $r['max'] );
			$ruleSum = Money::zero();
			foreach ( $keys as $k ) {
				$ruleSum = $ruleSum->add( $bases[ $k ] );
			}
			foreach ( $keys as $k ) {
				$base = $bases[ $k ];
				if ( 'percent' === $r['kind'] ) {
					$a = $base->multiplyRounded( $v, 100 );
				} elseif ( 'fixed_order' === $r['kind'] ) { // One amount for the order, compared by each line's share.
					$a = $ruleSum->isPositive() ? Money::min( $v->multiplyRounded( $factor, 1 )->multiplyRounded( Money::fromDecimalString( sprintf( '%.8F', $base->units() / $ruleSum->units() ) ), 1 ), $base ) : Money::zero();
				} else {
					$a = Money::min( $v->multiplyRounded( Money::fromDecimalString( (string) (int) $lines[ $k ]['qty'] ), 1 )->multiplyRounded( $factor, 1 ), $base );
				}
				if ( $max->isPositive() ) {
					$a = Money::min( $a, $max );
				}
				$offer[ $k ][] = array( $r, $a );
			}
		}
		$won     = array(); // rule id => line keys it pays.
		$covered = Money::zero();
		$open    = 0; // Product lines no rule covers.
		foreach ( $lines as $k => $l ) {
			if ( null === $bases[ $k ] ) {
				continue;
			}
			$best       = null;
			$bestAmount = Money::zero();
			foreach ( $offer[ $k ] ?? array() as $o ) {
				list( $r, $a ) = $o;
				if ( null === $best || $a->compare( $bestAmount ) > 0 || ( 0 === $a->compare( $bestAmount ) && (int) $r['id'] < (int) $best['id'] ) ) {
					$best       = $r;
					$bestAmount = $a;
				}
			}
			if ( null === $best ) {
				++$open;
				continue;
			}
			$covered                       = $covered->add( $bases[ $k ] );
			$won[ (int) $best['id'] ][]    = $k;
		}
		// Each rule's amount, rounded once for all its lines.
		$byRule = array();
		$left   = $paidM; // Never more than what was paid.
		foreach ( $rules as $r ) {
			$id = (int) $r['id'];
			if ( empty( $won[ $id ] ) ) {
				continue;
			}
			$sum = Money::zero();
			$qty = 0;
			foreach ( $won[ $id ] as $k ) {
				$sum  = $sum->add( $bases[ $k ] );
				$qty += (int) $lines[ $k ]['qty'];
			}
			$v = Money::fromDecimalString( $r['value'] );
			if ( 'percent' === $r['kind'] ) {
				$a = $sum->multiplyRounded( $v, 100 );
			} elseif ( 'fixed_order' === $r['kind'] ) {
				$a = Money::min( $v->multiplyRounded( $factor, 1 ), $sum );
			} else {
				$a = Money::min( $v->multiplyRounded( Money::fromDecimalString( (string) $qty ), 1 )->multiplyRounded( $factor, 1 ), $sum );
			}
			$max = Money::fromDecimalString( $r['max'] );
			$a   = $max->isPositive() ? Money::min( $a, $max ) : $a;
			$a   = Money::min( $a->round2(), $left );
			if ( $a->isPositive() ) {
				$out['rules'][ $id ] = $a;
				$left               = $left->sub( $a );
				$byRule[ $id ]      = $a;
			}
		}
		$out['covered'] = $covered;
		// A flat general cashback is per order: it is not paid again on shipping / tax alone when every product has a rule.
		if ( ! empty( $general['on'] ) && ( 'fixed' !== (string) $general['type'] || $open > 0 || empty( $byRule ) ) ) {
			$rest = $paidM->sub( Money::min( $covered, $paidM ) ); // Shipping, tax and the lines no rule covers.
			if ( $rest->isPositive() ) {
				$out['general'] = Cashback::compute( $rest, (string) $general['type'], (string) $general['value'], (string) $general['max'] );
			}
		}
		return $out;
	}

	/**
	 * When the cashback stops working: the EARLIER of "days after the order" and "the end of the last day".
	 *
	 * @param string      $orderUtc  Order date, UTC Y-m-d H:i:s.
	 * @param string|null $untilUtc  End of the last day in UTC (the caller converts the site date), null = none.
	 * @return string|null UTC Y-m-d H:i:s, null = open.
	 */
	public static function expiresAt( string $orderUtc, int $days, ?string $untilUtc ): ?string {
		$a = $days > 0 ? gmdate( 'Y-m-d H:i:s', strtotime( $orderUtc . ' UTC' ) + $days * 86400 ) : null;
		if ( null === $a ) {
			return $untilUtc;
		}
		if ( null === $untilUtc ) {
			return $a;
		}
		return strcmp( $a, $untilUtc ) <= 0 ? $a : $untilUtc;
	}

	private static function share( Money $line, Money $paid, Money $gross ): Money {
		if ( $paid->compare( $gross ) >= 0 ) {
			return $line;
		}
		// line * paid / gross. The ratio (0..1) is taken to 8 decimals; Money rounds the product to 2 below.
		$ratio = Money::fromDecimalString( sprintf( '%.8F', $paid->units() / max( 1, $gross->units() ) ) );
		return $line->multiplyRounded( $ratio, 1 );
	}

	private static function flag( $v ): bool {
		if ( is_bool( $v ) ) {
			return $v;
		}
		return is_scalar( $v ) && in_array( strtolower( (string) $v ), array( '1', 'true', 'yes', 'on' ), true );
	}

	/** @return int[] */
	private static function ints( $v ): array {
		$out = array();
		foreach ( is_array( $v ) ? $v : array() as $x ) {
			if ( is_numeric( $x ) && (int) $x > 0 ) {
				$out[ (int) $x ] = (int) $x;
			}
		}
		return array_values( $out );
	}

	private static function money( string $v ): ?Money {
		$v = trim( $v );
		if ( ! preg_match( '/^\d{1,8}(\.\d{1,2})?$/D', $v ) ) {
			return null;
		}
		return Money::fromDecimalString( $v );
	}

	private static function amount( $v ): string {
		$m = is_scalar( $v ) ? self::money( (string) $v ) : null;
		return null === $m ? '0' : $m->toDecimalString( 2 );
	}

	private static function date( $v ): string {
		$v = is_string( $v ) ? trim( $v ) : '';
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $v, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return '';
		}
		return $v;
	}

	private static function text( $v, int $max ): string {
		$v = is_string( $v ) ? trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $v ) ) : '';
		return function_exists( 'mb_substr' ) ? mb_substr( $v, 0, $max, 'UTF-8' ) : substr( $v, 0, $max );
	}
}
