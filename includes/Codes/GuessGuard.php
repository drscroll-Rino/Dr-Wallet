<?php
/**
 * Protection against guessing codes (feature `code_guard`). Pure: storage, clock and alerts are injected.
 *
 * Rules (numbers are settings):
 *  1. An account with `account_max` wrong codes (default 5) in `account_window` (1 hour) is stopped for `account_lock`
 *     (1 hour). The networks it used are marked for `link_window` (24 hours).
 *  2. When `accounts` accounts (default 3) were stopped by rule 1 from the same connection or device within 24 hours,
 *     that connection, device, every account that tried codes from it and every other connection of those accounts are
 *     blocked from redeeming for `group_lock` (24 hours), and the alert names the stopped accounts: the plugin freezes
 *     their wallets until an admin reviews them. A connection is the network (IPv6: its /64) and, on the website, the
 *     device (a long-lived browser cookie). A connection also has a short bucket (`ip_max` in `ip_window`).
 *  3. Everyone together: past `site_max` wrong codes in `site_window` an alarm is raised (once an hour) and, when `pause`
 *     is on, code redemption waits `pause_for` seconds for everyone.
 * An IPv6 address counts as its /64 network. Only hashes are stored: no IP and no user id in option names; stored
 * links hold user ids and network hashes, never addresses.
 *
 * Codes themselves are 160 random bits (CodeHasher): they cannot be guessed; this stops anyone from trying.
 *
 * @package DrWallet
 */

namespace DrWallet\Codes;

final class GuessGuard implements Throttle {

	const DEFAULTS = array(
		'account_max'    => 5,
		'account_window' => 3600,
		'account_lock'   => 3600,
		'group_lock'     => 86400,
		'accounts'       => 3,     // Stopped accounts on one connection / device (24 hours) that block it and freeze them.
		'link_window'    => 86400,
		'ip_max'         => RateLimiter::DEFAULT_MAX,
		'ip_window'      => RateLimiter::DEFAULT_WINDOW,
		'site_max'       => 200,
		'site_window'    => 600,
		'pause'          => false,
		'pause_for'      => 900,
		'device'         => '',    // This browser's device id (a long-lived cookie): counted like a connection.
		'frozen'         => null,  // fn(int $userId): bool - a wallet frozen until an admin reviews it.
		'shared_ip'      => false, // Every visitor has the same address (a proxy): the address is not a connection.
	);

	const SITE_KEY  = 'drw_gg_site';
	const ALARM_KEY = 'drw_gg_alarm';
	const PAUSE_KEY = 'drw_gg_pause';

	/** @var callable */
	private $get;
	/** @var callable */
	private $set;
	/** @var callable */
	private $clock;
	/** @var array */
	private $cfg;
	/** @var callable|null fn(string $kind, array $data): void */
	private $alert;

	public function __construct( callable $get, callable $set, callable $clock, array $cfg = array(), ?callable $alert = null ) {
		$this->get   = $get;
		$this->set   = $set;
		$this->clock = $clock;
		$this->cfg   = $cfg + self::DEFAULTS;
		foreach ( self::DEFAULTS as $k => $d ) {
			if ( is_int( $d ) ) {
				$this->cfg[ $k ] = max( 1, (int) $this->cfg[ $k ] );
			}
		}
		$this->cfg['pause']  = (bool) $this->cfg['pause'];
		$this->cfg['device'] = is_string( $this->cfg['device'] ) && preg_match( '/^[a-f0-9]{32}$/D', $this->cfg['device'] ) ? $this->cfg['device'] : '';
		$this->alert         = $alert;
	}

	/** The address a bucket counts: IPv4 as it is, IPv6 cut to its /64 network. */
	public static function network( ?string $ip ): ?string {
		if ( null === $ip || '' === $ip ) {
			return null;
		}
		if ( false === strpos( $ip, ':' ) ) {
			return $ip;
		}
		$bin = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- an invalid address is handled below.
		if ( false === $bin || 16 !== strlen( $bin ) ) {
			return $ip;
		}
		return bin2hex( substr( $bin, 0, 8 ) ) . '::/64';
	}

