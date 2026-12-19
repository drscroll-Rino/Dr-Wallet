<?php
/**
 * The visitor's real address behind Cloudflare. Pure.
 *
 * Behind Cloudflare every request reaches the server from a Cloudflare address, and the visitor's address is in the
 * `CF-Connecting-IP` header. That header is trusted ONLY when the request really comes from a Cloudflare address
 * (anyone can send the header to a server that is reachable directly). When the web server already put the visitor's
 * address in REMOTE_ADDR (LiteSpeed / nginx "real IP"), REMOTE_ADDR is not a Cloudflare address and is used as it is.
 *
 * Ranges: Cloudflare's published lists (cloudflare.com/ips-v4, /ips-v6) as known when this was written; the filter
 * `dr_wallet_cloudflare_ranges` replaces them.
 *
 * @package DrWallet
 */

namespace DrWallet;

final class CloudflareIp {

	const RANGES = array(
		'173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18',
		'190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
		'104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
		'2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
	);

	/**
	 * @param string   $remote REMOTE_ADDR.
	 * @param string   $header CF-Connecting-IP ('' when absent).
	 * @param string[] $ranges CIDR ranges of Cloudflare.
	 * @return string The visitor's address (the header when trusted and valid, else REMOTE_ADDR).
	 */
	public static function resolve( string $remote, string $header, array $ranges = self::RANGES ): string {
		$remote = self::unmap( $remote );
		$header = self::unmap( trim( $header ) );
		if ( '' === $header || false === filter_var( $header, FILTER_VALIDATE_IP ) || ! self::inAny( $remote, $ranges ) ) {
			return $remote;
		}
		return $header;
	}

	/** An IPv4-mapped IPv6 address (::ffff:a.b.c.d) in its IPv4 form; any other address as it is. */
	public static function unmap( string $ip ): string {
		return preg_match( '/^::ffff:(\d{1,3}(?:\.\d{1,3}){3})$/iD', $ip, $m ) && false !== filter_var( $m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ? $m[1] : $ip;
	}

	/**
	 * Is REMOTE_ADDR shared by many visitors (a private / loopback / reserved address of a proxy or load balancer, or a
	 * Cloudflare address while "Behind Cloudflare" is off)? Then it cannot tell one visitor from another.
	 *
	 * @param string[] $ranges CIDR ranges of Cloudflare.
	 */
	public static function shared( string $remote, bool $behindCloudflare, array $ranges = self::RANGES ): bool {
		$remote = self::unmap( $remote );
		if ( false === filter_var( $remote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return true;
		}
		return ! $behindCloudflare && self::inAny( $remote, $ranges );
	}

	/** @param string[] $ranges CIDR. */
	public static function inAny( string $ip, array $ranges ): bool {
		foreach ( $ranges as $r ) {
			if ( self::in( $ip, (string) $r ) ) {
				return true;
			}
		}
		return false;
	}

	public static function in( string $ip, string $cidr ): bool {
		$parts = explode( '/', $cidr, 2 );
		$net   = @inet_pton( $parts[0] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- invalid input answers false.
		$addr  = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false === $net || false === $addr || strlen( $net ) !== strlen( $addr ) ) {
			return false;
		}
		$bits = isset( $parts[1] ) ? (int) $parts[1] : strlen( $net ) * 8;
		$bits = max( 0, min( strlen( $net ) * 8, $bits ) );
		$full = intdiv( $bits, 8 );
		if ( substr( $net, 0, $full ) !== substr( $addr, 0, $full ) ) {
			return false;
		}
		$rest = $bits % 8;
		if ( 0 === $rest ) {
			return true;
		}
		$mask = ( 0xFF << ( 8 - $rest ) ) & 0xFF;
		return ( ord( $net[ $full ] ) & $mask ) === ( ord( $addr[ $full ] ) & $mask );
	}
}
