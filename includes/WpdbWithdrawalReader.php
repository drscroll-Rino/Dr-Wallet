<?php
/**
 * Reads one customer's withdrawal requests for the My Account page. $wpdb, read only.
 *
 * @package DrWallet
 */

namespace DrWallet;

final class WpdbWithdrawalReader {

	/** @return array[] Newest first: id, currency, amount (decimal string), status, created_at, processed_at. */
	public function forUser( int $userId, int $limit = 20 ): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, currency, amount, status, created_at, processed_at FROM ' . Tables::withdrawals() . ' WHERE user_id = %d ORDER BY id DESC LIMIT %d',
				$userId,
				max( 1, $limit )
			),
			ARRAY_A
		);
		return $rows;
	}
}
