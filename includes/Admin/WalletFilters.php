<?php
/**
 * Wallets tab filters and sorting (feature `wallets_filters`). Pure: parses the request into whitelisted values and
 * builds the SQL from constants and validated codes only; every value goes in as a prepare() argument.
 *
 * @package DrWallet\Admin
 */

namespace DrWallet\Admin;

use DrWallet\Expiry;
use DrWallet\Money;

final class WalletFilters {

	const PER_PAGE_CHOICES = array( 20, 50, 100, 200 );
	const EXPIRING_DAYS    = array( 7, 30, 90 );

	/**
	 * Filters from the request. Anything invalid is dropped (never an error page).
	 *
	 * @param array    $in    Raw query args (unslashed).
	 * @param string[] $codes Wallet currencies.
	 * @param string[] $roles Role slugs that exist on this site.
	 * @return array{q:string,status:string,currency:string,bal_min:?string,bal_max:?string,dep_min:?string,dep_max:?string,spent_min:?string,spent_max:?string,cashback:string,expiring:int,withdrawal:string,role:string,reg_from:string,reg_to:string,act_from:string,act_to:string,per_page:int,sort:string}
	 */
	public static function parse( array $in, array $codes, array $roles ): array {
		$s = static function ( string $k ) use ( $in ): string {
			return isset( $in[ $k ] ) && is_scalar( $in[ $k ] ) ? trim( (string) $in[ $k ] ) : '';
		};
		$codes    = self::codes( $codes );
		$currency = strtoupper( $s( 'wcur' ) );
		$expiring = (int) $s( 'wexp' );
		$per      = (int) $s( 'wper' );
		$role     = $s( 'wrole' );
		return array(
			'q'          => function_exists( 'mb_substr' ) ? mb_substr( $s( 'wq' ), 0, 100 ) : substr( $s( 'wq' ), 0, 100 ),
			'status'     => in_array( $s( 'wstatus' ), array( 'active', 'empty' ), true ) ? $s( 'wstatus' ) : '',
			'currency'   => in_array( $currency, $codes, true ) ? $currency : ( isset( $codes[0] ) ? $codes[0] : '' ),
			'bal_min'    => self::amount( $s( 'wbal_min' ) ),
			'bal_max'    => self::amount( $s( 'wbal_max' ) ),
			'dep_min'    => self::amount( $s( 'wdep_min' ) ),
			'dep_max'    => self::amount( $s( 'wdep_max' ) ),
			'spent_min'  => self::amount( $s( 'wspent_min' ) ),
			'spent_max'  => self::amount( $s( 'wspent_max' ) ),
			'cashback'   => in_array( $s( 'wcb' ), array( 'yes', 'no' ), true ) ? $s( 'wcb' ) : '',
			'expiring'   => in_array( $expiring, self::EXPIRING_DAYS, true ) ? $expiring : 0,
			'withdrawal' => 'pending' === $s( 'wwd' ) ? 'pending' : '',
			'role'       => in_array( $role, $roles, true ) ? $role : '',
			'reg_from'   => self::date( $s( 'wreg_from' ) ),
			'reg_to'     => self::date( $s( 'wreg_to' ) ),
			'act_from'   => self::date( $s( 'wact_from' ) ),
			'act_to'     => self::date( $s( 'wact_to' ) ),
			'per_page'   => in_array( $per, self::PER_PAGE_CHOICES, true ) ? $per : WalletRows::PER_PAGE,
			'sort'       => isset( self::sorts( $codes )[ $s( 'wsort' ) ] ) ? $s( 'wsort' ) : '',
		);
	}

	/** Query args that reproduce these filters (for sort links, paging and the reset check). Empty values left out. */
	public static function args( array $f ): array {
		$map = array(
			'q'          => 'wq',
			'status'     => 'wstatus',
			'currency'   => 'wcur',
			'bal_min'    => 'wbal_min',
			'bal_max'    => 'wbal_max',
			'dep_min'    => 'wdep_min',
			'dep_max'    => 'wdep_max',
			'spent_min'  => 'wspent_min',
			'spent_max'  => 'wspent_max',
			'cashback'   => 'wcb',
			'expiring'   => 'wexp',
			'withdrawal' => 'wwd',
			'role'       => 'wrole',
			'reg_from'   => 'wreg_from',
			'reg_to'     => 'wreg_to',
			'act_from'   => 'wact_from',
			'act_to'     => 'wact_to',
			'per_page'   => 'wper',
			'sort'       => 'wsort',
		);
		$out = array();
		foreach ( $map as $k => $arg ) {
			$v = isset( $f[ $k ] ) ? $f[ $k ] : null;
			if ( null === $v || '' === $v || 0 === $v || ( 'per_page' === $k && WalletRows::PER_PAGE === $v ) ) {
				continue;
			}
			$out[ $arg ] = (string) $v;
		}
		return $out;
	}