	/** An IP shown in alerts: the last part hidden (IPv4 a.b.c.x, IPv6 its /64 network). */
	public static function mask( ?string $net ): string {
		if ( null === $net ) {
			return '';
		}
		return preg_match( '/^(\d+\.\d+\.\d+)\.\d+$/', $net, $m ) ? $m[1] . '.x' : $net;
	}

	private static function h( string $what ): string {
		return substr( hash( 'sha256', $what ), 0, 32 );
	}

	private static function netHash( ?string $ip ): ?string {
		$net = self::network( $ip );
		return null === $net ? null : self::h( 'ip|' . $net );
	}

	private static function userHash( int $uid ): string {
		return self::h( 'user|' . $uid );
	}

	/** @return string[] Hashes of this request's connections: the network, and the device when known. */
	private function connections( ?string $ip ): array {
		$out = array();
		$ni  = empty( $this->cfg['shared_ip'] ) ? self::netHash( $ip ) : null;
		if ( null !== $ni ) {
			$out[] = $ni;
		}
		if ( '' !== $this->cfg['device'] ) {
			$out[] = self::h( 'device|' . $this->cfg['device'] );
		}
		return $out;
	}

	/**
	 * @return array{allowed:bool,retry_after:int,reason:string} reason: '' | account | group | ip | site.
	 */
	public function check( ?string $ip, int $userId ): array {
		$now  = $this->now();
		$best = array( 'allowed' => true, 'retry_after' => 0, 'reason' => '' );
		$take = static function ( string $reason, int $until ) use ( &$best, $now ) {
			if ( $until > $now && $until - $now >= $best['retry_after'] ) {
				$best = array( 'allowed' => false, 'retry_after' => $until - $now, 'reason' => $reason );
			}
		};
		if ( $this->cfg['pause'] ) {
			$take( 'site', $this->int( self::PAUSE_KEY ) );
		}
		if ( $userId > 0 && is_callable( $this->cfg['frozen'] ) && call_user_func( $this->cfg['frozen'], $userId ) ) {
			return array( 'allowed' => false, 'retry_after' => 86400, 'reason' => 'frozen' ); // Until an admin reviews it.
		}
		if ( $userId > 0 ) {
			$lock = $this->load( 'drw_gg_al_' . self::userHash( $userId ) );
			if ( isset( $lock['until'] ) ) {
				$take( 'group' === ( isset( $lock['kind'] ) ? $lock['kind'] : '' ) ? 'group' : 'account', (int) $lock['until'] );
			}
		}
		foreach ( $this->connections( $ip ) as $ni ) {
			$take( 'group', $this->int( 'drw_gg_il_' . $ni ) );
			$res = RateLimiter::check( $this->ints( 'drw_gg_i_' . $ni ), $now, $this->cfg['ip_max'], $this->cfg['ip_window'] );
			if ( ! $res['allowed'] ) {
				$take( 'ip', $now + $res['retry_after'] );
			}
		}
		return $best;
	}

	/** Storage key of an account's stop (an admin's unfreeze deletes it). */
	public static function accountLockKey( int $userId ): string {
		return 'drw_gg_al_' . self::userHash( $userId );
	}

	/**
	 * Storage keys an admin's unfreeze deletes: the account's stop, its failure count, and the blocks and failure counts
	 * of the connections it tried codes from (so the customer can redeem again at once).
	 *
	 * @param callable $load fn(string $key): mixed (what is stored, or false).
	 * @return string[]
	 */
	public static function releaseKeys( int $userId, callable $load ): array {
		$h    = self::userHash( $userId );
		$keys = array( 'drw_gg_al_' . $h, 'drw_gg_a_' . $h );
		$nets = $load( 'drw_gg_ai_' . $h );
		foreach ( is_array( $nets ) ? array_keys( $nets ) : array() as $net ) {
			$keys[] = 'drw_gg_il_' . $net;
			$keys[] = 'drw_gg_i_' . $net;
			$keys[] = 'drw_gg_it_' . $net;
		}
		return $keys;
	}

