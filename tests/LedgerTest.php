<?php
namespace DrWallet\Tests;

use DrWallet\Allocation;
use DrWallet\FeatureDisabled;
use DrWallet\InsufficientBalance;
use DrWallet\InvalidOperation;
use DrWallet\Money;
use DrWallet\NotAuthorized;
use DrWallet\Tests\Support\FakeOrder;
use DrWallet\Tests\Support\Factory;
use PHPUnit\Framework\TestCase;

class LedgerTest extends TestCase {

	/** @var Factory */
	private $f;

	protected function setUp(): void {
		$this->f = new Factory();
	}

	private function bal( int $u, string $c = 'USD' ): string {
		return $this->f->ledger->balance( $u, $c )->toDecimalString( 2 );
	}

	public function test_credit_creates_batch_transaction_and_mirror() {
		$r = $this->f->credit( 5, 'usd', '25.5' );
		$this->assertSame( '25.50', $this->bal( 5 ) );
		$this->assertCount( 1, $this->f->store->batches );
		$this->assertSame( 'USD', $this->f->store->batches[ $r['batch_id'] ]['currency'] );
		$tx = $this->f->store->transactions[ $r['transaction_id'] ];
		$this->assertSame( 'credit', $tx['category'] );
		$this->assertSame( 'wallet_' . 'topup', $tx['mode'] );
		$this->assertSame( '25.5', $this->f->store->meta[5] );
	}

	public function test_mirror_only_tracks_legacy_currency() {
		$this->f->credit( 5, 'USD', '10' );
		$this->f->credit( 5, 'EGP', '500' );
		$this->assertSame( '10', $this->f->store->meta[5] );
		$this->assertSame( '500.00', $this->bal( 5, 'EGP' ) );
	}

	public function test_credit_validation() {
		foreach ( array( '0', '-1' ) as $bad ) {
			try {
				$this->f->credit( 5, 'USD', $bad );
				$this->fail( 'accepted' );
			} catch ( InvalidOperation $e ) {
				$this->addToAssertionCount( 1 );
			}
		}
		$this->expectException( \InvalidArgumentException::class );
		$this->f->ledger->credit( 5, 'USD', '1', 'topup', array() ); // no idempotency key.
	}

	public function test_admin_credit_needs_capability_and_is_audited() {
		try {
			$this->f->ledger->credit( 5, 'USD', '5', 'admin', array( 'idempotency_key' => 'a1', 'actor_id' => 2 ) );
			$this->fail( 'allowed' );
		} catch ( NotAuthorized $e ) {
			$this->assertSame( array(), $this->f->store->batches );
		}
		$this->f->ledger->credit( 5, 'USD', '5', 'admin', array( 'idempotency_key' => 'a2', 'actor_id' => 1, 'reason' => 'goodwill' ) );
		$this->assertSame( 'credit_admin', $this->f->store->audit[0]['action'] );
		$this->assertSame( 1, $this->f->store->audit[0]['actor_id'] );
		$this->assertSame( 5, $this->f->store->audit[0]['user_id'] );
	}

	public function test_expires_at_must_be_in_the_future() {
		$this->expectException( \InvalidArgumentException::class );
		$this->f->credit( 5, 'USD', '5', array( 'expires_at' => '2025-01-01 00:00:00' ) );
	}

	public function test_debit_consumes_expiring_batches_first_and_exhausts() {
		$open    = $this->f->credit( 5, 'USD', '10' );
		$expires = $this->f->credit( 5, 'USD', '4', array( 'expires_at' => '2026-02-01 00:00:00' ) );
		$r       = $this->f->ledger->debit( 5, 'USD', '6', array( 'idempotency_key' => 'd1', 'actor_id' => 1 ) );
		$this->assertSame( '0.00000000', $this->f->store->batches[ $expires['batch_id'] ]['remaining'] );
		$this->assertSame( 'exhausted', $this->f->store->batches[ $expires['batch_id'] ]['status'] );
		$this->assertSame( '8.00000000', $this->f->store->batches[ $open['batch_id'] ]['remaining'] );
		$this->assertSame( '8.00', $this->bal( 5 ) );
		$this->assertCount( 2, $r['batches'] );
		$this->assertCount( 2, $this->f->store->usages );
		$this->assertSame( 'admin_debit', array_values( $this->f->store->usages )[0]['kind'] );
		$this->assertSame( 'wallet_admin_debit', $this->f->store->transactions[ $r['transaction_id'] ]['mode'] );
		$this->assertSame( '8', $this->f->store->meta[5] );
	}

