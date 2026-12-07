<?php
/**
 * $wpdb TransactionReader. Column set discovered with SHOW COLUMNS (like WpdbStore). Not unit-tested.
 *
 * @package DrWallet
 */

namespace DrWallet\Api;

use DrWallet\Tables;

final class WpdbTransactionReader implements TransactionReader {

	public function page( int $userId, int $page, int $perPage ): array {
		global $wpdb;
		$table = Tables::legacy_transactions();
		$cols  = array_map( 'strval', (array) $wpdb->get_col( 'SHOW COLUMNS FROM ' . $table, 0 ) );
		if ( empty( $cols ) ) {
			throw new \RuntimeException( 'woo_wallet_transactions table not found' );
		}
		$where = 'user_id = %d' . ( in_array( 'deleted', $cols, true ) ? ' AND deleted = 0' : '' ) . Tables::legacyBlogClause( $cols );
		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . $table . ' WHERE ' . $where, $userId ) );
		$rows  = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM ' . $table . ' WHERE ' . $where . ' ORDER BY transaction_id DESC LIMIT %d OFFSET %d',
				$userId,
				$perPage,
				max( 0, ( $page - 1 ) * $perPage )
			),
			ARRAY_A
		);
		return array( 'rows' => $rows, 'total' => $total, 'columns' => $cols );
	}
}
