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

/* ---------------------------------------------------------------------- */
/* Connector (Social): everything else. Behind the `connector` switch.     */
/* Contract: docs/connector.md. Writes need "Read and control", a service  */
/* user who can manage WooCommerce and actor = {platform, id, name}.       */
/* ---------------------------------------------------------------------- */

if ( ! function_exists( 'drwallet_connector_status' ) ) {
	/** Health and contract info: version, connector on/off, mode (read|control|off), can_write, features, currencies, time zone, type codes. Works while the connector is off. */
	function drwallet_connector_status(): array {
		return \DrWallet\Plugin::connector()->status();
	}
}

if ( ! function_exists( 'drwallet_wallet' ) ) {
	/** One customer's wallet: balances per currency (balance, cashback, withdrawable), credits in spending order, withdrawals. */
	function drwallet_wallet( $user ): array {
		return \DrWallet\Plugin::connector()->wallet( $user );
	}
}

if ( ! function_exists( 'drwallet_wallets' ) ) {
	/** The Wallets screen list with its filters and sort (page by page). */
	function drwallet_wallets( array $args = array() ): array {
		return \DrWallet\Plugin::connector()->wallets( $args );
	}
}

if ( ! function_exists( 'drwallet_transactions' ) ) {
	/** History newest first by cursor: one customer (user) or all customers. */
	function drwallet_transactions( array $args = array() ): array {
		return \DrWallet\Plugin::connector()->transactions( $args );
	}
}

if ( ! function_exists( 'drwallet_totals' ) ) {
	/** Figures for the wallet page: balances, wallets with a balance, open cashback, expiring in 30 days, today, pending withdrawals. */
	function drwallet_totals(): array {
		return \DrWallet\Plugin::connector()->totals();
	}
}

if ( ! function_exists( 'drwallet_adjust' ) ) {
	/** Credit or debit by hand, once per ref (write). */
	function drwallet_adjust( array $args ): array {
		return \DrWallet\Plugin::connector()->adjust( $args );
	}
}

if ( ! function_exists( 'drwallet_codes' ) ) {
	/** Codes list (search, type, status, page). */
	function drwallet_codes( array $args = array() ): array {
		return \DrWallet\Plugin::connector()->codes( $args );
	}
}

if ( ! function_exists( 'drwallet_code' ) ) {
	/** One code with its uses. */
	function drwallet_code( $id ): array {
		return \DrWallet\Plugin::connector()->code( $id );
	}
}

if ( ! function_exists( 'drwallet_code_create' ) ) {
	/** Create codes; the plaintext codes are in this answer only (write). */
	function drwallet_code_create( array $args ): array {
		return \DrWallet\Plugin::connector()->codeCreate( $args );
	}
}

if ( ! function_exists( 'drwallet_code_update' ) ) {
	/** Edit a code: name, valid_until, max_uses, value (write). */
	function drwallet_code_update( array $args ): array {
		return \DrWallet\Plugin::connector()->codeUpdate( $args );
	}
}

if ( ! function_exists( 'drwallet_code_status' ) ) {
	/** Enable or disable a code (write). */
	function drwallet_code_status( array $args ): array {
		return \DrWallet\Plugin::connector()->codeStatus( $args );
	}
}

if ( ! function_exists( 'drwallet_withdrawals' ) ) {
	/** Withdrawal requests (status, page). */
	function drwallet_withdrawals( array $args = array() ): array {
		return \DrWallet\Plugin::connector()->withdrawals( $args );
	}
}

if ( ! function_exists( 'drwallet_withdrawal_decide' ) ) {
	/** Approve or reject a withdrawal (write). */
	function drwallet_withdrawal_decide( array $args ): array {
		return \DrWallet\Plugin::connector()->withdrawalDecide( $args );
	}
}

if ( ! function_exists( 'drwallet_withdrawal_request' ) ) {
	/** Ask for a withdrawal for a customer, once per ref (write). */
	function drwallet_withdrawal_request( array $args ): array {
		return \DrWallet\Plugin::connector()->withdrawalRequest( $args );
	}
}

if ( ! function_exists( 'drwallet_redeem_code' ) ) {
	/** Redeem a code for a customer (write). */
	function drwallet_redeem_code( array $args ): array {
		return \DrWallet\Plugin::connector()->redeem( $args );
	}
}

if ( ! function_exists( 'drwallet_order_gift' ) ) {
	/** Gift state and ownership history of one order. */
	function drwallet_order_gift( $order_id ): array {
		return \DrWallet\Plugin::connector()->orderGift( $order_id );
	}
}

if ( ! function_exists( 'drwallet_order_gifts' ) ) {
	/** A customer's completed orders that can be sent as a gift, or hold an unused gift code. */
	function drwallet_order_gifts( $user ): array {
		return \DrWallet\Plugin::connector()->orderGifts( $user );
	}
}

if ( ! function_exists( 'drwallet_order_gift_send' ) ) {
	/** Make the one-time gift code of a customer's completed order (write). */
	function drwallet_order_gift_send( array $args ): array {
		return \DrWallet\Plugin::connector()->orderGiftSend( $args );
	}
}

if ( ! function_exists( 'drwallet_order_gift_disable' ) ) {
	/** Disable an unused order gift code (write). */
	function drwallet_order_gift_disable( array $args ): array {
		return \DrWallet\Plugin::connector()->orderGiftDisable( $args );
	}
}

