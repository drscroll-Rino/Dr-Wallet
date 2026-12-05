<?php
/**
 * Sliding-window attempt limiter. Pure: the caller passes the stored attempt timestamps and the clock.
 * Persistence (transients keyed by a hash of IP / user id) lives in AttemptThrottle.
 *
 * @package DrWallet
 */

namespace DrWallet\Codes;

final class RateLimiter {

	const DEFAULT_MAX    = 10;
	const DEFAULT_WINDOW = 900; // 15 minutes.

	/**
	 * @param int[] $attempts Unix timestamps of past FAILED attempts.
	 * @return array{allowed:bool,attempts:int[],retry_after:int}
	 */
	public static function check( array $attempts, int $now, int $max, int $window ): array {
		$max      = max( 1, $max );
		$window   = max( 1, $window );
		$attempts = self::prune( $attempts, $now, $window );
		if ( count( $attempts ) < $max ) {
			return array( 'allowed' => true, 'attempts' => $attempts, 'retry_after' => 0 );
		}
		// Blocked until the (count - max + 1)-th oldest attempt leaves the window.
		$idx   = count( $attempts ) - $max;
		$retry = $attempts[ $idx ] + $window - $now;
		return array( 'allowed' => false, 'attempts' => $attempts, 'retry_after' => max( 1, $retry ) );
	}

	/**
	 * @param int[] $attempts Past attempts.
	 * @return int[] Attempts inside the window plus this one.
	 */
	public static function record( array $attempts, int $now, int $window ): array {
		$attempts   = self::prune( $attempts, $now, max( 1, $window ) );
		$attempts[] = $now;
		return $attempts;
	}

	/** @return int[] Sorted ascending, only those newer than now - window. */
	public static function prune( array $attempts, int $now, int $window ): array {
		$out = array();
		foreach ( $attempts as $t ) {
			$t = (int) $t;
			if ( $t > $now - $window && $t <= $now + 60 ) { // Future stamps (clock skew) beyond a minute are dropped.
				$out[] = $t;
			}
		}
		sort( $out );
		return $out;
	}
}
