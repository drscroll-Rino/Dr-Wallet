<?php
namespace DrWallet\Tests;

use DrWallet\Admin\WalletFilters;
use DrWallet\LegacyTx;
use PHPUnit\Framework\TestCase;

class WalletFiltersTest extends TestCase {

	const CODES = array( 'USD', 'EGP' );
	const ROLES = array( 'administrator', 'customer' );

	private function ctx( bool $oldTable = true ): array {
		$cols  = array( 'transaction_id', 'blog_id', 'user_id', 'type', 'category', 'amount', 'mode', 'currency', 'details', 'deleted', 'date' );
		$types = array( 'mode' => 'tinyint(3) unsigned' );
		return array(
			'users'           => 'wp_users',
			'usermeta'        => 'wp_usermeta',
			'cap_key'         => 'wp_capabilities',
			'batches'         => 'wp_dr_wallet_batches',
			'usages'          => 'wp_dr_wallet_batch_usage',
			'withdrawals'     => 'wp_dr_wallet_withdrawals',
			'tx'              => 'wp_woo_wallet_transactions',
			'tx_cols'         => $cols,
			'totals'          => $oldTable ? LegacyTx::totalsSql( $cols, $types ) : null,
			'tx_where'        => ' AND deleted = 0',
			'legacy_currency' => 'USD',
			'now'             => '2026-12-10 00:00:00',
			'codes'           => self::CODES,
			'reg_from_utc'    => '',
			'reg_to_utc'      => '',
			'act_from_utc'    => '',
			'act_to_utc'      => '',
		);
	}

	private static function placeholders( string $sql ): int {
		return preg_match_all( '/%[sd]/', $sql );
	}

	public function test_parse_keeps_only_valid_values() {
		$f = WalletFilters::parse(
			array(
				'wq' => ' ali ', 'wstatus' => 'active', 'wcur' => 'egp', 'wbal_min' => '10', 'wbal_max' => '1.234', 'wdep_min' => '-5',
				'wspent_max' => '99.5', 'wcb' => 'yes', 'wexp' => '30', 'wwd' => 'pending', 'wrole' => 'customer', 'wreg_from' => '2026-02-31',
				'wreg_to' => '2026-03-01', 'wact_from' => 'x', 'wper' => '100', 'wsort' => 'dep_egp_desc', 'junk' => array( 1 ),
			),
			self::CODES,
			self::ROLES
		);
		$this->assertSame( 'ali', $f['q'] );
		$this->assertSame( 'active', $f['status'] );
		$this->assertSame( 'EGP', $f['currency'] );
		$this->assertSame( '10.00', $f['bal_min'] );
		$this->assertNull( $f['bal_max'] ); // 3 decimals.
		$this->assertNull( $f['dep_min'] ); // Negative.
		$this->assertSame( '99.50', $f['spent_max'] );
		$this->assertSame( 'yes', $f['cashback'] );
		$this->assertSame( 30, $f['expiring'] );
		$this->assertSame( 'pending', $f['withdrawal'] );
		$this->assertSame( 'customer', $f['role'] );
		$this->assertSame( '', $f['reg_from'] ); // Not a real date.
		$this->assertSame( '2026-03-01', $f['reg_to'] );
		$this->assertSame( '', $f['act_from'] );
		$this->assertSame( 100, $f['per_page'] );
		$this->assertSame( 'dep_egp_desc', $f['sort'] );

		$bad = WalletFilters::parse( array( 'wstatus' => 'x', 'wcur' => 'EUR', 'wexp' => '5', 'wrole' => 'hacker', 'wper' => '7', 'wsort' => 'u.ID; DROP', 'wcb' => 'maybe' ), self::CODES, self::ROLES );
		$this->assertSame( array( '', 'USD', 0, '', 50, '', '' ), array( $bad['status'], $bad['currency'], $bad['expiring'], $bad['role'], $bad['per_page'], $bad['sort'], $bad['cashback'] ) );
		$this->assertFalse( WalletFilters::active( $bad ) );
		$this->assertTrue( WalletFilters::active( $f ) );
	}

	public function test_args_round_trip() {
		$in = array( 'wq' => 'ali', 'wstatus' => 'empty', 'wcur' => 'EGP', 'wbal_min' => '1.00', 'wexp' => '7', 'wper' => '20', 'wsort' => 'email_asc', 'wreg_from' => '2026-01-01' );
		$f  = WalletFilters::parse( $in, self::CODES, self::ROLES );
		$this->assertSame( $f, WalletFilters::parse( WalletFilters::args( $f ), self::CODES, self::ROLES ) );
		$this->assertArrayNotHasKey( 'wper', WalletFilters::args( WalletFilters::parse( array(), self::CODES, self::ROLES ) ) ); // Default size left out.
	}

