<?php
/**
 * WP-CLI commands. Loaded/registered only when WP_CLI is defined.
 *
 * @package DrWallet
 */

namespace DrWallet;

class CLI {

	/**
	 * Migrate legacy wallet balances into Dr Wallet batches.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Report only, write nothing (default).
	 *
	 * [--apply]
	 * : Perform the migration. Safe to re-run.
	 *
	 * ## EXAMPLES
	 *
	 *     wp dr-wallet migrate --dry-run
	 *     wp dr-wallet migrate --apply
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Flags.
	 */
	public function migrate( $args, $assoc_args ) {
		$apply = ! empty( $assoc_args['apply'] );
		if ( $apply && ! empty( $assoc_args['dry-run'] ) ) {
			\WP_CLI::error( 'Use either --dry-run or --apply, not both.' );
		}
		$report = Plugin::migration()->run( ! $apply );
		\WP_CLI::log( sprintf( 'Mode: %s | legacy currency: %s', $report['dry_run'] ? 'DRY RUN (nothing written)' : 'APPLIED', $report['legacy_currency'] ) );
		\WP_CLI::log( sprintf( 'Scanned: %d | To migrate: %d | Migrated: %d | Already migrated: %d | Skipped (<=0/invalid): %d', $report['scanned'], $report['to_migrate'], $report['migrated'], $report['already_migrated'], $report['skipped_non_positive'] ) );
		foreach ( $report['totals'] as $cur => $total ) {
			\WP_CLI::log( sprintf( 'Total to migrate: %s %s', $total, $cur ) );
		}
		$this->print_drift( $report['drift'] );
		foreach ( $report['errors'] as $uid => $msg ) {
			\WP_CLI::warning( sprintf( 'User %d: %s', $uid, $msg ) );
		}
		\WP_CLI::success( $report['dry_run'] ? 'Dry run finished.' : 'Migration finished.' );
	}

	/**
	 * List users whose `_current_woo_wallet_balance` differs from their batch total (report only).
	 *
	 * ## EXAMPLES
	 *
	 *     wp dr-wallet reconcile
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Flags.
	 */
	public function reconcile( $args, $assoc_args ) {
		$r = Plugin::migration()->reconcile();
		\WP_CLI::log( sprintf( 'Checked %d users with batches (legacy currency %s).', $r['checked'], $r['legacy_currency'] ) );
		$this->print_drift( $r['mismatches'] );
		if ( empty( $r['mismatches'] ) ) {
			\WP_CLI::success( 'No mismatches.' );
		}
	}

	/** @param array[] $drift Drift rows. */
	private function print_drift( array $drift ) {
		if ( empty( $drift ) ) {
			return;
		}
		\WP_CLI::warning( sprintf( 'Drift detected for %d user(s); nothing was adjusted.', count( $drift ) ) );
		\WP_CLI\Utils\format_items( 'table', $drift, array( 'user_id', 'legacy_meta', 'batch_total' ) );
	}
}
