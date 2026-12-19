<?php
/**
 * Everything the wallet does, for a connector plugin on the same site (Social). No HTTP: the connector calls the
 * drwallet_* functions (includes/functions.php), which call this class. Behind the `connector` switch (off by default):
 * while it is off every function answers `feature_disabled` and nothing is announced.
 *
 * Every method returns an array and never throws: {ok:true, ...} or {ok:false, error:<code>, message:<English>}.
 * Writes need Settings > Connector access = "Read and control", a current WordPress user who can manage WooCommerce
 * (the connector's service user) and `actor` = {platform, id, name}: the person in Social, written to the audit log.
 * Each write runs the same code as the matching screen, so every rule of the site applies.
 *
 * The contract (names, fields, error codes, events) is docs/connector.md.
 *
 * @package DrWallet
 */

namespace DrWallet\Connector;

use DrWallet\Admin\AdminQueries;
use DrWallet\Admin\WalletFilters;
use DrWallet\Admin\WalletsAdmin;
use DrWallet\Allocator;
use DrWallet\Codes\CodeCustomers;
use DrWallet\Codes\CodeRejected;
use DrWallet\Codes\CodeRules;
use DrWallet\Codes\CodeService;
use DrWallet\Codes\GiftProduct;
use DrWallet\Codes\OrderGift;
use DrWallet\Codes\Redeem;
use DrWallet\Currency;
use DrWallet\FeatureDisabled;
use DrWallet\FeatureGate;
use DrWallet\Features;
use DrWallet\InsufficientBalance;
use DrWallet\InvalidOperation;
use DrWallet\Ledger;
use DrWallet\LegacyTx;
use DrWallet\Money;
use DrWallet\NotAuthorized;
use DrWallet\PlatformCredits;
use DrWallet\PlatformError;
use DrWallet\Plugin;
use DrWallet\Rules\RuleConfig;
use DrWallet\Settings;
use DrWallet\Tables;
use DrWallet\WithdrawGate;

final class Connector {

	/** Version of this contract (docs/connector.md). */
	const CONTRACT = '1.7';

	/** Option prefix of the remembered answers of calls sent with a ref (codes, gift codes, redemptions). */
	const REF_OPTION = 'dr_wallet_conn_ref_';

	/* ------------------------------------------------------------------ */
	/* Gate and envelope                                                  */
	/* ------------------------------------------------------------------ */

	private static function fail( string $code, string $message, array $extra = array() ): array {
		return array( 'ok' => false, 'error' => $code, 'message' => $message ) + $extra;
	}

	/** Read call: the switch must be on and the wallet running. */
	private function read( callable $work ): array {
		if ( ! Plugin::ready() ) {
			return self::fail( 'unavailable', 'Dr Wallet is not running on this site.' );
		}
		if ( ! Features::enabled( 'connector' ) ) {
			return self::fail( 'feature_disabled', 'The connector is turned off in Dr Wallet settings.' );
		}
		return $this->guard( $work );
	}

	/**
	 * Write call: also "Read and control", the service user's capability and a valid actor (written to the audit log).
	 *
	 * @param mixed $actor {platform, id, name}.
	 */
	private function control( $actor, callable $work ): array {
		$via = Input::actor( $actor );
		return $this->read(
			function () use ( $via, $work ) {
				if ( 'control' !== Settings::connector_mode() ) {
					return self::fail( 'read_only', 'The connector has read-only access (Dr Wallet settings).' );
				}
				if ( get_current_user_id() <= 0 || ! current_user_can( 'manage_woocommerce' ) ) {
					return self::fail( 'not_allowed', 'The connector must run as a WordPress user who can manage WooCommerce.' );
				}
				if ( null === $via ) {
					return self::fail( 'invalid_actor', 'actor must be {platform, id, name}: platform a-z0-9_- (1-20), id 1-64 characters.' );
				}
				return Context::run( $via, $work );
			}
		);
	}

