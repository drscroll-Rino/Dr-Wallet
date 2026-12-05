<?php
/**
 * Feature toggles stored in option `dr_wallet_features` (array of booleans).
 *
 * @package DrWallet
 */

namespace DrWallet;

final class Features {

	const OPTION = 'dr_wallet_features';

	/**
	 * Defaults. Customer top-up is locked by default; the rest follow the "safe" rule:
	 * on only where nothing new is exposed to customers (payment/refund/expiry),
	 * off where money can leave or be created (cashback, transfers, withdrawals).
	 *
	 * @return array<string,bool>
	 */
	public static function defaults(): array {
		return array(
			'topup'          => false,
			'wallet_payment' => true,
			'cashback'       => false,
			'refunds'        => true,
			'transfers'      => false,
			'withdrawals'    => false,
			'expiry'         => true,
			'expiry_notice'  => true,
			'discount_rules' => true,
			'actions'        => true,  // Master switch for automated credits and sell content; each action still has its own switch (default off).
			'api'            => false, // Application API (dr-wallet/v1): opt-in; every route answers 503 while off.
		);
	}

	/**
	 * Pure resolver (unit-tested).
	 *
	 * @param mixed  $stored Raw option value.
	 * @param string $key    Feature key.
	 */
	public static function resolve( $stored, string $key ): bool {
		$defaults = self::defaults();
		if ( ! array_key_exists( $key, $defaults ) ) {
			return false;
		}
		if ( is_array( $stored ) && array_key_exists( $key, $stored ) ) {
			return filter_var( $stored[ $key ], FILTER_VALIDATE_BOOLEAN );
		}
		return $defaults[ $key ];
	}

	public static function enabled( string $key ): bool {
		return self::resolve( get_option( self::OPTION, array() ), $key );
	}

	/** @return array<string,bool> */
	public static function all(): array {
		$stored = get_option( self::OPTION, array() );
		$out    = array();
		foreach ( array_keys( self::defaults() ) as $k ) {
			$out[ $k ] = self::resolve( $stored, $k );
		}
		return $out;
	}
}
