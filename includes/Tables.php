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

	/**
	 * User meta key for data that belongs to ONE site (user meta is shared by the whole network on a multisite).
	 * Unchanged on a single site and on the main site, so existing data keeps its key.
	 */
	public static function siteKey( string $key ): string {
		$sub = function_exists( 'is_multisite' ) && is_multisite() && ! is_main_site();
		return self::siteKeyFor( $key, $sub, $sub ? (int) get_current_blog_id() : 0 );
	}

	/** Pure part of siteKey(): a sub-site of a network gets its own suffix. */
	public static function siteKeyFor( string $key, bool $subSite, int $blogId ): string {
		return ( $subSite && $blogId > 0 ) ? $key . '_site' . $blogId : $key;
	}

	/**
	 * Every table this plugin owns, for a given table prefix (never the legacy wallet tables).
	 *
	 * @return string[]
	 */
	public static function ownTables( string $prefix ): array {
		$out = array();
		foreach ( array( 'dr_wallet_batches', 'dr_wallet_batch_usages', 'dr_wallet_operations', 'dr_wallet_withdrawals', 'dr_wallet_audit_log', 'dr_wallet_codes', 'dr_wallet_code_usages', 'dr_wallet_rules', 'dr_wallet_api_keys', 'dr_wallet_unlocks' ) as $t ) {
			$out[] = $prefix . $t;
		}
		return $out;
	}

	/**
	 * Multisite: the legacy ledger table is shared by the whole network (base_prefix) and tells sites apart by `blog_id`.
	 * Returns " AND blog_id = N" for the current site when that column exists on a multisite, '' otherwise.
	 *
	 * @param string[] $cols Columns of the legacy table.
	 */
	public static function blogClause( array $cols, bool $multisite, int $blogId ): string {
		return ( $multisite && $blogId > 0 && in_array( 'blog_id', $cols, true ) ) ? ' AND blog_id = ' . (int) $blogId : '';
	}

	/** blogClause() for this request. @param string[] $cols Columns of the legacy table. */
	public static function legacyBlogClause( array $cols ): string {
		return self::blogClause( $cols, function_exists( 'is_multisite' ) && is_multisite(), function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0 );
	}

	/** Legacy wallet ledger table (shared). The legacy wallet creates it with base_prefix (network-wide, hence blog_id). */
	public static function legacy_transactions(): string {
		global $wpdb;
		return $wpdb->base_prefix . 'woo_wallet_transactions';
	}
}
