<?php
namespace DrWallet\Tests;

use DrWallet\Allocation;
use DrWallet\Expiry;
use DrWallet\InsufficientBalance;
use DrWallet\Ledger;
use DrWallet\Money;
use DrWallet\PlatformCredits;
use DrWallet\Tests\Support\Factory;
use DrWallet\Tests\Support\FakeOrder;
use PHPUnit\Framework\TestCase;

class PlatformCreditsTest extends TestCase {

	/** @var Factory */
	private $f;
	/** @var PlatformCredits */
	private $p;
	/** @var array<string,int> */
	private $users = array( 'buyer@example.com' => 7, '01001234567' => 8 );

	protected function setUp(): void {
		$this->f                                 = new Factory();
		$this->f->features['platform_cashback'] = true;
		$this->p                                 = $this->make();
	}

	private function make( array $deps = array() ): PlatformCredits {
		return new PlatformCredits(
			$this->f->ledger,
			$deps + array(
				'features'     => function ( string $k ): bool {
					return ! empty( $this->f->features[ $k ] );
				},
				'resolve_user' => function ( string $kind, string $value ): int {
					if ( 'id' === $kind ) {
						return in_array( (int) $value, array( 5, 6, 7, 8 ), true ) ? (int) $value : 0;
					}
					return isset( $this->users[ $value ] ) ? $this->users[ $value ] : 0;
				},
				'text'         => static function ( string $kind, array $a ): string {
					return 'credit' === $kind ? 'كاش باك (المرجع ' . $a['ref'] . ')' : '';
				},
			)
		);
	}

	private function credit( array $over = array() ): array {
		return $this->p->credit(
			$over + array(
				'user'       => 5,
				'amount'     => '12.50',
				'currency'   => 'USD',
				'expires_at' => '2026-02-01T00:00:00Z',
				'ref'        => '1001',
				'source'     => 'safe_review_cashback',
			)
		);
	}

	public function test_off_by_default_answers_feature_disabled_and_writes_nothing() {
		$this->f->features['platform_cashback'] = false;
		foreach ( array( $this->credit(), $this->p->cancel( '1001' ), $this->p->credits( 5 ), $this->p->balance( 5 ) ) as $r ) {
			$this->assertFalse( $r['ok'] );
			$this->assertSame( 'feature_disabled', $r['error'] );
		}
		$this->assertCount( 0, $this->f->store->batches );
	}

	public function test_not_ready_answers_unavailable() {
		$p = $this->make( array( 'ready' => static function (): bool {
			return false;
		} ) );
		$this->assertSame( 'unavailable', $p->balance( 5 )['error'] );
	}

	public function test_credit_once_per_ref_and_replay_returns_same_transaction() {
		$a = $this->credit();
		$this->assertTrue( $a['ok'] );
		$this->assertFalse( $a['duplicate'] );
		$this->assertSame( '12.50', $a['amount'] );
		$this->assertSame( '12.50', $a['balance'] );
		$this->assertSame( '12.50', $a['cashback'] );
		$this->assertSame( '2026-02-01T00:00:00Z', $a['expires_at'] );
		$this->assertSame( 'active', $a['status'] );
		$this->assertSame( 'safe_review_cashback', $a['source'] );
		$tx = $this->f->store->transactions[ $a['transaction_id'] ];
		$this->assertSame( 'credit', $tx['category'] );
		$this->assertSame( 'wallet_cashback', $tx['mode'] );
		$this->assertSame( 'كاش باك (المرجع 1001)', $tx['details'] );
		$batch = $this->f->store->batches[ $a['credit_id'] ];
		$this->assertSame( Ledger::PLATFORM_SOURCE, $batch['source'] );
		$this->assertSame( '1001', $batch['reason'] );

		$b = $this->credit( array( 'expires_at' => '2026-03-01T00:00:00Z' ) ); // A retry computed later.
		$this->assertTrue( $b['ok'] );
		$this->assertTrue( $b['duplicate'] );
		$this->assertSame( $a['transaction_id'], $b['transaction_id'] );
		$this->assertSame( $a['credit_id'], $b['credit_id'] );
		$this->assertSame( '2026-02-01T00:00:00Z', $b['expires_at'] );
		$this->assertCount( 1, $this->f->store->batches );
		$this->assertSame( '12.50', $b['balance'] );
	}

