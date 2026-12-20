<?php
/**
 * Saving the cashback rules (option dr_wallet_cashback_rules) with an audit row per change. Used by the Cashback rules
 * screen and the connector.
 *
 * @package DrWallet
 */

namespace DrWallet;

final class CashbackRuleStore {

	/**
	 * Create (id 0) or replace a rule.
	 *
	 * @param array $in Fields of CashbackRules::validate().
	 * @return array{rule:?array,errors:string[]}
	 * @throws NotAuthorized
	 */
	public static function save( int $actor, array $in ): array {
		self::cap( $actor );
		$today = current_time( 'Y-m-d' );
		$had   = isset( $in['id'] ) && (int) $in['id'] > 0 ? self::get( (int) $in['id'] ) : null;
		if ( null !== $had && '' !== $had['until'] && isset( $in['until'] ) && $had['until'] === trim( (string) $in['until'] ) && strcmp( $had['until'], $today ) < 0 ) {
			$today = $had['until']; // A rule past its last day can still be edited (renamed, disabled...) without moving that day.
		}
		$res   = CashbackRules::validate( $in, $today );
		if ( ! empty( $res['errors'] ) ) {
			return array( 'rule' => null, 'errors' => $res['errors'] );
		}
		$rule  = $res['rule'];
		$rules = CashbackRules::all();
		if ( $rule['id'] > 0 ) {
			$found = false;
			foreach ( $rules as $i => $r ) {
				if ( $r['id'] === $rule['id'] ) {
					$rules[ $i ] = $rule;
					$found       = true;
				}
			}
			if ( ! $found ) {
				return array( 'rule' => null, 'errors' => array( 'Rule not found.' ) );
			}
		} else {
			if ( count( $rules ) >= CashbackRules::MAX_RULES ) {
				return array( 'rule' => null, 'errors' => array( 'Too many cashback rules.' ) );
			}
			$next       = (int) get_option( CashbackRules::OPTION . '_next', 1 );
			$max        = 0;
			foreach ( $rules as $r ) {
				$max = max( $max, (int) $r['id'] );
			}
			$rule['id'] = max( $next, $max + 1 );
			update_option( CashbackRules::OPTION . '_next', $rule['id'] + 1, false );
			$rules[] = $rule;
		}
		update_option( CashbackRules::OPTION, array_values( $rules ), false );
		self::audit( $actor, 'cashback_rule_saved', $rule );
		return array( 'rule' => $rule, 'errors' => array() );
	}

	/** @throws NotAuthorized */
	public static function setEnabled( int $actor, int $id, bool $on ): ?array {
		self::cap( $actor );
		$rules = CashbackRules::all();
		foreach ( $rules as $i => $r ) {
			if ( $r['id'] === $id ) {
				$rules[ $i ]['enabled'] = $on;
				update_option( CashbackRules::OPTION, array_values( $rules ), false );
				self::audit( $actor, $on ? 'cashback_rule_enabled' : 'cashback_rule_disabled', $rules[ $i ] );
				return $rules[ $i ];
			}
		}
		return null;
	}

	/** @throws NotAuthorized */
	public static function delete( int $actor, int $id ): bool {
		self::cap( $actor );
		$rules = CashbackRules::all();
		foreach ( $rules as $i => $r ) {
			if ( $r['id'] === $id ) {
				unset( $rules[ $i ] );
				update_option( CashbackRules::OPTION, array_values( $rules ), false );
				self::audit( $actor, 'cashback_rule_deleted', $r );
				return true;
			}
		}
		return false;
	}

	public static function get( int $id ): ?array {
		foreach ( CashbackRules::all() as $r ) {
			if ( $r['id'] === $id ) {
				return $r;
			}
		}
		return null;
	}

	private static function cap( int $actor ): void {
		if ( $actor <= 0 || ! user_can( $actor, 'manage_woocommerce' ) ) {
			throw new NotAuthorized( 'Missing capability: manage_woocommerce' );
		}
	}

	private static function audit( int $actor, string $action, array $rule ): void {
		try {
			Plugin::ledger()->atomicOp(
				'cashback_rule:' . $action . ':' . (int) $rule['id'] . ':' . bin2hex( random_bytes( 6 ) ),
				'cashback_rule_admin',
				array( $actor ),
				static function () use ( $actor, $action, $rule ) {
					Plugin::ledger()->auditWithin( $actor, $action, null, array( 'rule_id' => (int) $rule['id'], 'name' => $rule['name'], 'rule' => $rule ) );
					return array( 'id' => (int) $rule['id'] );
				}
			);
		} catch ( \Throwable $e ) {
			error_log( 'Dr Wallet: cashback rule audit failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}
	}
}
