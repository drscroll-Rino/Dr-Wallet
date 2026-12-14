<?php
/**
 * Failed code attempts: AttemptThrottle (per IP and per user, 15 minutes) or, with `code_guard` on, GuessGuard.
 *
 * @package DrWallet
 */

namespace DrWallet\Codes;

interface Throttle {

	/** @return array{allowed:bool,retry_after:int} */
	public function check( ?string $ip, int $userId ): array;

	public function recordFailure( ?string $ip, int $userId ): void;
}