	public function test_same_ref_for_another_credit_is_a_conflict() {
		$this->credit();
		$this->assertSame( 'ref_conflict', $this->credit( array( 'amount' => '13' ) )['error'] );
		$this->assertSame( 'ref_conflict', $this->credit( array( 'user' => 6 ) )['error'] );
		$this->assertSame( 'ref_conflict', $this->credit( array( 'currency' => 'EGP' ) )['error'] );
		$this->assertTrue( $this->credit( array( 'amount' => '12.5' ) )['duplicate'] );
		$this->assertCount( 1, $this->f->store->batches );
	}

	public function test_note_is_the_history_text() {
		$r = $this->credit( array( 'note' => '  <b>Review</b>   cashback  ' ) );
		$this->assertSame( 'Review cashback', $this->f->store->transactions[ $r['transaction_id'] ]['details'] );
	}

	public function test_guest_by_billing_email_or_phone() {
		$this->assertSame( 7, $this->credit( array( 'user' => 'buyer@example.com', 'ref' => 'A1' ) )['user_id'] );
		$this->assertSame( 8, $this->credit( array( 'user' => '01001234567', 'ref' => 'A2' ) )['user_id'] );
		$this->assertSame( 'user_not_found', $this->credit( array( 'user' => 'nobody@example.com', 'ref' => 'A3' ) )['error'] );
		$this->assertSame( 'user_not_found', $this->credit( array( 'user' => 99, 'ref' => 'A4' ) )['error'] );
		$this->assertSame( 'invalid_user', $this->credit( array( 'user' => null, 'ref' => 'A5' ) )['error'] );
		$this->assertSame( 8, $this->credit( array( 'user' => array( 'phone' => '01001234567' ), 'ref' => 'A7' ) )['user_id'] );
		$this->assertSame( 6, $this->credit( array( 'user' => array( 'id' => 6 ), 'ref' => 'A8' ) )['user_id'] );
		$this->assertSame( 6, $this->credit( array( 'user' => '6', 'ref' => 'A9' ) )['user_id'] );
		foreach ( array( array(), array( 'id' => 0 ), array( 'name' => 'x' ), array( 'id' => 5, 'email' => 'a@b.c' ), true, 1.5, 0, '  ' ) as $i => $bad ) {
			$this->assertSame( 'invalid_user', $this->credit( array( 'user' => $bad, 'ref' => 'B' . $i ) )['error'], 'case ' . $i );
		}
		$this->assertSame( array( 'phone', '201001234567' ), PlatformCredits::userRef( array( 'phone' => '201001234567' ) ) );
		$this->assertSame( array( 'phone', '+201001234567' ), PlatformCredits::userRef( '+201001234567' ) );
		$this->assertSame( array( 'id', '42' ), PlatformCredits::userRef( '42' ) );
		$this->assertSame( array( 'phone', '5551234' ), PlatformCredits::userRef( '5551234' ) ); // 7+ digits: a phone.
		$this->assertSame( array( 'id', '123456' ), PlatformCredits::userRef( '123456' ) );
		$this->assertSame( array( 'phone', '555123' ), PlatformCredits::userRef( '555123', 6 ) ); // As long as a phone on this site.
		$this->assertSame( array( 'id', '55512' ), PlatformCredits::userRef( '55512', 6 ) );
		$this->assertSame( array( 'id', '1234567' ), PlatformCredits::userRef( 1234567 ) );
		$this->assertSame( array( 'id', '1234567' ), PlatformCredits::userRef( array( 'id' => '1234567' ) ) );
		$amb = $this->make( array( 'resolve_user' => static function (): int {
			return -1;
		} ) );
		$this->assertSame( 'user_not_found', $amb->credit( array( 'user' => 'x@y.z', 'amount' => '1', 'currency' => 'USD', 'ref' => 'A6' ) )['error'] );
	}

