<?php
/**
 * Table names. Our own tables use the `dr_wallet_` prefix; the legacy wallet tables
 * are only ever read / inserted into, never altered.
 *
 * @package DrWallet
 */

namespace DrWallet;

final class Tables {

	private static function prefix(): string {
		global $wpdb;
		return $wpdb->prefix;
	}

	public static function batches(): string {
		return self::prefix() . 'dr_wallet_batches';
	}

	public static function usages(): string {
		return self::prefix() . 'dr_wallet_batch_usages';
	}

	public static function operations(): string {
		return self::prefix() . 'dr_wallet_operations';
	}

	public static function withdrawals(): string {
		return self::prefix() . 'dr_wallet_withdrawals';
	}

	public static function audit(): string {
		return self::prefix() . 'dr_wallet_audit_log';
	}

	public static function codes(): string {
		return self::prefix() . 'dr_wallet_codes';
	}

	public static function code_usages(): string {
		return self::prefix() . 'dr_wallet_code_usages';
	}

	public static function rules(): string {
		return self::prefix() . 'dr_wallet_rules';
	}

	public static function api_keys(): string {
		return self::prefix() . 'dr_wallet_api_keys';
	}

	public static function unlocks(): string {
		return self::prefix() . 'dr_wallet_unlocks';
	}

	/** Legacy wallet ledger table (shared). The legacy wallet creates it with base_prefix (network-wide, hence blog_id). */
	public static function legacy_transactions(): string {
		global $wpdb;
		return $wpdb->base_prefix . 'woo_wallet_transactions';
	}
}
