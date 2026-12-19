<?php
/**
 * $wpdb implementation of CodeStore. Every value goes through prepare()/insert()/update(); table names come from Tables.
 * Not unit-tested (needs MySQL).
 *
 * @package DrWallet
 */

namespace DrWallet\Codes;

use DrWallet\Tables;

class WpdbCodeStore implements CodeStore {

	/** Columns updateCode() may write. The test double reads this same list, so the two cannot drift apart. */
	const MUTABLE = array( 'status', 'valid_until', 'max_uses', 'used_count', 'value', 'name' );

	private function db(): \wpdb {
		global $wpdb;
		return $wpdb;
	}

	private function fail( string $what ): void {
		throw new \RuntimeException( 'Dr Wallet database error (' . $what . '): ' . $this->db()->last_error );
	}

	/** @return array|null Row with decoded rules. */
	private function decode( $row ): ?array {
		if ( ! is_array( $row ) ) {
			return null;
		}
		$rules        = json_decode( (string) $row['rules'], true );
		$row['rules'] = is_array( $rules ) ? $rules : array();
		foreach ( array( 'id', 'max_uses', 'used_count', 'created_by' ) as $k ) {
			$row[ $k ] = (int) $row[ $k ];
		}
		$row['locked_user_id'] = null === $row['locked_user_id'] ? null : (int) $row['locked_user_id'];
		return $row;
	}

	public function insertCode( array $row ): int {
		$row['rules'] = wp_json_encode( $row['rules'] );
		if ( false === $this->db()->insert( Tables::codes(), $row ) ) {
			$this->fail( 'insert code' );
		}
		return (int) $this->db()->insert_id;
	}

	public function findByHash( string $hash ): ?array {
		$db = $this->db();
		return $this->decode( $db->get_row( $db->prepare( 'SELECT * FROM ' . Tables::codes() . ' WHERE code_hash = %s', $hash ), ARRAY_A ) );
	}

	public function getCode( int $id, bool $forUpdate ): ?array {
		$db  = $this->db();
		$sql = 'SELECT * FROM ' . Tables::codes() . ' WHERE id = %d' . ( $forUpdate ? ' FOR UPDATE' : '' );
		return $this->decode( $db->get_row( $db->prepare( $sql, $id ), ARRAY_A ) );
	}

	public function updateCode( int $id, array $fields ): void {
		$fields = array_intersect_key( $fields, array_flip( self::MUTABLE ) );
		if ( empty( $fields ) ) {
			return;
		}
		if ( false === $this->db()->update( Tables::codes(), $fields, array( 'id' => $id ) ) ) {
			$this->fail( 'update code' );
		}
	}

	public function insertUsage( array $row ): int {
		if ( false === $this->db()->insert( Tables::code_usages(), $row ) ) {
			$this->fail( 'insert code usage' );
		}
		return (int) $this->db()->insert_id;
	}

	public function findUsageByKey( string $key ): ?array {
		$db  = $this->db();
		$row = $db->get_row( $db->prepare( 'SELECT * FROM ' . Tables::code_usages() . ' WHERE idempotency_key = %s', $key ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	public function countUserUsages( int $codeId, int $userId, string $kind ): int {
		$db = $this->db();
		return (int) $db->get_var(
			$db->prepare( 'SELECT COUNT(*) FROM ' . Tables::code_usages() . ' WHERE code_id = %d AND user_id = %d AND kind = %s', $codeId, $userId, $kind )
		);
	}

	public function countUsesSince( int $codeId, string $sinceUtc ): int {
		$db  = $this->db();
		$row = $db->get_row(
			$db->prepare(
				// A release counts back only when the use it gives back was made in this period too. A locking read: two
				// redemptions at once wait for each other on the code row and then see each other's use.
				"SELECT SUM(CASE WHEN u.kind IN ('redeemed_wallet','applied_discount','gift_card_completed') THEN 1 ELSE 0 END) AS used, SUM(CASE WHEN u.kind = 'released' AND EXISTS (SELECT 1 FROM " . Tables::code_usages() . " a WHERE a.code_id = u.code_id AND a.order_id = u.order_id AND a.kind = 'applied_discount' AND a.created_at >= %s) THEN 1 ELSE 0 END) AS back FROM " . Tables::code_usages() . ' u WHERE u.code_id = %d AND u.created_at >= %s LOCK IN SHARE MODE',
				$sinceUtc,
				$codeId,
				$sinceUtc
			),
			ARRAY_A
		);
		return is_array( $row ) ? max( 0, (int) $row['used'] - (int) $row['back'] ) : 0;
	}

	public function lastUserUsage( int $codeId, int $userId, string $kind ): ?array {
		$db  = $this->db();
		$row = $db->get_row(
			$db->prepare( 'SELECT * FROM ' . Tables::code_usages() . ' WHERE code_id = %d AND user_id = %d AND kind = %s ORDER BY id DESC LIMIT 1', $codeId, $userId, $kind ),
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	public function usagesForCode( int $codeId, int $limit ): array {
		$db = $this->db();
		return (array) $db->get_results(
			$db->prepare( 'SELECT * FROM ' . Tables::code_usages() . ' WHERE code_id = %d ORDER BY id DESC LIMIT %d', $codeId, max( 1, $limit ) ),
			ARRAY_A
		);
	}

	public function listCodes( array $filters, int $page, int $perPage ): array {
		$db     = $this->db();
		$where  = array( '1=1' );
		$args   = array();
		$search = isset( $filters['search'] ) ? trim( (string) $filters['search'] ) : '';
		if ( '' !== $search ) {
			$like    = '%' . $db->esc_like( $search ) . '%';
			$where[] = '(id = %d OR notes LIKE %s OR name LIKE %s)';
			$args[]  = (int) $search;
			$args[]  = $like;
			$args[]  = $like;
		}
		if ( ! empty( $filters['type'] ) ) {
			$where[] = 'type = %s';
			$args[]  = (string) $filters['type'];
		}
		if ( ! empty( $filters['status'] ) ) {
			$where[] = 'status = %s';
			$args[]  = (string) $filters['status'];
		}
		$cond    = implode( ' AND ', $where );
		$perPage = max( 1, $perPage );
		$offset  = max( 0, ( $page - 1 ) * $perPage );
		$countSql = 'SELECT COUNT(*) FROM ' . Tables::codes() . ' WHERE ' . $cond;
		$listSql  = 'SELECT * FROM ' . Tables::codes() . ' WHERE ' . $cond . ' ORDER BY id DESC LIMIT %d OFFSET %d';
		$total    = (int) $db->get_var( empty( $args ) ? $countSql : $db->prepare( $countSql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- $cond only holds fixed fragments with placeholders.
		$rows     = (array) $db->get_results( $db->prepare( $listSql, array_merge( $args, array( $perPage, $offset ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$out      = array();
		foreach ( $rows as $r ) {
			$out[] = $this->decode( $r );
		}
		return array( 'rows' => $out, 'total' => $total );
	}
}