	public function test_insufficient_balance_throws_and_writes_nothing() {
		$this->f->credit( 5, 'USD', '10' );
		$before = $this->f->store->batches;
		$opsBefore = $this->f->store->operations;
		try {
			$this->f->ledger->debit( 5, 'USD', '10.01', array( 'idempotency_key' => 'd2', 'actor_id' => 1 ) );
			$this->fail( 'no exception' );
		} catch ( InsufficientBalance $e ) {
			$this->assertSame( $before, $this->f->store->batches );
			$this->assertSame( $opsBefore, $this->f->store->operations ); // key not burnt.
			$this->assertCount( 1, $this->f->store->transactions );
		}
		// Expired-by-time batches are not spendable even before the cron runs.
		$f = new Factory();
		$f->credit( 6, 'USD', '5', array( 'expires_at' => '2026-01-02 00:00:00' ) );
		$f->now = '2026-01-03 00:00:00';
		$this->expectException( InsufficientBalance::class );
		$f->ledger->debit( 6, 'USD', '1', array( 'idempotency_key' => 'x', 'actor_id' => 1 ) );
	}

	public function test_idempotency_same_key_twice_is_one_write() {
		$a = $this->f->ledger->credit( 5, 'USD', '10', 'topup', array( 'idempotency_key' => 'k1' ) );
		$b = $this->f->ledger->credit( 5, 'USD', '10', 'topup', array( 'idempotency_key' => 'k1' ) );
		$this->assertSame( $a, $b );
		$this->assertCount( 1, $this->f->store->batches );
		$this->assertCount( 1, $this->f->store->transactions );
		$this->assertSame( '10.00', $this->bal( 5 ) );

		$d1 = $this->f->ledger->debit( 5, 'USD', '3', array( 'idempotency_key' => 'k2', 'actor_id' => 1 ) );
		$d2 = $this->f->ledger->debit( 5, 'USD', '3', array( 'idempotency_key' => 'k2', 'actor_id' => 1 ) );
		$this->assertSame( $d1, $d2 );
		$this->assertSame( '7.00', $this->bal( 5 ) );
		$this->assertCount( 1, $this->f->store->usages );
	}

	public function test_key_reused_by_another_operation_is_refused_not_returned() {
		$b = $this->f->credit( 7, 'USD', '20' );
		// A caller-supplied key equal to the internal spend key must not make the order look paid.
		$this->f->ledger->credit( 7, 'USD', '1', 'topup', array( 'idempotency_key' => 'order:55:spend' ) );
		$alloc = new Allocation(
			'USD',
			array( array( 'batch_id' => $b['batch_id'], 'currency' => 'USD', 'batch_amount' => Money::fromDecimalString( '5' ), 'order_amount' => Money::fromDecimalString( '5' ) ) )
		);
		$this->expectException( InvalidOperation::class );
		$this->f->ledger->spendForOrder( new FakeOrder( 55, 7 ), $alloc );
	}

	public function test_amount_above_column_capacity_is_refused() {
		$this->expectException( InvalidOperation::class );
		$this->f->credit( 5, 'USD', '100000000' );
	}

	public function test_corrupt_scope_restricts_to_nothing() {
		$this->assertNull( \DrWallet\Scope::decode( null ) );
		$this->assertNull( \DrWallet\Scope::decode( '' ) );
		$this->assertSame( array( 'products' => array(), 'categories' => array() ), \DrWallet\Scope::decode( '{not json' ) );
	}

	public function test_transfer_happy_path() {
		$this->f->credit( 1, 'USD', '10', array( 'expires_at' => '2026-02-01 00:00:00' ) );
		$this->f->credit( 1, 'USD', '10' );
		$r = $this->f->ledger->transfer( 1, 2, 'USD', '12', array( 'idempotency_key' => 't1' ) );
		$this->assertSame( '8.00', $this->bal( 1 ) );
		$this->assertSame( '12.00', $this->bal( 2 ) );
		$recv = $this->f->store->batches[ $r['batch_id'] ];
		$this->assertSame( 'transfer_in', $recv['source'] );
		$this->assertNull( $recv['expires_at'] );
		$this->assertNull( $recv['scope'] );
		$this->assertSame( 'wallet_transfer', $this->f->store->transactions[ $r['debit_transaction'] ]['mode'] );
		$this->assertSame( 'credit', $this->f->store->transactions[ $r['credit_transaction'] ]['category'] );
		// Replay does nothing.
		$this->f->ledger->transfer( 1, 2, 'USD', '12', array( 'idempotency_key' => 't1' ) );
		$this->assertSame( '8.00', $this->bal( 1 ) );
	}

