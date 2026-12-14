<?php
/**
 * Per-IP and per-user failed-attempt throttle on top of RateLimiter. Storage and clock are injected
 * (production: transients). Keys are hashes, so no IP or user id appears in the option name.
 * Transient read/modify/write is not atomic: under a burst a few extra attempts may slip through.
 *
 * @package DrWallet
 */

namespace DrWallet\Codes;

final class AttemptThrottle implements Throttle {

	/** @var callable fn(string $key): mixed */
	private $get;
	/** @var callable fn(string $key, array $value, int $ttl): void */
	private $set;
	/** @var callable fn(): int */
	private $clock;
	/** @var int */
	private $max;
	/** @var int */
	private $window;

	public function __construct( callable $get, callable $set, callable $clock, int $max = RateLimiter::DEFAULT_MAX, int $window = RateLimiter::DEFAULT_WINDOW ) {
		$this->get    = $get;
		$this->set    = $set;
		$this->clock  = $clock;
		$this->max    = max( 1, $max );
		$this->window = max( 1, $window );
	}

	/** @return string[] Bucket keys for this request (IP and/or user). */
	public static function keys( ?string $ip, int $userId ): array {
		$keys = array();
		if ( null !== $ip && '' !== $ip ) {
			$keys[] = 'drw_rl_' . substr( hash( 'sha256', 'ip|' . $ip ), 0, 32 );
		}
		if ( $userId > 0 ) {
			$keys[] = 'drw_rl_' . substr( hash( 'sha256', 'user|' . $userId ), 0, 32 );
		}
		return $keys;
	}

	/** @return array{allowed:bool,retry_after:int} Blocked when ANY bucket is full. */
	public function check( ?string $ip, int $userId ): array {
		$now     = (int) call_user_func( $this->clock );
		$allowed = true;
		$retry   = 0;
		foreach ( self::keys( $ip, $userId ) as $key ) {
			$res = RateLimiter::check( $this->load( $key ), $now, $this->max, $this->window );
			if ( ! $res['allowed'] ) {
				$allowed = false;
				$retry   = max( $retry, $res['retry_after'] );
			}
		}
		return array( 'allowed' => $allowed, 'retry_after' => $retry );
	}

	/** Count one failed lookup against every bucket. */
	public function recordFailure( ?string $ip, int $userId ): void {
		$now = (int) call_user_func( $this->clock );
		foreach ( self::keys( $ip, $userId ) as $key ) {
			call_user_func( $this->set, $key, RateLimiter::record( $this->load( $key ), $now, $this->window ), $this->window );
		}
	}

	/** @return int[] */
	private function load( string $key ): array {
		$v = call_user_func( $this->get, $key );
		return is_array( $v ) ? array_map( 'intval', $v ) : array();
	}
}
