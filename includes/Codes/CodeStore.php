<?php
/**
 * Persistence boundary for coupon / gift-card codes (SQL lives in WpdbCodeStore; tests use MemoryCodeStore).
 *
 * Code rows: id, code_hash, type, currency|null, value (decimal string), discount_kind|null, max_uses, used_count,
 * valid_from|null, valid_until|null (UTC), locked_user_id|null, status, created_at, created_by, rules (array), notes.
 * Usage rows: id, code_id, user_id, order_id|null, amount|null, currency|null, kind, created_at, idempotency_key.
 *
 * Writes that must be atomic with ledger work run inside Ledger::atomicOp() (same DB connection / transaction).
 *
 * @package DrWallet
 */

namespace DrWallet\Codes;

interface CodeStore {

	/** @throws \RuntimeException On failure (including a duplicate hash). */
	public function insertCode( array $row ): int;

	public function findByHash( string $hash ): ?array;

	/** Locking read (SELECT ... FOR UPDATE) when $forUpdate. */
	public function getCode( int $id, bool $forUpdate ): ?array;

	/** @param array $fields Subset of mutable columns: status, valid_until, max_uses, used_count, value, name. */
	public function updateCode( int $id, array $fields ): void;

	/** @throws \RuntimeException When the idempotency key already exists. */
	public function insertUsage( array $row ): int;

	public function findUsageByKey( string $key ): ?array;

	/** Rows of this kind for the user and code. */
	public function countUserUsages( int $codeId, int $userId, string $kind ): int;

	/** Newest usage row of this kind for the user and code, null when none. */
	public function lastUserUsage( int $codeId, int $userId, string $kind ): ?array;

	/** @return array[] Newest first. */
	public function usagesForCode( int $codeId, int $limit ): array;

	/** Uses of the code made at or after $sinceUtc (wallet redemptions, discounts applied, gift cards completed) minus the discount uses given back since then. */
	public function countUsesSince( int $codeId, string $sinceUtc ): int;

	/**
	 * @param array $filters search (id or notes substring), type, status.
	 * @return array{rows:array[],total:int}
	 */
	public function listCodes( array $filters, int $page, int $perPage ): array;
}
