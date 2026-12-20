<?php
/**
 * Normalisation and validation of the per-code `rules` JSON. Pure.
 *
 * Keys (all optional): batch_expiry_days, usage_limit_per_user, target (cart|product),
 * apply_to (all|categories|products|groups), mode (include|exclude), ids (int[] ; group names for `groups`; for
 * `products` the whole products), variations (parent id => variation ids, `products` only: the product restricted to
 * those variations), groups (name => canonical ProductScope {categories, products, variations}; codes made before
 * stored name => product ids, read as {"products":[ids]}), min_amount, max_amount, min_items, max_items,
 * order_rule (any|nth_order|specific_orders|returning), nth, ordinals, product_id + variation_id (gift cards; variation_id 0 = plain
 * product, and codes made before it existed have none), app_only (bool: redeemable only through the mobile app API,
 * never on the website), customers (int[]: only these customers may use the code; empty = anyone).
 *
 * @package DrWallet
 */

namespace DrWallet\Codes;

use DrWallet\Converter;
use DrWallet\Money;
use DrWallet\ProductScope;

final class CodeRules {

	const TYPES       = array( 'wallet_credit', 'cart_discount', 'gift_card_game' );
	const STATUSES    = array( 'active', 'disabled', 'used_up' );
	const KINDS       = array( 'percent', 'fixed' );
	const TARGETS     = array( 'cart', 'product' );
	const APPLY_TO    = array( 'all', 'categories', 'products', 'groups' );
	const MODES       = array( 'include', 'exclude' );
	const ORDER_RULES = array( 'any', 'nth_order', 'specific_orders', 'returning' ); // returning: not the customer's first order.

	/** @return array Fully populated rules (unknown keys dropped, bad values replaced by safe defaults). */
	public static function normalize( $raw ): array {
		if ( is_string( $raw ) ) {
			$raw = json_decode( $raw, true );
		}
		$raw = is_array( $raw ) ? $raw : array();
		$get = static function ( $k, $d = null ) use ( $raw ) {
			return array_key_exists( $k, $raw ) ? $raw[ $k ] : $d;
		};

		$applyTo = (string) $get( 'apply_to', 'all' );
		$groups  = ProductScope::groupDefs( $get( 'groups', array() ) );
		$vars    = array();
		if ( 'groups' === $applyTo ) {
			$ids = ProductScope::parse( array( 'groups' => (array) $get( 'ids', array() ) ) )['groups'];
		} elseif ( 'products' === $applyTo ) {
			$s    = ProductScope::parse( array( 'products' => self::ints( $get( 'ids', array() ) ), 'variations' => $get( 'variations', array() ) ) );
			$ids  = $s['products'];
			$vars = $s['variations'];
		} else {
			$ids = self::ints( $get( 'ids', array() ) );
		}

		return array(
			'batch_expiry_days'    => max( 0, (int) $get( 'batch_expiry_days', 0 ) ),
			'usage_limit_per_user' => max( 0, (int) $get( 'usage_limit_per_user', 0 ) ),
			'target'               => in_array( $get( 'target' ), self::TARGETS, true ) ? $get( 'target' ) : 'cart',
			'apply_to'             => in_array( $applyTo, self::APPLY_TO, true ) ? $applyTo : 'all',
			'mode'                 => in_array( $get( 'mode' ), self::MODES, true ) ? $get( 'mode' ) : 'include',
			'ids'                  => $ids,
			'variations'           => $vars,
			'groups'               => $groups,
			'min_amount'           => self::amount( $get( 'min_amount', '0' ) ),
			'max_amount'           => self::amount( $get( 'max_amount', '0' ) ),
			'min_items'            => max( 0, (int) $get( 'min_items', 0 ) ),
			'max_items'            => max( 0, (int) $get( 'max_items', 0 ) ),
			'order_rule'           => in_array( $get( 'order_rule' ), self::ORDER_RULES, true ) ? $get( 'order_rule' ) : 'any',
			'nth'                  => max( 0, (int) $get( 'nth', 0 ) ),
			'ordinals'             => self::ints( $get( 'ordinals', array() ) ),
			'product_id'           => max( 0, (int) $get( 'product_id', 0 ) ),
			'variation_id'         => max( 0, (int) $get( 'variation_id', 0 ) ),
			// A gift code bought by a customer: the order it was paid by (that order already took the stock).
			'paid_by_order'        => max( 0, (int) $get( 'paid_by_order', 0 ) ),
			'app_only'            => self::flag( $get( 'app_only', false ) ),
			'customers'            => CodeCustomers::ids( $get( 'customers', array() ) ),
			// Uses per period, the whole code together (feature `code_period_limit`): '' = no period limit.
			'period'               => in_array( $get( 'period', '' ), CodePeriod::PERIODS, true ) ? $get( 'period', '' ) : '',
			'period_uses'          => max( 0, min( 1000000, (int) $get( 'period_uses', 0 ) ) ),
			// Cashback given by a discount code on the order (feature `code_cashback`): '' = none.
			'cashback_kind'        => in_array( $get( 'cashback_kind', '' ), self::KINDS, true ) ? $get( 'cashback_kind', '' ) : '',
			'cashback_value'       => self::amount( $get( 'cashback_value', '0' ) ),
			'cashback_max'         => self::amount( $get( 'cashback_max', '0' ) ),
			'cashback_days'        => max( 0, min( 3650, (int) $get( 'cashback_days', 0 ) ) ),
			'cashback_until'       => self::day( $get( 'cashback_until', '' ) ),
		);
	}

