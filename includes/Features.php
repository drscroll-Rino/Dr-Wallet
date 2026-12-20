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
			'wallet_page'    => true,  // My Account > My wallet: balances, expiry, transactions, withdrawal requests (form also needs the withdrawal gate). On by default (owner's choice).
			'account_design' => true,
			'admin_lang_switch' => true, // Arabic / English links on the Dr Wallet screens (owner's choice: on by default).  // Designed My wallet and Redeem a code pages (off: the plain tables and form). On by default (owner's choice).
			'expiry'         => true,
			'expiry_notice'  => true,
			'discount_rules' => true,
			'actions'        => true,  // Master switch for automated credits and sell content; each action still has its own switch (default off).
			'api'            => false, // Application API (dr-wallet/v1): opt-in; every route answers 503 while off.
			'codes'                => true,  // Whole Codes system (redeem endpoint, cart discount codes, wallet-credit codes, gift cards).
			'codes_gift_cards'     => true,  // Gift card -> game order path only (needs `codes`).
			'buy_as_gift'          => false, // Game product option: buy as a gift, code shown or sent to a registered customer (needs `codes_gift_cards`).
			'no_refund_consent'    => false, // Gift / code carts need a "no refund once paid" consent before payment (product option for codes).
			'gift_email_only'      => false, // Gifts are sent by email only, with a warning and a required confirmation (needs `buy_as_gift`).
			'order_gift'           => false, // A completed order (chosen products / categories) can be sent to another account with a one-time code.
			'code_guard'           => false, // Stronger protection against guessing codes: long locks, IPv6 /64, site-wide alarm (and optional pause).
			'code_period_limit'    => false, // Codes made in the dashboard can allow N uses a day / week / month, then work again next period.
			'code_used_notice'     => false, // Redeem Code says "already redeemed" for a used code (and an order gift code) instead of "Invalid code".
			'bonus_games'          => false, // Buy a game, get a free game in the same order: fixed, chosen, random, or random close in price (Bonus games tab).
			'cashback_rules'       => false, // Cashback for chosen products / categories (best rule per line; the general cashback pays on the rest).
			'code_cashback'        => false, // A discount code can also give cashback on its order (amount or %, cap, days from the order, last day).
			'connector'            => false, // Connector plugin on this site (Social): the drwallet_* functions beyond cashback, and drwallet_event actions.
			'codes_customers'      => false, // Codes for chosen customers: one code shared by a list, or a separate code for each (Create codes).
			'gift_order_upfront'   => false, // Gift codes ("Show me the code" / by email) get their game order at payment, hidden from accounts until redeemed (needs `buy_as_gift`).
			'gift_pay_later'       => false, // Gift orders may wait for payment: kept pending with the gift details, issued once an admin confirms (needs `buy_as_gift`).
			'codes_wallet_credit'  => true,  // Wallet-credit codes only (needs `codes`).
			'codes_cart_discount'  => true,  // Cart-discount codes only (needs `codes`).
			'partial_payment'      => true,  // "Use my wallet balance" toggle + wallet fee at checkout (needs `wallet_payment`).
			'topup_gateway_charge' => false, // Gateway charge fee line on top-up orders.
			'topup_coupons'        => false, // Policy: allow coupons / codes on top-up carts (off = refused).
			'gateway_autodetect'   => false, // Scan this site's payment gateways and classify them (online / manual confirmation / cash on delivery).
			'topup_gateways_auto'  => false, // Offer every enabled online gateway for top-up automatically (needs `gateway_autodetect`).
			'settings_transfer'    => false, // Settings export / import (Settings tab card).
			'custom_currencies'    => false, // The site chooses its wallet currencies and their rates (off: USD and EGP, as before).
			'platform_cashback'    => false, // Connector functions drwallet_credit() / _credit_cancel() / _credits() / _get_balance(): cashback sent by an outside platform.
			'cashback_purchase_only' => false, // The plugin's own order cashback can only pay for purchases (platform cashback always can only).
			'wallets_filters'      => false, // Wallets tab: filters, sorting on every column, page size, registered / last activity columns.
			'sell_content'         => true,  // [dr-wallet-sell-content] shortcode and unlock endpoint (also needs `actions` and the sell action switch).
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
