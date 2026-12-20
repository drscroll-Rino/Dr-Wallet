<?php
/**
 * The throttle every code redemption uses (Redeem Code, the connector, the app API): the 15-minute throttle as
 * before, or GuessGuard while `code_guard` is on.
 *
 * @package DrWallet
 */

namespace DrWallet\Codes;

use DrWallet\Features;
use DrWallet\Plugin;
use DrWallet\Settings;

final class Throttles {

	/** The account's own lock while the protection is on: array{kind:account|group,until:int}|null. */
	public static function accountLock( int $userId ): ?array {
		$t = self::forCodes();
		return $t instanceof GuessGuard && $userId > 0 ? $t->accountLock( $userId ) : null;
	}

	/** What the customer reads when the throttle refuses. @param array $gate check() result. */
	public static function message( array $gate ): string {
		$mins = max( 1, (int) ceil( (int) $gate['retry_after'] / 60 ) );
		switch ( isset( $gate['reason'] ) ? $gate['reason'] : '' ) {
			case 'account':
				/* translators: %d: minutes. */
				return sprintf( __( 'Too many wrong codes on your account. Code redemption is stopped on it; try again in %d minutes.', 'dr-wallet' ), $mins );
			case 'group':
				/* translators: %d: hours. */
				return sprintf( __( 'Warning: wrong codes were tried from several accounts on the same connection. Code redemption is blocked on this account and connection for %d hours.', 'dr-wallet' ), max( 1, (int) ceil( (int) $gate['retry_after'] / 3600 ) ) );
			case 'frozen':
				return __( 'Your wallet is frozen for a review after repeated wrong codes. Contact us; only our team can unfreeze it.', 'dr-wallet' );
			case 'site':
				/* translators: %d: minutes. */
				return sprintf( __( 'Code redemption is paused for a few minutes. Try again in %d minutes.', 'dr-wallet' ), $mins );
		}
		/* translators: %d: minutes to wait. */
		return sprintf( __( 'Too many attempts. Try again in %d minutes.', 'dr-wallet' ), $mins );
	}

	/** Cookie that names this browser (a random id, a year): a "device" for the protection. */
	const DEVICE_COOKIE = 'drw_dev';

