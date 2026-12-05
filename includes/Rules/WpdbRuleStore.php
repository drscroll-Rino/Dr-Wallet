<?php
/**
 * $wpdb implementation of RuleStore. Every value goes through prepare()/insert()/update(); the table name comes from
 * Tables. Not unit-tested (needs MySQL).
 *
 * @package DrWallet
 */

namespace DrWallet\Rules;

use DrWallet\Tables;

class WpdbRuleStore implements RuleStore {

	const COLUMNS = array( 'name', 'enabled', 'priority', 'starts_at', 'ends_at', 'days_of_week', 'time_from', 'time_to', 'config', 'updated_at' );

	private function db(): \wpdb {
		global $wpdb;
		return $wpdb;
	}

	private function fail( string $what ): void {
		throw new \RuntimeException( 'Dr Wallet database error (' . $what . '): ' . $this->db()->last_error );
	}

	/** @return array|null */
	private function decode( $row ): ?array {
		if ( ! is_array( $row ) ) {
			return null;
		}
		$cfg           = json_decode( (string) $row['config'], true );
		$row['config'] = is_array( $cfg ) ? $cfg : array();
		foreach ( array( 'id', 'enabled', 'priority', 'created_by' ) as $k ) {
			$row[ $k ] = (int) $row[ $k ];
		}
		return $row;
	}

	public function insert( array $row ): int {
		$row['config'] = wp_json_encode( $row['config'] );
		if ( false === $this->db()->insert( Tables::rules(), $row ) ) {
			$this->fail( 'insert rule' );
		}
		return (int) $this->db()->insert_id;
	}

	public function get( int $id ): ?array {
		$db = $this->db();
		return $this->decode( $db->get_row( $db->prepare( 'SELECT * FROM ' . Tables::rules() . ' WHERE id = %d', $id ), ARRAY_A ) );
	}

	public function update( int $id, array $fields ): void {
		$fields = array_intersect_key( $fields, array_flip( self::COLUMNS ) );
		if ( empty( $fields ) ) {
			return;
		}
		if ( isset( $fields['config'] ) ) {
			$fields['config'] = wp_json_encode( $fields['config'] );
		}
		if ( false === $this->db()->update( Tables::rules(), $fields, array( 'id' => $id ) ) ) {
			$this->fail( 'update rule' );
		}
	}

	public function delete( int $id ): void {
		if ( false === $this->db()->delete( Tables::rules(), array( 'id' => $id ), array( '%d' ) ) ) {
			$this->fail( 'delete rule' );
		}
	}

	public function all(): array {
		$db   = $this->db();
		$rows = $db->get_results( 'SELECT * FROM ' . Tables::rules() . ' ORDER BY priority ASC, id ASC', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL -- table name from Tables, no user input.
		return array_values( array_filter( array_map( array( $this, 'decode' ), is_array( $rows ) ? $rows : array() ) ) );
	}

	public function enabled(): array {
		$db   = $this->db();
		$rows = $db->get_results( $db->prepare( 'SELECT * FROM ' . Tables::rules() . ' WHERE enabled = %d ORDER BY priority ASC, id ASC', 1 ), ARRAY_A );
		return array_values( array_filter( array_map( array( $this, 'decode' ), is_array( $rows ) ? $rows : array() ) ) );
	}
}