	/** True when a discount code also gives cashback on the order. */
	public static function hasCashback( array $rules ): bool {
		return isset( $rules['cashback_kind'] ) && in_array( $rules['cashback_kind'], self::KINDS, true )
			&& Money::fromDecimalString( (string) ( isset( $rules['cashback_value'] ) ? $rules['cashback_value'] : '0' ) )->isPositive();
	}

	/** Y-m-d or ''. */
	private static function day( $v ): string {
		$v = is_string( $v ) ? trim( $v ) : '';
		return preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $v, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? $v : '';
	}

	/** true for true, 1, '1', 'on', 'true' (form checkbox or stored JSON); anything else is false. */
	public static function flag( $v ): bool {
		if ( is_bool( $v ) ) {
			return $v;
		}
		return is_scalar( $v ) && in_array( strtolower( (string) $v ), array( '1', 'on', 'true' ), true );
	}

	/**
	 * Cross-field validation for the admin form. Messages are English literals (translated by the screen).
	 *
	 * @param array $rules Normalised rules.
	 * @return string[]
	 */
	public static function validate( string $type, array $rules ): array {
		$e = array();
		if ( '' !== $rules['period'] && $rules['period_uses'] < 1 ) {
			$e[] = 'Enter how many uses the code allows in each period (1 or more).';
		}
		if ( 'gift_card_game' === $type && $rules['product_id'] <= 0 ) {
			$e[] = 'A gift card needs a product.';
		}
		if ( 'cart_discount' === $type ) {
			if ( 'groups' === $rules['apply_to'] ) {
				if ( empty( $rules['ids'] ) || empty( $rules['groups'] ) ) {
					$e[] = 'Choose product groups and define them.';
				}
				foreach ( $rules['ids'] as $name ) {
					if ( ! isset( $rules['groups'][ $name ] ) ) {
						$e[] = 'Choose product groups and define them.';
						break;
					}
				}
			} elseif ( 'all' !== $rules['apply_to'] && empty( $rules['ids'] ) && empty( $rules['variations'] ) ) {
				$e[] = 'List at least one ID for the chosen restriction.';
			}
			if ( 'nth_order' === $rules['order_rule'] && $rules['nth'] < 1 ) {
				$e[] = 'Enter the order number (1 or more).';
			}
			if ( 'specific_orders' === $rules['order_rule'] && empty( $rules['ordinals'] ) ) {
				$e[] = 'Enter at least one order number.';
			}
			$min = Money::fromDecimalString( $rules['min_amount'] );
			$max = Money::fromDecimalString( $rules['max_amount'] );
			if ( $max->isPositive() && $min->compare( $max ) > 0 ) {
				$e[] = 'The minimum amount cannot exceed the maximum.';
			}
			if ( $rules['max_items'] > 0 && $rules['min_items'] > $rules['max_items'] ) {
				$e[] = 'The minimum items cannot exceed the maximum.';
			}
			if ( '' !== $rules['cashback_kind'] ) {
				$cb = Money::fromDecimalString( $rules['cashback_value'] );
				if ( ! $cb->isPositive() ) {
					$e[] = 'Enter a cashback value greater than 0.';
				} elseif ( 'percent' === $rules['cashback_kind'] && $cb->compare( Money::fromUnits( 100 * Money::UNIT ) ) > 0 ) {
					$e[] = 'A percentage cannot exceed 100.';
				}
			}
		}
		return array_values( array_unique( $e ) );
	}

