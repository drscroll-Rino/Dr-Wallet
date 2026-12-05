<?php
/**
 * Tiny TTL key/value cache (replay nonces, rate-limit windows). WordPress transients in production.
 *
 * @package DrWallet
 */

namespace DrWallet\Api;

interface Cache {

	/** @return mixed|null null when missing or expired. */
	public function get( string $key );

	/** @param mixed $value JSON-safe. */
	public function set( string $key, $value, int $ttl ): void;
}
