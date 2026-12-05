<?php
/**
 * $wpdb KeyStore (prepared statements only). Not unit-tested (needs $wpdb).
 *
 * @package DrWallet
 */

namespace DrWallet\Api;

use DrWallet\Tables;

final class WpdbKeyStore implements KeyStore {

	private function db(): \wpdb {
		global $wpdb;
		return $wpdb;
	}

	public function findByKeyId( string $keyId ): ?array {
		$db  = $this->db();
		$row = $db->get_row( $db->prepare( 'SELECT * FROM ' . Tables::api_keys() . ' WHERE key_id = %s', $keyId ), ARRAY_A );
		return $row ? $row : null;
	}

	public function insert( array $row ): int {
		if ( false === $this->db()->insert( Tables::api_keys(), $row ) ) {
			throw new \RuntimeException( 'Dr Wallet database error (insert api key).' );
		}
		return (int) $this->db()->insert_id;
	}

	public function revoke( int $id ): bool {
		$db   = $this->db();
		$rows = $db->query( $db->prepare( 'UPDATE ' . Tables::api_keys() . ' SET status = %s WHERE id = %d AND status = %s', 'revoked', $id, 'active' ) );
		return is_int( $rows ) && $rows > 0;
	}

	public function touch( string $keyId, string $now ): void {
		$db = $this->db();
		$db->query( $db->prepare( 'UPDATE ' . Tables::api_keys() . ' SET last_used_at = %s WHERE key_id = %s', $now, $keyId ) );
	}

	public function all(): array {
		return (array) $this->db()->get_results( 'SELECT * FROM ' . Tables::api_keys() . ' ORDER BY id DESC LIMIT 500', ARRAY_A );
	}
}
