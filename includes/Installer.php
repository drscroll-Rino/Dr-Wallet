<?php
/**
 * Activation / deactivation / schema. Creates OUR tables only (never touches
 * the legacy wallet tables).
 *
 * @package DrWallet
 */

namespace DrWallet;

final class Installer {

	const DB_VERSION        = '8';
	const DB_VERSION_OPTION = 'dr_wallet_db_version';

	/** Sites handled at once on network activation; the rest install themselves on their first page load. */
	const NETWORK_BATCH = 200;

	/**
	 * Activation. Network-wide on a multisite: every site gets its own tables, options and cron (up to NETWORK_BATCH
	 * sites now; any other site self-heals through maybe_upgrade() the first time it loads).
	 *
	 * @param bool $networkWide Passed by WordPress.
	 */
	public static function activate( $networkWide = false ): void {
		self::forEachSite( (bool) $networkWide, array( __CLASS__, 'install_site' ) );
	}

	/** @param bool $networkWide Passed by WordPress. */
	public static function deactivate( $networkWide = false ): void {
		self::forEachSite( (bool) $networkWide, array( __CLASS__, 'clear_site' ) );
	}

	/** Tables, default options and cron for the current site. */
	public static function install_site(): void {
		self::create_tables();
		foreach ( Settings::defaults() as $name => $value ) {
			add_option( $name, $value ); // No-op when the option already exists.
		}
		if ( ! wp_next_scheduled( Expiry::HOOK ) ) {
			wp_schedule_event( time() + 300, 'hourly', Expiry::HOOK );
		}
	}

	public static function clear_site(): void {
		wp_clear_scheduled_hook( Expiry::HOOK );
		wp_clear_scheduled_hook( Plugin::MIGRATION_HOOK );
	}

