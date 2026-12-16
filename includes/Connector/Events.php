<?php
/**
 * Events for a connector plugin on the same site: WordPress actions fired AFTER the change is saved.
 *
 *   do_action( 'drwallet_event', string $type, array $data )   - every event, one hook (write it to an outbox).
 *   do_action( 'drwallet_event_' . $type_with_underscores, array $data ) - one event type, e.g. drwallet_event_transaction_created.
 *
 * Events raised inside a database transaction wait for its COMMIT and are dropped on ROLLBACK, so a listener never sees
 * a change that was not saved. Nothing is fired while the `connector` switch is off (the site behaves as before).
 * The data never holds a plaintext code.
 *
 * @package DrWallet
 */

namespace DrWallet\Connector;

final class Events {

	/** Event types (stable names; data shapes are in docs/connector.md). */
	const TYPES = array(
		'transaction.created', 'balance.changed', 'credit.expiring', 'credit.expired',
		'wallet.adjusted', 'code.created', 'code.updated', 'code.used',
		'withdrawal.requested', 'withdrawal.decided', 'rule.changed', 'settings.changed',
		'cashback_rule.changed', 'bonus_offer.changed', 'security.code_guessing', 'wallet.frozen', 'wallet.unfrozen', 'gift.redeemed', 'order_gift.code_created', 'order_gift.transferred', 'order_gift.code_disabled',
		'platform_credit.added', 'platform_credit.cancelled', 'audit',
	);

	/** Audit action -> event type (any other audit row is sent as `audit`). */
	const AUDIT_MAP = array(
		'credit_admin'            => 'wallet.adjusted',
		'admin_debit'             => 'wallet.adjusted',
		'code_created'            => 'code.created',
		'code_enabled'            => 'code.updated',
		'code_disabled'           => 'code.updated',
		'code_edited'             => 'code.updated',
		'code_renamed'            => 'code.updated',
		'code_value_edited'       => 'code.updated',
		'code_revoked'            => 'code.updated',
		'code_redeemed'           => 'code.used',
		'code_discount_applied'   => 'code.used',
		'code_discount_released'  => 'code.used',
		'code_gift_completed'     => 'code.used',
		'withdrawal_requested'    => 'withdrawal.requested',
		'withdrawal_approved'     => 'withdrawal.decided',
		'withdrawal_rejected'     => 'withdrawal.decided',
		'rule_created'            => 'rule.changed',
		'rule_updated'            => 'rule.changed',
		'rule_enabled'            => 'rule.changed',
		'rule_disabled'           => 'rule.changed',
		'rule_deleted'            => 'rule.changed',
		'rule_priority_changed'   => 'rule.changed',
		'rule_types_changed'      => 'rule.changed',
		'platform_credit'         => 'platform_credit.added',
		'platform_cancel'         => 'platform_credit.cancelled',
		'batch_expired'           => 'credit.expired',
		'code_guessing_lockout'   => 'security.code_guessing',
		'code_guessing_alarm'     => 'security.code_guessing',
		'code_guessing_group_lock' => 'security.code_guessing',
		'wallet_frozen'           => 'wallet.frozen',
		'wallet_unfrozen'         => 'wallet.unfrozen',
		'cashback_rule_saved'     => 'cashback_rule.changed',
		'cashback_rule_enabled'   => 'cashback_rule.changed',
		'cashback_rule_disabled'  => 'cashback_rule.changed',
		'cashback_rule_deleted'   => 'cashback_rule.changed',
		'bonus_offer_saved'       => 'bonus_offer.changed',
		'bonus_offer_enabled'     => 'bonus_offer.changed',
		'bonus_offer_disabled'    => 'bonus_offer.changed',
		'bonus_offer_deleted'     => 'bonus_offer.changed',
	);