	/** Lock of one account, for its own warning: array{kind:string,until:int}|null. */
	public function accountLock( int $userId ): ?array {
		$lock = $this->load( 'drw_gg_al_' . self::userHash( $userId ) );
		return isset( $lock['until'] ) && (int) $lock['until'] > $this->now() ? array( 'kind' => (string) $lock['kind'], 'until' => (int) $lock['until'] ) : null;
	}

	public function recordFailure( ?string $ip, int $userId ): void {
		$now   = $this->now();
		$conns = $this->connections( $ip );
		$ha    = $userId > 0 ? self::userHash( $userId ) : null;
		$lw    = $this->cfg['link_window'];

		// Links between this connection (network, device) and this account (24 hours).
		if ( null !== $ha ) {
			foreach ( $conns as $ni ) {
				$this->link( 'drw_gg_ia_' . $ni, (string) $userId, $now );
				$this->link( 'drw_gg_ai_' . $ha, $ni, $now );
			}
		}

		// Rule 1: the account.
		if ( null !== $ha ) {
			$fails = RateLimiter::record( $this->ints( 'drw_gg_a_' . $ha ), $now, $this->cfg['account_window'] );
			$this->put( 'drw_gg_a_' . $ha, $fails, $this->cfg['account_window'] );
			if ( count( $fails ) >= $this->cfg['account_max'] && null === $this->accountLock( $userId ) ) {
				$until = $now + $this->cfg['account_lock'];
				$this->put( 'drw_gg_al_' . $ha, array( 'kind' => 'account', 'until' => $until ), $this->cfg['account_lock'] );
				$this->raise( 'account_lock', array( 'user_id' => $userId, 'until' => $until, 'network' => self::mask( self::network( $ip ) ) ) );
				// Rule 2: count the stop on the connection / device where it happened (not on every place the account was
				// seen). Each stop keeps its own time: only stops within the last link_window count.
				foreach ( $conns as $net ) {
					$mark  = $this->load( 'drw_gg_it_' . $net );
					$stops = array();
					foreach ( isset( $mark['stops'] ) && is_array( $mark['stops'] ) ? $mark['stops'] : array() as $uid => $at ) {
						if ( (int) $uid > 0 && (int) $at > $now - $lw ) {
							$stops[ (int) $uid ] = (int) $at;
						}
					}
					$stops[ $userId ] = $now;
					if ( count( $stops ) >= $this->cfg['accounts'] && $this->int( 'drw_gg_il_' . $net ) <= $now ) {
						$this->put( 'drw_gg_it_' . $net, array( 'stops' => array() ), 1 ); // Counted once: a later stop starts a new count.
						$this->groupLock( $net, $ip, array_keys( $stops ) );
					} else {
						$this->put( 'drw_gg_it_' . $net, array( 'stops' => $stops ), $lw );
					}
				}
			}
		}

		// The connection's short bucket (it slows one connection down; it never blocks for long by itself).
		foreach ( $conns as $ni ) {
			$fails = RateLimiter::record( $this->ints( 'drw_gg_i_' . $ni ), $now, $this->cfg['ip_window'] );
			$this->put( 'drw_gg_i_' . $ni, $fails, $this->cfg['ip_window'] );
		}
		$this->siteCount( $now );
	}

