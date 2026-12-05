<?php
namespace DrWallet\Tests;

use DrWallet\Migration;
use DrWallet\Scope;
use DrWallet\Tests\Support\Factory;
use PHPUnit\Framework\TestCase;

class LegacyEnsureTest extends TestCase {

	private function legacyBatches( Factory $f, int $user ): array {
		return array_values(
			array_filter(
				$f->store->batches,
				static function ( $b ) use ( $user ) {
					return $b['user_id'] === $user && 'legacy_migration' === $b['source'];
				}
			)
		);
	}

	public function test_first_write_migrates_legacy_balance_exactly_once() {
		$f                 = new Factory();
		$f->store->meta[7] = '40.5';
		$f->credit( 7, 'USD', '10' );
		$this->assertCount( 1, $this->legacyBatches( $f, 7 ) );
		$this->assertSame( '50.50', $f->ledger->balance( 7, 'USD' )->toDecimalString( 2 ) );
		$this->assertSame( '50.5', $f->store->meta[7] );
		$this->assertArrayHasKey( 'migration:user:7', $f->store->operations );

		$f->credit( 7, 'USD', '1' );
		$this->assertCount( 1, $this->legacyBatches( $f, 7 ) );
		$this->assertSame( '51.50', $f->ledger->balance( 7, 'USD' )->toDecimalString( 2 ) );
	}

	public function test_later_migration_run_does_not_double_count() {
		$f                 = new Factory();
		$f->store->meta[7] = '40';
		$f->credit( 7, 'USD', '10' );
		$r = ( new Migration( $f->ledger, $f->store ) )->run( false );
		$this->assertSame( 0, $r['migrated'] );
		$this->assertSame( 1, $r['already_migrated'] );
		$this->assertSame( '50.00', $f->ledger->balance( 7, 'USD' )->toDecimalString( 2 ) );
	}

	public function test_debit_after_legacy_balance_uses_it() {
		$f                 = new Factory();
		$f->store->meta[7] = '40';
		$f->ledger->debit( 7, 'USD', '15', array( 'actor_id' => 1, 'idempotency_key' => 'd1' ) );
		$this->assertSame( '25.00', $f->ledger->balance( 7, 'USD' )->toDecimalString( 2 ) );
		$this->assertSame( '25', $f->store->meta[7] );
	}

	public function test_transfer_migrates_both_users() {
		$f                 = new Factory();
		$f->store->meta[7] = '5';
		$f->store->meta[8] = '6';
		$f->ledger->transfer( 7, 8, 'USD', '2', array( 'idempotency_key' => 't1' ) );
		$this->assertCount( 1, $this->legacyBatches( $f, 7 ) );
		$this->assertCount( 1, $this->legacyBatches( $f, 8 ) );
		$this->assertSame( '3.00', $f->ledger->balance( 7, 'USD' )->toDecimalString( 2 ) );
		$this->assertSame( '8.00', $f->ledger->balance( 8, 'USD' )->toDecimalString( 2 ) );
	}

	public function test_withdrawal_request_migrates_first() {
		$f                 = new Factory();
		$f->store->meta[7] = '30';
		$f->ledger->requestWithdrawal( 7, 'USD', '10', array( 'idempotency_key' => 'w1' ) );
		$this->assertCount( 1, $this->legacyBatches( $f, 7 ) );
		$this->assertSame( '20.00', $f->ledger->balance( 7, 'USD' )->toDecimalString( 2 ) );
	}

	public function test_no_legacy_balance_still_writes_marker_and_no_batch() {
		$f = new Factory();
		$f->credit( 9, 'USD', '3' );
		$this->assertCount( 0, $this->legacyBatches( $f, 9 ) );
		$this->assertArrayHasKey( 'migration:user:9', $f->store->operations );
	}

	public function test_ensure_user_is_idempotent_outside_a_transaction() {
		$f                 = new Factory();
		$f->store->meta[7] = '12';
		$m                 = new Migration( $f->ledger, $f->store );
		$this->assertTrue( $m->ensureUser( 7 ) );
		$this->assertFalse( $m->ensureUser( 7 ) );
		$this->assertCount( 1, $this->legacyBatches( $f, 7 ) );
	}

