<?php
/**
 * Small helpers.
 *
 * @package DrWallet
 */

namespace DrWallet;

final class Util {

	/** Best-effort client IP for the audit log (validated, max 45 chars). */
	public static function client_ip(): ?string {
		if ( empty( $_SERVER['REMOTE_ADDR'] ) ) {
			return null;
		}
		$ip = filter_var( wp_unslash( $_SERVER['REMOTE_ADDR'] ), FILTER_VALIDATE_IP ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		return false === $ip ? null : substr( $ip, 0, 45 );
	}
}
