<?php
namespace DrWallet\Tests;

use DrWallet\Expiry;
use DrWallet\Tests\Support\Factory;
use PHPUnit\Framework\TestCase;

class ExpiryTest extends TestCase {

	public function test_expires_at_computation() {
		$this->assertSame( '2026-01-31 00:00:00', Expiry::expiresAt( '2026-01-01 00:00:00', 30 ) );
		$this->assertSame( '2026-01-01 12:30:00', Expiry::expiresAt( '2026-01-01 00:30:00', 0, 12 ) );
		$this->assertSame( '2026-01-04 06:00:00', Expiry::expiresAt( '2026-01-01 00:00:00', 3, 6 ) );
		$this->assertSame( '2027-03-01 00:00:00', Expiry::expiresAt( '2026-12-31 00:00:00', 60 ) );
		$this->assertNull( Expiry::expiresAt( '2026-01-01 00:00:00', 0, 0 ) );
		$this->assertNull( Expiry::expiresAt( '2026-01-01 00:00:00' ) );
	}

	public function test_notice_window() {
		$now = '2026-01-01 00:00:00';
		$this->assertTrue( Expiry::inNoticeWindow( '2026-01-02 23:59:59', $now, 48 ) );
		$this->assertTrue( Expiry::inNoticeWindow( '2026-01-03 00:00:00', $now, 48 ) ); // boundary inclusive.
		$this->assertFalse( Expiry::inNoticeWindow( '2026-01-03 00:00:01', $now, 48 ) );
		$this->assertFalse( Expiry::inNoticeWindow( '2026-01-01 00:00:00', $now, 48 ) ); // already due, not "soon".
		$this->assertFalse( Expiry::inNoticeWindow( '2025-12-31 00:00:00', $now, 48 ) );
		$this->assertFalse( Expiry::inNoticeWindow( null, $now, 48 ) );
		$this->assertFalse( Expiry::inNoticeWindow( '2026-01-01 10:00:00', $now, 0 ) );
	}

	public function test_expiring_batch_is_zeroed_exactly_once() {
		$f  = new Factory();
		$b  = $f->credit( 5, 'USD', '10', array( 'expires_at' => '2026-01-10 00:00:00' ) );
		$o  = $f->credit( 5, 'USD', '3' );
		$f->now = '2026-01-10 00:00:00';
		$e  = new Expiry( $f->ledger, $f->store, array( 'features' => function () {
			return true;
		} ) );

		$r1 = $e->run( $f->now );
		$this->assertCount( 1, $r1['expired'] );
		$batch = $f->store->batches[ $b['batch_id'] ];
		$this->assertSame( 'expired', $batch['status'] );
		$this->assertSame( '0.00000000', $batch['remaining'] );
		$this->assertSame( '3.00', $f->ledger->balance( 5, 'USD' )->toDecimalString( 2 ) );
		$this->assertSame( '3', $f->store->meta[5] );

		$usages = array_values( $f->store->usages );
		$this->assertCount( 1, $usages );
		$this->assertSame( 'expiry', $usages[0]['kind'] );
		$this->assertSame( '10.00000000', $usages[0]['amount'] );
		$tx = array_values( array_filter( $f->store->transactions, function ( $t ) {
			return 'wallet_expired' === $t['mode'];
		} ) );
		$this->assertCount( 1, $tx );
		$this->assertSame( 'debit', $tx[0]['category'] );
		$this->assertSame( '10.00000000', $tx[0]['amount'] );
		$this->assertContains( 'batch_expired', array_column( $f->store->audit, 'action' ) );

		$counts = array( count( $f->store->usages ), count( $f->store->transactions ), count( $f->store->audit ) );
		$r2     = $e->run( $f->now );
		$this->assertSame( array(), $r2['expired'] );
		$this->assertSame( $counts, array( count( $f->store->usages ), count( $f->store->transactions ), count( $f->store->audit ) ) );
		$this->assertSame( 'active', $f->store->batches[ $o['batch_id'] ]['status'] );
	}

