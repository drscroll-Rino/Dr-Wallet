<?php
/**
 * How many orders each cashback rule has paid: per customer (user meta, per site) and per day / week / month (a short
 * log per rule). Used for the rules' "per customer" and "per period" caps.
 *
 * @package DrWallet
 */

namespace DrWallet;

final class CashbackRuleUses {

	const USER_META = '_dr_wallet_cbrule_uses'; // Per site (Tables::siteKey): rule id => orders.
	const LOG       = 'dr_wallet_cbrule_log_';  // + rule id: UTC timestamps of the last 31 days.

	/** Rule ids whose cap is reached for this customer now. @param array[] $rules */
	public static function blocked( array $rules, int $userId, int $now ): array {
		$mine = self::mine( $userId );
		$out  = array();
		foreach ( $rules as $r ) {
			$id = (int) $r['id'];
			if ( (int) $r['per_customer'] > 0 && (int) ( $mine[ $id ] ?? 0 ) >= (int) $r['per_customer'] ) {
				$out[] = $id;
				continue;
			}
			if ( '' !== $r['period'] && (int) $r['period_uses'] > 0 ) {
				$w     = Codes\CodePeriod::window( $r['period'], gmdate( 'Y-m-d H:i:s', $now ), (string) wp_timezone_string(), (int) get_option( 'start_of_week', 1 ) );
				$start = strtotime( $w['start'] . ' UTC' );
				$used  = 0;
				foreach ( self::log( $id ) as $t ) {
					$used += $t >= $start ? 1 : 0;
				}
				if ( $used >= (int) $r['period_uses'] ) {
					$out[] = $id;
				}
			}
		}
		return $out;
	}

	/** The rule paid this customer's order. */
	public static function record( int $ruleId, int $userId, int $now ): void {
		$mine            = self::mine( $userId );
		$mine[ $ruleId ] = (int) ( $mine[ $ruleId ] ?? 0 ) + 1;
		update_user_meta( $userId, Tables::siteKey( self::USER_META ), $mine );
		$log   = array_values( array_filter( self::log( $ruleId ), static function ( $t ) use ( $now ) {
			return $t > $now - 32 * DAY_IN_SECONDS;
		} ) );
		$log[] = $now;
		update_option( self::LOG . $ruleId, $log, false );
	}

	/** @return array<int,int> */
	private static function mine( int $userId ): array {
		$v = get_user_meta( $userId, Tables::siteKey( self::USER_META ), true );
		return is_array( $v ) ? array_map( 'intval', $v ) : array();
	}

	/** @return int[] */
	private static function log( int $ruleId ): array {
		$v = get_option( self::LOG . $ruleId, array() );
		return is_array( $v ) ? array_map( 'intval', $v ) : array();
	}
}
