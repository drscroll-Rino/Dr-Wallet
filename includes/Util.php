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
		if ( false === $ip ) {
			return null;
		}
		// Behind Cloudflare (setting): the visitor's address, only when the request really comes from Cloudflare.
		if ( function_exists( 'get_option' ) && 1 === (int) get_option( 'dr_wallet_behind_cloudflare', 0 ) && ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) {
			$ranges = function_exists( 'apply_filters' ) ? (array) apply_filters( 'dr_wallet_cloudflare_ranges', CloudflareIp::RANGES ) : CloudflareIp::RANGES;
			$ip     = CloudflareIp::resolve( $ip, (string) wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ), $ranges ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- validated in resolve().
		}
		return substr( $ip, 0, 45 );
	}
}
