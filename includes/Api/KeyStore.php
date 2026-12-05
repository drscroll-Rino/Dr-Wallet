<?php
/**
 * Persistence for API keys. Row shape: id, key_id, secret_salt, scopes (CSV), status (active|revoked),
 * created_at, created_by, last_used_at, label.
 *
 * @package DrWallet
 */

namespace DrWallet\Api;

interface KeyStore {

	public function findByKeyId( string $keyId ): ?array;

	/** @param array $row Without id. @return int New id. */
	public function insert( array $row ): int;

	/** @return bool True when an active key was revoked. */
	public function revoke( int $id ): bool;

	public function touch( string $keyId, string $now ): void;

	/** @return array[] Newest first. */
	public function all(): array;
}