	/** @var int Open database transactions (WpdbStore begin/commit). */
	private static $depth = 0;
	/** @var array[] Events waiting for COMMIT: [type, data]. */
	private static $pending = array();
	/** @var int[] Users whose balance changed in the open transaction. */
	private static $users = array();
	/** @var callable|null fn(string $type, array $data): void (tests). */
	public static $emitter = null;
	/** @var callable|null fn(): bool (tests). */
	public static $enabled = null;
	/** @var callable|null fn(int $userId): array balance.changed data (set by the plugin). */
	public static $balanceFn = null;

	public static function begin(): void {
		++self::$depth;
	}

	public static function commit(): void {
		self::$depth = max( 0, self::$depth - 1 );
		if ( 0 === self::$depth ) {
			self::flush();
		}
	}

	public static function rollback(): void {
		self::$depth   = 0;
		self::$pending = array();
		self::$users   = array();
	}

	/** Raise an event: now, or at COMMIT when a transaction is open. */
	public static function raise( string $type, array $data ): void {
		if ( ! self::on() ) {
			return;
		}
		self::$pending[] = array( $type, $data );
		if ( 0 === self::$depth ) {
			self::flush();
		}
	}

	/** A history row was written: `transaction.created`, then one `balance.changed` per user at COMMIT. */
	public static function transaction( array $view ): void {
		if ( ! self::on() ) {
			return;
		}
		if ( ! empty( $view['user_id'] ) ) {
			self::$users[ (int) $view['user_id'] ] = true;
		}
		self::raise( 'transaction.created', $view );
	}

	/** An audit row was written. */
	public static function audit( array $row ): void {
		if ( ! self::on() ) {
			return;
		}
		$action = isset( $row['action'] ) ? (string) $row['action'] : '';
		$type   = isset( self::AUDIT_MAP[ $action ] ) ? self::AUDIT_MAP[ $action ] : 'audit';
		self::raise( $type, $row );
	}

	private static function flush(): void {
		$list          = self::$pending;
		$users         = array_keys( self::$users );
		self::$pending = array();
		self::$users   = array();
		foreach ( $list as $e ) {
			self::emit( $e[0], $e[1] );
		}
		foreach ( $users as $uid ) {
			if ( null === self::$balanceFn ) {
				break;
			}
			try {
				self::emit( 'balance.changed', (array) call_user_func( self::$balanceFn, (int) $uid ) );
			} catch ( \Throwable $e ) {
				self::log( 'balance event failed: ' . $e->getMessage() );
			}
		}
	}

	private static function emit( string $type, array $data ): void {
		// `event` / `event_at` never overwrite the data's own fields (a transaction has its own `type`).
		$data = $data + array( 'event' => $type, 'event_at' => gmdate( 'Y-m-d\TH:i:s\Z' ) );
		try {
			if ( null !== self::$emitter ) {
				call_user_func( self::$emitter, $type, $data );
				return;
			}
			if ( function_exists( 'do_action' ) ) {
				do_action( 'drwallet_event', $type, $data );
				do_action( 'drwallet_event_' . str_replace( '.', '_', $type ), $data );
			}
		} catch ( \Throwable $e ) {
			self::log( 'listener failed on ' . $type . ': ' . $e->getMessage() ); // A listener never breaks the wallet.
		}
	}

	/** True while the connector switch is on (events are fired). */
	public static function active(): bool {
		return self::on();
	}

	private static function on(): bool {
		if ( null !== self::$enabled ) {
			return (bool) call_user_func( self::$enabled );
		}
		return class_exists( '\DrWallet\Features' ) && function_exists( 'get_option' ) && \DrWallet\Features::enabled( 'connector' );
	}

	private static function log( string $msg ): void {
		if ( function_exists( 'error_log' ) ) {
			error_log( 'Dr Wallet connector: ' . $msg ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}
	}

	/** Tests: back to a clean state. */
	public static function reset(): void {
		self::$depth     = 0;
		self::$pending   = array();
		self::$users     = array();
		self::$emitter   = null;
		self::$enabled   = null;
		self::$balanceFn = null;
	}
}
