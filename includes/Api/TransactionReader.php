<?php
/**
 * Reads the shared ledger table (`woo_wallet_transactions`), which holds the legacy rows and every row our
 * Ledger writes.
 *
 * @package DrWallet
 */

namespace DrWallet\Api;

interface TransactionReader {

	/** @return array{rows:array[],total:int,columns:string[]} Raw rows, newest first, deleted rows excluded. */
	public function page( int $userId, int $page, int $perPage ): array;
}
