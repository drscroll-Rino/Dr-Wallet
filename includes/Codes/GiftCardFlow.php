<?php
/**
 * Pure gift-card rules.
 *
 * @package DrWallet
 */

namespace DrWallet\Codes;

final class GiftCardFlow {

	/** `processing` only when the details are complete and the order is `pending`; otherwise unchanged. */
	public static function nextStatus( bool $detailsComplete, string $currentStatus ): string {
		return ( $detailsComplete && 'pending' === $currentStatus ) ? 'processing' : $currentStatus;
	}
}
