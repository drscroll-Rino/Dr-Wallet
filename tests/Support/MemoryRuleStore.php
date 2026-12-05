<?php
namespace DrWallet\Tests\Support;

use DrWallet\Rules\RuleStore;

/** In-memory RuleStore. */
class MemoryRuleStore implements RuleStore {

	public $rows = array();
	private $seq = 0;

	public function insert( array $row ): int {
		$row['id']            = ++$this->seq;
		$this->rows[ $row['id'] ] = $row;
		return $row['id'];
	}

	public function get( int $id ): ?array {
		return isset( $this->rows[ $id ] ) ? $this->rows[ $id ] : null;
	}

	public function update( int $id, array $fields ): void {
		$this->rows[ $id ] = array_merge( $this->rows[ $id ], $fields );
	}

	public function delete( int $id ): void {
		unset( $this->rows[ $id ] );
	}

	public function all(): array {
		$rows = array_values( $this->rows );
		usort(
			$rows,
			static function ( $a, $b ) {
				return array( $a['priority'], $a['id'] ) <=> array( $b['priority'], $b['id'] );
			}
		);
		return $rows;
	}

	public function enabled(): array {
		return array_values( array_filter( $this->all(), static function ( $r ) {
			return ! empty( $r['enabled'] );
		} ) );
	}
}
