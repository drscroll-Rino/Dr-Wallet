<?php
namespace DrWallet\Tests\Support;

use DrWallet\UnlockStore;

class MemoryUnlockStore implements UnlockStore {

	public $rows = array(); // sell_key => array(user_id, post_id, created_at).

	public function has( int $userId, string $sellKey ): bool {
		return isset( $this->rows[ $sellKey ] ) && $this->rows[ $sellKey ]['user_id'] === $userId;
	}

	public function insert( int $userId, int $postId, string $sellKey, string $now ): bool {
		if ( isset( $this->rows[ $sellKey ] ) ) {
			return false;
		}
		$this->rows[ $sellKey ] = array( 'user_id' => $userId, 'post_id' => $postId, 'created_at' => $now );
		return true;
	}
}
