<?php
/**
 * Cache on WordPress transients. Keys are hashed (transient names are limited to 172 characters).
 * Not atomic across processes: a replay inside the same millisecond on two PHP workers is a known, accepted
 * race; the timestamp window still bounds it to 5 minutes.
 *
 * @package DrWallet
 */

namespace DrWallet\Api;

final class TransientCache implements Cache {

	public function get( string $key ) {
		$v = get_transient( $this->name( $key ) );
		return false === $v ? null : $v;
	}

	public function set( string $key, $value, int $ttl ): void {
		set_transient( $this->name( $key ), $value, $ttl );
	}

	private function name( string $key ): string {
		return 'drw_api_' . substr( hash( 'sha256', $key ), 0, 40 );
	}
}