	public function test_input_validation() {
		$bad = array(
			array( array( 'amount' => '0' ), 'invalid_amount' ),
			array( array( 'amount' => '-1' ), 'invalid_amount' ),
			array( array( 'amount' => '1.234' ), 'invalid_amount' ),
			array( array( 'amount' => 'abc' ), 'invalid_amount' ),
			array( array( 'amount' => 1.005 ), 'invalid_amount' ),
			array( array( 'currency' => 'XXX' ), 'invalid_currency' ),
			array( array( 'currency' => '' ), 'invalid_currency' ),
			array( array( 'ref' => '' ), 'invalid_ref' ),
			array( array( 'ref' => 'has space' ), 'invalid_ref' ),
			array( array( 'ref' => str_repeat( 'a', 101 ) ), 'invalid_ref' ),
			array( array( 'source' => 'Bad Source' ), 'invalid_source' ),
			array( array( 'expires_at' => '2025-12-31T00:00:00Z' ), 'invalid_expires_at' ),
			array( array( 'expires_at' => '2026-02-31' ), 'invalid_expires_at' ),
			array( array( 'expires_at' => 'next month' ), 'invalid_expires_at' ),
			array( array( 'expires_at' => '2026-02-01T00:00:00' ), 'invalid_expires_at' ), // No zone.
			array( array( 'expires_at' => '2040-01-01' ), 'invalid_expires_at' ),
		);
		foreach ( $bad as $i => $case ) {
			$r = $this->credit( $case[0] + array( 'ref' => 'V' . $i ) );
			$this->assertFalse( $r['ok'], 'case ' . $i );
			$this->assertSame( $case[1], $r['error'], 'case ' . $i );
		}
		$this->assertCount( 0, $this->f->store->batches );
		$this->assertTrue( $this->credit( array( 'amount' => 5, 'ref' => 7001 ) )['ok'] );
		$this->assertSame( '2.50', $this->credit( array( 'amount' => 2.5, 'ref' => 'f1' ) )['amount'] );
	}

	public function test_expires_at_formats() {
		$now = '2026-01-01 00:00:00';
		$this->assertSame( '2026-01-31 00:00:00', PlatformCredits::expiresAt( null, $now ) );
		$this->assertSame( '2026-02-01 23:59:59', PlatformCredits::expiresAt( '2026-02-01', $now ) );
		$this->assertSame( '2026-02-01 10:00:00', PlatformCredits::expiresAt( '2026-02-01 10:00:00', $now ) );
		$this->assertSame( '2026-02-01 08:00:00', PlatformCredits::expiresAt( '2026-02-01T10:00:00+02:00', $now ) );
		$this->assertSame( '2026-02-01 10:00:00', PlatformCredits::expiresAt( '2026-02-01T10:00:00.000Z', $now ) );
		$this->assertSame( '2026-02-01 00:00:00', PlatformCredits::expiresAt( 1769904000, $now ) );
	}

	public function test_missing_expiry_defaults_to_thirty_days() {
		$r = $this->credit( array( 'expires_at' => null ) );
		$this->assertSame( '2026-01-31T00:00:00Z', $r['expires_at'] );
	}

	public function test_plugin_expiry_email_is_skipped_unless_notify() {
		$a = $this->credit();
		$this->assertNotNull( $this->f->store->batches[ $a['credit_id'] ]['expiry_notified_at'] );
		$b = $this->credit( array( 'ref' => '1002', 'notify' => true ) );
		$this->assertNull( $this->f->store->batches[ $b['credit_id'] ]['expiry_notified_at'] );
	}