	/** This browser's device id, set when missing (only on a normal front-end request before output). */
	public static function device(): string {
		$id = isset( $_COOKIE[ self::DEVICE_COOKIE ] ) ? (string) $_COOKIE[ self::DEVICE_COOKIE ] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( preg_match( '/^[a-f0-9]{32}$/D', $id ) ) {
			return $id;
		}
		if ( headers_sent() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI ) || is_admin() ) {
			return '';
		}
		$id = bin2hex( random_bytes( 16 ) );
		setcookie( self::DEVICE_COOKIE, $id, array( 'expires' => time() + YEAR_IN_SECONDS, 'path' => COOKIEPATH ? COOKIEPATH : '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ) );
		$_COOKIE[ self::DEVICE_COOKIE ] = $id;
		return $id;
	}

	public static function forCodes(): Throttle {
		if ( ! Features::enabled( 'code_guard' ) ) {
			return new AttemptThrottle( 'get_transient', 'set_transient', 'time', Settings::code_attempts_max(), RateLimiter::DEFAULT_WINDOW );
		}
		$g = Settings::code_guard();
		return new GuessGuard(
			'get_transient',
			'set_transient',
			'time',
			array(
				'account_max'  => $g['account_max'],
				'account_lock' => $g['account_lock_minutes'] * 60,
				'group_lock'   => $g['group_lock_hours'] * 3600,
				'accounts'     => $g['accounts'],
				'ip_max'       => Settings::code_attempts_max(),
				'ip_window'    => RateLimiter::DEFAULT_WINDOW,
				'site_max'     => $g['site_max'],
				'pause'        => $g['pause'],
				'device'       => self::device(),
				'frozen'       => array( \DrWallet\WalletFreeze::class, 'isFrozen' ),
				'shared_ip'    => \DrWallet\Util::shared_ip(),
			),
			array( __CLASS__, 'alert' )
		);
	}

	/**
	 * A lockout or a site-wide alarm: an audit row (and so a connector event), and an email to the site admin for an alarm.
	 *
	 * @param array $data From GuessGuard.
	 */
	public static function alert( string $kind, array $data ): void {
		$action = 'site' === $kind ? 'code_guessing_alarm' : ( 'group_lock' === $kind ? 'code_guessing_group_lock' : 'code_guessing_lockout' );
		$users  = ! empty( $data['user_ids'] ) ? array_map( 'intval', (array) $data['user_ids'] ) : ( ! empty( $data['user_id'] ) ? array( (int) $data['user_id'] ) : array( 0 ) );
		if ( 'group_lock' === $kind ) { // Caught with several accounts: their wallets wait for an admin's review.
			foreach ( $users as $uid ) {
				try { // One account that cannot be frozen must not leave the others open.
					\DrWallet\WalletFreeze::freeze( $uid, 'guessing', 0, array( 'networks' => (int) $data['networks'], 'accounts' => $users ) );
				} catch ( \Throwable $e ) {
					error_log( 'Dr Wallet: could not freeze wallet ' . (int) $uid . ': ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
				}
			}
			self::mailAdmin(
				/* translators: %s: site name. */
				sprintf( __( '[%s] Wallets frozen after wrong codes', 'dr-wallet' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
				/* translators: 1: number of accounts, 2: account list. */
				sprintf( __( "%1\$d accounts tried wrong codes from the same connection or device. Their wallets are frozen and that connection is blocked from redeeming codes.\n\n%2\$s\n\nReview them in Dr Wallet > Wallets > Frozen wallets; only an admin can unfreeze a wallet.", 'dr-wallet' ), count( $users ), self::accountList( $users ) )
			);
		}
		foreach ( $users as $uid ) { // One row per account, so each account's audit shows its lock.
			Plugin::store()->insertAudit(
				array(
					'actor_id'   => 0,
					'action'     => $action,
					'user_id'    => $uid > 0 ? $uid : null,
					'payload'    => $data,
					'created_at' => gmdate( 'Y-m-d H:i:s' ),
				)
			);
		}
		if ( 'site' !== $kind ) {
			return;
		}
		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		/* translators: %s: site name. */
		$subject = sprintf( __( '[%s] Many wrong code attempts', 'dr-wallet' ), $site );
		/* translators: 1: number of wrong attempts, 2: minutes. */
		$body = sprintf( __( 'Dr Wallet saw %1$d wrong code attempts on this site in the last %2$d minutes. Someone may be trying to guess codes.', 'dr-wallet' ), (int) $data['failures'], (int) round( (int) $data['window'] / 60 ) ) . "\n\n";
		$body .= ! empty( $data['paused'] )
			/* translators: %s: date and time. */
			? sprintf( __( 'Code redemption is paused for everyone until %s.', 'dr-wallet' ), get_date_from_gmt( gmdate( 'Y-m-d H:i:s', (int) $data['paused'] ), 'Y-m-d H:i' ) ) . "\n"
			: __( 'Codes still work: each address and account that keeps failing is locked on its own.', 'dr-wallet' ) . "\n";
		$body .= __( 'Details are in Dr Wallet > Audit log.', 'dr-wallet' );
		self::mailAdmin( $subject, $body );
	}

	private static function mailAdmin( string $subject, string $body ): void {
		$to = (string) get_option( 'admin_email' );
		if ( is_email( $to ) ) {
			wp_mail( $to, $subject, $body );
		}
	}

	/** @param int[] $ids */
	private static function accountList( array $ids ): string {
		$out = array();
		foreach ( $ids as $id ) {
			$u     = get_userdata( (int) $id );
			$out[] = $u ? sprintf( '- %s <%s> #%d', $u->display_name, $u->user_email, (int) $id ) : '- #' . (int) $id;
		}
		return implode( "\n", $out );
	}
}
