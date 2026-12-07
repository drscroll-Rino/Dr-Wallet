<?php
namespace DrWallet\Tests;

use DrWallet\Tables;
use PHPUnit\Framework\TestCase;

/** Multisite helpers (pure parts). */
class MultisiteTest extends TestCase {

	public function test_legacy_rows_are_filtered_by_site_only_on_a_network_with_the_column() {
		$this->assertSame( ' AND blog_id = 3', Tables::blogClause( array( 'user_id', 'blog_id' ), true, 3 ) );
		$this->assertSame( '', Tables::blogClause( array( 'user_id', 'blog_id' ), false, 3 ) ); // Single site: unchanged.
		$this->assertSame( '', Tables::blogClause( array( 'user_id' ), true, 3 ) );           // Old table without the column.
		$this->assertSame( '', Tables::blogClause( array( 'blog_id' ), true, 0 ) );
	}

	public function test_site_user_meta_keys() {
		$this->assertSame( '_dr_wallet_visit_day', Tables::siteKeyFor( '_dr_wallet_visit_day', false, 0 ) ); // Single / main site: same key as before.
		$this->assertSame( '_dr_wallet_visit_day_site7', Tables::siteKeyFor( '_dr_wallet_visit_day', true, 7 ) );
		$this->assertSame( '_x', Tables::siteKeyFor( '_x', true, 0 ) );
	}

	public function test_own_tables_for_a_prefix_never_include_the_legacy_ones() {
		$t = Tables::ownTables( 'wp_5_' );
		$this->assertCount( 10, $t );
		$this->assertContains( 'wp_5_dr_wallet_batches', $t );
		$this->assertContains( 'wp_5_dr_wallet_api_keys', $t );
		foreach ( $t as $name ) {
			$this->assertStringStartsWith( 'wp_5_dr_wallet_', $name );
			$this->assertStringNotContainsString( 'woo_wallet', $name );
		}
	}
}