	private function guard( callable $work ): array {
		try {
			return $work();
		} catch ( PlatformError $e ) {
			return self::fail( $e->errorCode, $e->getMessage() );
		} catch ( FeatureDisabled $e ) {
			return self::fail( 'feature_disabled', 'This part of the wallet is turned off in Dr Wallet settings.' );
		} catch ( NotAuthorized $e ) {
			return self::fail( 'not_allowed', 'The connector user is not allowed to do this.' );
		} catch ( InsufficientBalance $e ) {
			return self::fail( 'insufficient_balance', 'Insufficient balance. Nothing was changed.' );
		} catch ( \DrWallet\WalletFrozen $e ) {
			return self::fail( 'wallet_frozen', 'The customer\'s wallet is frozen until an admin reviews it.' );
		} catch ( InvalidOperation $e ) {
			return self::fail( 'conflict', $e->getMessage() );
		} catch ( \InvalidArgumentException $e ) {
			return self::fail( 'invalid_input', $e->getMessage() );
		} catch ( \Throwable $e ) {
			error_log( 'Dr Wallet connector: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			return self::fail( 'internal_error', 'The wallet could not do this. Nothing was changed.' );
		}
	}

	/** User id from an id, {id}, {email} or {phone}. @throws PlatformError */
	private function user( $raw ): int {
		list( $kind, $value ) = PlatformCredits::userRef( $raw, Settings::phone_digits() );
		$id = PlatformCredits::resolveUser( $kind, $value );
		if ( -1 === $id ) {
			throw new PlatformError( 'user_not_found', 'More than one account matches this email or phone; send the user id.' );
		}
		if ( $id <= 0 ) {
			throw new PlatformError( 'user_not_found', 'No customer account matches this user.' );
		}
		return $id;
	}

	/** @throws PlatformError */
	private static function currency( $raw ): string {
		$c = is_string( $raw ) ? strtoupper( trim( $raw ) ) : '';
		if ( ! Currency::isSupported( $c ) ) {
			throw new PlatformError( 'invalid_currency', 'currency must be one of: ' . implode( ', ', Currency::all() ) . '.' );
		}
		return $c;
	}

	/** @param array $args Raw args. @param mixed $default @return mixed */
	private static function arg( array $args, string $k, $default = null ) {
		return array_key_exists( $k, $args ) ? $args[ $k ] : $default;
	}

	/* ------------------------------------------------------------------ */
	/* Remembered answers (calls sent with a ref)                          */
	/* ------------------------------------------------------------------ */

	/**
	 * Run $work once per (operation, ref). A repeat with the same input answers the first result with duplicate = true
	 * (secrets such as a new code are never stored, so they are not in a repeated answer); a repeat with other input is
	 * ref_conflict; a call still running is `busy`.
	 *
	 * @param array    $fingerprint Input that defines "the same call".
	 * @param callable $work        Returns the answer; [ 'store' => array, 'answer' => array ] keeps secrets out of storage.
	 */
	/** A settings value as the settings form sends it: booleans (and "true" / "yes" / "on"...) become "1" / "0". */
	private static function formValue( $v ): string {
		if ( is_bool( $v ) ) {
			return $v ? '1' : '0';
		}
		if ( ! is_scalar( $v ) ) {
			return '';
		}
		$l = strtolower( trim( (string) $v ) );
		if ( in_array( $l, array( 'true', 'yes', 'on' ), true ) ) {
			return '1';
		}
		return in_array( $l, array( 'false', 'no', 'off' ), true ) ? '0' : (string) $v;
	}

	/** Store a ref's first state atomically (add_option() is not atomic): false when the ref is already there. */
	private static function claimRef( string $key, array $value ): bool {
		global $wpdb;
		$ok = 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $key, maybe_serialize( $value ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		wp_cache_delete( 'notoptions', 'options' ); // The option API must see the row written behind its back.
		wp_cache_delete( $key, 'options' );
		return $ok;
	}

	private function once( string $op, ?string $ref, array $fingerprint, callable $work ): array {
		if ( null === $ref ) {
			$res = $work();
			return isset( $res['answer'] ) ? $res['answer'] : $res;
		}
		$key = self::REF_OPTION . md5( $op . '|' . $ref );
		$fp  = hash( 'sha256', (string) wp_json_encode( $fingerprint ) );
		if ( ! self::claimRef( $key, array( 'state' => 'running', 'fp' => $fp, 'at' => time() ) ) ) {
			wp_cache_delete( $key, 'options' );
			$seen = get_option( $key );
			if ( ! is_array( $seen ) || ! isset( $seen['fp'] ) ) {
				return self::fail( 'busy', 'This ref is being processed. Try again in a moment.' );
			}
			if ( ! hash_equals( (string) $seen['fp'], $fp ) ) {
				return self::fail( 'ref_conflict', 'This ref was already used for a different call.' );
			}
			if ( 'done' !== ( isset( $seen['state'] ) ? $seen['state'] : '' ) ) {
				if ( (int) ( $seen['at'] ?? 0 ) < time() - 600 ) {
					// The first call stopped half-way (a timeout): what it did is unknown, so it is not run again blindly.
					return self::fail( 'ref_stuck', 'The first call with this ref stopped before it finished. Check what it did, then send it again with a new ref if needed.' );
				}
				return self::fail( 'busy', 'This ref is being processed. Try again in a moment.' );
			}
			return array( 'duplicate' => true ) + ( isset( $seen['result'] ) && is_array( $seen['result'] ) ? $seen['result'] : array( 'ok' => true ) );
		}
		$res = null;
		try {
			$res = $work();
		} finally {
			if ( ! is_array( $res ) || ( isset( $res['answer'] ) ? empty( $res['answer']['ok'] ) : empty( $res['ok'] ) ) ) {
				delete_option( $key ); // Nothing was done: the same ref may be sent again.
			}
		}
		$answer = isset( $res['answer'] ) ? $res['answer'] : $res;
		if ( empty( $answer['ok'] ) ) {
			return $answer;
		}
		$stored = isset( $res['store'] ) ? $res['store'] : $answer;
		update_option( $key, array( 'state' => 'done', 'fp' => $fp, 'at' => time(), 'result' => $stored ), false );
		return array( 'duplicate' => false ) + $answer;
	}

	/* ------------------------------------------------------------------ */
	/* Status                                                             */
	/* ------------------------------------------------------------------ */

	/** Works even while the connector is off (health check). */
	public function status(): array {
		$on = Plugin::ready() && Features::enabled( 'connector' );
		return array(
			'ok'                   => true,
			'version'              => defined( 'DRWALLET_VERSION' ) ? (string) DRWALLET_VERSION : '',
			'contract'             => self::CONTRACT,
			'running'              => Plugin::ready(),
			'connector'            => $on,
			'mode'                 => $on ? Settings::connector_mode() : 'off',
			'mute_customer_emails' => $on && Settings::mute_customer_emails(),
			'can_write'            => $on && 'control' === Settings::connector_mode() && get_current_user_id() > 0 && current_user_can( 'manage_woocommerce' ),
			'features'             => Plugin::ready() ? Features::all() : array(),
			'currencies'           => Currency::all(),
			'base_currency'        => Currency::base(),
			'timezone'             => function_exists( 'wp_timezone_string' ) ? wp_timezone_string() : 'UTC',
			'transaction_types'    => TxType::CODES,
			'event_types'          => Events::TYPES,
		);
	}

	/* ------------------------------------------------------------------ */
	/* Phase 1: wallets, history, totals, credit / debit                   */
	/* ------------------------------------------------------------------ */

	/** Balance data of one user (also sent with the balance.changed event). */
	public static function balanceOf( int $uid ): array {
		$ledger = Plugin::ledger();
		$now    = $ledger->now();
		$out    = array();
		foreach ( Currency::all() as $c ) {
			$out[ $c ] = array(
				'balance'      => $ledger->balance( $uid, $c, $now )->toDecimalString( 2 ),
				'cashback'     => $ledger->cashbackBalance( $uid, $c, $now )->toDecimalString( 2 ),
				'withdrawable' => $ledger->withdrawableBalance( $uid, $c, $now )->toDecimalString( 2 ),
			);
		}
		return array( 'user_id' => $uid, 'balances' => $out );
	}

	/** @param mixed $user Id, {id}, {email} or {phone}. */
	public function wallet( $user ): array {
		return $this->read(
			function () use ( $user ) {
				$uid   = $this->user( $user );
				$now   = Plugin::ledger()->now();
				$parts = array();
				foreach ( Allocator::sort( Plugin::store()->activeBatches( $uid, null, $now ) ) as $b ) {
					if ( Money::fromDecimalString( (string) $b['remaining'] )->isPositive() ) {
						$parts[] = Views::credit( $b );
					}
				}
				$u   = get_userdata( $uid );
				$wds = array();
				foreach ( ( new \DrWallet\WpdbWithdrawalReader() )->forUser( $uid, 20 ) as $w ) {
					$wds[] = Views::withdrawal( $w + array( 'user_id' => $uid ) );
				}
				return array(
					'ok'          => true,
					'user'        => array(
						'id'         => $uid,
						'name'       => $u ? (string) $u->display_name : '',
						'email'      => $u ? (string) $u->user_email : '',
						'registered' => $u ? Input::iso( $u->user_registered ) : null,
					),
				) + self::balanceOf( $uid ) + array(
					'credits'     => $parts, // Spending order: soonest expiry first.
					'withdrawals' => $wds,
					'can_withdraw' => WithdrawGate::permits( $uid, Features::enabled( 'withdrawals' ), Settings::withdraw_gate() ),
					'frozen'       => \DrWallet\WalletFreeze::isFrozen( $uid ) ? \DrWallet\WalletFreeze::info( $uid ) : null,
				);
			}
		);
	}

	/**
	 * The Wallets screen list: same filters and sort.
	 *
	 * @param array $args q, status (active|empty), currency, balance_min/max, deposits_min/max, spent_min/max,
	 *                    cashback (yes|no), expiring (7|30|90), withdrawal (pending), role, registered_from/to,
	 *                    active_from/to (Y-m-d, site time), sort (see docs), page, per_page (20|50|100|200).
	 */
	public function wallets( array $args = array() ): array {
		return $this->read(
			function () use ( $args ) {
				$map = array(
					'q' => 'wq', 'status' => 'wstatus', 'currency' => 'wcur', 'balance_min' => 'wbal_min', 'balance_max' => 'wbal_max',
					'deposits_min' => 'wdep_min', 'deposits_max' => 'wdep_max', 'spent_min' => 'wspent_min', 'spent_max' => 'wspent_max',
					'cashback' => 'wcb', 'expiring' => 'wexp', 'withdrawal' => 'wwd', 'role' => 'wrole',
					'registered_from' => 'wreg_from', 'registered_to' => 'wreg_to', 'active_from' => 'wact_from', 'active_to' => 'wact_to',
					'sort' => 'wsort', 'per_page' => 'wper',
				);
				$in = array();
				foreach ( $map as $k => $w ) {
					if ( isset( $args[ $k ] ) && is_scalar( $args[ $k ] ) ) {
						$in[ $w ] = (string) $args[ $k ];
					}
				}
				$codes = Currency::all();
				$roles = array_keys( function_exists( 'wp_roles' ) ? wp_roles()->get_names() : array() );
				$f     = WalletFilters::parse( $in, $codes, $roles );
				$page  = Input::page( self::arg( $args, 'page', 1 ) );
				$res   = ( new WalletsAdmin() )->filtered( $f, $page );
				if ( $res['error'] ) {
					return self::fail( 'internal_error', 'The wallets list could not be loaded.' );
				}
				$items = array();
				foreach ( $res['rows'] as $r ) {
					$uid  = (int) $r['user_id'];
					$u    = get_userdata( $uid );
					$bal  = array();
					$dep  = array();
					$spt  = array();
					foreach ( $codes as $c ) {
						$lc        = strtolower( $c );
						$bal[ $c ] = Views::money( isset( $r[ $lc . '_balance' ] ) ? $r[ $lc . '_balance' ] : '0' );
						$dep[ $c ] = Views::money( isset( $r[ 'deposits_' . $lc ] ) ? $r[ 'deposits_' . $lc ] : '0' );
						$spt[ $c ] = Views::money( isset( $r[ 'spent_' . $lc ] ) ? $r[ 'spent_' . $lc ] : '0' );
					}
					$items[] = array(
						'user_id'       => $uid,
						'login'         => (string) $r['user_login'],
						'name'          => $u ? (string) $u->display_name : '',
						'email'         => (string) $r['user_email'],
						'registered'    => Input::iso( $r['user_registered'] ),
						'last_activity' => Input::iso( isset( $r['last_at'] ) ? $r['last_at'] : null ),
						'active'        => ! empty( $r['active_flag'] ),
						'balances'      => $bal,
						'deposits'      => $dep,
						'spent'         => $spt,
						'has_cashback'  => Money::fromNumeric( (string) ( isset( $r['cashback_total'] ) ? $r['cashback_total'] : '0' ) )->isPositive(),
						'expiring_soon' => Money::fromNumeric( (string) ( isset( $r['expiring_total'] ) ? $r['expiring_total'] : '0' ) )->isPositive(),
					);
				}
				return array(
					'ok'       => true,
					'page'     => $page,
					'per_page' => (int) $f['per_page'],
					'total'    => (int) $res['total'],
					'sort'     => $f['sort'],
					'sorts'    => array_keys( WalletFilters::sorts( $codes ) ),
					'items'    => $items,
				);
			}
		);
	}

	/**
	 * History, newest first, by cursor: one customer (`user`) or every customer.
	 *
	 * @param array $args user (optional), cursor (the next_cursor of the previous page), limit (1-100, default 20).
	 */
	public function transactions( array $args = array() ): array {
		return $this->read(
			function () use ( $args ) {
				$uid    = null === self::arg( $args, 'user' ) ? 0 : $this->user( $args['user'] );
				$cursor = Input::cursor( self::arg( $args, 'cursor', 0 ) );
				$limit  = Input::limit( self::arg( $args, 'limit', Input::DEFAULT_LIMIT ) );
				global $wpdb;
				$table = Tables::legacy_transactions();
				$cols  = array_map( 'strval', (array) $wpdb->get_col( 'SHOW COLUMNS FROM ' . $table, 0 ) );
				if ( empty( $cols ) ) {
					return array( 'ok' => true, 'items' => array(), 'next_cursor' => null );
				}
				$where = '1=1' . ( in_array( 'deleted', $cols, true ) ? ' AND deleted = 0' : '' ) . Tables::legacyBlogClause( $cols );
				$vals  = array();
				if ( $uid > 0 ) {
					$where .= ' AND user_id = %d';
					$vals[] = $uid;
				}
				if ( $cursor > 0 ) {
					$where .= ' AND transaction_id < %d';
					$vals[] = $cursor;
				}
				$vals[] = $limit + 1;
				$utc    = in_array( 'date', $cols, true ) ? ", COALESCE(CONVERT_TZ(date, @@session.time_zone, '+00:00'), date) AS date_utc" : '';
				$rows   = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT *' . $utc . ' FROM ' . $table . ' WHERE ' . $where . ' ORDER BY transaction_id DESC LIMIT %d', $vals ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL -- fixed fragments with placeholders.
				$more   = count( $rows ) > $limit;
				$rows   = array_slice( $rows, 0, $limit );
				$fb     = Plugin::ledger()->legacyCurrency();
				$items  = array();
				foreach ( $rows as $r ) {
					$items[] = Views::transaction( $r, $fb );
				}
				$last = end( $items );
				return array(
					'ok'          => true,
					'items'       => $items,
					'next_cursor' => $more && $last ? (int) $last['id'] : null,
				);
			}
		);
	}

	/** Figures for the top of the wallet page in Social. Days are counted in the site's time zone. */
	public function totals(): array {
		return $this->read(
			function () {
				global $wpdb;
				$now   = Plugin::ledger()->now();
				$in30  = gmdate( 'Y-m-d H:i:s', strtotime( $now . ' UTC' ) + 30 * DAY_IN_SECONDS );
				$today = get_gmt_from_date( current_time( 'Y-m-d' ) . ' 00:00:00' );
				$B     = Tables::batches();
				$U     = Tables::usages();
				$W     = Tables::withdrawals();
				$cur   = array();
				foreach ( Currency::all() as $c ) {
					$cur[ $c ] = array(
						'balance' => '0.00', 'cashback_open' => '0.00', 'expiring_30_days' => '0.00',
						'topup_today' => '0.00', 'credited_today' => '0.00', 'spent_today' => '0.00',
						'withdrawals_pending' => 0, 'withdrawals_pending_amount' => '0.00',
					);
				}
				$set = static function ( array $rows, array $fields ) use ( &$cur ) {
					foreach ( $rows as $r ) {
						$c = strtoupper( (string) $r['currency'] );
						if ( ! isset( $cur[ $c ] ) ) {
							continue;
						}
						foreach ( $fields as $col => $key ) {
							$cur[ $c ][ $key ] = is_int( $cur[ $c ][ $key ] ) ? (int) $r[ $col ] : Views::money( $r[ $col ] );
						}
					}
				};
				$live = "status = 'active' AND remaining > 0 AND (expires_at IS NULL OR expires_at > %s)";
				$set(
					(array) $wpdb->get_results( $wpdb->prepare( "SELECT currency, SUM(remaining) AS bal, SUM(CASE WHEN source IN ('cashback','platform_cashback') THEN remaining ELSE 0 END) AS cb, SUM(CASE WHEN expires_at IS NOT NULL AND expires_at <= %s THEN remaining ELSE 0 END) AS exp FROM {$B} WHERE {$live} GROUP BY currency", $in30, $now ), ARRAY_A ), // phpcs:ignore WordPress.DB.PreparedSQL
					array( 'bal' => 'balance', 'cb' => 'cashback_open', 'exp' => 'expiring_30_days' )
				);
				$set(
					(array) $wpdb->get_results( $wpdb->prepare( "SELECT currency, SUM(CASE WHEN source = 'topup' THEN amount ELSE 0 END) AS topup, SUM(amount) AS credited FROM {$B} WHERE created_at >= %s AND source <> 'legacy_migration' GROUP BY currency", $today ), ARRAY_A ), // phpcs:ignore WordPress.DB.PreparedSQL
					array( 'topup' => 'topup_today', 'credited' => 'credited_today' )
				);
				$set(
					(array) $wpdb->get_results( $wpdb->prepare( "SELECT b.currency AS currency, SUM(u.amount) AS spent FROM {$U} u INNER JOIN {$B} b ON b.id = u.batch_id WHERE u.kind = 'spend' AND u.created_at >= %s GROUP BY b.currency", $today ), ARRAY_A ), // phpcs:ignore WordPress.DB.PreparedSQL
					array( 'spent' => 'spent_today' )
				);
				$set(
					(array) $wpdb->get_results( "SELECT currency, COUNT(*) AS n, SUM(amount) AS amt FROM {$W} WHERE status = 'pending' GROUP BY currency", ARRAY_A ), // phpcs:ignore WordPress.DB.PreparedSQL
					array( 'n' => 'withdrawals_pending', 'amt' => 'withdrawals_pending_amount' )
				);
				$wallets = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT user_id) FROM {$B} WHERE {$live}", $now ) ); // phpcs:ignore WordPress.DB.PreparedSQL
				return array(
					'ok'                  => true,
					'as_of'               => Input::iso( $now ),
					'day_starts_at'       => Input::iso( $today ),
					'wallets_with_balance' => $wallets,
					'currencies'          => $cur,
				);
			}
		);
	}

	/**
	 * Credit or debit by hand (the Wallets screen's adjust form). Once per ref.
	 *
	 * @param array $args user, op (credit|debit), amount ("12.50"), currency, expires_at (credit only: ISO 8601 with its
	 *                    zone; absent = open), reason, ref, actor.
	 */
	public function adjust( array $args ): array {
		return $this->control(
			self::arg( $args, 'actor' ),
			function () use ( $args ) {
				$uid    = $this->user( self::arg( $args, 'user' ) );
				$op     = self::arg( $args, 'op' );
				$amount = Input::amount( self::arg( $args, 'amount' ) );
				$ref    = Input::ref( self::arg( $args, 'ref' ) );
				$reason = Input::text( self::arg( $args, 'reason', '' ) );
				if ( ! in_array( $op, array( 'credit', 'debit' ), true ) ) {
					return self::fail( 'invalid_input', 'op must be credit or debit.' );
				}
				if ( null === $amount ) {
					return self::fail( 'invalid_amount', 'amount must be a decimal string greater than 0 with at most 2 decimals.' );
				}
				if ( null === $ref ) {
					return self::fail( 'invalid_ref', 'ref is required: 1-100 printable characters, no spaces.' );
				}
				$currency = self::currency( self::arg( $args, 'currency' ) );
				$expires  = null;
				if ( null !== self::arg( $args, 'expires_at' ) ) {
					$expires = Input::utc( $args['expires_at'] );
					if ( 'credit' !== $op || null === $expires || strcmp( $expires, Plugin::ledger()->now() ) <= 0 ) {
						return self::fail( 'invalid_expires_at', 'expires_at is for credits only: a future ISO 8601 date-time with its zone.' );
					}
				}
				$key = 'connector:adjust:' . sha1( $ref ); // Hashed: refs differing only in case are different refs.
				$fp  = hash( 'sha256', implode( '|', array( $uid, $op, $amount, $currency, (string) $expires ) ) );
				$old = Plugin::store()->findOperation( $key );
				if ( array() === $old ) {
					return self::fail( 'busy', 'This ref is being processed. Try again in a moment.' );
				}
				if ( null !== $old && ( ! isset( $old['_fp'] ) || ! hash_equals( (string) $old['_fp'], $fp ) ) ) {
					return self::fail( 'ref_conflict', 'This ref was already used for a different adjustment.' );
				}
				$text = '' === $reason ? '' : ': ' . $reason;
				$opts = array(
					'idempotency_key' => $key,
					'actor_id'        => get_current_user_id(),
					'reason'          => $reason,
					'details'         => ( 'credit' === $op ? 'Manual credit (Social)' : 'Manual debit (Social)' ) . $text,
					'result_extra'    => array( '_fp' => $fp ),
				);
				$res = 'credit' === $op
					? Plugin::ledger()->credit( $uid, $currency, $amount, 'admin', $opts + array( 'expires_at' => $expires ) )
					: Plugin::ledger()->debit( $uid, $currency, $amount, $opts );
				if ( ! isset( $res['_fp'] ) || ! hash_equals( (string) $res['_fp'], $fp ) ) {
					return self::fail( 'ref_conflict', 'This ref was already used for a different adjustment.' );
				}
				return array(
					'ok'             => true,
					'duplicate'      => null !== $old,
					'op'             => $op,
					'user_id'        => $uid,
					'currency'       => $currency,
					'amount'         => Views::money( $amount ),
					'transaction_id' => isset( $res['transaction_id'] ) ? (int) $res['transaction_id'] : null,
					'balance'        => Plugin::ledger()->balance( $uid, $currency )->toDecimalString( 2 ),
				);
			}
		);
	}

	/* ------------------------------------------------------------------ */
	/* Phase 2: codes                                                     */
	/* ------------------------------------------------------------------ */

	/** @param array $args search, type, status, page, per_page (1-100). */
	public function codes( array $args = array() ): array {
		return $this->read(
			function () use ( $args ) {
				$page = Input::page( self::arg( $args, 'page', 1 ) );
				$per  = Input::limit( self::arg( $args, 'per_page', Input::DEFAULT_LIMIT ) );
				$f    = array();
				foreach ( array( 'search', 'type', 'status' ) as $k ) {
					if ( isset( $args[ $k ] ) && is_scalar( $args[ $k ] ) && '' !== (string) $args[ $k ] ) {
						$f[ $k ] = (string) $args[ $k ];
					}
				}
				if ( isset( $f['type'] ) && ! in_array( $f['type'], CodeRules::TYPES, true ) ) {
					return self::fail( 'invalid_input', 'type must be one of: ' . implode( ', ', CodeRules::TYPES ) . '.' );
				}
				if ( isset( $f['status'] ) && ! in_array( $f['status'], CodeRules::STATUSES, true ) ) {
					return self::fail( 'invalid_input', 'status must be one of: ' . implode( ', ', CodeRules::STATUSES ) . '.' );
				}
				$res   = Plugin::codes()->listCodes( $f, $page, $per );
				$items = array();
				foreach ( $res['rows'] as $r ) {
					$items[] = Views::code( $r );
				}
				return array( 'ok' => true, 'page' => $page, 'per_page' => $per, 'total' => (int) $res['total'], 'items' => $items );
			}
		);
	}

	/** One code with its uses. */
	public function code( $id ): array {
		return $this->read(
			function () use ( $id ) {
				$row = is_numeric( $id ) ? Plugin::codes()->getCode( (int) $id ) : null;
				if ( null === $row ) {
					return self::fail( 'not_found', 'No code has this id.' );
				}
				$usages = Plugin::codes()->usages( (int) $id );
				$sum    = CodeService::usageSummary( $usages );
				$uses   = array();
				foreach ( $usages as $u ) {
					$uses[] = array(
						'kind'       => (string) $u['kind'],
						'user_id'    => (int) $u['user_id'],
						'order_id'   => empty( $u['order_id'] ) ? null : (int) $u['order_id'],
						'amount'     => null === $u['amount'] || '' === (string) $u['amount'] ? null : Views::money( $u['amount'] ),
						'currency'   => null === $u['currency'] ? null : (string) $u['currency'],
						'created_at' => Input::iso( $u['created_at'] ),
					);
				}
				$totals = array();
				foreach ( $sum['totals'] as $c => $m ) {
					$totals[ $c ] = $m->toDecimalString( 2 );
				}
				return array(
					'ok'      => true,
					'code'    => Views::code( $row ),
					'summary' => array( 'uses' => $sum['uses'], 'customers' => $sum['customers'], 'totals' => $totals ),
					'usages'  => $uses,
				);
			}
		);
	}

	/**
	 * Create codes (the Create codes form). The plaintext codes are in THIS answer only (never stored; a repeat with the
	 * same ref answers the ids without the codes).
	 *
	 * @param array $args type (wallet_credit|cart_discount|gift_card_game), value, currency, discount_kind (percent|fixed),
	 *                    product_id (gift card: product or variation id), max_uses (default 1; 0 = unlimited), valid_from,
	 *                    valid_until (ISO 8601 with zone), name, notes, count (1-500), rules (see docs), locked_user,
	 *                    customers_mode (none|shared|each), customers (user ids), email_customers (each), ref, actor.
	 */
	public function codeCreate( array $args ): array {
		return $this->control(
			self::arg( $args, 'actor' ),
			function () use ( $args ) {
				$type = (string) self::arg( $args, 'type', '' );
				if ( ! FeatureGate::codesAllowed( Features::all(), in_array( $type, CodeRules::TYPES, true ) ? $type : null ) ) {
					return self::fail( 'feature_disabled', 'Codes, or this code type, are turned off in Dr Wallet settings.' );
				}
				$ref = null === self::arg( $args, 'ref' ) ? null : Input::ref( $args['ref'] );
				if ( null !== self::arg( $args, 'ref' ) && null === $ref ) {
					return self::fail( 'invalid_ref', 'ref must be 1-100 printable characters, no spaces.' );
				}
				$rules = is_array( self::arg( $args, 'rules' ) ) ? $args['rules'] : array();
				if ( ! Features::enabled( 'code_cashback' ) ) {
					unset( $rules['cashback_kind'], $rules['cashback_value'], $rules['cashback_max'], $rules['cashback_days'], $rules['cashback_until'] );
				}
				if ( ! Features::enabled( 'code_period_limit' ) ) {
					unset( $rules['period'], $rules['period_uses'] );
				}
				$dates = array();
				foreach ( array( 'valid_from', 'valid_until' ) as $k ) {
					$dates[ $k ] = '';
					if ( null !== self::arg( $args, $k ) && '' !== $args[ $k ] ) {
						$d = Input::utc( $args[ $k ] );
						if ( null === $d ) {
							return self::fail( 'invalid_input', $k . ' must be an ISO 8601 date-time with its zone.', array( 'fields' => array( $k => 'Enter valid dates.' ) ) );
						}
						$dates[ $k ] = $d;
					}
				}
				$errors = array();
				if ( 'gift_card_game' === $type ) {
					$chosen = (int) self::arg( $args, 'product_id', 0 );
					$p      = $chosen > 0 && function_exists( 'wc_get_product' ) ? wc_get_product( $chosen ) : null;
					$parent = $p && $p->get_parent_id() > 0 ? wc_get_product( $p->get_parent_id() ) : null;
					$gift   = GiftProduct::resolve( $chosen, $p ? GiftProduct::describe( $p, $parent ? $parent : null ) : null );
					$errors = array_merge( $errors, $gift['errors'] );
					$rules['product_id']   = $gift['product_id'];
					$rules['variation_id'] = $gift['variation_id'];
				}
				$locked = null;
				$lockIn = self::arg( $args, 'locked_user' );
				if ( null !== $lockIn && '' !== $lockIn ) {
					$locked = $this->user( $lockIn );
				}
				$who = array( 'mode' => 'none', 'ids' => array(), 'errors' => array() );
				$mode = (string) self::arg( $args, 'customers_mode', 'none' );
				if ( 'none' !== $mode ) {
					if ( ! Features::enabled( 'codes_customers' ) ) {
						return self::fail( 'feature_disabled', 'Codes for chosen customers are turned off in Dr Wallet settings.' );
					}
					$who = CodeCustomers::parse(
						$mode,
						self::arg( $args, 'customers', array() ),
						null === $locked ? '' : (string) $locked,
						static function ( int $id ): bool {
							return false !== get_userdata( $id );
						}
					);
					$errors = array_merge( $errors, $who['errors'] );
					if ( 'shared' === $who['mode'] ) {
						$rules['customers'] = $who['ids'];
						if ( 'cart_discount' !== $type && ! isset( $rules['usage_limit_per_user'] ) ) {
							$rules['usage_limit_per_user'] = 1;
						}
					}
				}
				$each  = 'each' === $who['mode'];
				$count = $each ? count( $who['ids'] ) : (int) self::arg( $args, 'count', 1 );
				if ( ! $each && ( $count < 1 || $count > CodeService::MAX_BATCH ) ) {
					$errors[] = 'The number of codes must be between 1 and ' . CodeService::MAX_BATCH . '.';
				}
				$in = array(
					'type'           => $type,
					'currency'       => (string) self::arg( $args, 'currency', '' ),
					'value'          => (string) self::arg( $args, 'value', '' ),
					'discount_kind'  => (string) self::arg( $args, 'discount_kind', '' ),
					'max_uses'       => (string) self::arg( $args, 'max_uses', '1' ),
					'valid_from'     => $dates['valid_from'],
					'valid_until'    => $dates['valid_until'],
					'locked_user_id' => null === $locked ? '' : (string) $locked,
					'notes'          => Input::text( self::arg( $args, 'notes', '' ), 1000 ),
					'name'           => Input::text( self::arg( $args, 'name', '' ), 100 ),
					'rules'          => $rules,
				);
				$v      = CodeService::validateSpec( $in, Plugin::ledger()->now() );
				$errors = array_values( array_unique( array_merge( $errors, $v['errors'] ) ) );
				if ( ! empty( $errors ) ) {
					return self::fail( 'invalid_input', $errors[0], array( 'errors' => $errors ) );
				}
				$spec = $v['spec'];
				return $this->once(
					'code_create',
					$ref,
					array( $spec, $count, $who['ids'], $who['mode'] ),
					function () use ( $spec, $count, $each, $who, $args ) {
						$res   = Plugin::codes()->create( get_current_user_id(), $spec, $count, false, $each ? $who['ids'] : array() );
						$items = array();
						foreach ( $res['ids'] as $i => $id ) {
							$items[] = array( 'id' => (int) $id, 'code' => $res['codes'][ $i ], 'user_id' => $each ? (int) $who['ids'][ $i ] : null );
						}
						$mailed = null;
						if ( $each && Input::flag( self::arg( $args, 'email_customers', false ) ) ) {
							$mailed = array( 'sent' => 0, 'failed' => 0 );
							foreach ( $items as $it ) {
								try { // The codes exist already: a failing mailer must not make the call look undone.
									$ok = \DrWallet\Admin\CodesAdmin::emailCode( (int) $it['user_id'], $it['code'], $spec );
								} catch ( \Throwable $e ) {
									$ok = false;
								}
								++$mailed[ $ok ? 'sent' : 'failed' ];
							}
						}
						$ids = array_map( 'intval', $res['ids'] );
						return array(
							'answer' => array( 'ok' => true, 'ids' => $ids, 'items' => $items, 'emails' => $mailed ),
							'store'  => array( 'ok' => true, 'ids' => $ids, 'items' => array(), 'emails' => $mailed ),
						);
					}
				);
			}
		);
	}

	/**
	 * Edit a code: name, valid_until (ISO with zone; null = never expires), max_uses, value (only before the first use).
	 *
	 * @param array $args id, and any of name, valid_until, max_uses, value; actor.
	 */
	public function codeUpdate( array $args ): array {
		return $this->control(
			self::arg( $args, 'actor' ),
			function () use ( $args ) {
				$id  = (int) self::arg( $args, 'id', 0 );
				$row = $id > 0 ? Plugin::codes()->getCode( $id ) : null;
				if ( null === $row ) {
					return self::fail( 'not_found', 'No code has this id.' );
				}
				$changes = array(
					'valid_until' => $row['valid_until'],
					'max_uses'    => (int) $row['max_uses'],
				);
				if ( array_key_exists( 'valid_until', $args ) ) {
					if ( null === $args['valid_until'] || '' === $args['valid_until'] ) {
						$changes['valid_until'] = null;
					} else {
						$d = Input::utc( $args['valid_until'] );
						if ( null === $d ) {
							return self::fail( 'invalid_input', 'valid_until must be an ISO 8601 date-time with its zone, or null.' );
						}
						$changes['valid_until'] = $d;
					}
				}
				if ( array_key_exists( 'max_uses', $args ) ) {
					if ( ! is_numeric( $args['max_uses'] ) || (int) $args['max_uses'] < 0 ) {
						return self::fail( 'invalid_input', 'max_uses must be a whole number, 0 or more (0 = unlimited).' );
					}
					$changes['max_uses'] = (int) $args['max_uses'];
				}
				if ( array_key_exists( 'name', $args ) ) {
					$changes['name'] = Input::text( $args['name'], 100 );
				}
				if ( array_key_exists( 'value', $args ) ) {
					$changes['value'] = (string) $args['value'];
				}
				$changed = Plugin::codes()->update( get_current_user_id(), $id, $changes );
				return array( 'ok' => true, 'changed' => $changed, 'code' => Views::code( Plugin::codes()->getCode( $id ) ) );
			}
		);
	}

	/** @param array $args id, enable (bool), actor. */
	public function codeStatus( array $args ): array {
		return $this->control(
			self::arg( $args, 'actor' ),
			function () use ( $args ) {
				$id = (int) self::arg( $args, 'id', 0 );
				if ( $id <= 0 || null === Plugin::codes()->getCode( $id ) ) {
					return self::fail( 'not_found', 'No code has this id.' );
				}
				$status = Plugin::codes()->setStatus( get_current_user_id(), $id, Input::flag( self::arg( $args, 'enable', false ) ) );
				return array( 'ok' => true, 'id' => $id, 'status' => $status );
			}
		);
	}

	/* ------------------------------------------------------------------ */
	/* Phase 2: withdrawals                                               */
	/* ------------------------------------------------------------------ */

	/** @param array $args status (pending|approved|rejected|all), page, per_page. */
	public function withdrawals( array $args = array() ): array {
		return $this->read(
			function () use ( $args ) {
				$status = (string) self::arg( $args, 'status', 'pending' );
				$page   = Input::page( self::arg( $args, 'page', 1 ) );
				$per    = Input::limit( self::arg( $args, 'per_page', Input::DEFAULT_LIMIT ) );
				$res    = ( new AdminQueries() )->withdrawals( $status, $page, $per );
				$items  = array();
				foreach ( $res['rows'] as $w ) {
					$u       = get_userdata( (int) $w['user_id'] );
					$items[] = Views::withdrawal( $w ) + array(
						'name'  => $u ? (string) $u->display_name : '',
						'email' => $u ? (string) $u->user_email : '',
					);
				}
				return array( 'ok' => true, 'page' => $page, 'per_page' => $per, 'total' => (int) $res['total'], 'items' => $items );
			}
		);
	}

	/** @param array $args id, decision (approve|reject), note, actor. Deciding the same way again answers the same result. */
	public function withdrawalDecide( array $args ): array {
		return $this->control(
			self::arg( $args, 'actor' ),
			function () use ( $args ) {
				$id       = (int) self::arg( $args, 'id', 0 );
				$decision = (string) self::arg( $args, 'decision', '' );
				if ( ! in_array( $decision, array( 'approve', 'reject' ), true ) ) {
					return self::fail( 'invalid_input', 'decision must be approve or reject.' );
				}
				if ( $id <= 0 || null === Plugin::store()->getWithdrawal( $id, false ) ) {
					return self::fail( 'not_found', 'No withdrawal has this id.' );
				}
				try {
					$res = Plugin::ledger()->decideWithdrawal( $id, $decision, get_current_user_id(), Input::text( self::arg( $args, 'note', '' ) ) );
				} catch ( InvalidOperation $e ) {
					return self::fail( 'conflict', 'The withdrawal is not pending or was already decided differently.' );
				}
				return array(
					'ok'             => true,
					'id'             => (int) $res['withdrawal_id'],
					'status'         => (string) $res['status'],
					'transaction_id' => isset( $res['transaction_id'] ) ? $res['transaction_id'] : null,
				);
			}
		);
	}

	/* ------------------------------------------------------------------ */
	/* Phase 2: for a customer                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Redeem a code for a customer: wallet credit, gift card (an order is made) or an order-gift code (the order moves).
	 *
	 * @param array $args user, code, ref (optional: a retry answers the first result), actor.
	 */
	public function redeem( array $args ): array {
		return $this->control(
			self::arg( $args, 'actor' ),
			function () use ( $args ) {
				$uid  = $this->user( self::arg( $args, 'user' ) );
				$code = self::arg( $args, 'code' );
				if ( ! is_string( $code ) || '' === trim( $code ) || strlen( $code ) > 128 ) {
					return self::fail( 'invalid_code', 'Invalid code.' );
				}
				$ref = null === self::arg( $args, 'ref' ) ? null : Input::ref( $args['ref'] );
				if ( null !== self::arg( $args, 'ref' ) && null === $ref ) {
					return self::fail( 'invalid_ref', 'ref must be 1-100 printable characters, no spaces.' ); // Never run without the idempotency asked for.
				}
				return $this->once(
					'redeem',
					$ref,
					array( $uid, hash( 'sha256', \DrWallet\Codes\CodeHasher::normalize( $code ) ) ),
					function () use ( $code, $uid ) {
						$r = ( new Redeem( Plugin::codes() ) )->redeem_for( $code, $uid );
						if ( ! $r['ok'] ) {
							$msg = array(
								'codes_disabled'      => 'Codes are turned off.',
								'too_many_attempts'   => 'Too many failed attempts. Try again later.',
								'invalid_code'        => 'Invalid code.',
								'gift_not_redeemable' => 'This gift can no longer be redeemed, or is already in this account.',
								'already_redeemed'    => 'This code has already been redeemed.',
								'wallet_frozen'       => 'The customer\'s wallet is frozen until an admin reviews it.',
								'period_limit'        => 'This code has reached its limit for now; see available_at.',
								'checkout_only'       => 'A discount code is used at checkout on the website.',
								'internal_error'      => 'The code could not be processed. Try again.',
							);
							$extra = array_intersect_key( $r, array_flip( array( 'retry_after', 'available_at', 'order_id' ) ) );
							return self::fail( $r['error'], isset( $msg[ $r['error'] ] ) ? $msg[ $r['error'] ] : 'Refused.', $extra );
						}
						unset( $r['ok'] );
						return array( 'ok' => true, 'user_id' => $uid ) + $r;
					}
				);
			}
		);
	}

	/**
	 * Ask for a withdrawal for a customer (the gate of Settings applies; platform cashback is never withdrawn).
	 *
	 * @param array $args user, amount, currency, note, ref, actor.
	 */
	public function withdrawalRequest( array $args ): array {
		return $this->control(
			self::arg( $args, 'actor' ),
			function () use ( $args ) {
				$uid    = $this->user( self::arg( $args, 'user' ) );
				$amount = Input::amount( self::arg( $args, 'amount' ) );
				$ref    = Input::ref( self::arg( $args, 'ref' ) );
				if ( null === $amount ) {
					return self::fail( 'invalid_amount', 'amount must be a decimal string greater than 0 with at most 2 decimals.' );
				}
				if ( null === $ref ) {
					return self::fail( 'invalid_ref', 'ref is required: 1-100 printable characters, no spaces.' );
				}
				$currency = self::currency( self::arg( $args, 'currency' ) );
				$key      = 'connector:withdraw:' . sha1( $ref );
				$old      = Plugin::store()->findOperation( $key );
				if ( array() === $old ) {
					return self::fail( 'busy', 'This ref is being processed. Try again in a moment.' );
				}
				// A repeat answers the first result even if withdrawals were closed since (the ledger replays it).
				if ( null === $old && ! WithdrawGate::permits( $uid, Features::enabled( 'withdrawals' ), Settings::withdraw_gate() ) ) {
					return self::fail( 'withdrawals_closed', 'This customer cannot ask for a withdrawal (Dr Wallet settings).' );
				}
				if ( null !== $old && ( (int) $old['user_id'] !== $uid || (string) $old['currency'] !== $currency || 0 !== Money::fromDecimalString( (string) $old['amount'] )->compare( Money::fromDecimalString( $amount ) ) ) ) {
					return self::fail( 'ref_conflict', 'This ref was already used for a different withdrawal.' );
				}
				$res = $old; // A repeat: the first result, whatever changed since (closed, frozen).
				if ( null === $old ) {
					try {
						$res = Plugin::ledger()->requestWithdrawal( $uid, $currency, $amount, array( 'idempotency_key' => $key, 'note' => Input::text( self::arg( $args, 'note', '' ) ) ) );
					} catch ( InvalidOperation $e ) {
						if ( false !== strpos( $e->getMessage(), 'minimum' ) ) {
							return self::fail( 'below_minimum', 'The amount is below the minimum withdrawal (' . Settings::withdraw_min() . ').' );
						}
						throw $e;
					}
				}
				return array(
					'ok'             => true,
					'duplicate'      => null !== $old,
					'id'             => (int) $res['withdrawal_id'],
					'transaction_id' => isset( $res['transaction_id'] ) ? (int) $res['transaction_id'] : null,
					'status'         => 'pending',
				);
			}
		);
	}

	/* ------------------------------------------------------------------ */
	/* Phase 2: order gifts                                               */
	/* ------------------------------------------------------------------ */

	/** Gift state and ownership history of one order. */
	public function orderGift( $orderId ): array {
		return $this->read(
			function () use ( $orderId ) {
				$order = is_numeric( $orderId ) ? wc_get_order( (int) $orderId ) : false;
				if ( ! $order instanceof \WC_Order ) {
					return self::fail( 'not_found', 'No order has this id.' );
				}
				return array( 'ok' => true ) + OrderGift::info( $order );
			}
		);
	}

	/** A customer's completed orders that are offered as gifts (with the waiting time left) or hold an unused code. */
	public function orderGifts( $user ): array {
		return $this->read(
			function () use ( $user ) {
				$uid    = $this->user( $user );
				$orders = wc_get_orders( array( 'customer_id' => $uid, 'status' => array( 'wc-completed' ), 'limit' => 100, 'orderby' => 'date', 'order' => 'DESC' ) );
				$items  = array();
				foreach ( (array) $orders as $o ) {
					if ( ! $o instanceof \WC_Order ) {
						continue;
					}
					$info = OrderGift::info( $o );
					if ( $info['offered'] || $info['code_pending'] ) {
						$items[] = $info;
					}
				}
				return array( 'ok' => true, 'user_id' => $uid, 'enabled' => OrderGift::enabled(), 'items' => $items );
			}
		);
	}

	/**
	 * Make the one-time gift code of a customer's completed order. The customer must have accepted the warning in
	 * Social (accept_warning = true). The code is in this answer only.
	 *
	 * @param array $args user, order_id, accept_warning, ref, actor.
	 */
	public function orderGiftSend( array $args ): array {
		return $this->control(
			self::arg( $args, 'actor' ),
			function () use ( $args ) {
				if ( ! OrderGift::enabled() ) {
					return self::fail( 'feature_disabled', 'Sending an order as a gift is turned off in Dr Wallet settings.' );
				}
				$uid     = $this->user( self::arg( $args, 'user' ) );
				$orderId = (int) self::arg( $args, 'order_id', 0 );
				if ( true !== Input::flag( self::arg( $args, 'accept_warning', false ) ) ) {
					return self::fail( 'warning_not_accepted', 'The customer must accept that the gift code cannot be cancelled or refunded.' );
				}
				$order = $orderId > 0 ? wc_get_order( $orderId ) : false;
				if ( ! $order instanceof \WC_Order || (int) $order->get_user_id() !== $uid ) {
					return self::fail( 'not_found', 'This customer has no order with this id.' );
				}
				$ref = null === self::arg( $args, 'ref' ) ? null : Input::ref( $args['ref'] );
				if ( null !== self::arg( $args, 'ref' ) && null === $ref ) {
					return self::fail( 'invalid_ref', 'ref must be 1-100 printable characters, no spaces.' ); // Never run without the idempotency asked for.
				}
				return $this->once(
					'order_gift',
					$ref,
					array( $uid, $orderId ),
					function () use ( $order, $orderId, $uid ) {
						$st = OrderGift::state( $order, $uid );
						if ( ! $st['eligible'] ) {
							$wait = (int) $st['wait'];
							return self::fail(
								$wait > 0 ? 'waiting_period' : 'not_eligible',
								$wait > 0 ? 'The order can be sent as a gift after the waiting period.' : 'This order cannot be sent as a gift.',
								array( 'wait_seconds' => $wait, 'wait_days' => \DrWallet\Codes\OrderGiftPolicy::daysLeft( $wait ) )
							);
						}
						$res = OrderGift::make_code( $orderId, $uid );
						if ( ! $res['ok'] ) {
							return self::fail( 'internal_error' === $res['error'] ? 'internal_error' : 'not_eligible', 'This order cannot be sent as a gift.' );
						}
						return array(
							'answer' => array( 'ok' => true, 'order_id' => $orderId, 'code' => $res['code'] ),
							'store'  => array( 'ok' => true, 'order_id' => $orderId, 'code' => null ),
						);
					}
				);
			}
		);
	}

	/** Disable an unused order-gift code (manual, like the order screen). @param array $args order_id, actor. */
	public function orderGiftDisable( array $args ): array {
		return $this->control(
			self::arg( $args, 'actor' ),
			function () use ( $args ) {
				$orderId = (int) self::arg( $args, 'order_id', 0 );
				if ( $orderId <= 0 || ! wc_get_order( $orderId ) ) {
					return self::fail( 'not_found', 'No order has this id.' );
				}
				return array( 'ok' => true, 'order_id' => $orderId, 'disabled' => OrderGift::disable_code( $orderId ) );
			}
		);
	}

	/** Exempt one order from the waiting period, or apply it again. @param array $args order_id, no_wait (bool), actor. */
	public function orderGiftNoWait( array $args ): array {
		return $this->control(
			self::arg( $args, 'actor' ),
			function () use ( $args ) {
				$order = wc_get_order( (int) self::arg( $args, 'order_id', 0 ) );
				if ( ! $order instanceof \WC_Order ) {
					return self::fail( 'not_found', 'No order has this id.' );
				}
				OrderGift::set_no_wait( $order, Input::flag( self::arg( $args, 'no_wait', false ) ) );
				return array( 'ok' => true ) + OrderGift::info( wc_get_order( (int) $order->get_id() ) );
			}
		);
	}

	/* ------------------------------------------------------------------ */
	/* Phase 3: settings                                                  */
	/* ------------------------------------------------------------------ */

	/** Every setting and switch, with the field names settings_update() takes. */
	public function settings(): array {
		return $this->read(
			static function () {
				$state = ( new \DrWallet\Admin\Admin() )->settings_form_state();
				foreach ( array( 'rule_types_form', 'act_form', 'gateway_kinds_form' ) as $marker ) {
					unset( $state[ $marker ] );
				}
				return array( 'ok' => true, 'settings' => $state, 'feature_keys' => array_keys( Features::defaults() ) );
			}
		);
	}

	/**
	 * Change settings: only the fields sent change; everything is validated like the Settings screen and nothing is
	 * saved when one field is wrong.
	 *
	 * @param array $args changes (field => value; features / rule_types / rates / gateway_kinds: key => value), actor.
	 */
	public function settingsUpdate( array $args ): array {
		return $this->control(
			self::arg( $args, 'actor' ),
			static function () use ( $args ) {
				$changes = self::arg( $args, 'changes' );
				if ( ! is_array( $changes ) || empty( $changes ) ) {
					return self::fail( 'invalid_input', 'changes must be an object of setting fields.' );
				}
				$admin = new \DrWallet\Admin\Admin();
				$form  = $admin->settings_form_state();
				$base  = $form;
				$bad   = array();
				foreach ( $changes as $k => $v ) {
					$k = (string) $k;
					if ( ! array_key_exists( $k, $form ) || in_array( $k, array( 'rule_types_form', 'act_form', 'gateway_kinds_form' ), true ) ) {
						$bad[ $k ] = 'Unknown setting.';
						continue;
					}
					if ( is_array( $form[ $k ] ) && in_array( $k, array( 'features', 'rule_types', 'rates', 'gateway_kinds' ), true ) ) {
						if ( ! is_array( $v ) ) {
							$bad[ $k ] = 'Send an object.';
							continue;
						}
						foreach ( $v as $sub => $val ) {
							$form[ $k ][ (string) $sub ] = self::formValue( $val );
						}
						continue;
					}
					if ( is_array( $form[ $k ] ) ) {
						$form[ $k ] = is_array( $v ) ? array_values( array_map( 'strval', array_filter( $v, 'is_scalar' ) ) ) : array();
						continue;
					}
					$form[ $k ] = self::formValue( $v );
				}
				if ( ! empty( $bad ) ) {
					return self::fail( 'invalid_input', 'Unknown or malformed settings: ' . implode( ', ', array_keys( $bad ) ) . '.', array( 'fields' => $bad ) );
				}
				$form = map_deep( $form, 'sanitize_text_field' );
				$new  = $admin->validate_settings( $form );
				// A problem already in the saved settings (e.g. a missing manual rate) must not block an unrelated change:
				// only the errors this change brings, or on the fields it sends, refuse it.
				$old  = $admin->validate_settings( map_deep( $base, 'sanitize_text_field' ) );
				$sent = array_map( 'strval', array_keys( $changes ) );
				$own  = array();
				foreach ( $new['errors'] as $field => $msg ) {
					$f = (string) $field;
					if ( ! array_key_exists( $f, $old['errors'] ) || in_array( $f, $sent, true ) || 0 === strpos( $f, 'features_' ) && in_array( 'features', $sent, true ) ) {
						$own[ $f ] = $msg;
					}
				}
				if ( ! empty( $own ) ) {
					return self::fail( 'invalid_input', 'Nothing was saved: some fields are invalid.', array( 'fields' => $own ) );
				}
				$values = array();
				foreach ( $new['values'] as $opt => $val ) {
					if ( ! array_key_exists( $opt, $old['values'] ) || $old['values'][ $opt ] !== $val ) {
						$values[ $opt ] = $val; // Only what this change moves; everything else stays exactly as stored.
					}
				}
				if ( empty( $values ) ) {
					return array( 'ok' => true, 'changed' => array(), 'other_problems' => $new['errors'] );
				}
				$res = $admin->save_setting_values( $values, get_current_user_id() );
				if ( ! $res['saved'] ) {
					return self::fail( 'internal_error', 'The settings could not be saved.' );
				}
				return array( 'ok' => true, 'changed' => $res['changed'], 'other_problems' => $new['errors'] );
			}
		);
	}

	/* ------------------------------------------------------------------ */
	/* Phase 3: discount rules                                            */
	/* ------------------------------------------------------------------ */

	/** @param array $args type (optional). */
	public function rules( array $args = array() ): array {
		return $this->read(
			function () use ( $args ) {
				$type  = (string) self::arg( $args, 'type', '' );
				$items = array();
				foreach ( Plugin::rules()->store()->all() as $r ) {
					if ( '' === $type || $type === (string) $r['type'] ) {
						$items[] = self::rule_view( $r );
					}
				}
				return array( 'ok' => true, 'types' => RuleConfig::TYPES, 'enabled_types' => \DrWallet\Rules\RuleTypes::enabledMap(), 'items' => $items );
			}
		);
	}

	public function rule( $id ): array {
		return $this->read(
			static function () use ( $id ) {
				$r = is_numeric( $id ) ? Plugin::rules()->store()->get( (int) $id ) : null;
				return null === $r ? self::fail( 'not_found', 'No rule has this id.' ) : array( 'ok' => true, 'rule' => self::rule_view( $r ) );
			}
		);
	}

	/**
	 * Create a rule (no id) or replace one (id; the type never changes). `input` takes the fields of
	 * RuleConfig::validate() (the same as the Rules form; see docs/connector.md).
	 *
	 * @param array $args id (optional), input, actor.
	 */
	public function ruleSave( array $args ): array {
		return $this->control(
			self::arg( $args, 'actor' ),
			function () use ( $args ) {
				$input = self::arg( $args, 'input' );
				if ( ! is_array( $input ) ) {
					return self::fail( 'invalid_input', 'input must be an object of rule fields.' );
				}
				$id = (int) self::arg( $args, 'id', 0 );
				if ( $id > 0 ) {
					$row = Plugin::rules()->store()->get( $id );
					if ( null === $row ) {
						return self::fail( 'not_found', 'No rule has this id.' );
					}
					$input['type'] = $row['type'];
				}
				$res = RuleConfig::validate( $input, self::rule_env() );
				if ( ! empty( $res['errors'] ) ) {
					return self::fail( 'invalid_input', $res['errors'][0], array( 'errors' => array_values( $res['errors'] ) ) );
				}
				if ( $id > 0 ) {
					Plugin::rules()->update( get_current_user_id(), $id, $res['spec'] );
				} else {
					$id = Plugin::rules()->create( get_current_user_id(), $res['spec'] );
				}
				return array( 'ok' => true, 'rule' => self::rule_view( Plugin::rules()->store()->get( $id ) ) );
			}
		);
	}

	/** @param array $args id, enable, actor. */
	public function ruleStatus( array $args ): array {
		return $this->control(
			self::arg( $args, 'actor' ),
			static function () use ( $args ) {
				$id = (int) self::arg( $args, 'id', 0 );
				if ( $id <= 0 || null === Plugin::rules()->store()->get( $id ) ) {
					return self::fail( 'not_found', 'No rule has this id.' );
				}
				Plugin::rules()->setEnabled( get_current_user_id(), $id, Input::flag( self::arg( $args, 'enable', false ) ) );
				return array( 'ok' => true, 'rule' => self::rule_view( Plugin::rules()->store()->get( $id ) ) );
			}
		);
	}

	/** @param array $args id, actor. */
	public function ruleDelete( array $args ): array {
		return $this->control(
			self::arg( $args, 'actor' ),
			static function () use ( $args ) {
				$id = (int) self::arg( $args, 'id', 0 );
				if ( $id <= 0 || null === Plugin::rules()->store()->get( $id ) ) {
					return self::fail( 'not_found', 'No rule has this id.' );
				}
				Plugin::rules()->delete( get_current_user_id(), $id );
				return array( 'ok' => true, 'id' => $id, 'deleted' => true );
			}
		);
	}

	private static function rule_view( ?array $r ): ?array {
		if ( null === $r ) {
			return null;
		}
		// starts_at / ends_at stay as stored: site time "Y-m-d H:i:s" (the rule window is in the shop's time zone).
		foreach ( array( 'created_at', 'updated_at' ) as $k ) {
			if ( array_key_exists( $k, $r ) ) {
				$r[ $k ] = Input::iso( $r[ $k ] );
			}
		}
		$r['id'] = (int) $r['id'];
		return $r;
	}

	/** @return array Allow-lists for rule validation (as the Rules screen). */
	private static function rule_env(): array {
		$gateways = function_exists( 'WC' ) && WC()->payment_gateways() ? array_map( 'strval', array_keys( WC()->payment_gateways()->payment_gateways() ) ) : array();
		$methods  = function_exists( 'WC' ) && WC()->shipping() ? array_map( 'strval', array_keys( WC()->shipping()->get_shipping_methods() ) ) : array();
		return array(
			'countries' => function_exists( 'WC' ) && WC()->countries ? array_map( 'strval', array_keys( WC()->countries->get_countries() ) ) : array(),
			'gateways'  => $gateways,
			'methods'   => $methods,
			'roles'     => array_map( 'strval', array_keys( wp_roles()->roles ) ),
		);
	}

	/* ------------------------------------------------------------------ */
	/* Phase 3: audit log                                                 */
	/* ------------------------------------------------------------------ */

	/** @param array $args cursor, limit, action, user. Newest first. */
	public function audit( array $args = array() ): array {
		return $this->read(
			function () use ( $args ) {
				global $wpdb;
				$cursor = Input::cursor( self::arg( $args, 'cursor', 0 ) );
				$limit  = Input::limit( self::arg( $args, 'limit', Input::DEFAULT_LIMIT ) );
				$where  = '1=1';
				$vals   = array();
				$action = self::arg( $args, 'action' );
				if ( is_string( $action ) && preg_match( '/^[a-z0-9_]{1,64}$/D', $action ) ) {
					$where .= ' AND action = %s';
					$vals[] = $action;
				}
				if ( null !== self::arg( $args, 'user' ) ) {
					$where .= ' AND user_id = %d';
					$vals[] = $this->user( $args['user'] );
				}
				if ( $cursor > 0 ) {
					$where .= ' AND id < %d';
					$vals[] = $cursor;
				}
				$vals[] = $limit + 1;
				$rows   = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Tables::audit() . ' WHERE ' . $where . ' ORDER BY id DESC LIMIT %d', $vals ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
				$more   = count( $rows ) > $limit;
				$items  = array();
				foreach ( array_slice( $rows, 0, $limit ) as $r ) {
					$items[] = Views::audit( (int) $r['id'], $r );
				}
				$last = end( $items );
				return array( 'ok' => true, 'items' => $items, 'next_cursor' => $more && $last ? (int) $last['id'] : null );
			}
		);
	}

	/* ------------------------------------------------------------------ */
	/* Cashback rules (products / categories)                              */
	/* ------------------------------------------------------------------ */

	/** Cashback rules and the general cashback settings. */
	public function cashbackRules(): array {
		return $this->read(
			static function () {
				$cfg = Settings::cashback();
				return array(
					'ok'      => true,
					'enabled' => Features::enabled( 'cashback_rules' ),
					'general' => array(
						'enabled'     => Features::enabled( 'cashback' ),
						'type'        => (string) $cfg['type'],
						'value'       => Views::money( $cfg['value'] ),
						'max'         => Views::money( $cfg['max'] ),
						'expiry_days' => (int) $cfg['expiry_days'],
					),
					'items'   => \DrWallet\CashbackRules::all(),
				);
			}
		);
	}

	/**
	 * Create (no id) or replace a cashback rule.
	 *
	 * @param array $args id, name, enabled, products (ids), categories (ids), kind (percent|fixed per unit), value, max,
	 *                    days (after the order, 0 = none), until (last day, site date Y-m-d, '' = none), actor.
	 */
	public function cashbackRuleSave( array $args ): array {
		return $this->control(
			self::arg( $args, 'actor' ),
			static function () use ( $args ) {
				if ( ! Features::enabled( 'cashback_rules' ) ) {
					return self::fail( 'feature_disabled', 'Cashback rules are turned off in Dr Wallet settings.' );
				}
				$in = $args;
				unset( $in['actor'] );
				foreach ( array( 'value', 'max', 'days' ) as $k ) {
					if ( isset( $in[ $k ] ) && is_scalar( $in[ $k ] ) ) {
						$in[ $k ] = (string) $in[ $k ];
					}
				}
				$res = \DrWallet\CashbackRuleStore::save( get_current_user_id(), $in );
				if ( ! empty( $res['errors'] ) ) {
					$code = in_array( 'Rule not found.', $res['errors'], true ) ? 'not_found' : 'invalid_input';
					return self::fail( $code, $res['errors'][0], array( 'errors' => $res['errors'] ) );
				}
				return array( 'ok' => true, 'rule' => $res['rule'] );
			}
		);
	}

	/** @param array $args id, enable, actor. */
	public function cashbackRuleStatus( array $args ): array {
		return $this->control(
			self::arg( $args, 'actor' ),
			static function () use ( $args ) {
				$r = \DrWallet\CashbackRuleStore::setEnabled( get_current_user_id(), (int) self::arg( $args, 'id', 0 ), Input::flag( self::arg( $args, 'enable', false ) ) );
				return null === $r ? self::fail( 'not_found', 'No cashback rule has this id.' ) : array( 'ok' => true, 'rule' => $r );
			}
		);
	}

	/** @param array $args id, actor. */
	public function cashbackRuleDelete( array $args ): array {
		return $this->control(
			self::arg( $args, 'actor' ),
			static function () use ( $args ) {
				$id = (int) self::arg( $args, 'id', 0 );
				return \DrWallet\CashbackRuleStore::delete( get_current_user_id(), $id )
					? array( 'ok' => true, 'id' => $id, 'deleted' => true )
					: self::fail( 'not_found', 'No cashback rule has this id.' );
			}
		);
	}

	/* ------------------------------------------------------------------ */
	/* Bonus games (buy a game, get a free game)                           */
	/* ------------------------------------------------------------------ */

	/** Bonus game offers. */
	public function bonusOffers(): array {
		return $this->read(
			static function () {
				return array( 'ok' => true, 'enabled' => Features::enabled( 'bonus_games' ), 'items' => \DrWallet\BonusOffers::all() );
			}
		);
	}

	/**
	 * Create (no id) or replace a bonus game offer.
	 *
	 * @param array $args id, name, enabled, products, categories (games that earn it), mode (fixed|choose|random|similar),
	 *                    gift_products, gift_categories (the free games; fixed: exactly one gift product), percent (similar:
	 *                    1-100), max (free games per order, 1-50), until (last day, site date Y-m-d, '' = none), actor.
	 */
	public function bonusOfferSave( array $args ): array {
		return $this->control(
			self::arg( $args, 'actor' ),
			static function () use ( $args ) {
				if ( ! Features::enabled( 'bonus_games' ) ) {
					return self::fail( 'feature_disabled', 'Bonus games are turned off in Dr Wallet settings.' );
				}
				$in = $args;
				unset( $in['actor'] );
				foreach ( array( 'percent', 'max' ) as $k ) {
					if ( isset( $in[ $k ] ) && is_scalar( $in[ $k ] ) ) {
						$in[ $k ] = (string) $in[ $k ];
					}
				}
				$res = \DrWallet\BonusOfferStore::save( get_current_user_id(), $in );
				if ( ! empty( $res['errors'] ) ) {
					$code = in_array( 'Offer not found.', $res['errors'], true ) ? 'not_found' : 'invalid_input';
					return self::fail( $code, $res['errors'][0], array( 'errors' => $res['errors'] ) );
				}
				return array( 'ok' => true, 'offer' => $res['offer'] );
			}
		);
	}

	/** @param array $args id, enable, actor. */
	public function bonusOfferStatus( array $args ): array {
		return $this->control(
			self::arg( $args, 'actor' ),
			static function () use ( $args ) {
				$r = \DrWallet\BonusOfferStore::setEnabled( get_current_user_id(), (int) self::arg( $args, 'id', 0 ), Input::flag( self::arg( $args, 'enable', false ) ) );
				return null === $r ? self::fail( 'not_found', 'No bonus game offer has this id.' ) : array( 'ok' => true, 'offer' => $r );
			}
		);
	}

	/** @param array $args id, actor. */
	public function bonusOfferDelete( array $args ): array {
		return $this->control(
			self::arg( $args, 'actor' ),
			static function () use ( $args ) {
				$id = (int) self::arg( $args, 'id', 0 );
				return \DrWallet\BonusOfferStore::delete( get_current_user_id(), $id )
					? array( 'ok' => true, 'id' => $id, 'deleted' => true )
					: self::fail( 'not_found', 'No bonus game offer has this id.' );
			}
		);
	}

	/* ------------------------------------------------------------------ */
	/* Frozen wallets (code guessing protection)                           */
	/* ------------------------------------------------------------------ */

	public function frozenWallets(): array {
		return $this->read(
			static function () {
				$items = array();
				foreach ( \DrWallet\WalletFreeze::all() as $f ) {
					$f['at'] = Input::iso( $f['at'] );
					$items[] = $f;
				}
				return array( 'ok' => true, 'enabled' => Features::enabled( 'code_guard' ), 'items' => $items );
			}
		);
	}

	/** @param array $args user, note, actor. */
	public function walletFreeze( array $args ): array {
		return $this->control(
			self::arg( $args, 'actor' ),
			function () use ( $args ) {
				if ( ! Features::enabled( 'code_guard' ) ) {
					return self::fail( 'feature_disabled', 'Code guessing protection is turned off in Dr Wallet settings.' );
				}
				$uid = $this->user( self::arg( $args, 'user' ) );
				$ok  = \DrWallet\WalletFreeze::freeze( $uid, 'admin', get_current_user_id(), array( 'note' => Input::text( self::arg( $args, 'note', '' ) ) ) );
				return array( 'ok' => true, 'user_id' => $uid, 'frozen' => true, 'changed' => $ok );
			}
		);
	}

	/** Unfreeze after a review. @param array $args user, note (required), actor. */
	public function walletUnfreeze( array $args ): array {
		return $this->control(
			self::arg( $args, 'actor' ),
			function () use ( $args ) {
				$uid  = $this->user( self::arg( $args, 'user' ) );
				$note = Input::text( self::arg( $args, 'note', '' ) );
				if ( '' === $note ) {
					return self::fail( 'invalid_input', 'note is required: what the review found.' );
				}
				$ok = \DrWallet\WalletFreeze::unfreeze( $uid, get_current_user_id(), $note );
				return $ok ? array( 'ok' => true, 'user_id' => $uid, 'frozen' => false ) : self::fail( 'not_found', 'This wallet is not frozen.' );
			}
		);
	}
}