	public function test_cancel_removes_only_the_unspent_part() {
		$c = $this->credit( array( 'amount' => '10' ) );
		$this->f->credit( 5, 'USD', '5' );
		// The customer spends 4 of the cashback (soonest expiry first) on an order.
		$this->f->ledger->spendForOrder( new FakeOrder( 50, 5 ), Allocation::fromArray( array(
			'order_currency' => 'USD',
			'lines'          => array( array( 'batch_id' => $c['credit_id'], 'currency' => 'USD', 'batch_amount' => '4', 'order_amount' => '4' ) ),
		) ) );
		$this->assertSame( '11.00', $this->f->ledger->balance( 5, 'USD' )->toDecimalString( 2 ) );

		$r = $this->p->cancel( '1001' );
		$this->assertTrue( $r['ok'] );
		$this->assertFalse( $r['duplicate'] );
		$this->assertSame( '6.00', $r['removed'] );
		$this->assertSame( '4.00', $r['spent'] );
		$this->assertSame( '0.00', $r['expired'] );
		$this->assertSame( '5.00', $r['balance'] );
		$tx = $this->f->store->transactions[ $r['transaction_id'] ];
		$this->assertSame( 'debit', $tx['category'] );
		$this->assertSame( 'wallet_cashback_cancel', $tx['mode'] );
		$this->assertSame( 'cancelled', $this->f->store->batches[ $c['credit_id'] ]['status'] );

		$again = $this->p->cancel( '1001' );
		$this->assertTrue( $again['duplicate'] );
		$this->assertSame( $r['transaction_id'], $again['transaction_id'] );
		$this->assertSame( '5.00', $this->f->ledger->balance( 5, 'USD' )->toDecimalString( 2 ) );

		// A late retry of the credit does not bring it back.
		$late = $this->credit( array( 'amount' => '10' ) );
		$this->assertTrue( $late['duplicate'] );
		$this->assertSame( 'cancelled', $late['status'] );
		$this->assertSame( '5.00', $late['balance'] );
	}

	public function test_cancel_unknown_ref_and_fully_spent_credit() {
		$this->assertSame( 'not_found', $this->p->cancel( 'nope' )['error'] );
		$this->assertSame( 'invalid_ref', $this->p->cancel( 'bad ref' )['error'] );
		$c = $this->credit( array( 'amount' => '3' ) );
		$this->f->ledger->spendForOrder( new FakeOrder( 51, 5 ), Allocation::fromArray( array(
			'order_currency' => 'USD',
			'lines'          => array( array( 'batch_id' => $c['credit_id'], 'currency' => 'USD', 'batch_amount' => '3', 'order_amount' => '3' ) ),
		) ) );
		$r = $this->p->cancel( 1001 );
		$this->assertSame( '0.00', $r['removed'] );
		$this->assertSame( '3.00', $r['spent'] );
		$this->assertNull( $r['transaction_id'] );
		$this->assertSame( 'cancelled', $this->f->store->batches[ $c['credit_id'] ]['status'] );
	}

	public function test_expiry_is_a_visible_transaction_and_cancel_after_expiry_reports_it() {
		$c = $this->credit( array( 'amount' => '10' ) );
		$this->f->now = '2026-02-01 00:00:00';
		$e = new Expiry( $this->f->ledger, $this->f->store, array( 'features' => function ( $k ) {
			return 'expiry' === $k;
		} ) );
		$out = $e->run( $this->f->now );
		$this->assertCount( 1, $out['expired'] );
		$tx = $this->f->store->transactions[ $out['expired'][0]['transaction_id'] ];
		$this->assertSame( 'wallet_expired', $tx['mode'] );
		$this->assertSame( 'Cashback expired (ref 1001)', $tx['details'] );
		$this->assertSame( '10.00', Money::fromDecimalString( $tx['amount'] )->toDecimalString( 2 ) );

		$r = $this->p->cancel( '1001' );
		$this->assertSame( '0.00', $r['removed'] );
		$this->assertSame( '10.00', $r['expired'] );
		$this->assertSame( '0.00', $r['spent'] );
	}

