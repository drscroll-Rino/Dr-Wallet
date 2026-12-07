<?php
/**
 * Shape of `GET /me/balance`. Pure: takes the user's CURRENT batches (BatchStore::activeBatches).
 *
 * @package DrWallet
 */

namespace DrWallet\Api;

use DrWallet\Currency;
use DrWallet\Money;
use DrWallet\Scope;

final class BalanceView {

	/**
	 * @param array[] $batches Active, non-expired batches of the user (any currency).
	 * @param string  $nowUtc  'Y-m-d H:i:s' UTC.
	 */
	public static function build( int $userId, array $batches, string $nowUtc ): array {
		$cur = array();
		foreach ( Currency::all() as $c ) {
			$cur[ $c ] = array( 'sum' => Money::zero(), 'batches' => array() );
		}
		foreach ( $batches as $b ) {
			$c = (string) $b['currency'];
			if ( ! isset( $cur[ $c ] ) ) {
				continue;
			}
			$rem = Money::fromDecimalString( (string) $b['remaining'] );
			if ( ! $rem->isPositive() ) {
				continue;
			}
			// Defence in depth: the store already filters, but a stale row must never be reported as spendable.
			if ( 'active' !== ( isset( $b['status'] ) ? $b['status'] : 'active' ) || ( ! empty( $b['expires_at'] ) && strcmp( (string) $b['expires_at'], $nowUtc ) <= 0 ) ) {
				continue;
			}
			$cur[ $c ]['sum']       = $cur[ $c ]['sum']->add( $rem );
			$cur[ $c ]['batches'][] = array(
				'id'            => (int) $b['id'],
				'remaining'     => $rem->toDecimalString( 8 ),
				'display'       => $rem->toDecimalString( 2 ),
				'currency'      => $c,
				'expires_at'    => self::iso( isset( $b['expires_at'] ) ? $b['expires_at'] : null ),
				'scope_summary' => self::scopeSummary( isset( $b['scope'] ) ? $b['scope'] : null ),
				'source'        => (string) $b['source'],
			);
		}
		$out = array();
		foreach ( $cur as $c => $v ) {
			$out[ $c ] = array(
				'total'   => $v['sum']->toDecimalString( 8 ),
				'display' => $v['sum']->toDecimalString( 2 ),
				'batches' => $v['batches'],
			);
		}
		return array(
			'user_id'    => $userId,
			'currencies' => $out,
			'as_of'      => self::iso( $nowUtc ),
		);
	}

	/** Counts only: never the product or category lists. */
	public static function scopeSummary( $scope ): array {
		$s = Scope::decode( $scope );
		if ( null === $s ) {
			return array( 'limited' => false, 'products' => 0, 'categories' => 0 );
		}
		// A product restricted to some of its variations counts once, like a whole product.
		return array( 'limited' => true, 'products' => count( $s['products'] ) + ( isset( $s['variations'] ) ? count( $s['variations'] ) : 0 ), 'categories' => count( $s['categories'] ) );
	}

	/** 'Y-m-d H:i:s' UTC -> ISO 8601 `Y-m-dTH:i:sZ`; null stays null. */
	public static function iso( $utc ): ?string {
		if ( null === $utc || '' === $utc ) {
			return null;
		}
		return str_replace( ' ', 'T', (string) $utc ) . 'Z';
	}
}
