<?php
/**
 * Pure gift-card rules.
 *
 * @package DrWallet
 */

namespace DrWallet\Codes;

final class GiftCardFlow {

	/** Required details collected from the customer before the order may leave `pending`. */
	const REQUIRED = array( 'billing_first_name', 'billing_last_name', 'billing_phone', 'game_account' );

	/** `processing` only when the details are complete and the order is `pending`; otherwise unchanged. */
	public static function nextStatus( bool $detailsComplete, string $currentStatus ): string {
		return ( $detailsComplete && 'pending' === $currentStatus ) ? 'processing' : $currentStatus;
	}

	/**
	 * @param array $details Submitted values keyed like REQUIRED.
	 * @return array{complete:bool,missing:string[],clean:array<string,string>}
	 */
	public static function validateDetails( array $details ): array {
		$clean   = array();
		$missing = array();
		foreach ( self::REQUIRED as $k ) {
			$v = isset( $details[ $k ] ) && is_scalar( $details[ $k ] ) ? trim( (string) $details[ $k ] ) : '';
			$v = preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $v );
			if ( 'billing_phone' === $k && ! preg_match( '/^\+?[0-9][0-9 ()\-]{5,24}$/', $v ) ) {
				$v = '';
			}
			if ( 'game_account' === $k && strlen( $v ) > 190 ) {
				$v = '';
			}
			if ( '' === $v ) {
				$missing[] = $k;
			}
			$clean[ $k ] = $v;
		}
		return array( 'complete' => empty( $missing ), 'missing' => $missing, 'clean' => $clean );
	}
}