	public function test_platform_cashback_expires_even_when_general_expiry_is_off() {
		$this->credit( array( 'amount' => '10' ) );
		$other = $this->f->credit( 5, 'USD', '4', array( 'expires_at' => '2026-01-15 00:00:00' ) );
		$this->f->now = '2026-02-02 00:00:00';
		$e   = new Expiry( $this->f->ledger, $this->f->store, array( 'features' => function ( $k ) {
			return 'platform_cashback' === $k;
		} ) );
		$out = $e->run( $this->f->now );
		$this->assertCount( 1, $out['expired'] );
		$this->assertSame( 'active', $this->f->store->batches[ $other['batch_id'] ]['status'] ); // General expiry stays off.
		$none = new Expiry( $this->f->ledger, $this->f->store, array( 'features' => function () {
			return false;
		} ) );
		$this->assertCount( 0, $none->run( $this->f->now )['expired'] );
	}

	public function test_credits_list_and_balance_with_cashback_part() {
		$this->credit( array( 'ref' => 'late', 'amount' => '7', 'expires_at' => '2026-03-01T00:00:00Z' ) );
		$this->credit( array( 'ref' => 'soon', 'amount' => '3', 'expires_at' => '2026-01-20T00:00:00Z' ) );
		$this->credit( array( 'ref' => 'egp', 'amount' => '50', 'currency' => 'EGP' ) );
		$this->f->credit( 5, 'USD', '20' );
		$this->p->cancel( 'egp' );

		$l = $this->p->credits( 5 );
		$this->assertTrue( $l['ok'] );
		$this->assertSame( array( 'soon', 'late' ), array_column( $l['credits'], 'ref' ) ); // Spending order.
		$this->assertSame( '3.00', $l['credits'][0]['remaining'] );
		$this->assertSame( '2026-01-20T00:00:00Z', $l['credits'][0]['expires_at'] );
		$this->assertSame( array( 'id', 'ref', 'currency', 'amount', 'remaining', 'expires_at', 'created_at' ), array_keys( $l['credits'][0] ) );

		$b = $this->p->balance( 5 );
		$this->assertTrue( $b['ok'] );
		$this->assertSame( 'USD', $b['currency'] );
		$this->assertSame( '30.00', $b['balance'] );
		$this->assertSame( '10.00', $b['cashback'] );
		$this->assertSame( '30.00 USD', $b['display'] );
		$egp = $b['balances'][ array_search( 'EGP', array_column( $b['balances'], 'currency' ), true ) ];
		$this->assertSame( '0.00', $egp['balance'] );

		$shop = $this->make( array( 'primary_currency' => static function (): string {
			return 'EGP';
		} ) );
		$this->assertSame( 'EGP', $shop->balance( 5 )['currency'] );
		$this->assertSame( 'user_not_found', $this->p->credits( 404 )['error'] );
	}

	public function test_cashback_spends_soonest_expiry_first() {
		$late = $this->credit( array( 'ref' => 'late', 'amount' => '5', 'expires_at' => '2026-03-01T00:00:00Z' ) );
		$soon = $this->credit( array( 'ref' => 'soon', 'amount' => '5', 'expires_at' => '2026-01-20T00:00:00Z' ) );
		$this->f->features['cashback_purchase_only'] = true;
		$this->f->ledger->debit( 5, 'USD', '6', array( 'idempotency_key' => 'd1', 'actor_id' => 1 ) );
		$this->assertSame( '0', Money::fromDecimalString( $this->f->store->batches[ $soon['credit_id'] ]['remaining'] )->toPlainString() );
		$this->assertSame( '4.00', Money::fromDecimalString( $this->f->store->batches[ $late['credit_id'] ]['remaining'] )->toDecimalString( 2 ) );
	}

