<?php
/**
 * Saving the bonus game offers (option dr_wallet_bonus_offers) with an audit row per change. Used by the Bonus games
 * screen and the connector.
 *
 * @package DrWallet
 */

namespace DrWallet;

final class BonusOfferStore {

	/**
	 * Create (id 0) or replace a rule.
	 *
	 * @param array $in Fields of BonusOffers::validate().
	 * @return array{offer:?array,errors:string[]}
	 * @throws NotAuthorized
	 */
	public static function save( int $actor, array $in ): array {
		self::cap( $actor );
		$today = current_time( 'Y-m-d' );
		$res   = BonusOffers::validate( $in, $today );
		if ( ! empty( $res['errors'] ) ) {
			return array( 'offer' => null, 'errors' => $res['errors'] );
		}
		$rule  = $res['offer'];
		if ( 'fixed' === $rule['mode'] && function_exists( 'wc_get_product' ) ) {
			$p = wc_get_product( (int) ( $rule['gift_products'][0] ?? 0 ) );
			if ( $p && $p->is_type( 'variable' ) ) {
				return array( 'offer' => null, 'errors' => array( 'The fixed free game must be a game or one variation, not a variable game.' ) );
			}
		}
		$rules = BonusOffers::all();
		if ( $rule['id'] > 0 ) {
			$found = false;
			foreach ( $rules as $i => $r ) {
				if ( $r['id'] === $rule['id'] ) {
					$rules[ $i ] = $rule;
					$found       = true;
				}
			}
			if ( ! $found ) {
				return array( 'offer' => null, 'errors' => array( 'Offer not found.' ) );
			}
		} else {
			if ( count( $rules ) >= BonusOffers::MAX_OFFERS ) {
				return array( 'offer' => null, 'errors' => array( 'Too many offers.' ) );
			}
			$next       = (int) get_option( BonusOffers::OPTION . '_next', 1 );
			$max        = 0;
			foreach ( $rules as $r ) {
				$max = max( $max, (int) $r['id'] );
			}
			$rule['id'] = max( $next, $max + 1 );
			update_option( BonusOffers::OPTION . '_next', $rule['id'] + 1, false );
			$rules[] = $rule;
		}
		update_option( BonusOffers::OPTION, array_values( $rules ), false );
		BonusGames::flush();
		self::audit( $actor, 'bonus_offer_saved', $rule );
		return array( 'offer' => $rule, 'errors' => array() );
	}

	/** @throws NotAuthorized */
	public static function setEnabled( int $actor, int $id, bool $on ): ?array {
		self::cap( $actor );
		$rules = BonusOffers::all();
		foreach ( $rules as $i => $r ) {
			if ( $r['id'] === $id ) {
				$rules[ $i ]['enabled'] = $on;
				update_option( BonusOffers::OPTION, array_values( $rules ), false );
		BonusGames::flush();
				self::audit( $actor, $on ? 'bonus_offer_enabled' : 'bonus_offer_disabled', $rules[ $i ] );
				return $rules[ $i ];
			}
		}
		return null;
	}

	/** @throws NotAuthorized */
	public static function delete( int $actor, int $id ): bool {
		self::cap( $actor );
		$rules = BonusOffers::all();
		foreach ( $rules as $i => $r ) {
			if ( $r['id'] === $id ) {
				unset( $rules[ $i ] );
				update_option( BonusOffers::OPTION, array_values( $rules ), false );
		BonusGames::flush();
				self::audit( $actor, 'bonus_offer_deleted', $r );
				return true;
			}
		}
		return false;
	}

	public static function get( int $id ): ?array {
		foreach ( BonusOffers::all() as $r ) {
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
				'bonus_offer:' . $action . ':' . (int) $rule['id'] . ':' . bin2hex( random_bytes( 6 ) ),
				'bonus_offer_admin',
				array( $actor ),
				static function () use ( $actor, $action, $rule ) {
					Plugin::ledger()->auditWithin( $actor, $action, null, array( 'offer_id' => (int) $rule['id'], 'name' => $rule['name'], 'offer' => $rule ) );
					return array( 'id' => (int) $rule['id'] );
				}
			);
		} catch ( \Throwable $e ) {
			error_log( 'Dr Wallet: bonus offer audit failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}
	}
}
