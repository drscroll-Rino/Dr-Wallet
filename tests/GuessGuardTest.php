<?php
/**
 * Protection against guessing codes (feature code_guard).
 *
 * @package DrWallet
 */

namespace DrWallet\Tests;

use DrWallet\Codes\AttemptThrottle;
use DrWallet\Codes\CodeHasher;
use DrWallet\Codes\GuessGuard;
use DrWallet\Codes\Throttle;
use PHPUnit\Framework\TestCase;

final class GuessGuardTest extends TestCase {

	/** @var array */
	private $store = array();
	/** @var int */
	private $now = 1000000;
	/** @var array[] */
	private $alerts = array();
	/** @var int[] */
	private $frozen = array();

	private function guard( array $cfg = array() ): GuessGuard {
		return new GuessGuard(
			function ( $k ) {
				return isset( $this->store[ $k ] ) ? $this->store[ $k ] : false;
			},
			function ( $k, $v ) {
				$this->store[ $k ] = $v;
			},
			function () {
				return $this->now;
			},
			$cfg + array(
				'site_max' => 1000,
				'frozen'   => function ( int $uid ): bool {
					return in_array( $uid, $this->frozen, true );
				},
			),
			function ( $kind, $data ) {
				$this->alerts[] = array( $kind, $data );
				if ( 'group_lock' === $kind ) {
					$this->frozen = array_merge( $this->frozen, $data['user_ids'] ); // What the plugin does: freeze them.
				}
			}
		);
	}

	private function tries( GuessGuard $g, ?string $ip, int $uid, int $times ): void {
		for ( $i = 0; $i < $times; $i++ ) {
			$this->assertTrue( $g->check( $ip, $uid )['allowed'], 'try ' . ( $i + 1 ) . ' should be allowed' );
			$g->recordFailure( $ip, $uid );
		}
	}

	public function test_both_throttles_share_one_interface() {
		$this->assertInstanceOf( Throttle::class, $this->guard() );
		$this->assertInstanceOf( Throttle::class, new AttemptThrottle( 'is_array', 'is_array', 'time' ) );
	}

	public function test_five_wrong_codes_stop_the_account_for_an_hour() {
		$g = $this->guard();
		$this->tries( $g, '203.0.113.9', 5, 5 );
		$c = $g->check( '203.0.113.9', 5 );
		$this->assertFalse( $c['allowed'] );
		$this->assertSame( 'account', $c['reason'] );
		$this->assertSame( 3600, $c['retry_after'] );
		$this->assertSame( 'account', $g->check( '198.51.100.1', 5 )['reason'], 'from any address' );
		$this->assertSame( array( 'account_lock' ), array_column( $this->alerts, 0 ) );
		$this->now += 3601;
		$this->assertTrue( $g->check( '203.0.113.9', 5 )['allowed'], 'one hour later' );
		$this->assertSame( array(), $this->frozen, 'one account alone is not frozen' );
	}

	public function test_another_account_from_the_same_connection_blocks_everything_for_24_hours() {
		$g = $this->guard();
		$this->tries( $g, '203.0.113.9', 5, 5 );          // Account 5 stopped for an hour.
		$g->recordFailure( '198.51.100.20', 9 );           // Account 9 elsewhere earlier...
		$this->tries( $g, '203.0.113.9', 9, 1 );           // ...then on the same connection: caught.
		$kinds = array_column( $this->alerts, 0 );
		$this->assertContains( 'group_lock', $kinds );
		$group = $this->alerts[ array_search( 'group_lock', $kinds, true ) ][1];
		$this->assertSame( 'new_account', $group['why'] );
		sort( $group['user_ids'] );
		$this->assertSame( array( 5, 9 ), $group['user_ids'] );
		$this->assertSame( 2, $group['networks'], 'the shared connection and the other one account 9 used' );
		$this->assertEqualsCanonicalizing( array( 5, 9 ), $this->frozen );
		foreach ( array( array( '203.0.113.9', 77 ), array( '198.51.100.20', 78 ) ) as $who ) {
			$c = $g->check( $who[0], $who[1] );
			$this->assertFalse( $c['allowed'], 'every connection of the group is blocked, for any account' );
			$this->assertSame( 'group', $c['reason'] );
			$this->assertGreaterThan( 80000, $c['retry_after'] );
		}
		$this->assertSame( 'frozen', $g->check( '192.0.2.1', 9 )['reason'], 'the accounts are frozen until an admin reviews them' );
		$this->now += 86401;
		$this->assertTrue( $g->check( '203.0.113.9', 77 )['allowed'], 'the connection block ends after 24 hours' );
		$this->assertSame( 'frozen', $g->check( '203.0.113.9', 5 )['reason'], 'the frozen wallet does not end by itself' );
	}

