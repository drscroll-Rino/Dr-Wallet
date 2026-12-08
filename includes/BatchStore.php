<?php
/**
 * Persistence boundary of the ledger. All SQL lives behind this interface so the
 * business rules can be tested with an in-memory implementation.
 *
 * Amount fields are decimal strings (8 decimals). Datetimes are UTC 'Y-m-d H:i:s'.
 * Batch rows: id, user_id, currency, amount, remaining, expires_at|null, scope(array|null),
 * source, status, expiry_notified_at|null, created_at, created_by, reason|null, notify_customer.
 *
 * @package DrWallet
 */

namespace DrWallet;

interface BatchStore {

	public function begin(): void;

	public function commit(): void;

	public function rollback(): void;

	/** Lock every batch row of the user (SELECT ... FOR UPDATE). */
	public function lockUser( int $userId ): void;

	/** Stored result for an idempotency key, or null when unknown. Locking read. */
	public function findOperation( string $key ): ?array;

	/** Insert the key (UNIQUE guards races). False when it already exists. */
	public function reserveOperation( string $key, string $operation, int $userId, string $now ): bool;

	public function completeOperation( string $key, array $result ): void;

	public function getBatch( int $id ): ?array;

	/** Active, remaining > 0, not expired at $now. Null currency = all currencies. */
	public function activeBatches( int $userId, ?string $currency, string $now ): array;

	public function insertBatch( array $data ): int;

	public function updateBatch( int $id, string $remaining, string $status ): void;

	public function insertUsage( array $data ): int;

	/** Sum of a batch's usage rows by kind (spend, expiry, cancel, restore...), as decimal strings. @return array<string,string> */
	public function usageTotals( int $batchId ): array;

	/** Row for woo_wallet_transactions. Keys: user_id, category, amount, currency, mode, details, created_by, original_*. */
	public function insertTransaction( array $data ): int;

	/** Active batches with expires_at <= $now (only batches of $source when given). */
	public function dueBatches( string $now, int $limit, ?string $source = null ): array;

	/** Active, remaining > 0, now < expires_at <= $until, not yet notified. */
	public function batchesToNotify( string $now, string $until, int $limit, ?string $source = null ): array;

	public function markNotified( int $batchId, string $now ): void;

	public function insertWithdrawal( array $data ): int;

	public function getWithdrawal( int $id, bool $forUpdate ): ?array;

	public function updateWithdrawal( int $id, array $fields ): void;

	/** Write `_current_woo_wallet_balance`. */
	public function setMirror( int $userId, string $value ): void;

	public function getMirror( int $userId ): ?string;

	public function insertAudit( array $row ): void;

	/** @return array<int,string> user_id => raw legacy meta value, for rows with a non-empty meta. */
	public function usersWithLegacyBalance(): array;

	/** @return int[] */
	public function userIdsWithBatches(): array;

	/** True when the user has at least one batch row (any status). */
	public function hasBatches( int $userId ): bool;
}
