<?php
namespace DrWallet\Tests\Support;

use DrWallet\Api\KeyStore;

class MemoryKeyStore implements KeyStore {

	public $rows = array();
	private $seq = 0;

	public function findByKeyId( string $keyId ): ?array {
		foreach ( $this->rows as $r ) {
			if ( $r['key_id'] === $keyId ) {
				return $r;
			}
		}
		return null;
	}

	public function insert( array $row ): int {
		$row['id']             = ++$this->seq;
		$this->rows[ $row['id'] ] = $row;
		return $row['id'];
	}

	public function revoke( int $id ): bool {
		if ( isset( $this->rows[ $id ] ) && 'active' === $this->rows[ $id ]['status'] ) {
			$this->rows[ $id ]['status'] = 'revoked';
			return true;
		}
		return false;
	}

	public function touch( string $keyId, string $now ): void {
		foreach ( $this->rows as $id => $r ) {
			if ( $r['key_id'] === $keyId ) {
				$this->rows[ $id ]['last_used_at'] = $now;
			}
		}
	}

	public function all(): array {
		return array_reverse( array_values( $this->rows ) );
	}
}
