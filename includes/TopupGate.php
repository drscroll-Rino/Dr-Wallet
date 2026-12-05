<?php
/**
 * Who may top up the wallet. Pure decision (unit-tested).
 *
 * @package DrWallet
 */

namespace DrWallet;

final class TopupGate {

	const CLOSED   = 'closed';
	const ALL      = 'all';
	const SELECTED = 'selected';

	/**
	 * @param int   $userId   Current user (0 = guest).
	 * @param array $settings {mode:string, users:int[]}. Unknown/missing mode = closed.
	 */
	public static function allows( int $userId, array $settings ): bool {
		if ( $userId <= 0 ) {
			return false;
		}
		$mode = isset( $settings['mode'] ) ? $settings['mode'] : self::CLOSED;
		if ( self::ALL === $mode ) {
			return true;
		}
		if ( self::SELECTED === $mode ) {
			$users = isset( $settings['users'] ) && is_array( $settings['users'] ) ? array_map( 'intval', $settings['users'] ) : array();
			return in_array( $userId, $users, true );
		}
		return false;
	}

	/** Feature toggle AND gate. */
	public static function permits( int $userId, bool $featureEnabled, array $settings ): bool {
		return $featureEnabled && self::allows( $userId, $settings );
	}

	/** Runtime check with the stored options. */
	public static function currentUserCan( int $userId ): bool {
		return self::permits( $userId, Features::enabled( 'topup' ), Settings::topup_gate() );
	}
}