	public function test_every_column_can_be_sorted_both_ways() {
		$s = WalletFilters::sorts( self::CODES );
		foreach ( array( 'id', 'username', 'email', 'status', 'registered', 'activity', 'usd', 'egp', 'dep_usd', 'dep_egp', 'spent_usd', 'spent_egp' ) as $k ) {
			$this->assertSame( 'ASC', $s[ $k . '_asc' ][1], $k );
			$this->assertSame( 'DESC', $s[ $k . '_desc' ][1], $k );
		}
		$this->assertSame( 'usd_balance', $s['usd_asc'][0] ); // The old sort keys still work.
		$this->assertSame( 'deposits_egp', $s['dep_egp_desc'][0] );
	}

	public function test_query_arguments_match_placeholders_in_every_shape() {
		$all = WalletFilters::parse(
			array(
				'wq' => '#12', 'wstatus' => 'active', 'wcur' => 'EGP', 'wbal_min' => '1', 'wbal_max' => '9', 'wdep_min' => '2', 'wdep_max' => '8',
				'wspent_min' => '3', 'wspent_max' => '7', 'wcb' => 'no', 'wexp' => '7', 'wwd' => 'pending', 'wrole' => 'customer', 'wsort' => 'activity_desc',
			),
			self::CODES,
			self::ROLES
		);
		$none = WalletFilters::parse( array(), self::CODES, self::ROLES );
		foreach ( array( true, false ) as $old ) {
			foreach ( array( $all, $none ) as $f ) {
				$ctx = $this->ctx( $old );
				if ( $f === $all ) {
					$ctx['reg_from_utc'] = '2026-01-01 00:00:00';
					$ctx['act_to_utc']   = '2026-12-01 00:00:00';
				}
				$q = WalletFilters::query( $f, $ctx, 3 );
				$this->assertSame( self::placeholders( $q['sql'] ), count( $q['args'] ), $q['sql'] );
				$this->assertSame( self::placeholders( $q['count_sql'] ), count( $q['count_args'] ) );
				$this->assertSame( array( $f['per_page'], 2 * $f['per_page'] ), array_slice( $q['args'], -2 ) );
			}
		}
		$q = WalletFilters::query( $all, $this->ctx(), 1 );
		$this->assertStringContainsString( 'ORDER BY last_at DESC, u.ID ASC', $q['sql'] );
		$this->assertStringContainsString( 'deposits_egp >= %s', $q['sql'] );
		$this->assertStringContainsString( 'cashback_total = 0', $q['sql'] );
		$this->assertStringContainsString( 'OR u.ID = %d', $q['sql'] );
		$this->assertContains( 12, $q['args'] );
		$this->assertContains( '%"customer"%', $q['args'] );
	}

	public function test_user_input_never_reaches_the_sql_text() {
		$evil = "x' OR 1=1; DROP TABLE wp_users; --";
		$f    = WalletFilters::parse( array( 'wq' => $evil, 'wsort' => "usd_asc'; --" ), self::CODES, self::ROLES );
		$q    = WalletFilters::query( $f, $this->ctx(), 1 );
		$this->assertStringNotContainsString( 'DROP', $q['sql'] );
		$this->assertStringContainsString( 'ORDER BY u.ID ASC', $q['sql'] );
		$this->assertContains( '%' . addcslashes( $evil, '_%\\' ) . '%', $q['args'] ); // LIKE wildcards escaped, sent as a value.
	}

	public function test_fallback_totals_when_the_history_table_cannot_tell_spending() {
		$q = WalletFilters::query( WalletFilters::parse( array(), self::CODES, self::ROLES ), $this->ctx( false ), 1 );
		$this->assertStringContainsString( "source <> 'legacy_migration'", $q['sql'] );
		$this->assertStringContainsString( "un.kind = 'spend'", $q['sql'] );
		$noTx        = $this->ctx( false );
		$noTx['tx']  = '';
		$q2          = WalletFilters::query( WalletFilters::parse( array(), self::CODES, self::ROLES ), $noTx, 1 );
		$this->assertStringNotContainsString( 'woo_wallet_transactions', $q2['sql'] );
		$this->assertSame( self::placeholders( $q2['sql'] ), count( $q2['args'] ) );
	}
}