	/**
	 * `wp_initialize_site`: a site added to the network while the plugin is network-active gets installed at once.
	 *
	 * @param \WP_Site|object $site New site.
	 */
	public static function new_site( $site ): void {
		if ( ! is_object( $site ) || empty( $site->blog_id ) || ! function_exists( 'is_plugin_active_for_network' ) ) {
			return;
		}
		if ( ! is_plugin_active_for_network( plugin_basename( DR_WALLET_FILE ) ) ) {
			return;
		}
		switch_to_blog( (int) $site->blog_id );
		try {
			self::install_site();
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * `wpmu_drop_tables`: a deleted site takes its wallet tables with it (WordPress only drops its own tables).
	 *
	 * @param string[] $tables Tables WordPress will drop for the site being deleted.
	 * @param int      $blogId The site being deleted.
	 * @return string[]
	 */
	public static function drop_site_tables( $tables, $blogId = 0 ): array {
		global $wpdb;
		$tables = is_array( $tables ) ? $tables : array();
		$blogId = (int) $blogId;
		if ( $blogId <= 0 ) {
			return $tables;
		}
		$prefix = $wpdb->get_blog_prefix( $blogId ); // Never the current site's prefix by accident.
		return array_values( array_unique( array_merge( $tables, Tables::ownTables( $prefix ) ) ) );
	}

	/**
	 * Run `$fn` for this site, or for every site of the network when network-wide.
	 *
	 * @param callable $fn Work for one site (the current blog).
	 */
	private static function forEachSite( bool $networkWide, callable $fn ): void {
		if ( ! $networkWide || ! function_exists( 'is_multisite' ) || ! is_multisite() ) {
			call_user_func( $fn );
			return;
		}
		// Activation does the first NETWORK_BATCH sites (the rest self-heal); deactivation pages through all of them.
		$all    = array( __CLASS__, 'clear_site' ) === $fn;
		$offset = 0;
		do {
			$ids = (array) get_sites( array( 'fields' => 'ids', 'number' => self::NETWORK_BATCH, 'offset' => $offset ) );
			foreach ( $ids as $id ) {
				switch_to_blog( (int) $id );
				try {
					call_user_func( $fn );
				} finally {
					restore_current_blog();
				}
			}
			$offset += self::NETWORK_BATCH;
		} while ( $all && count( $ids ) === self::NETWORK_BATCH );
	}

	/** Run on plugins_loaded so updates and manual file drops self-heal. */
	public static function maybe_upgrade(): void {
		if ( get_option( self::DB_VERSION_OPTION ) !== self::DB_VERSION ) {
			self::create_tables();
			foreach ( Settings::defaults() as $name => $value ) {
				add_option( $name, $value ); // A site of a network that was never activated on its own gets its defaults too.
			}
		}
		if ( ! wp_next_scheduled( Expiry::HOOK ) ) {
			wp_schedule_event( time() + 300, 'hourly', Expiry::HOOK );
		}
	}

	/**
	 * Wallet history table (`{base_prefix}woo_wallet_transactions`). A site that never had the old wallet plugin has none,
	 * and every wallet movement writes a row there: create a compatible one. An existing table is never altered.
	 */
	public static function ensure_legacy_table( string $charset ): void {
		global $wpdb;
		$t = Tables::legacy_transactions();
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ) === $t ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return;
		}
		dbDelta(
			"CREATE TABLE {$t} (
  transaction_id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  blog_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 1,
  user_id BIGINT(20) UNSIGNED NOT NULL,
  type VARCHAR(200) NOT NULL DEFAULT '',
  category VARCHAR(200) NOT NULL DEFAULT '',
  mode VARCHAR(100) NULL,
  amount DECIMAL(16,8) NOT NULL DEFAULT 0,
  balance DECIMAL(16,8) NOT NULL DEFAULT 0,
  currency CHAR(3) NOT NULL DEFAULT '',
  original_amount DECIMAL(16,8) NULL,
  original_currency CHAR(3) NULL,
  original_rate DECIMAL(20,8) NULL,
  details LONGTEXT NULL,
  created_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
  deleted TINYINT(1) NOT NULL DEFAULT 0,
  date TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY  (transaction_id),
  KEY user_id (user_id),
  KEY blog_id (blog_id)
) {$charset};"
		);
	}

	public static function create_tables(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$b       = Tables::batches();
		$u       = Tables::usages();
		$o       = Tables::operations();
		$w       = Tables::withdrawals();
		$a       = Tables::audit();
		$c       = Tables::codes();
		$cu      = Tables::code_usages();
		$r       = Tables::rules();
		$k       = Tables::api_keys();
		$ul      = Tables::unlocks();

		// dbDelta is picky: two spaces after PRIMARY KEY, one definition per line.
		$sql   = array();
		$sql[] = "CREATE TABLE {$b} (
  id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT(20) UNSIGNED NOT NULL,
  currency CHAR(3) NOT NULL,
  amount DECIMAL(16,8) NOT NULL,
  remaining DECIMAL(16,8) NOT NULL,
  expires_at DATETIME NULL DEFAULT NULL,
  scope LONGTEXT NULL,
  source VARCHAR(32) NOT NULL,
  status VARCHAR(16) NOT NULL DEFAULT 'active',
  expiry_notified_at DATETIME NULL DEFAULT NULL,
  created_at DATETIME NOT NULL,
  created_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
  reason TEXT NULL,
  notify_customer TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY user_currency_status (user_id,currency,status),
  KEY expires_at (expires_at)
) {$charset};";
		$sql[] = "CREATE TABLE {$u} (
  id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  batch_id BIGINT(20) UNSIGNED NOT NULL,
  user_id BIGINT(20) UNSIGNED NOT NULL,
  amount DECIMAL(16,8) NOT NULL,
  order_id BIGINT(20) UNSIGNED NULL DEFAULT NULL,
  transaction_id BIGINT(20) UNSIGNED NULL DEFAULT NULL,
  kind VARCHAR(24) NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY  (id),
  KEY batch_id (batch_id),
  KEY user_id (user_id),
  KEY order_id (order_id)
) {$charset};";
		$sql[] = "CREATE TABLE {$o} (
  id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  idempotency_key VARCHAR(191) NOT NULL,
  operation VARCHAR(32) NOT NULL,
  user_id BIGINT(20) UNSIGNED NOT NULL,
  payload LONGTEXT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY idempotency_key (idempotency_key),
  KEY user_id (user_id)
) {$charset};";
		$sql[] = "CREATE TABLE {$w} (
  id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT(20) UNSIGNED NOT NULL,
  currency CHAR(3) NOT NULL,
  amount DECIMAL(16,8) NOT NULL,
  status VARCHAR(16) NOT NULL DEFAULT 'pending',
  note TEXT NULL,
  admin_note TEXT NULL,
  created_at DATETIME NOT NULL,
  processed_at DATETIME NULL DEFAULT NULL,
  processed_by BIGINT(20) UNSIGNED NULL DEFAULT NULL,
  hold_batches LONGTEXT NULL,
  PRIMARY KEY  (id),
  KEY user_status (user_id,status)
) {$charset};";
		$sql[] = "CREATE TABLE {$a} (
  id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  actor_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
  action VARCHAR(64) NOT NULL,
  user_id BIGINT(20) UNSIGNED NULL DEFAULT NULL,
  payload LONGTEXT NULL,
  ip VARCHAR(45) NULL DEFAULT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY  (id),
  KEY user_id (user_id),
  KEY action (action)
) {$charset};";
		$sql[] = "CREATE TABLE {$c} (
  id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  code_hash CHAR(64) NOT NULL,
  type VARCHAR(20) NOT NULL,
  currency CHAR(3) NULL DEFAULT NULL,
  value DECIMAL(16,8) NOT NULL DEFAULT 0,
  discount_kind VARCHAR(8) NULL DEFAULT NULL,
  max_uses INT(10) UNSIGNED NOT NULL DEFAULT 1,
  used_count INT(10) UNSIGNED NOT NULL DEFAULT 0,
  valid_from DATETIME NULL DEFAULT NULL,
  valid_until DATETIME NULL DEFAULT NULL,
  locked_user_id BIGINT(20) UNSIGNED NULL DEFAULT NULL,
  status VARCHAR(12) NOT NULL DEFAULT 'active',
  created_at DATETIME NOT NULL,
  created_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
  rules LONGTEXT NULL,
  notes TEXT NULL,
  name VARCHAR(100) NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY code_hash (code_hash),
  KEY type_status (type,status)
) {$charset};";
		$sql[] = "CREATE TABLE {$cu} (
  id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  code_id BIGINT(20) UNSIGNED NOT NULL,
  user_id BIGINT(20) UNSIGNED NOT NULL,
  order_id BIGINT(20) UNSIGNED NULL DEFAULT NULL,
  amount DECIMAL(16,8) NULL DEFAULT NULL,
  currency CHAR(3) NULL DEFAULT NULL,
  kind VARCHAR(24) NOT NULL,
  created_at DATETIME NOT NULL,
  idempotency_key VARCHAR(191) NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY idempotency_key (idempotency_key),
  KEY code_user (code_id,user_id),
  KEY order_id (order_id)
) {$charset};";

		$sql[] = "CREATE TABLE {$r} (
  id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(191) NOT NULL,
  type VARCHAR(20) NOT NULL,
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  priority INT(11) NOT NULL DEFAULT 10,
  starts_at DATETIME NULL DEFAULT NULL,
  ends_at DATETIME NULL DEFAULT NULL,
  days_of_week VARCHAR(20) NULL DEFAULT NULL,
  time_from CHAR(5) NULL DEFAULT NULL,
  time_to CHAR(5) NULL DEFAULT NULL,
  config LONGTEXT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  created_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY enabled_priority (enabled,priority)
) {$charset};";

		$sql[] = "CREATE TABLE {$k} (
  id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  key_id CHAR(32) NOT NULL,
  secret_salt CHAR(64) NOT NULL,
  scopes VARCHAR(255) NOT NULL DEFAULT '',
  status VARCHAR(16) NOT NULL DEFAULT 'active',
  created_at DATETIME NOT NULL,
  created_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
  last_used_at DATETIME NULL DEFAULT NULL,
  label VARCHAR(100) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  UNIQUE KEY key_id (key_id)
) {$charset};";

		$sql[] = "CREATE TABLE {$ul} (
  id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT(20) UNSIGNED NOT NULL,
  post_id BIGINT(20) UNSIGNED NOT NULL,
  sell_key VARCHAR(191) NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY sell_key (sell_key),
  KEY user_post (user_id,post_id)
) {$charset};";

		foreach ( $sql as $statement ) {
			dbDelta( $statement );
		}
		self::ensure_legacy_table( $charset );
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
	}
}
