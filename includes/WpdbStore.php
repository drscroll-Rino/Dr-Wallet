<?php
/**
 * $wpdb implementation of BatchStore.
 *
 * Rules: every value goes through $wpdb->prepare() / $wpdb->insert() / ->update();
 * table names come from Tables (which derive from $wpdb->prefix). The legacy wallet
 * table is only INSERTed into; its column set is discovered once with SHOW COLUMNS
 * and our row is trimmed/mapped to what exists. The legacy wallet's transaction_meta table
 * is deliberately never written.
 *
 * @package DrWallet
 */

namespace DrWallet;

class WpdbStore implements BatchStore {

	const MIRROR_META = '_current_woo_wallet_balance';

	/** @var bool */
	private $inTx = false;

	/** @var int[] Users whose mirror meta was touched in the open transaction. */
	private $touched = array();

	/** @var string[]|null Cached column names of woo_wallet_transactions. */
	private $legacyColumns = null;
	/** @var array<string,string> Column => SQL type of the history table (filled with legacyColumns). */
	private $legacyTypes = array();

	private function db(): \wpdb {
		global $wpdb;
		return $wpdb;
	}

	private function fail( string $what ): void {
		throw new \RuntimeException( 'Dr Wallet database error (' . $what . '): ' . $this->db()->last_error );
	}

	public function begin(): void {
		if ( false === $this->db()->query( 'START TRANSACTION' ) ) {
			$this->fail( 'begin' );
		}
		$this->inTx    = true;
		$this->touched = array();
		Connector\Events::begin();
	}

	public function commit(): void {
		$this->inTx = false;
		if ( false === $this->db()->query( 'COMMIT' ) ) {
			Connector\Events::rollback();
			$this->fail( 'commit' );
		}
		$this->touched = array();
		Connector\Events::commit(); // Connector events of this transaction, now that it is saved.
	}

	public function rollback(): void {
		$this->inTx = false;
		$this->db()->query( 'ROLLBACK' );
		Connector\Events::rollback();
		// update_user_meta wrote to the object cache; drop what the rolled-back transaction cached.
		foreach ( $this->touched as $uid ) {
			wp_cache_delete( $uid, 'user_meta' );
		}
		$this->touched = array();
	}

	public function lockUser( int $userId ): void {
		$db = $this->db();
		$db->get_col( $db->prepare( 'SELECT id FROM ' . Tables::batches() . ' WHERE user_id = %d FOR UPDATE', $userId ) );
		if ( '' !== $db->last_error ) {
			$this->fail( 'lock' );
		}
	}

	public function findOperation( string $key ): ?array {
		$db  = $this->db();
		$row = $db->get_var( $db->prepare( 'SELECT payload FROM ' . Tables::operations() . ' WHERE idempotency_key = %s FOR UPDATE', $key ) );
		if ( null === $row ) {
			return null;
		}
		$decoded = json_decode( (string) $row, true );
		return is_array( $decoded ) ? $decoded : array();
	}

	public function reserveOperation( string $key, string $operation, int $userId, string $now ): bool {
		$db   = $this->db();
		$rows = $db->query(
			$db->prepare(
				'INSERT IGNORE INTO ' . Tables::operations() . ' (idempotency_key, operation, user_id, payload, created_at) VALUES (%s, %s, %d, %s, %s)',
				$key,
				$operation,
				$userId,
				'',
				$now
			)
		);
		if ( false === $rows ) {
			$this->fail( 'reserve' );
		}
		return $rows > 0;
	}

	public function completeOperation( string $key, array $result ): void {
		$ok = $this->db()->update( Tables::operations(), array( 'payload' => wp_json_encode( $result ) ), array( 'idempotency_key' => $key ) );
		if ( false === $ok ) {
			$this->fail( 'complete operation' );
		}
	}

	public function getBatch( int $id ): ?array {
		$db  = $this->db();
		$row = $db->get_row( $db->prepare( 'SELECT * FROM ' . Tables::batches() . ' WHERE id = %d' . ( $this->inTx ? ' FOR UPDATE' : '' ), $id ), ARRAY_A );
		return $row ? $this->batch( $row ) : null;
	}

	public function activeBatches( int $userId, ?string $currency, string $now ): array {
		$db   = $this->db();
		$lock = $this->inTx ? ' FOR UPDATE' : '';
		$base = 'SELECT * FROM ' . Tables::batches() . ' WHERE user_id = %d AND status = %s AND remaining > 0 AND (expires_at IS NULL OR expires_at > %s)';
		if ( null === $currency ) {
			$sql = $db->prepare( $base . ' ORDER BY id ASC' . $lock, $userId, 'active', $now );
		} else {
			$sql = $db->prepare( $base . ' AND currency = %s ORDER BY id ASC' . $lock, $userId, 'active', $now, $currency );
		}
		return array_map( array( $this, 'batch' ), (array) $db->get_results( $sql, ARRAY_A ) );
	}