	/**
	 * The code's restriction as a canonical ProductScope (null for `all`).
	 *
	 * @param array $rules Normalised rules.
	 */
	public static function scope( array $rules ): ?array {
		$s = ProductScope::none();
		switch ( $rules['apply_to'] ) {
			case 'categories':
				$s['categories'] = $rules['ids'];
				return $s;
			case 'products':
				$s['products']   = $rules['ids'];
				$s['variations'] = isset( $rules['variations'] ) ? $rules['variations'] : array();
				return $s;
			case 'groups':
				$s['groups'] = array_map( 'strval', $rules['ids'] );
				return $s;
		}
		return null;
	}

	/**
	 * Groups a line belongs to, by name (same matching as everywhere: variation, parent listed whole, or category).
	 *
	 * @param int[] $categoryIds The product's categories.
	 * @return string[]
	 */
	public static function groupsForProduct( array $rules, int $productId, int $variationId = 0, array $categoryIds = array() ): array {
		$out = array();
		foreach ( ProductScope::groupDefs( $rules['groups'] ) as $name => $def ) {
			if ( ProductScope::matches( $def, $productId, $variationId, $categoryIds ) ) {
				$out[] = (string) $name;
			}
		}
		return $out;
	}

	/** min/max amounts are stored in the code currency; convert them to the cart currency (half-up, 2 decimals). */
	public static function toCartCurrency( array $rules, Converter $converter, string $from, string $to ): array {
		foreach ( array( 'min_amount', 'max_amount' ) as $k ) {
			$m = Money::fromDecimalString( $rules[ $k ] );
			if ( $m->isPositive() ) {
				$rules[ $k ] = $converter->convert( $m, $from, $to )->toDecimalString( 8 );
			}
		}
		return $rules;
	}

	/**
	 * "vip: 1, 2, 3" per line -> array('vip' => array(1,2,3)). Lines without a name or any valid id are dropped.
	 *
	 * @return array<string,int[]>
	 */
	public static function parseGroups( string $text ): array {
		$out = array();
		foreach ( preg_split( '/\R/', $text ) as $line ) {
			$parts = explode( ':', $line, 2 );
			if ( 2 !== count( $parts ) ) {
				continue;
			}
			$name = trim( $parts[0] );
			$ids  = self::ints( preg_split( '/[\s,;]+/', $parts[1], -1, PREG_SPLIT_NO_EMPTY ) );
			if ( '' !== $name && ! empty( $ids ) ) {
				$out[ function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 60, 'UTF-8' ) : substr( $name, 0, 60 ) ] = $ids;
			}
		}
		return $out;
	}

	/** @return string[] Comma/space separated tokens. */
	public static function parseList( string $text ): array {
		return array_values( array_unique( preg_split( '/[\s,;]+/', $text, -1, PREG_SPLIT_NO_EMPTY ) ) );
	}

	/** @return int[] positive, unique, ordered. */
	private static function ints( $v ): array {
		$out = array();
		foreach ( (array) $v as $x ) {
			if ( is_numeric( $x ) && (int) $x > 0 ) {
				$out[ (int) $x ] = (int) $x;
			}
		}
		return array_values( $out );
	}

	/** Non-negative decimal string, '0' when invalid. */
	private static function amount( $v ): string {
		try {
			$m = Money::fromNumeric( (string) $v );
		} catch ( \InvalidArgumentException $e ) {
			return '0';
		}
		return $m->isNegative() ? '0' : $m->toDecimalString( 8 );
	}
}
