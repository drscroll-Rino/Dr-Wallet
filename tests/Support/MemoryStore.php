<?php
namespace DrWallet\Tests\Support;

use DrWallet\BatchStore;
use DrWallet\Money;
use DrWallet\Scope;

/**
 * In-memory BatchStore with real begin/commit/rollback semantics (state snapshot).
 */
class MemoryStore implements BatchStore {

	public $batches      = array();
	public $usages       = array();
	public $transactions = array();
	public $operations   = array();
	public $withdrawals  = array();
	public $audit        = array();
	public $meta         = array(); // user_id => `_current_woo_wallet_balance` string.

	/** Method name that should throw once (to test rollback), e.g. 'insertUsage'. */
	public $failOn = null;

	private $snapshot = null;
	private $seq      = array();

	private function next( string $k ): int {
		$this->seq[ $k ] = ( isset( $this->seq[ $k ] ) ? $this->seq[ $k ] : 0 ) + 1;
		return $this->seq[ $k ];
	}

	private function maybeFail( string $method ): void {
		if ( $this->failOn === $method ) {
			$this->failOn = null;
			throw new \RuntimeException( 'boom in ' . $method );
		}
	}

	private function state(): array {
		return array( $this->batches, $this->usages, $this->transactions, $this->operations, $this->withdrawals, $this->audit, $this->meta, $this->seq );
	}

	public function begin(): void {
		if ( null !== $this->snapshot ) {
			throw new \LogicException( 'nested tx' );
		}
		$this->snapshot = $this->state();
	}

	public function commit(): void {
		$this->snapshot = null;
	}

	public function rollback(): void {
		if ( null !== $this->snapshot ) {
			list( $this->batches, $this->usages, $this->transactions, $this->operations, $this->withdrawals, $this->audit, $this->meta, $this->seq ) = $this->snapshot;
		}
		$this->snapshot = null;
	}

	public function lockUser( int $userId ): void {
	}

	public function findOperation( string $key ): ?array {
		return isset( $this->operations[ $key ] ) ? $this->operations[ $key ]['payload'] : null;
	}

	public function reserveOperation( string $key, string $operation, int $userId, string $now ): bool {
		if ( isset( $this->operations[ $key ] ) ) {
			return false;
		}
		$this->operations[ $key ] = array(
			'operation' => $operation,
			'user_id'   => $userId,
			'payload'   => array(),
		);
		return true;
	}

	public function completeOperation( string $key, array $result ): void {
		$this->maybeFail( 'completeOperation' );
		$this->operations[ $key ]['payload'] = json_decode( json_encode( $result ), true );
	}

	public function getBatch( int $id ): ?array {
		return isset( $this->batches[ $id ] ) ? $this->batches[ $id ] : null;
	}

	public function activeBatches( int $userId, ?string $currency, string $now ): array {
		$out = array();
		foreach ( $this->batches as $b ) {
			if ( $b['user_id'] !== $userId || 'active' !== $b['status'] ) {
				continue;
			}
			if ( null !== $currency && $b['currency'] !== $currency ) {
				continue;
			}
			if ( ! Money::fromDecimalString( $b['remaining'] )->isPositive() ) {
				continue;
			}
			if ( null !== $b['expires_at'] && strcmp( $b['expires_at'], $now ) <= 0 ) {
				continue;
			}
			$out[] = $b;
		}
		return $out;
	}

	public function insertBatch( array $data ): int {
		$this->maybeFail( 'insertBatch' );
		$id               = $this->next( 'batch' );
		$data['id']       = $id;
		$data['scope']    = Scope::decode( $data['scope'] );
		$this->batches[ $id ] = $data;
		return $id;
	}

	public function updateBatch( int $id, string $remaining, string $status ): void {
		$this->maybeFail( 'updateBatch' );
		$this->batches[ $id ]['remaining'] = $remaining;
		$this->batches[ $id ]['status']    = $status;
	}