	public function test_purchase_only_blocks_withdrawal_and_transfer_of_cashback() {
		$this->credit( array( 'amount' => '10' ) );
		$this->f->ledger->cashback( new FakeOrder( 60, 5 ), '2', 'USD', 0 );
		$this->f->credit( 5, 'USD', '3' );

		// Switch off: platform cashback still stays (always purchase-only), order cashback may leave as before.
		$this->assertSame( '5.00', $this->f->ledger->withdrawableBalance( 5, 'USD' )->toDecimalString( 2 ) );
		// Platform switch off later: credits already made stay purchase-only (the switch only stops new ones).
		$this->f->features['platform_cashback'] = false;
		$this->assertSame( '5.00', $this->f->ledger->withdrawableBalance( 5, 'USD' )->toDecimalString( 2 ) );
		$this->f->features['platform_cashback'] = true;

		$this->f->features['cashback_purchase_only'] = true;
		$this->assertSame( '3.00', $this->f->ledger->withdrawableBalance( 5, 'USD' )->toDecimalString( 2 ) );
		try {
			$this->f->ledger->requestWithdrawal( 5, 'USD', '4', array( 'idempotency_key' => 'w1' ) );
			$this->fail( 'withdrew cashback' );
		} catch ( InsufficientBalance $e ) {
			$this->addToAssertionCount( 1 );
		}
		try {
			$this->f->ledger->transfer( 5, 6, 'USD', '4', array( 'idempotency_key' => 't1' ) );
			$this->fail( 'transferred cashback' );
		} catch ( InsufficientBalance $e ) {
			$this->addToAssertionCount( 1 );
		}
		$this->f->ledger->requestWithdrawal( 5, 'USD', '3', array( 'idempotency_key' => 'w2' ) );
		$this->assertSame( '12.00', $this->f->ledger->balance( 5, 'USD' )->toDecimalString( 2 ) );
		$this->assertSame( '12.00', $this->f->ledger->cashbackBalance( 5, 'USD' )->toDecimalString( 2 ) );
	}

	public function test_platform_cashback_is_never_withdrawn_or_transferred() {
		$this->credit( array( 'amount' => '10' ) );
		$this->assertSame( array( 'platform_cashback' ), $this->f->ledger->purchaseOnlySources() );
		foreach ( array(
			function () {
				$this->f->ledger->requestWithdrawal( 5, 'USD', '1', array( 'idempotency_key' => 'w1' ) );
			},
			function () {
				$this->f->ledger->transfer( 5, 6, 'USD', '1', array( 'idempotency_key' => 't1' ) );
			},
		) as $try ) {
			try {
				$try();
				$this->fail( 'platform cashback left the wallet' );
			} catch ( InsufficientBalance $e ) {
				$this->addToAssertionCount( 1 );
			}
		}
		// The exception is manual: an administrator debit (spends it like any balance) then a credit to someone else.
		$this->f->ledger->debit( 5, 'USD', '10', array( 'idempotency_key' => 'manual', 'actor_id' => 1 ) );
		$this->assertSame( '0.00', $this->f->ledger->balance( 5, 'USD' )->toDecimalString( 2 ) );
	}

	public function test_both_switches_off_keep_old_withdrawal_of_order_cashback() {
		$this->f->features['platform_cashback'] = false;
		$this->f->ledger->cashback( new FakeOrder( 61, 5 ), '10', 'USD', 0 );
		$this->assertSame( array( 'platform_cashback' ), $this->f->ledger->purchaseOnlySources() ); // No such batch here: nothing changes.
		$this->f->ledger->requestWithdrawal( 5, 'USD', '10', array( 'idempotency_key' => 'w1' ) );
		$this->assertSame( '0.00', $this->f->ledger->balance( 5, 'USD' )->toDecimalString( 2 ) );
	}

	public function test_default_life_comes_from_the_setting() {
		$p = $this->make( array( 'default_days' => static function (): int {
			return 45;
		} ) );
		$r = $p->credit( array( 'user' => 5, 'amount' => '1', 'currency' => 'USD', 'ref' => 'd45' ) );
		$this->assertSame( '2026-02-15T00:00:00Z', $r['expires_at'] );
		$this->assertSame( '2026-02-01 00:00:00', PlatformCredits::expiresAt( '', '2026-01-01 00:00:00', 31 ) );
		$this->assertSame( '2026-02-01T00:00:00Z', $this->credit( array( 'ref' => 'given', 'expires_at' => '2026-02-01T00:00:00Z' ) )['expires_at'] ); // The platform's own date wins.
	}

