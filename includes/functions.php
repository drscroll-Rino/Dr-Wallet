<?php
/**
 * Public functions for a connector plugin on the same site (no HTTP: call them directly).
 * Each one returns an array and never throws: {ok:true, ...} or {ok:false, error:<code>, message:<English>}.
 * They answer `feature_disabled` until "Platform cashback" is turned on in Dr Wallet > Settings > Features.
 * Check `defined( 'DRWALLET_VERSION' )` or `function_exists( 'drwallet_credit' )` first.
 *
 * @package DrWallet
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'DRWALLET_VERSION' ) ) {
	define( 'DRWALLET_VERSION', DR_WALLET_VERSION );
}

if ( ! function_exists( 'drwallet_credit' ) ) {
	/**
	 * Add cashback once per reference. A repeat with the same ref returns the first credit with duplicate = true.
	 *
	 * @param array $args user, amount, currency, expires_at, ref, source, note, notify. See DrWallet\PlatformCredits::credit().
	 */
	function drwallet_credit( array $args ): array {
		return \DrWallet\Plugin::platform()->credit( $args );
	}
}

if ( ! function_exists( 'drwallet_credit_cancel' ) ) {
	/**
	 * Cancel the cashback of a reference: removes only the unspent part; reports removed and spent.
	 *
	 * @param string|int $ref Reference given to drwallet_credit().
	 */
	function drwallet_credit_cancel( $ref ): array {
		return \DrWallet\Plugin::platform()->cancel( $ref );
	}
}

if ( ! function_exists( 'drwallet_credits' ) ) {
	/**
	 * Open cashback credits of a customer: id, ref, amount, remaining, expires_at (soonest expiry first).
	 *
	 * @param int|string $user User id, or the billing email / phone of the customer.
	 */
	function drwallet_credits( $user ): array {
		return \DrWallet\Plugin::platform()->credits( $user );
	}
}

if ( ! function_exists( 'drwallet_get_balance' ) ) {
	/**
	 * Whole balance and its cashback part (base currency at the top, every wallet currency in `balances`).
	 *
	 * @param int|string $user User id, or the billing email / phone of the customer.
	 */
	function drwallet_get_balance( $user ): array {
		return \DrWallet\Plugin::platform()->balance( $user );
	}
}
