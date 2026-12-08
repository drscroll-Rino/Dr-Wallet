<?php
/**
 * Legacy wallet -> Dr Wallet migration and reconciliation.
 *
 * For each user with `_current_woo_wallet_balance` > 0 and no operation
 * `migration:user:{id}`, one open, unscoped `legacy_migration` batch is created
 * in the legacy currency. No woo_wallet_transactions row is written (the legacy wallet
 * already holds that history; a new row would double count). Re-running is safe.
 *
 * @package DrWallet
 */

namespace DrWallet;

class Migration {

	/** The automatic job stops retrying a user after this many failed batches. */
	const MAX_ATTEMPTS = 3;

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
	 * @param int   $limit Apply mode only: stop after this many users were attempted (0 = no limit). `more` tells the caller
	 *                     that users may remain, so the automatic job runs again.
	 * @param int[] $skip  User ids not to attempt (the automatic job's users that failed too often); counted in skipped_failed.
	 * @return array Report: dry_run, more, legacy_currency, scanned, to_migrate, migrated,
	 *               already_migrated, skipped_non_positive, skipped_failed, totals (per currency, of users to migrate),
	 *               errors, drift.
	 */
	public function run( bool $dryRun = true, int $limit = 0, array $skip = array() ): array {
		$skip   = array_flip( array_map( 'intval', $skip ) );
		$cur    = $this->ledger->legacyCurrency();
		$total  = Money::zero();
		$report = array(
			'dry_run'              => $dryRun,
			'more'                 => false,
			'legacy_currency'      => $cur,
			'scanned'              => 0,
			'to_migrate'           => 0,
			'migrated'             => 0,
			'already_migrated'     => 0,
			'skipped_non_positive' => 0,
			'skipped_has_batches'  => 0,
			'skipped_failed'       => 0,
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
			if ( $this->store->hasBatches( $userId ) && ! ( method_exists( $this->store, 'legacyUntouched' ) && $this->store->legacyUntouched( $userId ) ) ) {
				// The mirror was already overwritten by this plugin before a marker existed: never double count.
				++$report['skipped_has_batches'];
				continue;
			}
			if ( isset( $skip[ $userId ] ) ) {
				++$report['skipped_failed'];
				continue;
			}
			if ( ! $dryRun && $limit > 0 && $report['migrated'] + count( $report['errors'] ) >= $limit ) {
				$report['more'] = true; // A later batch picks up from here (migrated users are skipped by their marker).
				break;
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
						'details'          => 'Migrated from the legacy wallet',
						'skip_transaction' => true,
						'actor_id'         => 0,
					)
				);
				++$report['migrated'];
				if ( method_exists( $this->store, 'clearLegacyUntouched' ) ) {
					$this->store->clearLegacyUntouched( $userId );
				}
			} catch ( \Throwable $e ) {
				$report['errors'][ $userId ] = $e->getMessage();
			}
		}
		$report['totals'][ $cur ] = $total->toDecimalString( 2 );
		$report['drift']          = $this->drift();
		return $report;
	}

	/**
	 * Pure: the automatic job's failure counts after one batch. Each user in $errors gains one attempt; users that reached
	 * MAX_ATTEMPTS are skipped by later batches (so one broken user can never keep the job running forever). They still
	 * migrate lazily on their next wallet write (Ledger::migrateLegacyUser), or through `wp dr-wallet migrate --apply`.
	 *
	 * @param array<int,int>    $failures User id => failed attempts so far.
	 * @param array<int,string> $errors   The batch report's errors (user id => message).
	 * @return array<int,int>
	 */
	public static function nextFailures( array $failures, array $errors ): array {
		$out = array();
		foreach ( $failures as $uid => $n ) {
			$out[ (int) $uid ] = (int) $n;
		}
		foreach ( array_keys( $errors ) as $uid ) {
			$uid         = (int) $uid;
			$out[ $uid ] = ( isset( $out[ $uid ] ) ? $out[ $uid ] : 0 ) + 1;
		}
		return $out;
	}

	/**
	 * Pure: user ids the automatic job must not attempt again.
	 *
	 * @param array<int,int> $failures User id => failed attempts.
	 * @return int[]
	 */
	public static function givenUp( array $failures ): array {
		$out = array();
		foreach ( $failures as $uid => $n ) {
			if ( (int) $n >= self::MAX_ATTEMPTS ) {
				$out[] = (int) $uid;
			}
		}
		return $out;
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

	/**
	 * Idempotently migrate ONE user's legacy balance (same rules as run()). Called by the Ledger on
	 * every write path, inside the write's own DB transaction, before its first write for the user.
	 * Always records the `migration:user:{id}` marker, so run() skips the user afterwards.
	 *
	 * @return bool True when this call performed the migration step; false when it was already done.
	 */
	public function ensureUser( int $userId ): bool {
		return $this->ledger->migrateLegacyUser( $userId );
	}

	/**
	 * Pure-ish: the legacy balance that should become a batch, or null (no/invalid/non-positive meta,
	 * or the user already has batches, meaning the meta now holds OUR mirror, not the legacy balance).
	 */
	public static function legacyBalance( BatchStore $store, int $userId ): ?Money {
		$raw = $store->getMirror( $userId );
		// Batches normally mean the meta holds OUR mirror; not when it was left untouched while legacy handling was paused.
		$untouched = method_exists( $store, 'legacyUntouched' ) && $store->legacyUntouched( $userId );
		if ( null === $raw || ( $store->hasBatches( $userId ) && ! $untouched ) ) {
			return null;
		}
		try {
			$m = Money::fromNumeric( $raw );
		} catch ( \InvalidArgumentException $e ) {
			return null;
		}
		return $m->isPositive() ? $m : null;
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
