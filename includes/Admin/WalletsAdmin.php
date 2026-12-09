<?php
/**
 * Admin tab "Wallets": read-only, paginated list of wallet users with balances, total deposits and total spent.
 * Capability checked first; no nonce (nothing changes); every value escaped. NOT unit-tested (needs $wpdb);
 * the formatting and the sort whitelist live in WalletRows.
 *
 * Definitions: remaining = active, unexpired batches per currency; total deposits = credit rows of woo_wallet_transactions except
 * migration rows; total spent = debit rows that paid orders (old wallet kinds purchase / partial_payment, or our text mode
 * wallet_payment; see LegacyTx::totalsSql for both table layouts). When the table cannot tell spending apart, both fall back
 * to the batches / usages tables (sources except legacy_migration / usage kind spend).
 *
 * @package DrWallet
 */

namespace DrWallet\Admin;

use DrWallet\Currency;
use DrWallet\Money;
use DrWallet\Plugin;
use DrWallet\Tables;

class WalletsAdmin {

	const SLUG = 'dr-wallet';

	private function db(): \wpdb {
		global $wpdb;
		return $wpdb;
	}

	public function render(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'dr-wallet' ), '', array( 'response' => 403 ) );
		}
		$q     = isset( $_GET['wq'] ) ? sanitize_text_field( wp_unslash( $_GET['wq'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$codes = Currency::all();
		$sort  = WalletRows::sort( isset( $_GET['wsort'] ) ? sanitize_key( wp_unslash( $_GET['wsort'] ) ) : '', $codes ); // phpcs:ignore WordPress.Security.NonceVerification
		$page  = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification
		$now   = Plugin::ledger()->now();
		$res   = $this->page( $q, $sort, $page, $now );
		$base  = array( 'page' => self::SLUG, 'tab' => 'wallets' );
		$link  = function ( string $key ) use ( $base, $q ): string {
			return add_query_arg( array_merge( $base, array( 'wsort' => $key ), '' !== $q ? array( 'wq' => $q ) : array() ), admin_url( 'admin.php' ) );
		};
		$arrow = function ( string $code ) use ( $sort, $link ): string {
			$cur  = strtolower( $code );
			$asc  = $cur . '_asc';
			$next = $sort['key'] === $asc ? $cur . '_desc' : $asc;
			$mark = $sort['key'] === $asc ? ' &uarr;' : ( $sort['key'] === $cur . '_desc' ? ' &darr;' : '' );
			return '<a href="' . esc_url( $link( $next ) ) . '">' . esc_html( $code ) . '</a>' . $mark;
		};

		echo '<div class="drw-card"><form method="get" class="drw-inline"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" /><input type="hidden" name="tab" value="wallets" />';
		if ( '' !== $sort['key'] ) {
			echo '<input type="hidden" name="wsort" value="' . esc_attr( $sort['key'] ) . '" />';
		}
		echo '<input type="text" name="wq" value="' . esc_attr( $q ) . '" placeholder="' . esc_attr__( 'Username or email', 'dr-wallet' ) . '" /> <button class="button">' . esc_html__( 'Search', 'dr-wallet' ) . '</button></form>';
		echo '<p class="description">' . esc_html__( 'Remaining = spendable balance now. Total deposits = every credit except the migration of an old balance. Total spent = payments made from the wallet. A user whose old legacy wallet balance is not migrated yet shows 0 until their first wallet operation or the migration.', 'dr-wallet' ) . '</p></div>';

		echo '<table class="widefat striped drw-table"><thead><tr>'
			. '<th>' . esc_html__( 'Username', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Email', 'dr-wallet' ) . '</th>'
			. implode( '', array_map( function ( $code ) use ( $arrow ) {
				return '<th>' . esc_html__( 'Remaining', 'dr-wallet' ) . ' ' . $arrow( $code ) . '</th>'; // $arrow() escapes.
			}, $codes ) ) // phpcs:ignore WordPress.Security.EscapeOutput
			. '<th>' . esc_html__( 'Total deposits', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Total spent', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Status', 'dr-wallet' ) . '</th></tr></thead><tbody>';
		if ( empty( $res['rows'] ) ) {
			echo '<tr><td colspan="' . (int) ( 5 + count( $codes ) ) . '">' . esc_html__( 'No wallets found.', 'dr-wallet' ) . '</td></tr>';
		}
		foreach ( $res['rows'] as $r ) {
			$cust = add_query_arg( array( 'page' => self::SLUG, 'tab' => 'customers', 'user_q' => (string) $r['id'] ), admin_url( 'admin.php' ) );
			$per = function ( array $map ) use ( $codes ): string {
				$parts = array();
				foreach ( $codes as $code ) {
					$parts[] = ( isset( $map[ $code ] ) ? $map[ $code ] : '0.00' ) . ' ' . $code;
				}
				return implode( ' / ', $parts );
			};
			echo '<tr><td><a href="' . esc_url( $cust ) . '">' . esc_html( $r['username'] ) . '</a> <small>#' . (int) $r['id'] . '</small></td><td>' . esc_html( $r['email'] ) . '</td>';
			foreach ( $codes as $code ) {
				echo '<td>' . esc_html( ( isset( $r['balances'][ $code ] ) ? $r['balances'][ $code ] : '0.00' ) . ' ' . $code ) . '</td>';
			}
			echo '<td>' . esc_html( $per( $r['deposits'] ) ) . '</td><td>' . esc_html( $per( $r['spent'] ) ) . '</td><td>' . esc_html( $r['active'] ? __( 'Active', 'dr-wallet' ) : __( 'Empty', 'dr-wallet' ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
		$pages = (int) ceil( $res['total'] / WalletRows::PER_PAGE );
		if ( $pages > 1 ) {
			echo '<div class="drw-pager">' . wp_kses_post(
				paginate_links(
					array(
						'base'      => add_query_arg( 'paged', '%#%' ),
						'format'    => '',
						'total'     => $pages,
						'current'   => $page,
						'prev_text' => '&lsaquo;',
						'next_text' => '&rsaquo;',
					)
				)
			) . '</div>';
		}
	}

	/**
	 * One page of wallet users plus their aggregates.
	 *
	 * @param array{column:string,dir:string,key:string} $sort From WalletRows::sort().
	 * @return array{rows:array[],total:int} Rows already passed through WalletRows::format().
	 */
	public function page( string $search, array $sort, int $page, string $now ): array {
		$db   = $this->db();
		$per  = WalletRows::PER_PAGE;
		$cols = $this->legacy_columns();
		$del  = ' WHERE 1=1' . ( in_array( 'deleted', $cols, true ) ? ' AND deleted = 0' : '' ) . Tables::legacyBlogClause( $cols );
		// Wallet users: anyone with a batch or a ledger row.
		$where = 'u.ID IN (SELECT user_id FROM ' . Tables::batches() . ( empty( $cols ) ? '' : ' UNION SELECT user_id FROM ' . Tables::legacy_transactions() . $del ) . ')';
		$wArgs = array();
		if ( '' !== $search ) {
			$like    = '%' . $db->esc_like( $search ) . '%';
			$where  .= ' AND (u.user_login LIKE %s OR u.user_email LIKE %s)';
			$wArgs[] = $like;
			$wArgs[] = $like;
		}
		$countSql = 'SELECT COUNT(*) FROM ' . $db->users . ' u WHERE ' . $where;
		$total    = (int) ( empty( $wArgs ) ? $db->get_var( $countSql ) : $db->get_var( $db->prepare( $countSql, $wArgs ) ) );

		// One column per wallet currency. Aliases come from validated 3-letter codes (a-z only) and are whitelisted again.
		$codes   = array_values( array_filter( Currency::all(), static function ( $c ) {
			return 1 === preg_match( '/^[A-Z]{3}$/D', (string) $c );
		} ) );
		$allowed = array( 'u.ID' );
		$outer   = '';
		$inner   = '';
		foreach ( $codes as $code ) {
			$lc        = strtolower( $code );
			$allowed[] = $lc . '_balance';
			$outer    .= ', COALESCE(b.c_' . $lc . ', 0) AS ' . $lc . '_balance'; // c_ prefix: never a reserved word (ALL, AND...).
			$inner    .= ', SUM(CASE WHEN currency = %s THEN remaining ELSE 0 END) AS c_' . $lc;
		}
		$col = in_array( $sort['column'], $allowed, true ) ? $sort['column'] : 'u.ID'; // Whitelist again at the point of use.
		$dir = 'DESC' === $sort['dir'] ? 'DESC' : 'ASC';
		$sql = 'SELECT u.ID AS user_id, u.user_login, u.user_email' . $outer . ' FROM ' . $db->users . ' u'
			. ' LEFT JOIN (SELECT user_id' . $inner . ' FROM ' . Tables::batches()
			. ' WHERE status = %s AND remaining > 0 AND (expires_at IS NULL OR expires_at > %s) GROUP BY user_id) b ON b.user_id = u.ID'
			. ' WHERE ' . $where . ' ORDER BY ' . $col . ' ' . $dir . ', u.ID ASC LIMIT %d OFFSET %d';
		$args = array_merge( $codes, array( 'active', $now ), $wArgs, array( $per, max( 0, ( $page - 1 ) * $per ) ) );
		$rows = (array) $db->get_results( $db->prepare( $sql, $args ), ARRAY_A );

		$ids = array_map( 'intval', wp_list_pluck( $rows, 'user_id' ) );
		$agg = empty( $ids ) ? array() : $this->aggregates( $ids, $cols );
		$out = array();
		foreach ( $rows as $r ) {
			$uid   = (int) $r['user_id'];
			$a     = isset( $agg[ $uid ] ) ? $agg[ $uid ] : array();
			$out[] = WalletRows::format( $r + $a, $codes );
		}
		return array( 'rows' => $out, 'total' => $total );
	}

	/**
	 * Deposits and spent per user and currency for one page of users (one grouped query on the ledger table).
	 *
	 * @param int[]    $ids  User ids of the page.
	 * @param string[] $cols Columns of woo_wallet_transactions.
	 * @return array<int,array<string,string>> user_id => deposits_usd, deposits_egp, spent_usd, spent_egp.
	 */
	private function aggregates( array $ids, array $cols ): array {
		$db       = $this->db();
		$sqlParts = in_array( 'amount', $cols, true ) ? \DrWallet\LegacyTx::totalsSql( $cols, $this->legacy_types() ) : null;
		$in       = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$out      = array();
		$add      = static function ( int $uid, string $cur, string $key, $val ) use ( &$out ): void {
			$code = strtoupper( trim( $cur ) );
			$code = '' === $code ? \DrWallet\Settings::legacy_currency() : $code; // Old rows without a currency.
			if ( ! in_array( $code, Currency::all(), true ) ) {
				return; // A currency outside the wallet list is not shown (never added to another one).
			}
			$suffix = strtolower( $code );
			$k      = $key . '_' . $suffix;
			try {
				$add2 = Money::fromNumeric( is_scalar( $val ) ? (string) $val : '0' );
				$old  = isset( $out[ $uid ][ $k ] ) ? Money::fromDecimalString( $out[ $uid ][ $k ] ) : Money::zero();
				$out[ $uid ][ $k ] = $old->add( $add2 )->toPlainString() ?: '0'; // A currency with two spellings (usd/USD) is summed, never floated.
			} catch ( \InvalidArgumentException $e ) {
				$out[ $uid ][ $k ] = '0';
			}
		};
		if ( null !== $sqlParts ) {
			// Both history layouts: credit|debit from `type` (old wallet) or `category`; spending = old wallet kinds
			// purchase / partial_payment, or our text mode wallet_payment; deposits exclude the migration credit.
			$curExpr = in_array( 'currency', $cols, true ) ? 'currency' : '%s';
			$sql     = 'SELECT user_id, ' . $curExpr . ' AS cur,'
				. ' SUM(CASE WHEN ' . $sqlParts['dir'] . " = 'credit' AND " . $sqlParts['deposit'] . ' THEN amount ELSE 0 END) AS deposits,'
				. ' SUM(CASE WHEN ' . $sqlParts['dir'] . " = 'debit' AND " . $sqlParts['spent'] . ' THEN amount ELSE 0 END) AS spent'
				. ' FROM ' . Tables::legacy_transactions() . ' WHERE user_id IN (' . $in . ')' . ( in_array( 'deleted', $cols, true ) ? ' AND deleted = 0' : '' ) . Tables::legacyBlogClause( $cols )
				. ' GROUP BY user_id, cur';
			$args    = array_merge( in_array( 'currency', $cols, true ) ? array() : array( \DrWallet\Settings::legacy_currency() ), $ids );
			foreach ( (array) $db->get_results( $db->prepare( $sql, $args ), ARRAY_A ) as $r ) {
				$add( (int) $r['user_id'], (string) $r['cur'], 'deposits', $r['deposits'] );
				$add( (int) $r['user_id'], (string) $r['cur'], 'spent', $r['spent'] );
			}
			return $out;
		}
		// Fallback without the `mode` column: our own tables.
		$dep = 'SELECT user_id, currency AS cur, SUM(amount) AS total FROM ' . Tables::batches() . ' WHERE source <> %s AND user_id IN (' . $in . ') GROUP BY user_id, currency';
		foreach ( (array) $db->get_results( $db->prepare( $dep, array_merge( array( 'legacy_migration' ), $ids ) ), ARRAY_A ) as $r ) {
			$add( (int) $r['user_id'], (string) $r['cur'], 'deposits', $r['total'] );
		}
		$sp = 'SELECT un.user_id AS user_id, b.currency AS cur, SUM(un.amount) AS total FROM ' . Tables::usages() . ' un INNER JOIN ' . Tables::batches() . ' b ON b.id = un.batch_id WHERE un.kind = %s AND un.user_id IN (' . $in . ') GROUP BY un.user_id, b.currency';
		foreach ( (array) $db->get_results( $db->prepare( $sp, array_merge( array( 'spend' ), $ids ) ), ARRAY_A ) as $r ) {
			$add( (int) $r['user_id'], (string) $r['cur'], 'spent', $r['total'] );
		}
		return $out;
	}

	/** @return array<string,string> Column => SQL type of the history table (empty when it is missing). */
	private function legacy_types(): array {
		$out = array();
		foreach ( (array) $this->db()->get_results( 'SHOW COLUMNS FROM ' . Tables::legacy_transactions(), ARRAY_A ) as $r ) {
			$out[ (string) $r['Field'] ] = (string) $r['Type'];
		}
		return $out;
	}

	/** @return string[] Column names of the legacy wallet ledger table (SHOW COLUMNS), empty when it is missing. */
	private function legacy_columns(): array {
		$cols = $this->db()->get_col( 'SHOW COLUMNS FROM ' . Tables::legacy_transactions(), 0 );
		return is_array( $cols ) ? array_map( 'strval', $cols ) : array();
	}
}
