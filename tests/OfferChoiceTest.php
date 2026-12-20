<?php
/**
 * One offer per order: which discount / cashback is used.
 *
 * @package DrWallet
 */

namespace DrWallet\Tests;

use DrWallet\OfferChoice;
use PHPUnit\Framework\TestCase;

final class OfferChoiceTest extends TestCase {

	private function offers(): array {
		return array(
			array( 'key' => 'code', 'label' => 'Discount code', 'amount' => '10' ),
			array( 'key' => 'rule:4', 'label' => 'Summer', 'amount' => '25.5' ),
			array( 'key' => 'coupon:abc', 'label' => 'Coupon ABC', 'amount' => '25.50' ),
			array( 'key' => 'rule:9', 'label' => 'Nothing', 'amount' => '0' ),
		);
	}

	public function test_the_biggest_offer_until_the_customer_chooses() {
		$this->assertSame( 'rule:4', OfferChoice::pick( $this->offers(), null ) ); // Tie: the first listed.
		$this->assertSame( 'code', OfferChoice::pick( $this->offers(), 'code' ) );
	}

	public function test_a_choice_no_longer_on_offer_falls_back_to_the_biggest() {
		$this->assertSame( 'rule:4', OfferChoice::pick( $this->offers(), 'rule:9' ) ); // Worth nothing now.
		$this->assertSame( 'rule:4', OfferChoice::pick( $this->offers(), 'coupon:gone' ) );
	}

	public function test_nothing_on_offer() {
		$this->assertNull( OfferChoice::pick( array(), 'code' ) );
		$this->assertNull( OfferChoice::pick( array( array( 'key' => 'code', 'amount' => '0' ) ), null ) );
	}

	public function test_worth_drops_empty_and_repeated_offers_and_rounds() {
		$w = OfferChoice::worth( array_merge( $this->offers(), array( array( 'key' => 'code', 'amount' => '99' ), array( 'key' => 'bad', 'amount' => 'x' ) ) ) );
		$this->assertSame( array( 'code', 'rule:4', 'coupon:abc' ), array_column( $w, 'key' ) );
		$this->assertSame( '25.50', $w[1]['amount'] );
	}

	public function test_cashback_parts() {
		$this->assertSame( array( 'code' => true, 'rules' => true, 'general' => true ), OfferChoice::cashbackParts( '' ) );
		$this->assertSame( array( 'code' => false, 'rules' => true, 'general' => false ), OfferChoice::cashbackParts( 'rules' ) );
		$this->assertSame( array( 'code' => true, 'rules' => false, 'general' => false ), OfferChoice::cashbackParts( 'code' ) );
		$this->assertSame( array( 'code' => false, 'rules' => false, 'general' => true ), OfferChoice::cashbackParts( 'general' ) );
	}

	public function test_coupon_keys() {
		$this->assertTrue( OfferChoice::isCoupon( 'coupon:abc' ) );
		$this->assertFalse( OfferChoice::isCoupon( 'code' ) );
		$this->assertFalse( OfferChoice::isCoupon( null ) );
	}
}
