<?php
namespace DrWallet\Tests;

use DrWallet\Features;
use DrWallet\Migration;
use DrWallet\Tests\Support\Factory;
use PHPUnit\Framework\TestCase;

class MigrationTest extends TestCase {

	private function setup_users( Factory $f ): void {
		$f->store->meta = array(
			3 => '25.5',
			1 => '100',
			2 => '0',
			4 => '-5',
			5 => 'oops',
		);
	}

	public function test_dry_run_reports_and_writes_nothing() {
		$f = new Factory();
		$this->setup_users( $f );
		$before = array( $f->store->meta, $f->store->batches, $f->store->operations, $f->store->audit, $f->store->transactions );
		$r      = ( new Migration( $f->ledger, $f->store ) )->run( true );
		$this->assertTrue( $r['dry_run'] );
		$this->assertSame( 5, $r['scanned'] );
		$this->assertSame( 2, $r['to_migrate'] );
		$this->assertSame( 0, $r['migrated'] );
		$this->assertSame( 3, $r['skipped_non_positive'] );
		$this->assertSame( array( 'USD' => '125.50' ), $r['totals'] );
		$this->assertSame( $before, array( $f->store->meta, $f->store->batches, $f->store->operations, $f->store->audit, $f->store->transactions ) );
	}

	public function test_apply_creates_one_open_batch_per_user_and_is_rerunnable() {
		$f = new Factory();
		$this->setup_users( $f );
		$m = new Migration( $f->ledger, $f->store );
		$r = $m->run( false );
		$this->assertSame( 2, $r['migrated'] );
		$this->assertCount( 2, $f->store->batches );
		foreach ( $f->store->batches as $b ) {
			$this->assertSame( 'legacy_migration', $b['source'] );
			$this->assertNull( $b['expires_at'] );
			$this->assertNull( $b['scope'] );
			$this->assertSame( 'USD', $b['currency'] );
			$this->assertSame( $b['amount'], $b['remaining'] );
		}
		$this->assertSame( '100.00', $f->ledger->balance( 1, 'USD' )->toDecimalString( 2 ) );
		$this->assertSame( '25.50', $f->ledger->balance( 3, 'USD' )->toDecimalString( 2 ) );
		$this->assertSame( array(), $f->store->transactions ); // legacy wallet history already has these, no double count.
		$this->assertSame( array( 'credit_legacy_migration', 'credit_legacy_migration' ), array_column( $f->store->audit, 'action' ) );
		$this->assertSame( '25.5', $f->store->meta[3] );
		$this->assertArrayHasKey( 'migration:user:3', $f->store->operations );

		$again = $m->run( false );
		$this->assertSame( 0, $again['to_migrate'] );
		$this->assertSame( 0, $again['migrated'] );
		$this->assertSame( 2, $again['already_migrated'] );
		$this->assertCount( 2, $f->store->batches );
		$this->assertSame( array(), $again['drift'] );
	}

	public function test_dry_run_after_apply_matches_and_skips_migrated() {
		$f = new Factory();
		$this->setup_users( $f );
		$m = new Migration( $f->ledger, $f->store );
		$m->run( false );
		$r = $m->run( true );
		$this->assertSame( 2, $r['already_migrated'] );
		$this->assertSame( 0, $r['to_migrate'] );
	}

	public function test_migrated_users_spent_balance_does_not_get_remigrated() {
		$f = new Factory();
		$f->store->meta = array( 1 => '10' );
		$m = new Migration( $f->ledger, $f->store );
		$m->run( false );
		$f->ledger->debit( 1, 'USD', '10', array( 'idempotency_key' => 'd', 'actor_id' => 1 ) ); // mirror is now "0".
		$this->assertSame( '0', $f->store->meta[1] );
		$this->assertSame( 0, $m->run( false )['migrated'] );
	}

	public function test_drift_is_reported_never_adjusted() {
		$f = new Factory();
		$f->store->meta = array( 1 => '100' );
		$m = new Migration( $f->ledger, $f->store );
		$m->run( false );
		// Somebody (or a leftover process) edits the legacy meta behind our back.
		$f->store->meta[1] = '90';
		$r = $m->reconcile();
		$this->assertSame( 1, $r['checked'] );
		$this->assertSame( array( array( 'user_id' => 1, 'legacy_meta' => '90', 'batch_total' => '100' ) ), $r['mismatches'] );
		$this->assertSame( '90', $f->store->meta[1] ); // untouched.
		$this->assertSame( '100.00', $f->ledger->balance( 1, 'USD' )->toDecimalString( 2 ) );
		// And the migrate report carries the same drift.
		$this->assertCount( 1, $m->run( true )['drift'] );
	}

	public function test_legacy_currency_follows_setting() {
		$f = new Factory( null, 'EGP' );
		$f->store->meta = array( 1 => '500' );
		$r = ( new Migration( $f->ledger, $f->store ) )->run( false );
		$this->assertSame( array( 'EGP' => '500.00' ), $r['totals'] );
		$this->assertSame( '500.00', $f->ledger->balance( 1, 'EGP' )->toDecimalString( 2 ) );
		$this->assertSame( '500', $f->store->meta[1] );
	}

	public function test_batches_finish_in_several_runs_and_are_idempotent() {
		$f = new Factory();
		$f->store->meta = array( 1 => '10', 2 => '20', 3 => '30' );
		$m  = new Migration( $f->ledger, $f->store );
		$r1 = $m->run( false, 2 );
		$this->assertSame( 2, $r1['migrated'] );
		$this->assertTrue( $r1['more'] );
		$r2 = $m->run( false, 2 );
		$this->assertSame( 1, $r2['migrated'] );
		$this->assertFalse( $r2['more'] );
		$r3 = $m->run( false, 2 );
		$this->assertSame( 0, $r3['migrated'] );
		$this->assertFalse( $r3['more'] );
		$this->assertCount( 3, $f->store->batches );
	}

	public function test_skipped_users_are_not_attempted_and_do_not_use_the_limit() {
		$f = new Factory();
		$f->store->meta = array( 1 => '10', 2 => '20', 3 => '30' );
		$m = new Migration( $f->ledger, $f->store );
		$r = $m->run( false, 2, array( 1 ) );
		$this->assertSame( 2, $r['migrated'] );
		$this->assertSame( 1, $r['skipped_failed'] );
		$this->assertFalse( $r['more'] );
		$this->assertArrayNotHasKey( 'migration:user:1', $f->store->operations );
		$this->assertArrayHasKey( 'migration:user:3', $f->store->operations );
	}

	public function test_failing_user_is_given_up_after_max_attempts() {
		$failures = array();
		for ( $i = 1; $i <= Migration::MAX_ATTEMPTS; $i++ ) {
			$this->assertSame( array(), Migration::givenUp( $failures ), 'attempt ' . $i );
			$failures = Migration::nextFailures( $failures, array( 7 => 'boom' ) );
		}
		$this->assertSame( array( 7 => Migration::MAX_ATTEMPTS ), $failures );
		$this->assertSame( array( 7 ), Migration::givenUp( $failures ) );
		$this->assertSame( array( 7 => Migration::MAX_ATTEMPTS, 9 => 1 ), Migration::nextFailures( $failures, array( 9 => 'x' ) ) );
	}
}