	public function test_user_with_batches_but_no_marker_is_not_migrated_from_own_mirror() {
		$f                 = new Factory();
		$f->store->batches[99] = array( 'id' => 99, 'user_id' => 7, 'currency' => 'USD', 'amount' => '10.00000000', 'remaining' => '10.00000000', 'expires_at' => null, 'scope' => null, 'source' => 'topup', 'status' => 'active', 'expiry_notified_at' => null, 'created_at' => '2025-01-01 00:00:00', 'created_by' => 0, 'reason' => null, 'notify_customer' => 0 );
		$f->store->meta[7]    = '10';
		$f->credit( 7, 'USD', '1' );
		$this->assertCount( 0, $this->legacyBatches( $f, 7 ) );
		$this->assertSame( '11.00', $f->ledger->balance( 7, 'USD' )->toDecimalString( 2 ) );
	}

	public function test_failed_write_rolls_back_the_migration() {
		$f                 = new Factory();
		$f->store->meta[7] = '30';
		try {
			$f->ledger->debit( 7, 'USD', '100', array( 'actor_id' => 1, 'idempotency_key' => 'd2' ) );
			$this->fail( 'expected InsufficientBalance' );
		} catch ( \DrWallet\InsufficientBalance $e ) {
			$this->assertSame( array(), $f->store->batches );
			$this->assertArrayNotHasKey( 'migration:user:7', $f->store->operations );
			$this->assertSame( '30', $f->store->meta[7] );
		}
	}

	public function test_debit_scope_filter_only_hits_contained_scopes() {
		$f = new Factory();
		$f->credit( 4, 'USD', '10', array( 'scope' => array( 'categories' => array( 3 ) ) ) );
		$f->credit( 4, 'USD', '10' );
		$f->ledger->debit( 4, 'USD', '5', array( 'actor_id' => 1, 'idempotency_key' => 'sf1', 'scope_filter' => array( 'categories' => array( 3, 4 ) ) ) );
		$byScope = array();
		foreach ( $f->store->batches as $b ) {
			$byScope[ null === $b['scope'] ? 'open' : 'cat' ] = $b['remaining'];
		}
		$this->assertSame( '5.00000000', $byScope['cat'] );
		$this->assertSame( '10.00000000', $byScope['open'] );
		$this->expectException( \DrWallet\InsufficientBalance::class );
		$f->ledger->debit( 4, 'USD', '6', array( 'actor_id' => 1, 'idempotency_key' => 'sf2', 'scope_filter' => array( 'categories' => array( 3 ) ) ) );
	}

	public function test_debit_with_empty_or_junk_scope_filter_debits_nothing() {
		$f = new Factory();
		$f->credit( 4, 'USD', '10' );
		foreach ( array( '', 'junk', array() ) as $i => $filter ) {
			try {
				$f->ledger->debit( 4, 'USD', '1', array( 'actor_id' => 1, 'idempotency_key' => 'sfj' . $i, 'scope_filter' => $filter ) );
				$this->fail( 'expected InsufficientBalance' );
			} catch ( \DrWallet\InsufficientBalance $e ) {
				$this->assertSame( '10.00', $f->ledger->balance( 4, 'USD' )->toDecimalString( 2 ) );
			}
		}
	}

	public function test_scope_contained_in_and_from_input() {
		$this->assertFalse( Scope::containedIn( null, array( 'products' => array( 1 ), 'categories' => array() ) ) );
		$this->assertTrue( Scope::containedIn( array( 'products' => array( 1 ), 'categories' => array() ), array( 'products' => array( 1, 2 ), 'categories' => array() ) ) );
		$this->assertFalse( Scope::containedIn( array( 'products' => array( 1, 3 ), 'categories' => array() ), array( 'products' => array( 1, 2 ), 'categories' => array() ) ) );
		$this->assertNull( Scope::fromInput( array(), '' ) );
		$this->assertNull( Scope::fromInput( array( '0', 'x', '-3' ), array() ) );
		$this->assertSame( array( 'products' => array( 5, 9 ), 'categories' => array( 2 ) ), Scope::fromInput( array( '5', '9', '5' ), '2, abc' ) );
		$this->assertSame( 'Products: #5 | Categories: Shoes', Scope::summary( array( 'products' => array( 5 ), 'categories' => array( 2 ) ), array( 'c:2' => 'Shoes' ) ) );
	}
}
