<?php
namespace DrWallet\Tests;

use DrWallet\Api\TransactionView;
use DrWallet\LegacyTx;
use PHPUnit\Framework\TestCase;

class LegacyTxTest extends TestCase {

	/** The old wallet's table on the live shop: type = credit|debit, category = kind, mode = tinyint. */
	const OLD_COLS  = array( 'transaction_id', 'blog_id', 'user_id', 'type', 'category', 'amount', 'original_amount', 'original_currency', 'original_rate', 'mode', 'currency', 'details', 'created_by', 'deleted', 'date' );
	const OLD_TYPES = array( 'type' => 'varchar(200)', 'category' => 'varchar(32)', 'mode' => 'tinyint(3) unsigned' );
	/** The table this plugin creates. */
	const OWN_COLS  = array( 'transaction_id', 'blog_id', 'user_id', 'type', 'category', 'mode', 'amount', 'balance', 'currency', 'original_amount', 'original_currency', 'original_rate', 'details', 'created_by', 'deleted', 'date' );
	const OWN_TYPES = array( 'type' => 'varchar(200)', 'category' => 'varchar(200)', 'mode' => 'varchar(100)' );

	private function row( string $dir, string $mode ): array {
		return array(
			'user_id'  => 5,
			'category' => $dir,
			'amount'   => '10',
			'currency' => 'USD',
			'mode'     => $mode,
			'details'  => 'x',
			'blog_id'  => 1,
			'deleted'  => 0,
		);
	}

	public function test_kind_uses_the_old_wallet_names() {
		$this->assertSame( 'cashback', LegacyTx::kind( 'wallet_cashback' ) );
		$this->assertSame( 'purchase', LegacyTx::kind( 'wallet_payment' ) );
		$this->assertSame( 'topup', LegacyTx::kind( 'wallet_topup' ) );
		$this->assertSame( 'transfer', LegacyTx::kind( 'wallet_transfer' ) );
		$this->assertSame( 'cashback_cancel', LegacyTx::kind( 'wallet_cashback_cancel' ) );
		$this->assertSame( 'expired', LegacyTx::kind( 'wallet_expired' ) );
		$this->assertSame( 'other', LegacyTx::kind( null ) );
		$this->assertSame( 'other', LegacyTx::kind( 'odd' ) );
	}

	public function test_shape_for_the_old_wallet_table() {
		$r = LegacyTx::shape( $this->row( 'credit', 'wallet_cashback' ), self::OLD_COLS, self::OLD_TYPES );
		$this->assertSame( 'credit', $r['type'] );
		$this->assertSame( 'cashback', $r['category'] );
		$this->assertArrayNotHasKey( 'mode', $r ); // Numeric column: left at its default instead of storing 0.
		$d = LegacyTx::shape( $this->row( 'debit', 'wallet_payment' ), self::OLD_COLS, self::OLD_TYPES );
		$this->assertSame( array( 'debit', 'purchase' ), array( $d['type'], $d['category'] ) );
	}

	public function test_shape_for_our_own_table() {
		$r = LegacyTx::shape( $this->row( 'debit', 'wallet_payment' ), self::OWN_COLS, self::OWN_TYPES );
		$this->assertSame( 'debit', $r['type'] );
		$this->assertSame( 'purchase', $r['category'] );
		$this->assertSame( 'wallet_payment', $r['mode'] );
	}

	public function test_shape_for_a_table_with_category_only() {
		$cols = array( 'transaction_id', 'user_id', 'category', 'amount', 'details', 'mode' );
		$r    = LegacyTx::shape( $this->row( 'credit', 'wallet_topup' ), $cols, array( 'mode' => 'varchar(50)' ) );
		$this->assertSame( 'credit', $r['category'] );
		$this->assertSame( 'wallet_topup', $r['mode'] );
		$this->assertArrayNotHasKey( 'type', $r );
		$this->assertArrayNotHasKey( 'currency', $r );
	}

