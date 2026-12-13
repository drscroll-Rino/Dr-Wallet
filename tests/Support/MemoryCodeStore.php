<?php
namespace DrWallet\Tests\Support;

use DrWallet\Codes\CodeStore;

/** In-memory CodeStore (no transaction support: tests validate before writing). */
class MemoryCodeStore implements CodeStore {

	public $codes  = array();
	public $usages = array();
	private $seq   = array( 'c' => 0, 'u' => 0 );

	public function insertCode( array $row ): int {
		foreach ( $this->codes as $c ) {
			if ( $c['code_hash'] === $row['code_hash'] ) {
				throw new \RuntimeException( 'duplicate hash' );
			}
		}
		$id          = ++$this->seq['c'];
		$row['id']   = $id;
		$this->codes[ $id ] = $row;
		return $id;
	}

	public function findByHash( string $hash ): ?array {
		foreach ( $this->codes as $c ) {
			if ( $c['code_hash'] === $hash ) {
				return $c;
			}
		}
		return null;
	}

	public function getCode( int $id, bool $forUpdate ): ?array {
		return isset( $this->codes[ $id ] ) ? $this->codes[ $id ] : null;
	}

	public function updateCode( int $id, array $fields ): void {
		$this->codes[ $id ] = array_merge( $this->codes[ $id ], array_intersect_key( $fields, array_flip( \DrWallet\Codes\WpdbCodeStore::MUTABLE ) ) );
	}

	public function insertUsage( array $row ): int {
		foreach ( $this->usages as $u ) {
			if ( $u['idempotency_key'] === $row['idempotency_key'] ) {
				throw new \RuntimeException( 'duplicate usage key' );
			}
		}
		$id        = ++$this->seq['u'];
		$row['id'] = $id;
		$this->usages[ $id ] = $row;
		return $id;
	}

	public function findUsageByKey( string $key ): ?array {
		foreach ( $this->usages as $u ) {
			if ( $u['idempotency_key'] === $key ) {
				return $u;
			}
		}
		return null;
	}

	public function countUserUsages( int $codeId, int $userId, string $kind ): int {
		$n = 0;
		foreach ( $this->usages as $u ) {
			if ( $u['code_id'] === $codeId && $u['user_id'] === $userId && $u['kind'] === $kind ) {
				++$n;
			}
		}
		return $n;
	}

	public function countUsesSince( int $codeId, string $sinceUtc ): int {
		$n = 0;
		foreach ( $this->usages as $u ) {
			if ( $u['code_id'] !== $codeId || strcmp( (string) $u['created_at'], $sinceUtc ) < 0 ) {
				continue;
			}
			if ( in_array( $u['kind'], array( 'redeemed_wallet', 'applied_discount', 'gift_card_completed' ), true ) ) {
				++$n;
			} elseif ( 'released' === $u['kind'] ) {
				--$n;
			}
		}
		return max( 0, $n );
	}

	public function lastUserUsage( int $codeId, int $userId, string $kind ): ?array {
		$found = null;
		foreach ( $this->usages as $u ) {
			if ( $u['code_id'] === $codeId && $u['user_id'] === $userId && $u['kind'] === $kind ) {
				$found = $u;
			}
		}
		return $found;
	}

	public function usagesForCode( int $codeId, int $limit ): array {
		$out = array_values( array_filter( $this->usages, static function ( $u ) use ( $codeId ) {
			return $u['code_id'] === $codeId;
		} ) );
		return array_slice( array_reverse( $out ), 0, $limit );
	}

	public function listCodes( array $filters, int $page, int $perPage ): array {
		$rows = array_values( array_filter( $this->codes, static function ( $c ) use ( $filters ) {
			return ( empty( $filters['type'] ) || $c['type'] === $filters['type'] ) && ( empty( $filters['status'] ) || $c['status'] === $filters['status'] );
		} ) );
		return array( 'rows' => array_slice( array_reverse( $rows ), ( $page - 1 ) * $perPage, $perPage ), 'total' => count( $rows ) );
	}
}
