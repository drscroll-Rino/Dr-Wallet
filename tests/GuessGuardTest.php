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

	public function test_a_stop_counts_only_where_it_happened() {
		$g = $this->guard();
		foreach ( array( 11, 12, 13 ) as $i => $uid ) {
			$this->tries( $g, '198.51.100.7', $uid, 1 ); // One wrong code each at a cafe.
			$this->tries( $g, '203.0.11' . $i . '.5', $uid, 4 ); // Stopped at three different homes.
			$this->now += 60;
		}
		$this->assertSame( array(), $this->frozen );
		$this->assertTrue( $g->check( '198.51.100.7', 99 )['allowed'] ); // The cafe is not blocked.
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

	public function test_three_stopped_accounts_on_one_connection_are_frozen_and_blocked_for_24_hours() {
		$g = $this->guard();
		$this->tries( $g, '203.0.113.9', 5, 5 );   // Account 5 stopped.
		$g->recordFailure( '198.51.100.20', 9 );    // Account 9 also used another connection.
		$this->tries( $g, '203.0.113.9', 9, 4 );   // Account 9 stopped (5 in all).
		$this->assertNotContains( 'group_lock', array_column( $this->alerts, 0 ), 'two stopped accounts: not yet' );
		$this->tries( $g, '203.0.113.9', 21, 1 );  // Someone else mistyping once: not stopped, not frozen.
		$this->now += 901;                         // Past the connection's 15-minute bucket.
		$this->tries( $g, '203.0.113.9', 12, 5 );  // The third stopped account.
		$kinds = array_column( $this->alerts, 0 );
		$this->assertContains( 'group_lock', $kinds );
		$group = $this->alerts[ array_search( 'group_lock', $kinds, true ) ][1];
		$this->assertEqualsCanonicalizing( array( 5, 9, 12 ), $group['user_ids'], 'the three stopped accounts are frozen' );
		$this->assertEqualsCanonicalizing( array( 5, 9, 12, 21 ), $group['blocked'], 'every account of the connection is blocked from redeeming' );
		$this->assertSame( 2, $group['networks'], 'the shared connection and the other one account 9 used' );
		$this->assertEqualsCanonicalizing( array( 5, 9, 12 ), $this->frozen );
		$this->assertSame( 'group', $g->check( '203.0.113.9', 21 )['reason'], 'the mistyping customer waits 24 hours, not frozen' );
		foreach ( array( array( '203.0.113.9', 77 ), array( '198.51.100.20', 78 ) ) as $who ) {
			$c = $g->check( $who[0], $who[1] );
			$this->assertFalse( $c['allowed'], 'every connection of the group is blocked, for any account' );
			$this->assertSame( 'group', $c['reason'] );
			$this->assertGreaterThan( 80000, $c['retry_after'] );
		}
		$this->assertSame( 'frozen', $g->check( '192.0.2.1', 9 )['reason'], 'frozen until an admin reviews it' );
		$this->now += 86401;
		$this->assertTrue( $g->check( '203.0.113.9', 77 )['allowed'], 'the connection block ends after 24 hours' );
		$this->assertSame( 'frozen', $g->check( '203.0.113.9', 5 )['reason'], 'the frozen wallet does not end by itself' );
	}

	public function test_the_device_counts_like_a_connection() {
		$dev = str_repeat( 'a', 32 );
		$ips = array( '203.0.113.1', '198.51.100.2', '192.0.2.3' ); // A new address and a new account each time, same browser.
		foreach ( array( 31, 32, 33 ) as $i => $uid ) {
			$this->tries( $this->guard( array( 'device' => $dev ) ), $ips[ $i ], $uid, 5 );
			$this->now += 901; // Past the device's own 15-minute bucket.
		}
		$this->assertContains( 'group_lock', array_column( $this->alerts, 0 ) );
		$this->assertEqualsCanonicalizing( array( 31, 32, 33 ), $this->frozen );
		$this->assertSame( 'group', $this->guard( array( 'device' => $dev ) )->check( '10.9.9.9', 100 )['reason'], 'the device is blocked for any account' );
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

	public function test_cloudflare_header_trusted_only_from_cloudflare() {
		$this->assertSame( '41.33.10.5', \DrWallet\CloudflareIp::resolve( '172.68.1.2', '41.33.10.5' ), 'a Cloudflare address: the visitor\'s address' );
		$this->assertSame( '2a00:1450::1', \DrWallet\CloudflareIp::resolve( '2606:4700:10::1', '2a00:1450::1' ) );
		$this->assertSame( '41.33.10.5', \DrWallet\CloudflareIp::resolve( '41.33.10.5', '1.2.3.4' ), 'sent straight to the server: the header is ignored' );
		$this->assertSame( '172.68.1.2', \DrWallet\CloudflareIp::resolve( '172.68.1.2', 'not-an-ip' ) );
		$this->assertSame( '172.68.1.2', \DrWallet\CloudflareIp::resolve( '172.68.1.2', '' ) );
		$this->assertTrue( \DrWallet\CloudflareIp::in( '104.23.255.255', '104.16.0.0/13' ) );
		$this->assertFalse( \DrWallet\CloudflareIp::in( '104.24.0.0', '104.16.0.0/13' ) );
		$this->assertFalse( \DrWallet\CloudflareIp::in( '::1', '104.16.0.0/13' ) );
	}
	public function test_only_stops_within_24_hours_count_and_a_lock_starts_a_new_count() {
		$g = $this->guard();
		$this->tries( $g, '203.0.113.50', 41, 5 ); // Stopped at t0.
		$this->now += 23 * 3600;
		$this->tries( $g, '203.0.113.50', 42, 5 ); // +23h.
		$this->now += 2 * 3600;
		$this->tries( $g, '203.0.113.50', 43, 5 ); // +25h: the first stop is older than 24 hours.
		$this->assertNotContains( 'group_lock', array_column( $this->alerts, 0 ), 'three stops, but not within 24 hours' );
		$this->now += 3600;
		$this->tries( $g, '203.0.113.50', 44, 5 ); // +26h: 42, 43, 44 within 24 hours.
		$kinds = array_column( $this->alerts, 0 );
		$this->assertContains( 'group_lock', $kinds );
		$this->assertEqualsCanonicalizing( array( 42, 43, 44 ), $this->alerts[ array_search( 'group_lock', $kinds, true ) ][1]['user_ids'], 'the old stop is not frozen' );
		$this->assertNotContains( 41, $this->frozen );
		// The block ends; one more stopped account does not freeze the earlier three again.
		$this->now += 86401;
		$this->frozen = array();
		$this->alerts = array();
		$this->tries( $g, '203.0.113.50', 45, 5 );
		$this->assertNotContains( 'group_lock', array_column( $this->alerts, 0 ) );
	}

	public function test_a_shared_proxy_address_is_not_a_connection() {
		$g = $this->guard( array( 'shared_ip' => true ) );
		foreach ( array( 51, 52, 53 ) as $uid ) {
			$this->tries( $g, '10.0.0.1', $uid, 5 );
		}
		$this->assertNotContains( 'group_lock', array_column( $this->alerts, 0 ), 'everybody behind one proxy is not one connection' );
		$this->assertTrue( $g->check( '10.0.0.1', 60 )['allowed'] );
		$this->assertTrue( \DrWallet\CloudflareIp::shared( '10.0.0.1', false ) );
		$this->assertTrue( \DrWallet\CloudflareIp::shared( '127.0.0.1', true ) );
		$this->assertTrue( \DrWallet\CloudflareIp::shared( '172.68.1.2', false ), 'Cloudflare with the setting off' );
		$this->assertFalse( \DrWallet\CloudflareIp::shared( '172.68.1.2', true ) );
		$this->assertFalse( \DrWallet\CloudflareIp::shared( '41.33.10.5', false ) );
	}

	public function test_ipv4_mapped_addresses_are_ipv4() {
		$this->assertSame( '1.2.3.4', \DrWallet\CloudflareIp::unmap( '::ffff:1.2.3.4' ) );
		$this->assertSame( '2001:db8::1', \DrWallet\CloudflareIp::unmap( '2001:db8::1' ) );
		$this->assertSame( '41.33.10.5', \DrWallet\CloudflareIp::resolve( '::ffff:172.68.1.2', '41.33.10.5' ), 'a mapped Cloudflare address is still Cloudflare' );
		$this->assertNotSame( GuessGuard::network( \DrWallet\CloudflareIp::unmap( '::ffff:1.2.3.4' ) ), GuessGuard::network( \DrWallet\CloudflareIp::unmap( '::ffff:5.6.7.8' ) ) );
	}
}
