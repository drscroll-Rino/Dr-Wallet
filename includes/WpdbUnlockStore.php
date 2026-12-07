<?php
/**
 * $wpdb implementation of UnlockStore. Prepared statements only; the insert runs on the same connection as the ledger
 * transaction, so a rolled-back unlock leaves no row.
 *
 * @package DrWallet
 */

namespace DrWallet;

class WpdbUnlockStore implements UnlockStore {

	public function has( int $userId, string $sellKey ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var(
			$wpdb->prepare( 'SELECT id FROM ' . Tables::unlocks() . ' WHERE user_id = %d AND sell_key = %s LIMIT 1', $userId, $sellKey )
		);
	}

	public function insert( int $userId, int $postId, string $sellKey, string $now ): bool {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true ); // A duplicate key is an expected answer, not an error to print.
		$res      = $wpdb->insert(
			Tables::unlocks(),
			array(
				'user_id'    => $userId,
				'post_id'    => $postId,
				'sell_key'   => $sellKey,
				'created_at' => $now,
			),
			array( '%d', '%d', '%s', '%s' )
		);
		$wpdb->suppress_errors( $suppress );
		return 1 === $res;
	}
}