	/** True when any filter (not the sort or the page size) is set. */
	public static function active( array $f ): bool {
		$a = self::args( $f );
		unset( $a['wsort'], $a['wper'], $a['wcur'] );
		return ! empty( $a );
	}

	/**
	 * Sort whitelist: key => [SQL expression, direction]. Keys: id, username, email, status, registered, activity and,
	 * per wallet currency, {cur}_asc|desc (remaining; the old keys), dep_{cur}, spent_{cur}.
	 *
	 * @param string[] $codes Wallet currencies.
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function sorts( array $codes ): array {
		$map = array();
		foreach ( array(
			'id'         => 'u.ID',
			'username'   => 'u.user_login',
			'email'      => 'u.user_email',
			'status'     => 'active_flag',
			'registered' => 'u.user_registered',
			'activity'   => 'last_at',
		) as $k => $col ) {
			$map[ $k . '_asc' ]  = array( $col, 'ASC' );
			$map[ $k . '_desc' ] = array( $col, 'DESC' );
		}
		foreach ( self::codes( $codes ) as $code ) {
			$lc = strtolower( $code );
			foreach ( array( '' => $lc . '_balance', 'dep_' => 'deposits_' . $lc, 'spent_' => 'spent_' . $lc ) as $prefix => $col ) {
				$map[ $prefix . $lc . '_asc' ]  = array( $col, 'ASC' );
				$map[ $prefix . $lc . '_desc' ] = array( $col, 'DESC' );
			}
		}
		return $map;
	}

	/**
	 * The list query with filters and sort.
	 *
	 * @param array $f   From parse().
	 * @param array $ctx users, usermeta, cap_key (blog prefix + 'capabilities'), batches, usages, withdrawals, tx (history
	 *                   table or '' when missing), tx_cols (its columns), totals (LegacyTx::totalsSql() or null),
	 *                   tx_where (' AND deleted = 0 ...' or ''), legacy_currency, now (UTC), codes, reg_from_utc/reg_to_utc,
	 *                   act_from_utc/act_to_utc (UTC bounds of the date filters, '' = none).
	 * @return array{sql:string,args:array,count_sql:string,count_args:array}
	 */
	public static function query( array $f, array $ctx, int $page ): array {
		$codes = self::codes( $ctx['codes'] );
		$args  = array();

		// Balances, cashback and soon-expiring per user (current batches only).
		$bSel = '';
		foreach ( $codes as $code ) {
			$bSel  .= ', SUM(CASE WHEN currency = %s THEN remaining ELSE 0 END) AS c_' . strtolower( $code );
			$args[] = $code;
		}
		$expUntil = (string) Expiry::expiresAt( $ctx['now'], max( 1, (int) $f['expiring'] ) );
		$bSel    .= ", SUM(CASE WHEN source IN ('cashback','platform_cashback') THEN remaining ELSE 0 END) AS cb";
		$bSel    .= ', SUM(CASE WHEN expires_at IS NOT NULL AND expires_at <= %s THEN remaining ELSE 0 END) AS exp_soon';
		$args[]   = $expUntil;
		$b        = '(SELECT user_id' . $bSel . ' FROM ' . $ctx['batches'] . ' WHERE status = %s AND remaining > 0 AND (expires_at IS NULL OR expires_at > %s) GROUP BY user_id) b';
		$args[]   = 'active';
		$args[]   = $ctx['now'];

		// Deposits and spent per user and currency.
		$tJoin = '';
		$tSel  = '';
		if ( '' !== $ctx['tx'] && null !== $ctx['totals'] ) {
			$hasCur = in_array( 'currency', $ctx['tx_cols'], true );
			$curOf  = $hasCur ? "(CASE WHEN currency IS NULL OR TRIM(currency) = '' THEN %s ELSE UPPER(TRIM(currency)) END)" : '%s';
			$inner  = '';
			foreach ( $codes as $code ) {
				$lc     = strtolower( $code );
				$inner .= ', SUM(CASE WHEN ' . $ctx['totals']['credit'] . ' AND ' . $ctx['totals']['deposit'] . ' AND ' . $curOf . ' = %s THEN amount ELSE 0 END) AS d_' . $lc;
				$args[] = $ctx['legacy_currency'];
				$args[] = $code;
				$inner .= ', SUM(CASE WHEN ' . $ctx['totals']['debit'] . ' AND ' . $ctx['totals']['spent'] . ' AND ' . $curOf . ' = %s THEN amount ELSE 0 END) AS s_' . $lc;
				$args[] = $ctx['legacy_currency'];
				$args[] = $code;
			}
			$tJoin = ' LEFT JOIN (SELECT user_id' . $inner . ' FROM ' . $ctx['tx'] . ' WHERE 1=1' . $ctx['tx_where'] . ' GROUP BY user_id) t ON t.user_id = u.ID';
			foreach ( $codes as $code ) {
				$lc    = strtolower( $code );
				$tSel .= ', COALESCE(t.d_' . $lc . ', 0) AS deposits_' . $lc . ', COALESCE(t.s_' . $lc . ', 0) AS spent_' . $lc;
			}
		} else {
			// The history table cannot tell spending apart: credits from the batches, spending from the usages (as before).
			$dIn = '';
			$sIn = '';
			foreach ( $codes as $code ) {
				$lc     = strtolower( $code );
				$dIn   .= ', SUM(CASE WHEN currency = %s THEN amount ELSE 0 END) AS d_' . $lc;
				$args[] = $code;
			}
			$tJoin = ' LEFT JOIN (SELECT user_id' . $dIn . ' FROM ' . $ctx['batches'] . " WHERE source <> 'legacy_migration' GROUP BY user_id) td ON td.user_id = u.ID";
			foreach ( $codes as $code ) {
				$lc     = strtolower( $code );
				$sIn   .= ', SUM(CASE WHEN bb.currency = %s THEN un.amount ELSE 0 END) AS s_' . $lc;
				$args[] = $code;
			}
			$tJoin .= ' LEFT JOIN (SELECT un.user_id' . $sIn . ' FROM ' . $ctx['usages'] . ' un INNER JOIN ' . $ctx['batches'] . " bb ON bb.id = un.batch_id WHERE un.kind = 'spend' GROUP BY un.user_id) ts ON ts.user_id = u.ID";
			foreach ( $codes as $code ) {
				$lc    = strtolower( $code );
				$tSel .= ', COALESCE(td.d_' . $lc . ', 0) AS deposits_' . $lc . ', COALESCE(ts.s_' . $lc . ', 0) AS spent_' . $lc;
			}
		}

		// Last activity: newest history row or batch.
		$aSrc = 'SELECT user_id, created_at AS at FROM ' . $ctx['batches'];
		if ( '' !== $ctx['tx'] && in_array( 'date', $ctx['tx_cols'], true ) ) {
			// `date` is a TIMESTAMP read in the session time zone; batches hold UTC text. Bring both to UTC.
			$aSrc .= " UNION ALL SELECT user_id, COALESCE(CONVERT_TZ(date, @@session.time_zone, '+00:00'), date) AS at FROM " . $ctx['tx'] . ' WHERE 1=1' . $ctx['tx_where'];
		}
		$aJoin = ' LEFT JOIN (SELECT user_id, MAX(at) AS last_at FROM (' . $aSrc . ') x GROUP BY user_id) a ON a.user_id = u.ID';

		$bal  = array();
		$oSel = '';
		foreach ( $codes as $code ) {
			$lc     = strtolower( $code );
			$oSel  .= ', COALESCE(b.c_' . $lc . ', 0) AS ' . $lc . '_balance';
			$bal[]  = 'COALESCE(b.c_' . $lc . ', 0)';
		}
		$activeExpr = empty( $bal ) ? '0' : '((' . implode( ' + ', $bal ) . ') > 0)';
		$select     = 'SELECT u.ID AS user_id, u.user_login, u.user_email, u.user_registered' . $oSel . $tSel
			. ', COALESCE(b.cb, 0) AS cashback_total, COALESCE(b.exp_soon, 0) AS expiring_total, a.last_at, ' . $activeExpr . ' AS active_flag'
			. ' FROM ' . $ctx['users'] . ' u LEFT JOIN ' . $b . ' ON b.user_id = u.ID' . $tJoin . $aJoin;

		// WHERE: wallet users, then the user-level filters.
		$walletUsers = 'SELECT user_id FROM ' . $ctx['batches'] . ( '' !== $ctx['tx'] ? ' UNION SELECT user_id FROM ' . $ctx['tx'] . ' WHERE 1=1' . $ctx['tx_where'] : '' );
		$where       = ' WHERE u.ID IN (' . $walletUsers . ')';
		if ( '' !== $f['q'] ) {
			$like  = '%' . self::escLike( ltrim( $f['q'], '#' ) ) . '%';
			$where .= ' AND (u.user_login LIKE %s OR u.user_email LIKE %s OR u.display_name LIKE %s';
			array_push( $args, $like, $like, $like );
			if ( preg_match( '/^#?\d{1,19}$/D', $f['q'] ) ) {
				$where .= ' OR u.ID = %d';
				$args[] = (int) ltrim( $f['q'], '#' );
			}
			$where .= ')';
		}
		if ( '' !== $f['role'] ) {
			$where .= ' AND u.ID IN (SELECT user_id FROM ' . $ctx['usermeta'] . ' WHERE meta_key = %s AND meta_value LIKE %s)';
			$args[] = $ctx['cap_key'];
			$args[] = '%' . self::escLike( '"' . $f['role'] . '"' ) . '%';
		}
		if ( 'pending' === $f['withdrawal'] ) {
			$where .= ' AND u.ID IN (SELECT user_id FROM ' . $ctx['withdrawals'] . " WHERE status = 'pending')";
		}
		foreach ( array( 'reg_from_utc' => '>=', 'reg_to_utc' => '<' ) as $k => $op ) {
			if ( ! empty( $ctx[ $k ] ) ) {
				$where .= ' AND u.user_registered ' . $op . ' %s';
				$args[] = $ctx[ $k ];
			}
		}

		// HAVING: filters on computed values (the select aliases).
		$having = array();
		$lc     = strtolower( $f['currency'] );
		if ( 'active' === $f['status'] ) {
			$having[] = 'active_flag = 1';
		} elseif ( 'empty' === $f['status'] ) {
			$having[] = 'active_flag = 0';
		}
		if ( '' !== $lc ) {
			foreach ( array( 'bal' => $lc . '_balance', 'dep' => 'deposits_' . $lc, 'spent' => 'spent_' . $lc ) as $p => $col ) {
				if ( null !== $f[ $p . '_min' ] ) {
					$having[] = $col . ' >= %s';
					$args[]   = $f[ $p . '_min' ];
				}
				if ( null !== $f[ $p . '_max' ] ) {
					$having[] = $col . ' <= %s';
					$args[]   = $f[ $p . '_max' ];
				}
			}
		}
		if ( 'yes' === $f['cashback'] ) {
			$having[] = 'cashback_total > 0';
		} elseif ( 'no' === $f['cashback'] ) {
			$having[] = 'cashback_total = 0';
		}
		if ( $f['expiring'] > 0 ) {
			$having[] = 'expiring_total > 0';
		}
		foreach ( array( 'act_from_utc' => '>=', 'act_to_utc' => '<' ) as $k => $op ) {
			if ( ! empty( $ctx[ $k ] ) ) {
				$having[] = 'last_at ' . $op . ' %s';
				$args[]   = $ctx[ $k ];
			}
		}
		$hav = empty( $having ) ? '' : ' HAVING ' . implode( ' AND ', $having );

		$sorts = self::sorts( $codes );
		$sort  = isset( $sorts[ $f['sort'] ] ) ? $sorts[ $f['sort'] ] : array( 'u.ID', 'ASC' );
		$per   = in_array( (int) $f['per_page'], self::PER_PAGE_CHOICES, true ) ? (int) $f['per_page'] : WalletRows::PER_PAGE;
		$base  = $select . $where . $hav;
		$sql   = $base . ' ORDER BY ' . $sort[0] . ' ' . ( 'DESC' === $sort[1] ? 'DESC' : 'ASC' ) . ', u.ID ASC LIMIT %d OFFSET %d';
		return array(
			'sql'        => $sql,
			'args'       => array_merge( $args, array( $per, max( 0, ( $page - 1 ) * $per ) ) ),
			'count_sql'  => 'SELECT COUNT(*) FROM (' . $base . ') q',
			'count_args' => $args,
		);
	}

	/** @param string[] $codes Currency codes. @return string[] Only 3-letter upper-case codes. */
	private static function codes( array $codes ): array {
		return array_values( array_filter( array_map( 'strval', $codes ), static function ( $c ) {
			return 1 === preg_match( '/^[A-Z]{3}$/D', $c );
		} ) );
	}

	/** Non-negative amount with at most 2 decimals, as a plain decimal string; null when empty or invalid. */
	private static function amount( string $raw ): ?string {
		if ( ! preg_match( '/^\d{1,10}(\.\d{1,2})?$/D', $raw ) ) {
			return null;
		}
		return Money::fromDecimalString( $raw )->toDecimalString( 2 );
	}

	/** A real calendar date "Y-m-d", else ''. */
	private static function date( string $raw ): string {
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $raw, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return '';
		}
		return $raw;
	}

	/** Same as wpdb::esc_like (pure). */
	private static function escLike( string $s ): string {
		return addcslashes( $s, '_%\\' );
	}
}