	public function test_the_device_counts_like_a_connection() {
		$g = $this->guard( array( 'device' => str_repeat( 'a', 32 ) ) );
		$this->tries( $g, '203.0.113.9', 5, 5 );
		$other = $this->guard( array( 'device' => str_repeat( 'a', 32 ) ) ); // Same browser, new address, new account.
		$this->assertTrue( $other->check( '198.51.100.50', 6 )['allowed'] );
		$other->recordFailure( '198.51.100.50', 6 );
		$this->assertContains( 'group_lock', array_column( $this->alerts, 0 ) );
		$this->assertContains( 6, $this->frozen );
		$this->assertSame( 'group', $this->guard( array( 'device' => str_repeat( 'a', 32 ) ) )->check( '192.0.2.9', 100 )['reason'], 'the device is blocked for any account' );
	}

	public function test_one_connection_with_many_accounts_is_caught_even_without_a_stopped_account() {
		$g = $this->guard( array( 'ip_max' => 6 ) );
		foreach ( array( 11, 12, 13 ) as $uid ) {
			$this->tries( $g, '203.0.113.30', $uid, 2 ); // Two tries each: no account reaches 5.
		}
		$group = array_values( array_filter( $this->alerts, static function ( $a ) {
			return 'group_lock' === $a[0];
		} ) );
		$this->assertCount( 1, $group );
		$this->assertSame( 'many_accounts', $group[0][1]['why'] );
		$this->assertEqualsCanonicalizing( array( 11, 12, 13 ), $this->frozen );
	}

	public function test_a_shared_connection_alone_is_not_enough() {
		$g = $this->guard();
		$this->tries( $g, '203.0.113.40', 21, 2 );
		$this->tries( $g, '203.0.113.40', 22, 1 ); // Two people on one connection, each mistyping: nobody stopped.
		$this->assertSame( array(), $this->alerts );
		$this->assertTrue( $g->check( '203.0.113.40', 23 )['allowed'] );
	}

	public function test_ipv6_counts_per_64_network() {
		$this->assertSame( GuessGuard::network( '2001:db8:aa:bb:1::1' ), GuessGuard::network( '2001:db8:aa:bb:ffff::2' ) );
		$this->assertNotSame( GuessGuard::network( '2001:db8:aa:bb::1' ), GuessGuard::network( '2001:db8:aa:bc::1' ) );
		$this->assertSame( '192.0.2.4', GuessGuard::network( '192.0.2.4' ) );
		$this->assertNull( GuessGuard::network( '' ) );
		$this->assertSame( '192.0.2.x', GuessGuard::mask( '192.0.2.4' ) );
	}

	public function test_site_alarm_once_an_hour_and_optional_pause() {
		$g = $this->guard( array( 'pause' => true, 'site_max' => 10 ) );
		for ( $i = 0; $i < 12; $i++ ) {
			$g->recordFailure( '192.0.2.' . $i, 1000 + $i ); // A botnet: one try per address and account.
		}
		$site = array_values( array_filter( $this->alerts, static function ( $a ) {
			return 'site' === $a[0];
		} ) );
		$this->assertCount( 1, $site, 'one alarm, not one per failure' );
		$this->assertSame( 'site', $g->check( '198.51.100.1', 9 )['reason'], 'paused for everyone' );
		$this->now += 901;
		$this->assertTrue( $g->check( '198.51.100.1', 9 )['allowed'], 'the pause ends' );
	}

	public function test_codes_are_not_guessable() {
		$this->assertSame( 32, strlen( CodeHasher::ALPHABET ) );
		$this->assertSame( 20, CodeHasher::BYTES, '160 random bits' );
		$code = CodeHasher::generate();
		$this->assertMatchesRegularExpression( '/^([A-HJ-NP-Z2-9]{4}-){7}[A-HJ-NP-Z2-9]{4}$/', $code );
		$this->assertNotSame( $code, CodeHasher::generate() );
	}
}
