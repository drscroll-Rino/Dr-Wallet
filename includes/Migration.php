<?php
/**
 * TeraWallet -> Dr Wallet migration and reconciliation.
 *
 * For each user with `_current_woo_wallet_balance` > 0 and no operation
 * `migration:user:{id}`, one open, unscoped `legacy_migration` batch is created
 * in the legacy currency. No woo_wallet_transactions row is written (TeraWallet
 * already holds that history; a new row would double count). Re-running is safe.
 *
 * @package DrWallet
 */

namespace DrWallet;

class Migration {

	/** @var Ledger */
	private $ledger;
	/** @var BatchStore */
	private $store;

	public function __construct( Ledger $ledger, BatchStore $store ) {
		$this->ledger = $ledger;
		$this->store  = $store;
	}

	/**
	 * @param bool $dryRun True (default) computes the report and writes nothing.
	 * @return array Report: dry_run, legacy_currency, scanned, to_migrate, migrated,
	 *               already_migrated, skipped_non_positive, totals (per currency, of users to migrate),
	 *               errors, drift.
	 */
	public function run( bool $dryRun = true ): array {
		$cur    = $this->ledger->legacyCurrency();
		$total  = Money::zero();
		$report = array(
			'dry_run'              => $dryRun,
			'legacy_currency'      => $cur,
			'scanned'              => 0,
			'to_migrate'           => 0,
			'migrated'             => 0,
			'already_migrated'     => 0,
			'skipped_non_positive' => 0,
			'totals'               => array(),
			'errors'               => array(),
			'drift'                => array(),
		);

		$legacy = $this->store->usersWithLegacyBalance();
		ksort( $legacy );
		foreach ( $legacy as $userId => $raw ) {
			$userId = (int) $userId;
			++$report['scanned'];
			try {
				$balance = Money::fromNumeric( (string) $raw );
			} catch ( \InvalidArgumentException $e ) {
				++$report['skipped_non_positive'];
				continue;
			}
			if ( ! $balance->isPositive() ) {
				++$report['skipped_non_positive'];
				continue;
			}
			$key = self::key( $userId );
			if ( null !== $this->store->findOperation( $key ) ) {
				++$report['already_migrated'];
				continue;
			}
			++$report['to_migrate'];
			$total = $total->add( $balance );
			if ( $dryRun ) {
				continue;
			}
			try {
				$this->ledger->credit(
					$userId,
					$cur,
					$balance,
					'legacy_migration',
					array(
						'idempotency_key'  => $key,
						'details'          => 'Migrated from TeraWallet',
						'skip_transaction' => true,
						'actor_id'         => 0,
					)
				);
				++$report['migrated'];
			} catch ( \Throwable $e ) {
				$report['errors'][ $userId ] = $e->getMessage();
			}
		}
		$report['totals'][ $cur ] = $total->toDecimalString( 2 );
		$report['drift']          = $this->drift();
		return $report;
	}

	/**
	 * Report-only: users whose legacy meta differs from our batch total in the legacy currency.
	 *
	 * @return array{legacy_currency:string,checked:int,mismatches:array[]}
	 */
	public function reconcile(): array {
		$ids = $this->store->userIdsWithBatches();
		return array(
			'legacy_currency' => $this->ledger->legacyCurrency(),
			'checked'         => count( $ids ),
			'mismatches'      => $this->drift(),
		);
	}

	public static function key( int $userId ): string {
		return 'migration:user:' . $userId;
	}

	/** @return array[] Each: user_id, legacy_meta, batch_total. Never auto-adjusted. */
	private function drift(): array {
		$cur   = $this->ledger->legacyCurrency();
		$out   = array();
		$ids   = $this->store->userIdsWithBatches();
		sort( $ids );
		foreach ( $ids as $userId ) {
			$meta = $this->store->getMirror( (int) $userId );
			try {
				$legacy = null === $meta ? Money::zero() : Money::fromNumeric( $meta );
			} catch ( \InvalidArgumentException $e ) {
				$legacy = null;
			}
			$batch = $this->ledger->balance( (int) $userId, $cur );
			if ( null === $legacy || ! $legacy->equals( $batch ) ) {
				$out[] = array(
					'user_id'     => (int) $userId,
					'legacy_meta' => null === $meta ? '' : $meta,
					'batch_total' => $batch->toPlainString(),
				);
			}
		}
		return $out;
	}
}
