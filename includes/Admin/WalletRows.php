<?php
/**
 * Pure formatting of the Wallets tab rows and the sort whitelist.
 *
 * @package DrWallet
 */

namespace DrWallet\Admin;

use DrWallet\Currency;
use DrWallet\Money;

final class WalletRows {

	const PER_PAGE = 50;

	/** @return array{column:string,dir:string,key:string} Whitelisted ORDER BY (never raw user input in SQL). */
	public static function sort( string $raw, array $codes = Currency::DEFAULT_LIST ): array {
		$map = array();
		foreach ( $codes as $code ) {
			$lc = strtolower( (string) $code );
			if ( 1 !== preg_match( '/^[a-z]{3}$/D', $lc ) ) {
				continue;
			}
			$map[ $lc . '_asc' ]  = array( $lc . '_balance', 'ASC' );
			$map[ $lc . '_desc' ] = array( $lc . '_balance', 'DESC' );
		}
		if ( ! isset( $map[ $raw ] ) ) {
			return array( 'column' => 'u.ID', 'dir' => 'ASC', 'key' => '' );
		}
		return array( 'column' => $map[ $raw ][0], 'dir' => $map[ $raw ][1], 'key' => $raw );
	}

	private static function dec( $v ): string {
		try {
			return Money::fromNumeric( is_scalar( $v ) ? (string) $v : '0' )->toDecimalString( 2 );
		} catch ( \InvalidArgumentException $e ) {
			return '0.00';
		}
	}

	/**
	 * @param array $row user_id, user_login, user_email, usd_balance, egp_balance, deposits_usd, deposits_egp, spent_usd, spent_egp.
	 * @return array{id:int,username:string,email:string,usd_balance:string,egp_balance:string,deposits_usd:string,deposits_egp:string,spent_usd:string,spent_egp:string,active:bool}
	 *         Amounts as 2-decimal strings (unreadable = 0.00). active = the wallet holds a spendable balance in some currency.
	 */
	public static function format( array $row, array $codes = Currency::DEFAULT_LIST ): array {
		$usd      = self::dec( isset( $row['usd_balance'] ) ? $row['usd_balance'] : '0' );
		$egp      = self::dec( isset( $row['egp_balance'] ) ? $row['egp_balance'] : '0' );
		$balances = array();
		$deposits = array();
		$spent    = array();
		$active   = false;
		foreach ( $codes as $code ) {
			$lc                = strtolower( (string) $code );
			$balances[ $code ] = self::dec( isset( $row[ $lc . '_balance' ] ) ? $row[ $lc . '_balance' ] : '0' );
			$deposits[ $code ] = self::dec( isset( $row[ 'deposits_' . $lc ] ) ? $row[ 'deposits_' . $lc ] : '0' );
			$spent[ $code ]    = self::dec( isset( $row[ 'spent_' . $lc ] ) ? $row[ 'spent_' . $lc ] : '0' );
			$active            = $active || '0.00' !== $balances[ $code ];
		}
		return array(
			'balances'     => $balances, // Per wallet currency (any list); the USD/EGP keys below are kept for older readers.
			'deposits'     => $deposits,
			'spent'        => $spent,
			'id'           => isset( $row['user_id'] ) ? (int) $row['user_id'] : 0,
			'username'     => isset( $row['user_login'] ) && is_scalar( $row['user_login'] ) ? (string) $row['user_login'] : '',
			'email'        => isset( $row['user_email'] ) && is_scalar( $row['user_email'] ) ? (string) $row['user_email'] : '',
			'usd_balance'  => $usd,
			'egp_balance'  => $egp,
			'deposits_usd' => self::dec( isset( $row['deposits_usd'] ) ? $row['deposits_usd'] : '0' ),
			'deposits_egp' => self::dec( isset( $row['deposits_egp'] ) ? $row['deposits_egp'] : '0' ),
			'spent_usd'    => self::dec( isset( $row['spent_usd'] ) ? $row['spent_usd'] : '0' ),
			'spent_egp'    => self::dec( isset( $row['spent_egp'] ) ? $row['spent_egp'] : '0' ),
			'active'       => $active,
		);
	}
}
