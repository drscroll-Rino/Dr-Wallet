<?php
/**
 * Encrypts a short secret (a code shown later to its buyer) with a key derived from the code secret. Pure.
 * AES-256-CBC with a random IV and an HMAC-SHA256 tag (encrypt-then-MAC). A wrong key or a changed value fails.
 *
 * @package DrWallet
 */

namespace DrWallet\Codes;

final class SecretBox {

	/** Key material for this purpose only: the same code secret never encrypts anything else. */
	public static function key( string $codeSecret ): string {
		return hash_hmac( 'sha256', 'dr-wallet:secret-box', $codeSecret, true );
	}

	public static function seal( string $plain, string $key ): string {
		$iv  = random_bytes( 16 );
		$ct  = openssl_encrypt( $plain, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv );
		if ( false === $ct ) {
			throw new \RuntimeException( 'Could not encrypt.' );
		}
		$tag = hash_hmac( 'sha256', $iv . $ct, $key, true );
		return base64_encode( $iv . $ct . $tag ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}

	/** @return string|null The plaintext, or null when the value is not valid for this key. */
	public static function open( string $sealed, string $key ): ?string {
		$raw = base64_decode( $sealed, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		if ( false === $raw || strlen( $raw ) < 16 + 32 + 1 ) {
			return null;
		}
		$iv  = substr( $raw, 0, 16 );
		$tag = substr( $raw, -32 );
		$ct  = substr( $raw, 16, -32 );
		if ( ! hash_equals( hash_hmac( 'sha256', $iv . $ct, $key, true ), $tag ) ) {
			return null;
		}
		$plain = openssl_decrypt( $ct, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv );
		return false === $plain ? null : $plain;
	}
}