	public function test_transfer_refuses_self_and_non_positive() {
		$this->f->credit( 1, 'USD', '10' );
		foreach ( array( array( 1, 1, '5' ), array( 1, 2, '0' ), array( 1, 2, '-3' ) ) as $i => $args ) {
			try {
				$this->f->ledger->transfer( $args[0], $args[1], 'USD', $args[2], array( 'idempotency_key' => 'bad' . $i ) );
				$this->fail( 'accepted' );
			} catch ( InvalidOperation $e ) {
				$this->addToAssertionCount( 1 );
			}
		}
		$this->assertSame( '10.00', $this->bal( 1 ) );
		$this->assertSame( '0.00', $this->bal( 2 ) );
	}

	public function test_transfer_never_moves_scoped_batches_and_fails_when_short() {
		$this->f->credit( 1, 'USD', '50', array( 'scope' => array( 'products' => array( 9 ), 'categories' => array() ) ) );
		$this->f->credit( 1, 'USD', '5' );
		$this->expectException( InsufficientBalance::class );
		$this->f->ledger->transfer( 1, 2, 'USD', '6', array( 'idempotency_key' => 't2' ) );
	}

	public function test_rollback_on_exception_leaves_state_unchanged() {
		$this->f->credit( 1, 'USD', '10' );
		$snapshot = array( $this->f->store->batches, $this->f->store->usages, $this->f->store->transactions, $this->f->store->operations, $this->f->store->meta, $this->f->store->audit );
		// Fail late: after batch update, tx insert and usage, while writing the audit row of the debit.
		$this->f->store->failOn = 'insertAudit';
		try {
			$this->f->ledger->debit( 1, 'USD', '4', array( 'idempotency_key' => 'rb', 'actor_id' => 1 ) );
			$this->fail( 'no exception' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'boom in insertAudit', $e->getMessage() );
		}
		$after = array( $this->f->store->batches, $this->f->store->usages, $this->f->store->transactions, $this->f->store->operations, $this->f->store->meta, $this->f->store->audit );
		$this->assertSame( $snapshot, $after );
		// Key was rolled back too, so a retry succeeds.
		$this->f->ledger->debit( 1, 'USD', '4', array( 'idempotency_key' => 'rb', 'actor_id' => 1 ) );
		$this->assertSame( '6.00', $this->bal( 1 ) );

		// Transfer fails after the sender was debited: receiver untouched, sender restored.
		$this->f->store->failOn = 'insertBatch';
		try {
			$this->f->ledger->transfer( 1, 2, 'USD', '2', array( 'idempotency_key' => 'rb2' ) );
			$this->fail( 'no exception' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( '6.00', $this->bal( 1 ) );
			$this->assertSame( '0.00', $this->bal( 2 ) );
		}
	}

	public function test_spend_for_order_debits_exact_allocation_and_is_idempotent() {
		$b1 = $this->f->credit( 7, 'USD', '5', array( 'expires_at' => '2026-02-01 00:00:00' ) );
		$b2 = $this->f->credit( 7, 'EGP', '1000' );
		$allocation = Allocation::fromArray(
			array(
				'order_currency' => 'USD',
				'rate'           => '50',
				'total'          => '7.00',
				'lines'          => array(
					array( 'batch_id' => $b1['batch_id'], 'currency' => 'USD', 'batch_amount' => '5.00', 'order_amount' => '5.00' ),
					array( 'batch_id' => $b2['batch_id'], 'currency' => 'EGP', 'batch_amount' => '100.00', 'order_amount' => '2.00' ),
				),
			)
		);
		$order = new FakeOrder( 99, 7 );
		$r1    = $this->f->ledger->spendForOrder( $order, $allocation );
		$r2    = $this->f->ledger->spendForOrder( $order, $allocation );
		$this->assertSame( $r1, $r2 );
		$this->assertSame( '0.00', $this->bal( 7 ) );
		$this->assertSame( '900.00', $this->bal( 7, 'EGP' ) );
		$this->assertSame( 'exhausted', $this->f->store->batches[ $b1['batch_id'] ]['status'] );
		// Cross-currency row records the original order amount, currency and the rate used.
		$egpTx = null;
		foreach ( $this->f->store->transactions as $tx ) {
			if ( 'wallet_payment' === $tx['mode'] && 'EGP' === $tx['currency'] ) {
				$egpTx = $tx;
			}
		}
		$this->assertSame( '2.00000000', $egpTx['original_amount'] );
		$this->assertSame( 'USD', $egpTx['original_currency'] );
		$this->assertSame( '50', $egpTx['original_rate'] );
		$this->assertSame( '100.00000000', $egpTx['amount'] );
		$this->assertArrayHasKey( 'order:99:spend', $this->f->store->operations );
	}

	public function test_spend_for_order_fails_atomically_when_a_batch_changed() {
		$b1 = $this->f->credit( 7, 'USD', '5' );
		$b2 = $this->f->credit( 7, 'USD', '1' );
		$alloc = new Allocation(
			'USD',
			array(
				array( 'batch_id' => $b1['batch_id'], 'currency' => 'USD', 'batch_amount' => Money::fromDecimalString( '5' ), 'order_amount' => Money::fromDecimalString( '5' ) ),
				array( 'batch_id' => $b2['batch_id'], 'currency' => 'USD', 'batch_amount' => Money::fromDecimalString( '2' ), 'order_amount' => Money::fromDecimalString( '2' ) ),
			)
		);
		try {
			$this->f->ledger->spendForOrder( new FakeOrder( 1, 7 ), $alloc );
			$this->fail( 'no exception' );
		} catch ( InsufficientBalance $e ) {
			$this->assertSame( '6.00', $this->bal( 7 ) );
			$this->assertCount( 2, $this->f->store->transactions );
		}
	}

	public function test_refund_to_wallet_creates_expiring_batch_idempotently() {
		$this->f->options['dr_wallet_refund_expiry_days'] = 30;
		$order = new FakeOrder( 12, 3 );
		$a     = $this->f->ledger->refundToWallet( $order, '9.5', 'USD' );
		$b     = $this->f->ledger->refundToWallet( $order, '9.50', 'USD' );
		$this->assertSame( $a, $b );
		$batch = $this->f->store->batches[ $a['batch_id'] ];
		$this->assertSame( 'refund', $batch['source'] );
		$this->assertSame( '2026-01-31 00:00:00', $batch['expires_at'] );
		$this->assertArrayHasKey( 'order:12:refund:9.5:USD', $this->f->store->operations );
		$this->assertSame( '9.50', $this->bal( 3 ) );
		$this->assertSame( 'wallet_refund', $this->f->store->transactions[ $a['transaction_id'] ]['mode'] );

		$this->f->options['dr_wallet_refund_expiry_days'] = 0;
		$c = $this->f->ledger->refundToWallet( $order, '1', 'USD' );
		$this->assertNull( $this->f->store->batches[ $c['batch_id'] ]['expires_at'] );
	}

	public function test_cashback_once_per_order() {
		$order = new FakeOrder( 40, 3 );
		$this->f->ledger->cashback( $order, '2.5', 'EGP', 10 );
		$this->f->ledger->cashback( $order, '2.5', 'EGP', 10 );
		$this->assertSame( '2.50', $this->bal( 3, 'EGP' ) );
		$this->assertArrayHasKey( 'cashback:order:40', $this->f->store->operations );
		$this->assertSame( '2026-01-11 00:00:00', array_values( $this->f->store->batches )[0]['expires_at'] );
	}

	public function test_disabled_features_short_circuit() {
		foreach ( array( 'transfers', 'refunds', 'cashback', 'withdrawals', 'wallet_payment' ) as $feature ) {
			$this->f->features[ $feature ] = false;
		}
		$counts = function () {
			return array( count( $this->f->store->batches ), count( $this->f->store->operations ) );
		};
		$this->f->credit( 1, 'USD', '10' );
		$before = $counts();
		$o      = new FakeOrder( 1, 1 );
		$calls  = array(
			function () {
				$this->f->ledger->transfer( 1, 2, 'USD', '1', array( 'idempotency_key' => 'z' ) );
			},
			function () use ( $o ) {
				$this->f->ledger->refundToWallet( $o, '1', 'USD' );
			},
			function () use ( $o ) {
				$this->f->ledger->cashback( $o, '1', 'USD' );
			},
			function () {
				$this->f->ledger->requestWithdrawal( 1, 'USD', '1', array( 'idempotency_key' => 'w' ) );
			},
			function () use ( $o ) {
				$this->f->ledger->spendForOrder( $o, array( 'order_currency' => 'USD', 'lines' => array() ) );
			},
		);
		foreach ( $calls as $call ) {
			try {
				$call();
				$this->fail( 'ran while disabled' );
			} catch ( FeatureDisabled $e ) {
				$this->addToAssertionCount( 1 );
			}
		}
		$this->assertSame( $before, $counts() );
	}

	public function test_rejected_withdrawal_keeps_the_expiry_of_the_held_credit() {
		$this->f->credit( 4, 'USD', '30', array( 'expires_at' => '2030-01-10 00:00:00' ) );
		$r = $this->f->ledger->requestWithdrawal( 4, 'USD', '30', array( 'idempotency_key' => 'wx' ) );
		$this->f->ledger->decideWithdrawal( $r['withdrawal_id'], 'reject', 1 );
		$this->assertCount( 1, $this->f->store->batches );
		$b = array_values( $this->f->store->batches )[0];
		$this->assertSame( '2030-01-10 00:00:00', $b['expires_at'] );
		$this->assertSame( 'active', $b['status'] );
		$this->assertSame( '30.00', $this->bal( 4 ) );
	}

	public function test_a_withdrawal_without_a_recorded_hold_is_returned_as_before() {
		$this->f->credit( 4, 'USD', '20' );
		$r = $this->f->ledger->requestWithdrawal( 4, 'USD', '15', array( 'idempotency_key' => 'wo' ) );
		$this->f->store->withdrawals[ $r['withdrawal_id'] ]['hold_batches'] = null; // Made before this version.
		$this->f->ledger->decideWithdrawal( $r['withdrawal_id'], 'reject', 1 );
		$this->assertSame( '20.00', $this->bal( 4 ) );
		$this->assertSame( array( 'withdrawal_refund' ), array_values( array_filter( array_column( $this->f->store->batches, 'source' ), function ( $s ) { return 'withdrawal_refund' === $s; } ) ) );
	}

	public function test_withdrawal_request_holds_funds_and_reject_returns_them() {
		$this->f->credit( 4, 'USD', '20' );
		$r = $this->f->ledger->requestWithdrawal( 4, 'USD', '15', array( 'idempotency_key' => 'w1', 'note' => 'PayPal' ) );
		$this->assertSame( '5.00', $this->bal( 4 ) );
		$this->assertSame( 'pending', $this->f->store->withdrawals[ $r['withdrawal_id'] ]['status'] );
		$this->assertSame( 'wallet_withdrawal', $this->f->store->transactions[ $r['transaction_id'] ]['mode'] );
		// Replay of the request does not hold twice.
		$this->f->ledger->requestWithdrawal( 4, 'USD', '15', array( 'idempotency_key' => 'w1' ) );
		$this->assertSame( '5.00', $this->bal( 4 ) );

		$d = $this->f->ledger->decideWithdrawal( $r['withdrawal_id'], 'reject', 1, 'no docs' );
		$this->assertSame( 'rejected', $d['status'] );
		$this->assertSame( '20.00', $this->bal( 4 ) );
		// Given back to the batch it was held from (no new batch): its source and expiry are kept.
		$this->assertCount( 1, $this->f->store->batches );
		$this->assertSame( 1, $this->f->store->withdrawals[ $r['withdrawal_id'] ]['processed_by'] );
		$actions = array_column( $this->f->store->audit, 'action' );
		$this->assertContains( 'withdrawal_rejected', $actions );
		// Idempotent: same decision again = no second credit; opposite decision = error.
		$this->f->ledger->decideWithdrawal( $r['withdrawal_id'], 'reject', 1 );
		$this->assertSame( '20.00', $this->bal( 4 ) );
		$this->expectException( InvalidOperation::class );
		$this->f->ledger->decideWithdrawal( $r['withdrawal_id'], 'approve', 1 );
	}

	public function test_withdrawal_approve_keeps_debit_and_needs_capability() {
		$this->f->credit( 4, 'USD', '20' );
		$r = $this->f->ledger->requestWithdrawal( 4, 'USD', '15', array( 'idempotency_key' => 'w2' ) );
		try {
			$this->f->ledger->decideWithdrawal( $r['withdrawal_id'], 'approve', 2 );
			$this->fail( 'allowed' );
		} catch ( NotAuthorized $e ) {
			$this->assertSame( 'pending', $this->f->store->withdrawals[ $r['withdrawal_id'] ]['status'] );
		}
		$d = $this->f->ledger->decideWithdrawal( $r['withdrawal_id'], 'approve', 1, 'paid' );
		$this->assertSame( 'approved', $d['status'] );
		$this->assertSame( '5.00', $this->bal( 4 ) );
		$this->assertContains( 'withdrawal_approved', array_column( $this->f->store->audit, 'action' ) );
	}
}
