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
		self::tell( $userId, true );
		return true;
	}

	/** Lift the freeze and the account's code-redemption stop. */
	public static function unfreeze( int $userId, int $by, string $note ): bool {
		if ( null === self::info( $userId ) ) {
			return false;
		}
		delete_user_meta( $userId, self::key() );
		foreach ( Codes\GuessGuard::releaseKeys( $userId, 'get_transient' ) as $key ) {
			delete_transient( $key );
		}
		self::audit( $by, 'wallet_unfrozen', $userId, array( 'note' => $note ) );
		self::tell( $userId, false );
		return true;
	}

	/** Email the customer (in their language) that the wallet was frozen or unfrozen. Not while Social sends the messages. */
	private static function tell( int $userId, bool $frozen ): void {
		if ( Settings::mute_customer_emails() || ! function_exists( 'wp_mail' ) ) {
			return;
		}
		$u = get_userdata( $userId );
		if ( ! $u || ! is_email( $u->user_email ) ) {
			return;
		}
		$switched = function_exists( 'switch_to_user_locale' ) ? switch_to_user_locale( $userId ) : false;
		Translations::pushUser( $userId );
		$site     = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		if ( $frozen ) {
			/* translators: %s: site name. */
			$subject = sprintf( __( 'Your %s wallet is frozen for a review', 'dr-wallet' ), $site );
			/* translators: 1: customer name, 2: site name. */
			$body = sprintf( __( "Hello %1\$s,\n\nWe saw repeated wrong codes from your account and other accounts on the same connection or device, so your wallet at %2\$s is frozen for a review. Until then you cannot use the wallet or its balance, or redeem codes. Your balance is kept.\n\nIf this was not you, or you need help, reply to this email or contact our support. Only our team can unfreeze the wallet.", 'dr-wallet' ), $u->display_name, $site );
		} else {
			/* translators: %s: site name. */
			$subject = sprintf( __( 'Your %s wallet works again', 'dr-wallet' ), $site );
			/* translators: 1: customer name, 2: site name. */
			$body = sprintf( __( "Hello %1\$s,\n\nOur team reviewed your wallet at %2\$s and unfroze it. You can use it and its balance again.", 'dr-wallet' ), $u->display_name, $site );
		}
		Translations::pop();
		wp_mail( $u->user_email, $subject, $body );
		if ( $switched ) {
			restore_previous_locale();
		}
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
