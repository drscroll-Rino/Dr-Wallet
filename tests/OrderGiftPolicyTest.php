<?php
namespace DrWallet\Tests;

use DrWallet\Codes\OrderGiftPolicy;
use DrWallet\SettingsValidator;
use PHPUnit\Framework\TestCase;

class OrderGiftPolicyTest extends TestCase {

	private function base( array $over = array() ): array {
		return $over + array(
			'owner'   => 5,
			'viewer'  => 5,
			'status'  => 'completed',
			'pending' => false,
			'lines'   => array( true, true ),
		);
	}

	public function test_scope() {
		$this->assertTrue( OrderGiftPolicy::lineInScope( 10, 0, array(), array(), array() ) ); // Nothing chosen = all.
		$this->assertTrue( OrderGiftPolicy::lineInScope( 10, 0, array(), array( 10 ), array() ) );
		$this->assertTrue( OrderGiftPolicy::lineInScope( 10, 11, array(), array( 11 ), array() ) ); // A chosen variation.
		$this->assertTrue( OrderGiftPolicy::lineInScope( 10, 0, array( 3, 1 ), array(), array( 1 ) ) ); // Parent category.
		$this->assertFalse( OrderGiftPolicy::lineInScope( 10, 0, array( 3 ), array( 99 ), array( 1 ) ) );
	}

	public function test_only_the_owner_of_a_completed_order_with_every_line_allowed() {
		$this->assertTrue( OrderGiftPolicy::eligible( $this->base() ) );
		$this->assertFalse( OrderGiftPolicy::eligible( $this->base( array( 'viewer' => 6 ) ) ) );
		$this->assertFalse( OrderGiftPolicy::eligible( $this->base( array( 'owner' => 0, 'viewer' => 0 ) ) ) );
		foreach ( array( 'processing', 'pending', 'refunded', 'cancelled', 'on-hold' ) as $st ) {
			$this->assertFalse( OrderGiftPolicy::eligible( $this->base( array( 'status' => $st ) ) ), $st );
		}
		$this->assertFalse( OrderGiftPolicy::eligible( $this->base( array( 'pending' => true ) ) ) ); // One code per order.
		$this->assertFalse( OrderGiftPolicy::eligible( $this->base( array( 'lines' => array( true, false ) ) ) ) );
		$this->assertFalse( OrderGiftPolicy::eligible( $this->base( array( 'lines' => array() ) ) ) );
	}

	public function test_waiting_period() {
		$day = 86400;
		$t0  = 1700000000;
		$this->assertSame( 10 * $day, OrderGiftPolicy::waitLeft( $t0, 10, $t0, false ) );
		$this->assertSame( 9 * $day, OrderGiftPolicy::waitLeft( $t0, 10, $t0 + $day, false ) );
		$this->assertSame( 0, OrderGiftPolicy::waitLeft( $t0, 10, $t0 + 10 * $day, false ) );
		$this->assertSame( 0, OrderGiftPolicy::waitLeft( $t0, 10, $t0, true ) ); // Exception from the order screen.
		$this->assertSame( 0, OrderGiftPolicy::waitLeft( $t0, 0, $t0, false ) ); // 0 days = no wait.
		$this->assertSame( 10, OrderGiftPolicy::daysLeft( 10 * $day ) );
		$this->assertSame( 1, OrderGiftPolicy::daysLeft( 1 ) );
		$this->assertSame( 0, OrderGiftPolicy::daysLeft( 0 ) );
		$o = $this->base();
		$this->assertTrue( OrderGiftPolicy::offered( $o + array( 'wait_left' => 5 ) ) ); // Shown, with the days left...
		$this->assertFalse( OrderGiftPolicy::eligible( $o + array( 'wait_left' => 5 ) ) ); // ...but not allowed yet.
		// The wait starts again for the new owner (last ownership change).
		$chain = array( array( 'type' => 'purchase', 'at' => '2026-01-01 00:00:00' ), array( 'type' => 'transfer', 'at' => '2026-02-01 00:00:00' ) );
		$this->assertSame( strtotime( '2026-02-01 00:00:00 UTC' ), OrderGiftPolicy::ownedSince( $chain, 123 ) );
		$this->assertSame( 123, OrderGiftPolicy::ownedSince( array(), 123 ) );
	}

	public function test_history_keeps_the_purchase_and_each_transfer() {
		$a = array( 'id' => 5, 'name' => 'Ali', 'email' => 'a@x.com' );
		$b = array( 'id' => 6, 'name' => 'Badr', 'email' => 'b@x.com' );
		$c = array( 'id' => 7, 'name' => 'Cyd', 'email' => 'c@x.com' );
		$h = OrderGiftPolicy::append( array(), $a, $b, '2026-01-01 10:00:00', '2026-01-20 10:00:00' );
		$this->assertCount( 2, $h );
		$this->assertSame( 'purchase', $h[0]['type'] );
		$this->assertSame( 5, $h[0]['to']['id'] );
		$this->assertSame( '2026-01-01 10:00:00', $h[0]['at'] );
		$this->assertSame( array( 5, 6 ), array( $h[1]['from']['id'], $h[1]['to']['id'] ) );
		$h = OrderGiftPolicy::append( $h, $b, $c, '2026-01-01 10:00:00', '2026-02-05 10:00:00' );
		$this->assertCount( 3, $h );
		$this->assertSame( array( 6, 7, '2026-02-05 10:00:00' ), array( $h[2]['from']['id'], $h[2]['to']['id'], $h[2]['at'] ) );
	}

	public function test_settings_days_and_scope() {
		$lookup = static function () {
			return 0;
		};
		$r = SettingsValidator::validate( array( 'order_gift_days' => '14', 'order_gift_products' => array( '12', 'x', '-3', '12' ), 'order_gift_categories' => array( '4' ) ), $lookup );
		$this->assertSame( 14, $r['values']['dr_wallet_order_gift_days'] );
		$this->assertSame( array( 12 ), $r['values']['dr_wallet_order_gift_products'] );
		$this->assertSame( array( 4 ), $r['values']['dr_wallet_order_gift_categories'] );
		$d = SettingsValidator::validate( array(), $lookup );
		$this->assertSame( 10, $d['values']['dr_wallet_order_gift_days'] ); // Default 10 days.
		$bad = SettingsValidator::validate( array( 'order_gift_days' => '-1' ), $lookup );
		$this->assertArrayHasKey( 'order_gift_days', $bad['errors'] );
	}
}
