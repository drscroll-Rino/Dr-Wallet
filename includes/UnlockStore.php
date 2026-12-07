<?php
/**
 * Persistence of paid content unlocks (table `dr_wallet_unlocks`).
 *
 * @package DrWallet
 */

namespace DrWallet;

interface UnlockStore {

	public function has( int $userId, string $sellKey ): bool;

	/** Insert the unlock row. False when the UNIQUE sell_key already exists (nothing is written then). */
	public function insert( int $userId, int $postId, string $sellKey, string $now ): bool;
}
