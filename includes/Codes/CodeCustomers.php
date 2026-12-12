<?php
/**
 * Codes for chosen customers (feature `codes_customers`). Pure (no WordPress).
 *
 * Two ways, chosen on "Create codes":
 *  - `shared`: ONE code that only the listed customers can use (rules.customers). Each of them can use it up to
 *    "Uses per customer"; "Max uses" still caps the total.
 *  - `each`:   one SEPARATE code per listed customer, created together; every code is locked to its customer
 *    (locked_user_id), so nobody else can use it.
 * The list is checked wherever a code is used (CodeValidity::reason): Redeem Code, the cart / checkout and the API.
 *
 * @package DrWallet
 */

namespace DrWallet\Codes;

final class CodeCustomers {

	const MODES = array( 'none', 'shared', 'each' );

	/** Most customers on one list (a shared code) or in one go (a code each). */
	const MAX = 500;

	/**
	 * Read the form choice.
	 *
	 * @param string       $mode      none|shared|each (anything else = none).
	 * @param mixed        $rawIds    Posted customer ids (array of numbers).
	 * @param string       $lockUser  The "Lock to customer" field (must be empty when a list is used).
	 * @param callable     $exists    fn(int $userId): bool.
	 * @return array{mode:string,ids:int[],errors:string[]} Errors are English literals (translated by the screen).
	 */
	public static function parse( string $mode, $rawIds, string $lockUser, callable $exists ): array {
		$mode = in_array( $mode, self::MODES, true ) ? $mode : 'none';
		if ( 'none' === $mode ) {
			return array( 'mode' => 'none', 'ids' => array(), 'errors' => array() );
		}
		$ids    = self::ids( $rawIds );
		$errors = array();
		if ( empty( $ids ) ) {
			$errors[] = 'Choose at least one customer.';
		} elseif ( count( $ids ) > self::MAX ) {
			$errors[] = 'Choose at most 500 customers.';
		} else {
			foreach ( $ids as $id ) {
				if ( ! $exists( $id ) ) {
					$errors[] = 'Choose an existing customer.';
					break;
				}
			}
		}
		if ( '' !== trim( $lockUser ) ) {
			$errors[] = 'Use either "Lock to customer" or the customer list, not both.';
		}
		return array( 'mode' => $mode, 'ids' => $ids, 'errors' => $errors );
	}

	/**
	 * Customers a code is limited to by its list (rules.customers); empty = no list.
	 *
	 * @param array $code Code row (rules decoded, or a JSON string).
	 * @return int[]
	 */
	public static function of( array $code ): array {
		$rules = isset( $code['rules'] ) ? $code['rules'] : array();
		if ( is_string( $rules ) ) {
			$rules = json_decode( $rules, true );
		}
		return is_array( $rules ) && isset( $rules['customers'] ) ? self::ids( $rules['customers'] ) : array();
	}

	/** True when the code has a customer list and the user is not on it. */
	public static function refuses( array $code, int $userId ): bool {
		$list = self::of( $code );
		return ! empty( $list ) && ! in_array( $userId, $list, true );
	}

	/** @return int[] Positive, unique, in the given order. */
	public static function ids( $v ): array {
		$out = array();
		foreach ( is_array( $v ) ? $v : array() as $x ) {
			if ( is_numeric( $x ) && (int) $x > 0 ) {
				$out[ (int) $x ] = (int) $x;
			}
		}
		return array_values( $out );
	}
}