	public function insertUsage( array $data ): int {
		$this->maybeFail( 'insertUsage' );
		$id           = $this->next( 'usage' );
		$data['id']   = $id;
		$this->usages[ $id ] = $data;
		return $id;
	}

	public function usageTotals( int $batchId ): array {
		$out = array();
		foreach ( $this->usages as $u ) {
			if ( (int) $u['batch_id'] !== $batchId ) {
				continue;
			}
			$k         = (string) $u['kind'];
			$out[ $k ] = ( isset( $out[ $k ] ) ? Money::fromDecimalString( $out[ $k ] ) : Money::zero() )->add( Money::fromDecimalString( (string) $u['amount'] ) )->toDecimalString();
		}
		return $out;
	}

	public function insertTransaction( array $data ): int {
		$this->maybeFail( 'insertTransaction' );
		$id                       = $this->next( 'tx' );
		$data['transaction_id']   = $id;
		$this->transactions[ $id ] = $data;
		return $id;
	}

	public function dueBatches( string $now, int $limit, ?string $source = null ): array {
		$out = array();
		foreach ( $this->batches as $b ) {
			if ( null !== $source && $b['source'] !== $source ) {
				continue;
			}
			if ( 'active' === $b['status'] && null !== $b['expires_at'] && strcmp( $b['expires_at'], $now ) <= 0 ) {
				$out[] = $b;
			}
		}
		return array_slice( $out, 0, $limit );
	}

	public function batchesToNotify( string $now, string $until, int $limit, ?string $source = null ): array {
		$out = array();
		foreach ( $this->batches as $b ) {
			if ( null !== $source && $b['source'] !== $source ) {
				continue;
			}
			if ( 'active' === $b['status'] && null === $b['expiry_notified_at'] && null !== $b['expires_at']
				&& strcmp( $b['expires_at'], $now ) > 0 && strcmp( $b['expires_at'], $until ) <= 0
				&& Money::fromDecimalString( $b['remaining'] )->isPositive() ) {
				$out[] = $b;
			}
		}
		return array_slice( $out, 0, $limit );
	}

	public function markNotified( int $batchId, string $now ): void {
		$this->batches[ $batchId ]['expiry_notified_at'] = $now;
	}

	public function insertWithdrawal( array $data ): int {
		$id                     = $this->next( 'wd' );
		$data['id']             = $id;
		$this->withdrawals[ $id ] = $data;
		return $id;
	}

	public function getWithdrawal( int $id, bool $forUpdate ): ?array {
		return isset( $this->withdrawals[ $id ] ) ? $this->withdrawals[ $id ] : null;
	}

	public function updateWithdrawal( int $id, array $fields ): void {
		$this->withdrawals[ $id ] = array_merge( $this->withdrawals[ $id ], $fields );
	}

	public function setMirror( int $userId, string $value ): void {
		$this->meta[ $userId ] = $value;
	}

	public function getMirror( int $userId ): ?string {
		return isset( $this->meta[ $userId ] ) && '' !== $this->meta[ $userId ] ? $this->meta[ $userId ] : null;
	}

	public function insertAudit( array $row ): void {
		$this->maybeFail( 'insertAudit' );
		$this->audit[] = $row;
	}

	public function usersWithLegacyBalance(): array {
		$out = array();
		foreach ( $this->meta as $uid => $v ) {
			if ( '' !== $v ) {
				$out[ $uid ] = $v;
			}
		}
		return $out;
	}

	public function userIdsWithBatches(): array {
		$ids = array();
		foreach ( $this->batches as $b ) {
			$ids[ $b['user_id'] ] = $b['user_id'];
		}
		return array_values( $ids );
	}

	public function hasBatches( int $userId ): bool {
		foreach ( $this->batches as $b ) {
			if ( $b['user_id'] === $userId ) {
				return true;
			}
		}
		return false;
	}
}
