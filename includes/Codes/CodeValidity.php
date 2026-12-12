<?php
/**
 * Pure validity rules of a code row (status, window, locked user, customer list, remaining uses).
 *
 * @package DrWallet
 */

namespace DrWallet\Codes;

final class CodeValidity {

	/**
	 * @param array  $code   Row: status, valid_from|null, valid_until|null, locked_user_id|null, max_uses, used_count.
	 * @param string $now    UTC 'Y-m-d H:i:s'.
	 * @return string|null Reason (status|not_started|expired|locked|used_up) or null when usable.
	 */
	public static function reason( array $code, int $userId, string $now ): ?string {
		if ( 'active' !== ( isset( $code['status'] ) ? $code['status'] : '' ) ) {
			return 'used_up' === $code['status'] ? 'used_up' : 'status';
		}
		if ( ! empty( $code['valid_from'] ) && strcmp( $now, (string) $code['valid_from'] ) < 0 ) {
			return 'not_started';
		}
		if ( ! empty( $code['valid_until'] ) && strcmp( $now, (string) $code['valid_until'] ) >= 0 ) {
			return 'expired';
		}
		if ( ! empty( $code['locked_user_id'] ) && (int) $code['locked_user_id'] !== $userId ) {
			return 'locked';
		}
		if ( CodeCustomers::refuses( $code, $userId ) ) { // A code for chosen customers only (rules.customers).
			return 'locked';
		}
		if ( ! self::hasUsesLeft( $code ) ) {
			return 'used_up';
		}
		return null;
	}

	public static function hasUsesLeft( array $code ): bool {
		$max = (int) $code['max_uses'];
		return 0 === $max || (int) $code['used_count'] < $max;
	}

	/** Status after a use-count change: used_up exactly when the limit is reached; disabled stays disabled. */
	public static function statusAfter( array $code, int $newUsed ): string {
		if ( 'disabled' === $code['status'] ) {
			return 'disabled';
		}
		$max = (int) $code['max_uses'];
		return ( $max > 0 && $newUsed >= $max ) ? 'used_up' : 'active';
	}
}