	public function test_direction_and_mode_read_both_layouts() {
		$this->assertSame( 'debit', LegacyTx::direction( array( 'type' => 'debit', 'category' => 'partial_payment' ) ) );
		$this->assertSame( 'credit', LegacyTx::direction( array( 'type' => 'credit', 'category' => 'other' ) ) );
		$this->assertSame( 'credit', LegacyTx::direction( array( 'type' => '', 'category' => 'credit' ) ) ); // A row with an empty type.
		$this->assertSame( 'debit', LegacyTx::direction( array( 'category' => 'Debit' ) ) );
		$this->assertSame( '', LegacyTx::direction( array( 'type' => 'x' ) ) );
		$this->assertNull( LegacyTx::mode( array( 'mode' => '0' ) ) );
		$this->assertNull( LegacyTx::mode( array( 'mode' => '' ) ) );
		$this->assertNull( LegacyTx::mode( array() ) );
		$this->assertSame( 'wallet_payment', LegacyTx::mode( array( 'mode' => 'wallet_payment' ) ) );
		$this->assertTrue( LegacyTx::isText( 'varchar(100)' ) );
		$this->assertFalse( LegacyTx::isText( 'tinyint(3) unsigned' ) );
	}

	public function test_history_view_of_old_wallet_rows() {
		$old = array( 'transaction_id' => 9, 'type' => 'debit', 'category' => 'partial_payment', 'amount' => '25', 'mode' => '0', 'currency' => 'EGP', 'details' => 'Order #1', 'date' => '2026-01-01 00:00:00' );
		$v   = TransactionView::row( $old, self::OLD_COLS, 'USD' );
		$this->assertSame( 'debit', $v['category'] );
		$this->assertNull( $v['mode'] );
		$other = TransactionView::row( array( 'type' => 'credit', 'category' => 'other', 'amount' => '5' ), self::OLD_COLS, 'USD' );
		$this->assertSame( 'credit', $other['category'] );
		$ours = TransactionView::row( array( 'type' => 'credit', 'category' => 'credit', 'mode' => 'wallet_topup', 'amount' => '5' ), self::OWN_COLS, 'USD' );
		$this->assertSame( 'credit', $ours['category'] );
		$this->assertSame( 'wallet_topup', $ours['mode'] );
	}

	public function test_totals_sql_for_each_layout() {
		$old = LegacyTx::totalsSql( self::OLD_COLS, self::OLD_TYPES );
		$this->assertSame( "(type = 'credit' OR ((type IS NULL OR type NOT IN ('credit','debit')) AND category = 'credit'))", $old['credit'] );
		$this->assertSame( "(type = 'debit' OR ((type IS NULL OR type NOT IN ('credit','debit')) AND category = 'debit'))", $old['debit'] );
		$this->assertSame( "(category IN ('purchase','partial_payment'))", $old['spent'] );
		$this->assertSame( "((category IS NULL OR category <> 'migration'))", $old['deposit'] );
		$own = LegacyTx::totalsSql( self::OWN_COLS, self::OWN_TYPES );
		$this->assertSame( "(category IN ('purchase','partial_payment') OR mode = 'wallet_payment')", $own['spent'] );
		$this->assertSame( "((category IS NULL OR category <> 'migration') AND (mode IS NULL OR mode <> 'wallet_migration'))", $own['deposit'] );
		$catOnly = LegacyTx::totalsSql( array( 'category', 'amount', 'mode' ), array( 'mode' => 'varchar(50)' ) );
		$this->assertSame( "category = 'credit'", $catOnly['credit'] );
		$this->assertSame( "(mode = 'wallet_payment')", $catOnly['spent'] );
		$this->assertNull( LegacyTx::totalsSql( array( 'type', 'amount', 'mode' ), array( 'mode' => 'tinyint(3)' ) ) ); // Cannot tell spending apart.
		$this->assertNull( LegacyTx::totalsSql( array( 'amount' ), array() ) );
	}
}
