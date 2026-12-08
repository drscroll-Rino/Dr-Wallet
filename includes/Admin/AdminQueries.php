<?php
/**
 * Read-only SQL for the admin screens (all statements prepared; table names from Tables).
 * Not unit-tested (needs $wpdb).
 *
 * @package DrWallet
 */

namespace DrWallet\Admin;

use DrWallet\Tables;

class AdminQueries {

	private function db(): \wpdb {
		global $wpdb;
		return $wpdb;
	}

	/**
	 * @return array{totals:array<string,string>,active_batches:int,expiring:int,pending_withdrawals:int,audit:array[]}
	 */
	public function overview( string $now, int $noticeHours ): array {
		$db     = $this->db();
		$until  = gmdate( 'Y-m-d H:i:s', strtotime( $now . ' UTC' ) + max( 1, $noticeHours ) * 3600 );
		$totals = array();
		$rows   = (array) $db->get_results(
			$db->prepare(
				'SELECT currency, SUM(remaining) AS total FROM ' . Tables::batches() . ' WHERE status = %s AND remaining > 0 AND (expires_at IS NULL OR expires_at > %s) GROUP BY currency',
				'active',
				$now
			),
			ARRAY_A
		);
		foreach ( $rows as $r ) {
			$totals[ $r['currency'] ] = (string) $r['total'];
		}
		$active   = (int) $db->get_var(
			$db->prepare( 'SELECT COUNT(*) FROM ' . Tables::batches() . ' WHERE status = %s AND remaining > 0 AND (expires_at IS NULL OR expires_at > %s)', 'active', $now )
		);
		$expiring = (int) $db->get_var(
			$db->prepare( 'SELECT COUNT(*) FROM ' . Tables::batches() . ' WHERE status = %s AND remaining > 0 AND expires_at > %s AND expires_at <= %s', 'active', $now, $until )
		);
		$pending  = (int) $db->get_var( $db->prepare( 'SELECT COUNT(*) FROM ' . Tables::withdrawals() . ' WHERE status = %s', 'pending' ) );
		return array(
			'totals'              => $totals,
			'active_batches'      => $active,
			'expiring'            => $expiring,
			'pending_withdrawals' => $pending,
			'audit'               => $this->audit( '', 0, 1, 10 )['rows'],
		);
	}

	/** @return array[] All batches of a user, newest first (limit 100). */
	public function userBatches( int $userId ): array {
		$db = $this->db();
		return (array) $db->get_results(
			$db->prepare( 'SELECT * FROM ' . Tables::batches() . ' WHERE user_id = %d ORDER BY id DESC LIMIT 100', $userId ),
			ARRAY_A
		);
	}

	/** @return array[] Recent legacy ledger rows for the user. */
	public function userTransactions( int $userId, int $limit = 20 ): array {
		$db   = $this->db();
		$cols = $db->get_col( 'SHOW COLUMNS FROM ' . Tables::legacy_transactions(), 0 );
		$cols = is_array( $cols ) ? array_map( 'strval', $cols ) : array();
		if ( empty( $cols ) ) {
			return array(); // No history table.
		}
		$blog = Tables::legacyBlogClause( $cols ) . ( in_array( 'deleted', $cols, true ) ? ' AND deleted = 0' : '' );
		return (array) $db->get_results(
			$db->prepare( 'SELECT * FROM ' . Tables::legacy_transactions() . ' WHERE user_id = %d' . $blog . ' ORDER BY transaction_id DESC LIMIT %d', $userId, $limit ),
			ARRAY_A
		);
	}

	/** @return array{rows:array[],total:int} */
	public function withdrawals( string $status, int $page, int $perPage ): array {
		$db     = $this->db();
		$offset = max( 0, ( $page - 1 ) * $perPage );
		if ( in_array( $status, array( 'pending', 'approved', 'rejected' ), true ) ) {
			$total = (int) $db->get_var( $db->prepare( 'SELECT COUNT(*) FROM ' . Tables::withdrawals() . ' WHERE status = %s', $status ) );
			$rows  = $db->get_results( $db->prepare( 'SELECT * FROM ' . Tables::withdrawals() . ' WHERE status = %s ORDER BY id DESC LIMIT %d OFFSET %d', $status, $perPage, $offset ), ARRAY_A );
		} else {
			$total = (int) $db->get_var( 'SELECT COUNT(*) FROM ' . Tables::withdrawals() );
			$rows  = $db->get_results( $db->prepare( 'SELECT * FROM ' . Tables::withdrawals() . ' ORDER BY id DESC LIMIT %d OFFSET %d', $perPage, $offset ), ARRAY_A );
		}
		return array(
			'rows'  => (array) $rows,
			'total' => $total,
		);
	}

	/** @return array{rows:array[],total:int} */
	public function audit( string $action, int $userId, int $page, int $perPage ): array {
		$db     = $this->db();
		$where  = array();
		$args   = array();
		if ( '' !== $action ) {
			$where[] = 'action = %s';
			$args[]  = $action;
		}
		if ( $userId > 0 ) {
			$where[] = 'user_id = %d';
			$args[]  = $userId;
		}
		$sqlWhere = empty( $where ) ? '' : ' WHERE ' . implode( ' AND ', $where );
		$countSql = 'SELECT COUNT(*) FROM ' . Tables::audit() . $sqlWhere;
		$total    = (int) ( empty( $args ) ? $db->get_var( $countSql ) : $db->get_var( $db->prepare( $countSql, $args ) ) );
		$rowsSql  = 'SELECT * FROM ' . Tables::audit() . $sqlWhere . ' ORDER BY id DESC LIMIT %d OFFSET %d';
		$rows     = $db->get_results( $db->prepare( $rowsSql, array_merge( $args, array( $perPage, max( 0, ( $page - 1 ) * $perPage ) ) ) ), ARRAY_A );
		return array(
			'rows'  => (array) $rows,
			'total' => $total,
		);
	}

	/** @return string[] Distinct audit actions (for the filter). */
	public function auditActions(): array {
		return array_map( 'strval', (array) $this->db()->get_col( 'SELECT DISTINCT action FROM ' . Tables::audit() . ' ORDER BY action ASC' ) );
	}
}
