<?php
/**
 * Who may request a withdrawal from the wallet. Pure decision; the same three modes as the top-up gate
 * (closed | all | selected), stored separately. Off by default.
 *
 * @package DrWallet
 */

namespace DrWallet;

final class WithdrawGate {

	/** @param array $settings {mode:string, users:int[]} as Settings::withdraw_gate(). */
	public static function permits( int $userId, bool $featureEnabled, array $settings ): bool {
		return $featureEnabled && TopupGate::allows( $userId, $settings );
	}

	/** Runtime check with the stored options. */
	public static function currentUserCan( int $userId ): bool {
		return self::permits( $userId, Features::enabled( 'withdrawals' ), Settings::withdraw_gate() );
	}
}