if ( ! function_exists( 'drwallet_order_gift_no_wait' ) ) {
	/** Exempt one order from the gift waiting period, or apply it again (write). */
	function drwallet_order_gift_no_wait( array $args ): array {
		return \DrWallet\Plugin::connector()->orderGiftNoWait( $args );
	}
}

if ( ! function_exists( 'drwallet_settings' ) ) {
	/** Every setting and switch. */
	function drwallet_settings(): array {
		return \DrWallet\Plugin::connector()->settings();
	}
}

if ( ! function_exists( 'drwallet_settings_update' ) ) {
	/** Change settings, validated like the Settings screen (write). */
	function drwallet_settings_update( array $args ): array {
		return \DrWallet\Plugin::connector()->settingsUpdate( $args );
	}
}

if ( ! function_exists( 'drwallet_rules' ) ) {
	/** Discount rules. */
	function drwallet_rules( array $args = array() ): array {
		return \DrWallet\Plugin::connector()->rules( $args );
	}
}

if ( ! function_exists( 'drwallet_rule' ) ) {
	/** One discount rule. */
	function drwallet_rule( $id ): array {
		return \DrWallet\Plugin::connector()->rule( $id );
	}
}

if ( ! function_exists( 'drwallet_rule_save' ) ) {
	/** Create or replace a discount rule (write). */
	function drwallet_rule_save( array $args ): array {
		return \DrWallet\Plugin::connector()->ruleSave( $args );
	}
}

if ( ! function_exists( 'drwallet_rule_status' ) ) {
	/** Enable or disable a discount rule (write). */
	function drwallet_rule_status( array $args ): array {
		return \DrWallet\Plugin::connector()->ruleStatus( $args );
	}
}

if ( ! function_exists( 'drwallet_rule_delete' ) ) {
	/** Delete a discount rule (write). */
	function drwallet_rule_delete( array $args ): array {
		return \DrWallet\Plugin::connector()->ruleDelete( $args );
	}
}

if ( ! function_exists( 'drwallet_audit' ) ) {
	/** Audit log newest first by cursor (action, user). */
	function drwallet_audit( array $args = array() ): array {
		return \DrWallet\Plugin::connector()->audit( $args );
	}
}

if ( ! function_exists( 'drwallet_cashback_rules' ) ) {
	/** Cashback rules for products / categories, and the general cashback settings. */
	function drwallet_cashback_rules(): array {
		return \DrWallet\Plugin::connector()->cashbackRules();
	}
}

if ( ! function_exists( 'drwallet_cashback_rule_save' ) ) {
	/** Create or replace a cashback rule (write). */
	function drwallet_cashback_rule_save( array $args ): array {
		return \DrWallet\Plugin::connector()->cashbackRuleSave( $args );
	}
}

if ( ! function_exists( 'drwallet_cashback_rule_status' ) ) {
	/** Enable or disable a cashback rule (write). */
	function drwallet_cashback_rule_status( array $args ): array {
		return \DrWallet\Plugin::connector()->cashbackRuleStatus( $args );
	}
}

if ( ! function_exists( 'drwallet_cashback_rule_delete' ) ) {
	/** Delete a cashback rule (write). */
	function drwallet_cashback_rule_delete( array $args ): array {
		return \DrWallet\Plugin::connector()->cashbackRuleDelete( $args );
	}
}

if ( ! function_exists( 'drwallet_bonus_offers' ) ) {
	/** Bonus game offers (buy a game, get a free game). */
	function drwallet_bonus_offers(): array {
		return \DrWallet\Plugin::connector()->bonusOffers();
	}
}

if ( ! function_exists( 'drwallet_bonus_offer_save' ) ) {
	/** Create or replace a bonus game offer (write). */
	function drwallet_bonus_offer_save( array $args ): array {
		return \DrWallet\Plugin::connector()->bonusOfferSave( $args );
	}
}

if ( ! function_exists( 'drwallet_bonus_offer_status' ) ) {
	/** Enable or disable a bonus game offer (write). */
	function drwallet_bonus_offer_status( array $args ): array {
		return \DrWallet\Plugin::connector()->bonusOfferStatus( $args );
	}
}

if ( ! function_exists( 'drwallet_bonus_offer_delete' ) ) {
	/** Delete a bonus game offer (write). */
	function drwallet_bonus_offer_delete( array $args ): array {
		return \DrWallet\Plugin::connector()->bonusOfferDelete( $args );
	}
}

if ( ! function_exists( 'drwallet_frozen_wallets' ) ) {
	/** Frozen wallets waiting for a review. */
	function drwallet_frozen_wallets(): array {
		return \DrWallet\Plugin::connector()->frozenWallets();
	}
}

if ( ! function_exists( 'drwallet_wallet_freeze' ) ) {
	/** Freeze a customer's wallet (write). */
	function drwallet_wallet_freeze( array $args ): array {
		return \DrWallet\Plugin::connector()->walletFreeze( $args );
	}
}

if ( ! function_exists( 'drwallet_wallet_unfreeze' ) ) {
	/** Unfreeze a wallet after a review; note required (write). */
	function drwallet_wallet_unfreeze( array $args ): array {
		return \DrWallet\Plugin::connector()->walletUnfreeze( $args );
	}
}
