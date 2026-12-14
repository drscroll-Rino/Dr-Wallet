<?php
/**
 * Frozen wallets (feature `code_guard`). A wallet is frozen when its account was caught trying wrong codes with other
 * accounts from the same connection or device (GuessGuard), or by an admin. While frozen the customer cannot open
 * My wallet, pay with the balance (full or partial), withdraw, transfer, unlock content or redeem codes. Only an admin
 * lifts it, after a review (Wallets tab, or the connector). Credits from the shop (refunds, cashback) still arrive.
 * Per site on a network (Tables::siteKey). While the switch is off nothing is frozen (the marks are kept).
 *
 * @package DrWallet
 */

namespace DrWallet;

final class WalletFreeze {

	const META = '_dr_wallet_frozen';

	private static function key(): string {
		return Tables::siteKey( self::META );
	}

	/** @return array{at:string,reason:string,by:int,data:array}|null */
	public static function info( int $userId ): ?array {
		if ( $userId <= 0 || ! function_exists( 'get_user_meta' ) ) {
			return null;
		}
		$v = get_user_meta( $userId, self::key(), true );
		return is_array( $v ) && ! empty( $v['at'] ) ? $v : null;
	}

	public static function isFrozen( int $userId ): bool {
		return Features::enabled( 'code_guard' ) && null !== self::info( $userId );
	}

	/**
	 * @param string $reason guessing | admin.
	 * @param int    $by     Admin user id (0 = the protection).
	 */
	public static function freeze( int $userId, string $reason, int $by = 0, array $data = array() ): bool {
		if ( $userId <= 0 || null !== self::info( $userId ) ) {
			return false;
		}
		update_user_meta( $userId, self::key(), array( 'at' => gmdate( 'Y-m-d H:i:s' ), 'reason' => $reason, 'by' => $by, 'data' => $data ) );
		self::audit( $by, 'wallet_frozen', $userId, array( 'reason' => $reason ) + $data );
		return true;
	}

	/** Lift the freeze and the account's code-redemption stop. */
	public static function unfreeze( int $userId, int $by, string $note ): bool {
		if ( null === self::info( $userId ) ) {
			return false;
		}
		delete_user_meta( $userId, self::key() );
		delete_transient( Codes\GuessGuard::accountLockKey( $userId ) );
		self::audit( $by, 'wallet_unfrozen', $userId, array( 'note' => $note ) );
		return true;
	}

	/** @return array[] Frozen accounts: user_id, name, email, at, reason. Newest first, at most 500. */
	public static function all(): array {
		$out = array();
		foreach ( get_users( array( 'meta_key' => self::key(), 'number' => 500, 'fields' => array( 'ID', 'display_name', 'user_email' ) ) ) as $u ) { // phpcs:ignore WordPress.DB.SlowDBQuery
			$i = self::info( (int) $u->ID );
			if ( null !== $i ) {
				$out[] = array( 'user_id' => (int) $u->ID, 'name' => (string) $u->display_name, 'email' => (string) $u->user_email, 'at' => $i['at'], 'reason' => (string) $i['reason'] );
			}
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return strcmp( $b['at'], $a['at'] );
			}
		);
		return $out;
	}

	private static function audit( int $actor, string $action, int $userId, array $payload ): void {
		Plugin::store()->insertAudit(
			array(
				'actor_id'   => $actor,
				'action'     => $action,
				'user_id'    => $userId,
				'payload'    => $payload,
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
	}
}