	public function test_expiring_partially_spent_batch_expires_only_the_rest_and_not_before_due() {
		$f = new Factory();
		$b = $f->credit( 5, 'USD', '10', array( 'expires_at' => '2026-01-10 00:00:00' ) );
		$f->ledger->debit( 5, 'USD', '4', array( 'idempotency_key' => 'x', 'actor_id' => 1 ) );
		$e = new Expiry( $f->ledger, $f->store, array( 'features' => function () {
			return true;
		} ) );
		$f->now = '2026-01-09 23:59:59';
		$this->assertSame( array(), $e->run( $f->now )['expired'] );
		$f->now = '2026-01-10 00:00:01';
		$r      = $e->run( $f->now );
		$this->assertSame( '6.00000000', $r['expired'][0]['expired_amount'] );
	}

	public function test_expiry_feature_off_does_nothing() {
		$f = new Factory();
		$f->credit( 5, 'USD', '10', array( 'expires_at' => '2026-01-10 00:00:00' ) );
		$f->now = '2026-02-01 00:00:00';
		$e = new Expiry( $f->ledger, $f->store, array( 'features' => function () {
			return false;
		} ) );
		$this->assertSame( array(), $e->run( $f->now )['expired'] );
		$this->assertSame( 'active', array_values( $f->store->batches )[0]['status'] );
	}

	public function test_notice_sent_once_per_batch() {
		$f = new Factory();
		$soon  = $f->credit( 5, 'USD', '10', array( 'expires_at' => '2026-01-02 00:00:00' ) );
		$later = $f->credit( 5, 'USD', '10', array( 'expires_at' => '2026-03-01 00:00:00' ) );
		$f->credit( 5, 'USD', '10' );
		$sent  = array();
		$e     = new Expiry(
			$f->ledger,
			$f->store,
			array(
				'features'     => function () {
					return true;
				},
				'notice_hours' => function () {
					return 48;
				},
				'notifier'     => function ( $b ) use ( &$sent ) {
					$sent[] = $b['id'];
					return true;
				},
			)
		);
		$this->assertSame( 1, $e->run( $f->now )['notified'] );
		$this->assertSame( 0, $e->run( $f->now )['notified'] );
		$this->assertSame( array( $soon['batch_id'] ), $sent );
		$this->assertSame( $f->now, $f->store->batches[ $soon['batch_id'] ]['expiry_notified_at'] );
		$this->assertNull( $f->store->batches[ $later['batch_id'] ]['expiry_notified_at'] );
	}

	public function test_notice_retried_when_mail_fails_and_disabled_by_flag() {
		$f = new Factory();
		$f->credit( 5, 'USD', '10', array( 'expires_at' => '2026-01-02 00:00:00' ) );
		$ok  = false;
		$off = false;
		$e   = new Expiry(
			$f->ledger,
			$f->store,
			array(
				'features'     => function ( $name ) use ( &$off ) {
					return 'expiry_notice' === $name ? ! $off : true;
				},
				'notice_hours' => function () {
					return 48;
				},
				'notifier'     => function () use ( &$ok ) {
					return $ok;
				},
			)
		);
		$this->assertSame( 0, $e->run( $f->now )['notified'] );
		$ok = true;
		$this->assertSame( 1, $e->run( $f->now )['notified'] );

		$g = new Factory();
		$g->credit( 5, 'USD', '10', array( 'expires_at' => '2026-01-02 00:00:00' ) );
		$off = true;
		$e2  = new Expiry( $g->ledger, $g->store, array( 'features' => function ( $name ) use ( &$off ) {
			return 'expiry_notice' === $name ? ! $off : true;
		}, 'notifier' => function () {
			return true;
		} ) );
		$this->assertSame( 0, $e2->run( $g->now )['notified'] );
	}
}
