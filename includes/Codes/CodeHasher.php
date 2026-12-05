<?php
/**
 * Code generation, normalisation and HMAC hashing. Pure (secret and randomness are injected).
 *
 * Only the hash is ever stored: hash_hmac('sha256', normalised code, site secret).
 *
 * @package DrWallet
 */

namespace DrWallet\Codes;

final class CodeHasher {

	/** Base32 without look-alike characters (no 0/O/1/I). Exactly 32 symbols, so one random byte maps without bias. */
	const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

	/** 20 random bytes = 160 bits, shown as 32 symbols in 8 dash-separated groups of 4. */
	const BYTES = 20;

	/**
	 * @param callable|null $random fn(int $bytes): string of raw bytes. Default random_bytes().
	 * @return string Display code, e.g. "ABCD-EFGH-...".
	 */
	public static function generate( ?callable $random = null ): string {
		$random = null === $random ? 'random_bytes' : $random;
		$raw    = (string) call_user_func( $random, self::BYTES );
		if ( strlen( $raw ) < self::BYTES ) {
			throw new \RuntimeException( 'Not enough random bytes to build a code.' );
		}
		// Pack all 160 bits into 32 five-bit symbols (no entropy is thrown away).
		$out    = '';
		$buffer = 0;
		$bits   = 0;
		for ( $i = 0; $i < self::BYTES; $i++ ) {
			$buffer = ( $buffer << 8 ) | ord( $raw[ $i ] );
			$bits  += 8;
			while ( $bits >= 5 ) {
				$bits  -= 5;
				$out   .= self::ALPHABET[ ( $buffer >> $bits ) & 31 ];
				$buffer &= ( 1 << $bits ) - 1;
			}
		}
		return implode( '-', str_split( $out, 4 ) );
	}

	/** Trim, uppercase, strip whitespace and dashes. */
	public static function normalize( string $code ): string {
		$code = strtoupper( trim( $code ) );
		return (string) preg_replace( '/[\s\-]+/u', '', $code );
	}

	/** A site secret is required; an empty one would make the hash unkeyed. */
	public static function hash( string $code, string $secret ): string {
		if ( strlen( $secret ) < 32 ) {
			throw new \InvalidArgumentException( 'The code secret is missing or too short.' );
		}
		return hash_hmac( 'sha256', self::normalize( $code ), $secret );
	}

	/** Constant-time comparison of two hashes. */
	public static function equals( string $storedHash, string $candidateHash ): bool {
		return hash_equals( $storedHash, $candidateHash );
	}

	/** Fresh secret (64 hex chars). */
	public static function newSecret( ?callable $random = null ): string {
		$random = null === $random ? 'random_bytes' : $random;
		return bin2hex( (string) call_user_func( $random, 32 ) );
	}
}
