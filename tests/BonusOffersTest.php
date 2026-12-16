<?php
/**
 * Bonus games: offers, matching, counts per order, price range and random picks (pure parts).
 *
 * @package DrWallet
 */

namespace DrWallet\Tests;

use DrWallet\BonusOffers;
use PHPUnit\Framework\TestCase;

final class BonusOffersTest extends TestCase {

	private static function offer( array $over ): array {
		return BonusOffers::normalize( $over + array( 'id' => 1, 'name' => 'O', 'enabled' => true, 'products' => array( 10 ), 'mode' => 'fixed', 'gift_products' => array( 50 ) ) );
	}

	private static function c( int $id, string $price, $stock = null ): array {
		return array( 'id' => $id, 'price' => $price, 'stock' => $stock, 'name' => 'G' . $id );
	}

	public function test_validation_per_mode() {
		$today = '2026-12-16';
		$ok    = BonusOffers::validate( array( 'name' => 'A', 'products' => array( 1 ), 'mode' => 'fixed', 'gift_products' => array( 2 ) ), $today );
		$this->assertSame( array(), $ok['errors'] );
		$two = BonusOffers::validate( array( 'name' => 'A', 'products' => array( 1 ), 'mode' => 'fixed', 'gift_products' => array( 2, 3 ) ), $today );
		$this->assertContains( 'Choose exactly one free game.', $two['errors'] );
		$none = BonusOffers::validate( array( 'name' => '', 'mode' => 'random' ), $today );
		$this->assertContains( 'Give the offer a name.', $none['errors'] );
		$this->assertContains( 'Choose at least one game or category that earns the free game.', $none['errors'] );
		$this->assertContains( 'Choose the free games (games or categories).', $none['errors'] );
		$one = BonusOffers::validate( array( 'name' => 'A', 'products' => array( 1 ), 'mode' => 'choose', 'gift_products' => array( 2 ) ), $today );
		$this->assertContains( 'Give the customer at least two free games to choose from.', $one['errors'] );
		$cat = BonusOffers::validate( array( 'name' => 'A', 'categories' => array( 7 ), 'mode' => 'choose', 'gift_categories' => array( 8 ) ), $today );
		$this->assertSame( array(), $cat['errors'] );
		$pct = BonusOffers::validate( array( 'name' => 'A', 'products' => array( 1 ), 'mode' => 'similar', 'gift_categories' => array( 8 ), 'percent' => '0' ), $today );
		$this->assertContains( 'The price range must be a whole number from 1 to 100.', $pct['errors'] );
		$max = BonusOffers::validate( array( 'name' => 'A', 'products' => array( 1 ), 'mode' => 'fixed', 'gift_products' => array( 2 ), 'max' => '51' ), $today );
		$this->assertContains( 'Free games per order must be a whole number from 1 to 50.', $max['errors'] );
		$past = BonusOffers::validate( array( 'name' => 'A', 'products' => array( 1 ), 'mode' => 'fixed', 'gift_products' => array( 2 ), 'until' => '2026-12-01' ), $today );
		$this->assertContains( 'The last day cannot be in the past.', $past['errors'] );
		$mode = BonusOffers::validate( array( 'name' => 'A', 'products' => array( 1 ), 'mode' => 'magic', 'gift_products' => array( 2 ) ), $today );
		$this->assertContains( 'Choose how the free game is given.', $mode['errors'] );
	}