	private function spend( array $c, int $orderId, string $amount ): void {
		$this->f->ledger->spendForOrder( new FakeOrder( $orderId, 5 ), Allocation::fromArray( array(
			'order_currency' => 'USD',
			'lines'          => array( array( 'batch_id' => $c['credit_id'], 'currency' => 'USD', 'batch_amount' => $amount, 'order_amount' => $amount ) ),
		) ) );
	}

	public function test_late_replay_is_a_duplicate_not_an_error() {
		$a = $this->credit( array( 'expires_at' => '2026-01-05T00:00:00Z' ) );
		$this->f->now = '2026-01-10 00:00:00';
		$b = $this->credit( array( 'expires_at' => '2026-01-05T00:00:00Z' ) );
		$this->assertTrue( $b['ok'] );
		$this->assertTrue( $b['duplicate'] );
		$this->assertSame( $a['transaction_id'], $b['transaction_id'] );
		$this->assertSame( 'expired', $b['status'] );
		$gone = $this->make( array( 'resolve_user' => static function (): int {
			return 0;
		} ) );
		$this->assertTrue( $gone->credit( array( 'user' => 5, 'amount' => '12.50', 'currency' => 'USD', 'ref' => '1001' ) )['duplicate'] );
		$this->assertSame( 'ref_conflict', $gone->credit( array( 'user' => 5, 'amount' => '12.50', 'currency' => 'EGP', 'ref' => '1001' ) )['error'] );
		$this->assertSame( 'ref_conflict', $gone->credit( array( 'user' => 5, 'amount' => '12.50', 'ref' => '1001' ) )['error'] );
	}

	public function test_refs_are_not_case_sensitive() {
		$a = $this->credit( array( 'ref' => 'ord-1a' ) );
		$b = $this->credit( array( 'ref' => 'ORD-1A' ) );
		$this->assertTrue( $b['duplicate'] );
		$this->assertSame( 'ord-1a', $b['ref'] );
		$this->assertSame( $a['credit_id'], $b['credit_id'] );
		$this->assertTrue( $this->p->cancel( 'Ord-1A' )['ok'] );
	}

	public function test_cancel_after_the_date_but_before_the_job_reports_expired() {
		$c = $this->credit( array( 'amount' => '10' ) );
		$this->spend( $c, 52, '4' );
		$this->f->now = '2026-02-01 00:00:10';
		$r = $this->p->cancel( '1001' );
		$this->assertSame( '0.00', $r['removed'] );
		$this->assertSame( '6.00', $r['expired'] );
		$this->assertSame( '4.00', $r['spent'] );
		$this->assertNull( $r['transaction_id'] );
		$this->assertSame( 'expired', $this->f->store->batches[ $c['credit_id'] ]['status'] );
		$modes = array_column( $this->f->store->transactions, 'mode' );
		$this->assertContains( 'wallet_expired', $modes );
		$this->assertNotContains( 'wallet_cashback_cancel', $modes );
	}

	public function test_notify_true_is_emailed_even_when_general_expiry_is_off() {
		$this->credit( array( 'ref' => 'quiet' ) );
		$this->credit( array( 'ref' => 'loud', 'notify' => true ) );
		$this->f->credit( 5, 'USD', '4', array( 'expires_at' => '2026-02-01 00:00:00' ) );
		$this->f->now = '2026-01-31 00:00:00';
		$sent = array();
		$e    = new Expiry( $this->f->ledger, $this->f->store, array(
			'features'     => function ( $k ) {
				return in_array( $k, array( 'platform_cashback', 'expiry_notice' ), true );
			},
			'notice_hours' => static function () {
				return 48;
			},
			'notifier'     => function ( array $b ) use ( &$sent ) {
				$sent[] = $b['reason'];
				return true;
			},
		) );
		$this->assertSame( 1, $e->run( $this->f->now )['notified'] );
		$this->assertSame( array( 'loud' ), $sent );
	}