	public function insertBatch( array $data ): int {
		$data['scope'] = Scope::encode( $data['scope'] );
		if ( false === $this->db()->insert( Tables::batches(), $data ) ) {
			$this->fail( 'insert batch' );
		}
		return (int) $this->db()->insert_id;
	}

	public function updateBatch( int $id, string $remaining, string $status ): void {
		$ok = $this->db()->update(
			Tables::batches(),
			array(
				'remaining' => $remaining,
				'status'    => $status,
			),
			array( 'id' => $id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
		if ( false === $ok ) {
			$this->fail( 'update batch' );
		}
	}

	public function insertUsage( array $data ): int {
		if ( false === $this->db()->insert( Tables::usages(), $data ) ) {
			$this->fail( 'insert usage' );
		}
		return (int) $this->db()->insert_id;
	}

	public function usageTotals( int $batchId ): array {
		$db   = $this->db();
		$rows = $db->get_results( $db->prepare( 'SELECT kind, SUM(amount) AS total FROM ' . Tables::usages() . ' WHERE batch_id = %d GROUP BY kind', $batchId ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ (string) $r['kind'] ] = (string) $r['total'];
		}
		return $out;
	}

	public function insertTransaction( array $data ): int {
		$cols            = $this->legacy_columns();
		$data['blog_id'] = get_current_blog_id();
		$data['deleted'] = 0;
		// Both layouts of the history table: credit|debit in `type` (else `category`), the kind in `category`,
		// and `mode` only when it is a text column (the old wallet's numeric `mode` would store 0).
		$row = LegacyTx::shape( $data, $cols, $this->legacyTypes );
		if ( false === $this->db()->insert( Tables::legacy_transactions(), $row ) ) {
			$this->fail( 'insert transaction' );
		}
		$id = (int) $this->db()->insert_id;
		if ( Connector\Events::active() ) {
			Connector\Events::transaction( Connector\Views::newTransaction( $id, $data ) );
		}
		return $id;
	}

	public function dueBatches( string $now, int $limit, ?string $source = null ): array {
		$db = $this->db();
		if ( null === $source ) {
			$sql = $db->prepare(
				'SELECT * FROM ' . Tables::batches() . ' WHERE status = %s AND expires_at IS NOT NULL AND expires_at <= %s ORDER BY id ASC LIMIT %d',
				'active',
				$now,
				$limit
			);
		} else {
			$sql = $db->prepare(
				'SELECT * FROM ' . Tables::batches() . ' WHERE status = %s AND source = %s AND expires_at IS NOT NULL AND expires_at <= %s ORDER BY id ASC LIMIT %d',
				'active',
				$source,
				$now,
				$limit
			);
		}
		return array_map( array( $this, 'batch' ), (array) $db->get_results( $sql, ARRAY_A ) );
	}

	public function batchesToNotify( string $now, string $until, int $limit, ?string $source = null ): array {
		$db   = $this->db();
		$base = 'SELECT * FROM ' . Tables::batches() . ' WHERE status = %s AND remaining > 0 AND expiry_notified_at IS NULL AND expires_at > %s AND expires_at <= %s';
		if ( null === $source ) {
			$sql = $db->prepare( $base . ' ORDER BY expires_at ASC, id ASC LIMIT %d', 'active', $now, $until, $limit );
		} else {
			$sql = $db->prepare( $base . ' AND source = %s ORDER BY expires_at ASC, id ASC LIMIT %d', 'active', $now, $until, $source, $limit );
		}
		return array_map( array( $this, 'batch' ), (array) $db->get_results( $sql, ARRAY_A ) );
	}

	public function markNotified( int $batchId, string $now ): void {
		$ok = $this->db()->update( Tables::batches(), array( 'expiry_notified_at' => $now ), array( 'id' => $batchId ), array( '%s' ), array( '%d' ) );
		if ( false === $ok ) {
			$this->fail( 'mark notified' );
		}
	}

	public function insertWithdrawal( array $data ): int {
		if ( false === $this->db()->insert( Tables::withdrawals(), $data ) ) {
			$this->fail( 'insert withdrawal' );
		}
		return (int) $this->db()->insert_id;
	}

	public function getWithdrawal( int $id, bool $forUpdate ): ?array {
		$db  = $this->db();
		$row = $db->get_row( $db->prepare( 'SELECT * FROM ' . Tables::withdrawals() . ' WHERE id = %d' . ( $forUpdate ? ' FOR UPDATE' : '' ), $id ), ARRAY_A );
		return $row ? $row : null;
	}

	public function updateWithdrawal( int $id, array $fields ): void {
		if ( false === $this->db()->update( Tables::withdrawals(), $fields, array( 'id' => $id ), null, array( '%d' ) ) ) {
			$this->fail( 'update withdrawal' );
		}
	}

	/** Per-user flag: the legacy balance meta was NOT overwritten while legacy handling was paused (still the original). */
	const UNTOUCHED_META = '_dr_wallet_legacy_untouched';

	/** While paused: a user with a legacy balance gets a wallet write; remember that the meta still holds the old balance. */
	public function noteLegacyUntouched( int $userId ): void {
		if ( ! Plugin::is_legacy_site() ) {
			return; // Other sites of a network never touch the legacy balance at all; the flag is network-wide.
		}
		$raw = get_user_meta( $userId, self::MIRROR_META, true );
		if ( '' !== (string) $raw && false !== $raw && '1' !== (string) get_user_meta( $userId, self::UNTOUCHED_META, true ) ) {
			update_user_meta( $userId, self::UNTOUCHED_META, '1' );
		}
	}

	public function clearLegacyUntouched( int $userId ): void {
		delete_user_meta( $userId, self::UNTOUCHED_META );
	}

	/** True when the user's legacy meta is still the original balance although the user already has batches. */
	public function legacyUntouched( int $userId ): bool {
		return '1' === (string) get_user_meta( $userId, self::UNTOUCHED_META, true );
	}

	/** Legacy balances must not be touched yet (not the legacy site, or their currency is unknown). */
	public function legacyPaused(): bool {
		return ! Plugin::is_legacy_site() || ! Settings::legacy_currency_known();
	}

	public function setMirror( int $userId, string $value ): void {
		if ( $this->legacyPaused() ) {
			return; // Multisite: the legacy balance meta is network-wide; only the legacy site writes it.
		}
		update_user_meta( $userId, self::MIRROR_META, $value );
		$this->touched[] = $userId;
	}

	public function getMirror( int $userId ): ?string {
		if ( $this->legacyPaused() ) {
			return null; // Multisite: the network-wide legacy balance belongs to the legacy site only (never migrated twice).
		}
		$v = get_user_meta( $userId, self::MIRROR_META, true );
		return ( '' === $v || false === $v ) ? null : (string) $v;
	}

	public function insertAudit( array $row ): void {
		if ( null !== Connector\Context::$via && is_array( $row['payload'] ) ) {
			$row['payload']['via'] = Connector\Context::$via; // The person in Social behind a connector call.
		}
		$event          = $row;
		$row['payload'] = wp_json_encode( $row['payload'] );
		$row['ip']      = Util::client_ip();
		if ( false === $this->db()->insert( Tables::audit(), $row ) ) {
			$this->fail( 'insert audit' );
		}
		if ( Connector\Events::active() ) {
			Connector\Events::audit( Connector\Views::audit( (int) $this->db()->insert_id, $event ) );
		}
	}

	public function usersWithLegacyBalance(): array {
		if ( $this->legacyPaused() ) {
			return array(); // See getMirror().
		}
		$db   = $this->db();
		$rows = (array) $db->get_results(
			$db->prepare( 'SELECT user_id, meta_value FROM ' . $db->usermeta . " WHERE meta_key = %s AND meta_value <> ''", self::MIRROR_META ),
			ARRAY_A
		);
		$out  = array();
		foreach ( $rows as $r ) {
			$out[ (int) $r['user_id'] ] = (string) $r['meta_value'];
		}
		return $out;
	}

	public function userIdsWithBatches(): array {
		$db = $this->db();
		return array_map( 'intval', (array) $db->get_col( 'SELECT DISTINCT user_id FROM ' . Tables::batches() . ' ORDER BY user_id ASC' ) );
	}

	public function hasBatches( int $userId ): bool {
		$db = $this->db();
		return null !== $db->get_var( $db->prepare( 'SELECT id FROM ' . Tables::batches() . ' WHERE user_id = %d LIMIT 1', $userId ) );
	}

	/** Normalise a DB row into the BatchStore batch shape. */
	private function batch( array $r ): array {
		$r['id']              = (int) $r['id'];
		$r['user_id']         = (int) $r['user_id'];
		$r['scope']           = Scope::decode( isset( $r['scope'] ) ? $r['scope'] : null );
		$r['notify_customer'] = (int) $r['notify_customer'];
		return $r;
	}

	/** @return string[] */
	private function legacy_columns(): array {
		if ( null === $this->legacyColumns ) {
			$db   = $this->db();
			$rows = (array) $db->get_results( 'SHOW COLUMNS FROM ' . Tables::legacy_transactions(), ARRAY_A );
			if ( empty( $rows ) ) {
				$this->fail( 'woo_wallet_transactions table not found' );
			}
			$this->legacyColumns = array();
			$this->legacyTypes   = array();
			foreach ( $rows as $r ) {
				$this->legacyColumns[]                     = (string) $r['Field'];
				$this->legacyTypes[ (string) $r['Field'] ] = (string) $r['Type'];
			}
		}
		return $this->legacyColumns;
	}
}