	/**
	 * Block a connection, every account that tried codes from it and every other connection of those accounts; the
	 * stopped accounts are named in the alert (their wallets are frozen).
	 *
	 * @param int[] $stopped Accounts stopped by rule 1 on this connection.
	 */
	private function groupLock( string $ni, ?string $ip, array $stopped ): void {
		$now   = $this->now();
		$until = $now + $this->cfg['group_lock'];
		$nets  = array( $ni => true );
		$users = array();
		foreach ( array_keys( $this->links( 'drw_gg_ia_' . $ni, $now ) ) as $uid ) {
			$uid = (int) $uid;
			if ( $uid <= 0 ) {
				continue;
			}
			$users[] = $uid;
			$this->put( 'drw_gg_al_' . self::userHash( $uid ), array( 'kind' => 'group', 'until' => $until ), $this->cfg['group_lock'] );
			if ( ! in_array( $uid, array_map( 'intval', $stopped ), true ) ) {
				continue; // Blocked here, but its other connections (home, work) are not: it was not stopped itself.
			}
			foreach ( array_keys( $this->links( 'drw_gg_ai_' . self::userHash( $uid ), $now ) ) as $net ) {
				$nets[ $net ] = true;
			}
		}
		foreach ( array_keys( $nets ) as $net ) {
			$this->put( 'drw_gg_il_' . $net, $until, $this->cfg['group_lock'] );
		}
		$this->raise(
			'group_lock',
			array(
				'user_ids' => array_values( array_map( 'intval', $stopped ) ), // Frozen: they each made the wrong codes.
				'blocked'  => $users,                                          // Blocked from redeeming for the period.
				'networks' => count( $nets ),
				'network'  => self::mask( self::network( $ip ) ),
				'until'    => $until,
			)
		);
	}

	private function siteCount( int $now ): void {
		$site = RateLimiter::record( $this->ints( self::SITE_KEY ), $now, $this->cfg['site_window'] );
		$this->put( self::SITE_KEY, array_slice( $site, -( $this->cfg['site_max'] + 50 ) ), $this->cfg['site_window'] );
		if ( count( $site ) >= $this->cfg['site_max'] && $this->int( self::ALARM_KEY ) <= $now ) {
			$this->put( self::ALARM_KEY, $now + 3600, 3600 );
			if ( $this->cfg['pause'] ) {
				$this->put( self::PAUSE_KEY, $now + $this->cfg['pause_for'], $this->cfg['pause_for'] );
			}
			$this->raise( 'site', array( 'failures' => count( $site ), 'window' => $this->cfg['site_window'], 'paused' => $this->cfg['pause'] ? $now + $this->cfg['pause_for'] : 0 ) );
		}
	}

	/** @return array<string,int> id => last time, newer than the link window. */
	private function links( string $key, int $now ): array {
		$out = array();
		foreach ( $this->load( $key ) as $id => $t ) {
			if ( (int) $t > $now - $this->cfg['link_window'] ) {
				$out[ (string) $id ] = (int) $t;
			}
		}
		return $out;
	}

	private function link( string $key, string $id, int $now ): void {
		$l        = $this->links( $key, $now );
		$l[ $id ] = $now;
		if ( count( $l ) > 200 ) { // A bound on what one network or account keeps.
			arsort( $l );
			$l = array_slice( $l, 0, 200, true );
		}
		$this->put( $key, $l, $this->cfg['link_window'] );
	}

	private function raise( string $kind, array $data ): void {
		if ( null === $this->alert ) {
			return;
		}
		try {
			call_user_func( $this->alert, $kind, $data );
		} catch ( \Throwable $e ) {
			unset( $e ); // An alert never stops the protection.
		}
	}

	private function now(): int {
		return (int) call_user_func( $this->clock );
	}

	/** @param mixed $v */
	private function put( string $key, $v, int $ttl ): void {
		call_user_func( $this->set, $key, $v, $ttl );
	}

	/** @return array */
	private function load( string $key ): array {
		$v = call_user_func( $this->get, $key );
		return is_array( $v ) ? $v : array();
	}

	/** @return int[] */
	private function ints( string $key ): array {
		return array_map( 'intval', array_values( $this->load( $key ) ) );
	}

	private function int( string $key ): int {
		$v = call_user_func( $this->get, $key );
		return is_numeric( $v ) ? (int) $v : 0;
	}
}