	public function test_matching_and_oldest_offer_wins() {
		$today  = '2026-12-16';
		$a      = self::offer( array( 'id' => 5, 'products' => array(), 'categories' => array( 3 ) ) );
		$b      = self::offer( array( 'id' => 2, 'products' => array( 10 ) ) );
		$off    = self::offer( array( 'id' => 1, 'products' => array( 10 ), 'enabled' => false ) );
		$ended  = self::offer( array( 'id' => 3, 'products' => array( 10 ), 'until' => '2026-12-15' ) );
		$this->assertSame( 2, BonusOffers::forProduct( array( $a, $b, $off, $ended ), 10, 0, array( 3 ), $today )['id'] );
		$this->assertSame( 5, BonusOffers::forProduct( array( $a, $b ), 11, 0, array( 9, 3 ), $today )['id'] ); // Parent category.
		$this->assertNull( BonusOffers::forProduct( array( $a, $b ), 11, 0, array( 9 ), $today ) );
		$v = self::offer( array( 'products' => array( 77 ) ) );
		$this->assertTrue( BonusOffers::matches( $v, 10, 77, array(), $today ) );
		$this->assertFalse( BonusOffers::matches( $v, 10, 78, array(), $today ) );
		$this->assertTrue( BonusOffers::matches( self::offer( array( 'until' => $today ) ), 10, 0, array(), $today ) ); // Last day included.
	}

	public function test_one_per_copy_up_to_the_offer_max() {
		$lines = array(
			array( 'key' => 'a', 'offer_id' => 1, 'qty' => 3 ),
			array( 'key' => 'b', 'offer_id' => 1, 'qty' => 2 ),
			array( 'key' => 'c', 'offer_id' => 2, 'qty' => 4 ),
		);
		$this->assertSame( array( 'a' => 3, 'b' => 1, 'c' => 1 ), BonusOffers::counts( $lines, array( 1 => 4, 2 => 1 ) ) );
		$this->assertSame( array( 'a' => 1 ), BonusOffers::counts( array( array( 'key' => 'a', 'offer_id' => 1, 'qty' => 5 ) ), array( 1 => 1 ) ) );
	}

	public function test_similar_price_is_never_above_and_within_range() {
		$o    = self::offer( array( 'mode' => 'similar', 'percent' => 20, 'gift_categories' => array( 8 ) ) );
		$pool = array( self::c( 1, '100' ), self::c( 2, '80' ), self::c( 3, '79.99' ), self::c( 4, '100.01' ), self::c( 5, '90' ), self::c( 6, '' ), self::c( 10, '95' ) );
		$ids  = array_column( BonusOffers::eligible( $o, $pool, array( 10, 0 ), '100' ), 'id' );
		$this->assertSame( array( 1, 2, 5 ), $ids ); // 10 is the bought game itself.
		$this->assertSame( array(), BonusOffers::eligible( $o, $pool, array(), '0' ) );
		$random = self::offer( array( 'mode' => 'random', 'gift_products' => array( 1, 4 ) ) );
		$this->assertSame( array( 1, 2, 3, 4, 5, 6 ), array_column( BonusOffers::eligible( $random, $pool, array( 10 ), '100' ), 'id' ) );
	}

	public function test_pick_prefers_different_games_and_respects_stock() {
		$first = static function ( int $max ): int {
			return 0;
		};
		$this->assertSame( array( 1, 2, 3 ), BonusOffers::pick( array( self::c( 1, '1' ), self::c( 2, '1' ), self::c( 3, '1' ) ), 3, $first ) );
		$this->assertSame( array( 1, 2, 1 ), BonusOffers::pick( array( self::c( 1, '1' ), self::c( 2, '1' ) ), 3, $first ) );
		$this->assertSame( array( 1, 2, 2 ), BonusOffers::pick( array( self::c( 1, '1', 1 ), self::c( 2, '1', 5 ) ), 3, $first ) );
		$this->assertSame( array( 1 ), BonusOffers::pick( array( self::c( 1, '1', 1 ), self::c( 2, '1', 0 ) ), 3, $first ) );
		$this->assertSame( array(), BonusOffers::pick( array(), 2, $first ) );
		$last = static function ( int $max ): int {
			return $max;
		};
		$this->assertSame( array( 3, 2 ), BonusOffers::pick( array( self::c( 1, '1' ), self::c( 2, '1' ), self::c( 3, '1' ) ), 2, $last ) );
	}
}
