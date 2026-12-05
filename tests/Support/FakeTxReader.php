<?php
namespace DrWallet\Tests\Support;

use DrWallet\Api\TransactionReader;

class FakeTxReader implements TransactionReader {

	public $rows    = array();
	public $columns = array( 'transaction_id', 'user_id', 'type', 'amount', 'details', 'date', 'currency', 'deleted' );

	public function page( int $userId, int $page, int $perPage ): array {
		$mine = array_values(
			array_filter(
				$this->rows,
				static function ( $r ) use ( $userId ) {
					return (int) $r['user_id'] === $userId;
				}
			)
		);
		usort(
			$mine,
			static function ( $a, $b ) {
				return $b['transaction_id'] <=> $a['transaction_id'];
			}
		);
		return array(
			'rows'    => array_slice( $mine, ( $page - 1 ) * $perPage, $perPage ),
			'total'   => count( $mine ),
			'columns' => $this->columns,
		);
	}
}
