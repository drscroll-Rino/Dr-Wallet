<?php
/**
 * Loads the customer facts the rule conditions need (WordPress / WooCommerce side; NOT unit-tested). Only the facts the
 * rules actually use are queried, and each is cached for the request.
 *
 * @package DrWallet
 */

namespace DrWallet\Rules;

use DrWallet\Ledger;
use DrWallet\Money;

final class CustomerData {

	/** @var array<int,int> */
	private static $orders = array();
	/** @var array<string,Money> */
	private static $spend = array();

	/**
	 * @param array $needs Output of Conditions::needs().
	 */
	public static function load( Ledger $ledger, int $userId, array $needs, string $currency ): Customer {
		if ( $userId <= 0 ) {
			return new Customer();
		}
		$user  = get_userdata( $userId );
		$roles = $user && is_array( $user->roles ) ? array_values( $user->roles ) : array();
		return new Customer(
			$userId,
			$roles,
			! empty( $needs['orders'] ) ? self::completedOrders( $userId ) : null,
			! empty( $needs['spend'] ) ? self::lifetimeSpend( $userId, $currency ) : null,
			! empty( $needs['balances'] ) ? $ledger->balances( $userId ) : null
		);
	}

	public static function completedOrders( int $userId ): int {
		if ( ! isset( self::$orders[ $userId ] ) ) {
			$q                      = wc_get_orders(
				array(
					'customer_id' => $userId,
					'status'      => array( 'processing', 'on-hold', 'completed' ), // Paid orders, not only completed: "first order" means first.
					'limit'       => 1,
					'paginate'    => true,
					'return'      => 'ids',
				)
			);
			self::$orders[ $userId ] = (int) $q->total;
		}
		return self::$orders[ $userId ];
	}

	/**
	 * Sum of the totals of the customer's COMPLETED orders placed in `$currency` (refunds are not subtracted).
	 * One prepared aggregate query; works with both order storages (HPOS table and legacy posts).
	 */
	public static function lifetimeSpend( int $userId, string $currency ): Money {
		$key = $userId . ':' . $currency;
		if ( isset( self::$spend[ $key ] ) ) {
			return self::$spend[ $key ];
		}
		global $wpdb;
		if ( self::hpos() ) {
			$sum = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT COALESCE(SUM(total_amount), 0) FROM {$wpdb->prefix}wc_orders WHERE type = %s AND status = %s AND customer_id = %d AND currency = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefix only.
					'shop_order',
					'wc-completed',
					$userId,
					$currency
				)
			);
		} else {
			$sum = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT COALESCE(SUM(CAST(t.meta_value AS DECIMAL(20,8))), 0)
					FROM {$wpdb->posts} p
					INNER JOIN {$wpdb->postmeta} u ON u.post_id = p.ID AND u.meta_key = '_customer_user'
					INNER JOIN {$wpdb->postmeta} c ON c.post_id = p.ID AND c.meta_key = '_order_currency'
					INNER JOIN {$wpdb->postmeta} t ON t.post_id = p.ID AND t.meta_key = '_order_total'
					WHERE p.post_type = %s AND p.post_status = %s AND u.meta_value = %d AND c.meta_value = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- core table names only.
					'shop_order',
					'wc-completed',
					$userId,
					$currency
				)
			);
		}
		try {
			$m = Money::fromNumeric( (string) $sum );
		} catch ( \Throwable $e ) {
			$m = Money::zero();
		}
		self::$spend[ $key ] = $m;
		return $m;
	}

	private static function hpos(): bool {
		return class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}
}