	public function test_restored_sources_follow_the_switches() {
		$this->f->features['platform_cashback'] = false;
		$this->assertSame( array( 'platform_cashback' ), $this->f->ledger->restoredSources() ); // Always: old credits stay purchase-only.
		$this->f->features['platform_cashback'] = true;
		$this->assertSame( array( 'platform_cashback' ), $this->f->ledger->restoredSources() );
		$this->f->features['cashback_purchase_only'] = true;
		$this->assertSame( array( 'platform_cashback', 'cashback' ), $this->f->ledger->restoredSources() );
	}

	public function test_cancelled_order_gives_cashback_back_to_its_batch() {
		$this->f->features['cashback_purchase_only'] = true;
		$c = $this->credit( array( 'amount' => '10' ) );
		$this->spend( $c, 53, '10' );
		$this->assertSame( 'exhausted', $this->f->store->batches[ $c['credit_id'] ]['status'] );
		$r = $this->f->ledger->restoreToBatch( new FakeOrder( 53, 5 ), $c['credit_id'], '10' );
		$this->assertSame( 'restored', $r['state'] );
		$again = $this->f->ledger->restoreToBatch( new FakeOrder( 53, 5 ), $c['credit_id'], '10' );
		$this->assertSame( $r['transaction_id'], $again['transaction_id'] ); // Idempotent.
		$b = $this->f->store->batches[ $c['credit_id'] ];
		$this->assertSame( 'active', $b['status'] );
		$this->assertSame( '2026-02-01 00:00:00', $b['expires_at'] );
		$this->assertSame( '10.00', $this->f->ledger->cashbackBalance( 5, 'USD' )->toDecimalString( 2 ) );
		$this->assertSame( '0.00', $this->f->ledger->withdrawableBalance( 5, 'USD' )->toDecimalString( 2 ) );
		$this->assertSame( 'wallet_refund', $this->f->store->transactions[ $r['transaction_id'] ]['mode'] );
		$x = $this->p->cancel( '1001' );
		$this->assertSame( '10.00', $x['removed'] );
		$this->assertSame( '0.00', $x['spent'] );
		$this->assertSame( '0.00', $this->f->ledger->balance( 5, 'USD' )->toDecimalString( 2 ) );
	}

	public function test_given_back_after_its_date_expires_at_once() {
		$c = $this->credit( array( 'amount' => '10' ) );
		$this->spend( $c, 54, '6' );
		$this->f->now = '2026-02-02 00:00:00';
		( new Expiry( $this->f->ledger, $this->f->store, array( 'features' => function ( $k ) {
			return 'expiry' === $k;
		} ) ) )->run( $this->f->now );
		$r = $this->f->ledger->restoreToBatch( new FakeOrder( 54, 5 ), $c['credit_id'], '6' );
		$this->assertSame( 'expired', $r['state'] );
		$this->assertSame( '0.00', $this->f->ledger->balance( 5, 'USD' )->toDecimalString( 2 ) );
		$x = $this->p->cancel( '1001' );
		$this->assertSame( '10.00', $x['expired'] );
		$this->assertSame( '0.00', $x['spent'] );
		$this->assertSame( '0.00', $x['removed'] );
	}

	public function test_given_back_after_a_cancel_is_removed_again() {
		$c = $this->credit( array( 'amount' => '10' ) );
		$this->spend( $c, 55, '10' );
		$this->assertSame( '10.00', $this->p->cancel( '1001' )['spent'] );
		$r = $this->f->ledger->restoreToBatch( new FakeOrder( 55, 5 ), $c['credit_id'], '10' );
		$this->assertSame( 'cancelled', $r['state'] );
		$this->assertSame( 'cancelled', $this->f->store->batches[ $c['credit_id'] ]['status'] );
		$this->assertSame( '0.00', $this->f->ledger->balance( 5, 'USD' )->toDecimalString( 2 ) );
	}

	public function test_restore_refuses_another_customers_batch() {
		$c = $this->credit( array( 'amount' => '10' ) );
		$this->expectException( \DrWallet\InvalidOperation::class );
		$this->f->ledger->restoreToBatch( new FakeOrder( 56, 6 ), $c['credit_id'], '1' );
	}
}
