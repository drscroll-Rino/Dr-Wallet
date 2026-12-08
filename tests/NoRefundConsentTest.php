<?php
namespace DrWallet\Tests;

use DrWallet\NoRefundConsent;
use PHPUnit\Framework\TestCase;

/** "No refund once paid" consent: which carts need it (pure part). */
class NoRefundConsentTest extends TestCase {

	public function test_needed_for_a_gift_or_a_flagged_code_product_only() {
		$this->assertFalse( NoRefundConsent::needed( array() ) );
		$this->assertFalse( NoRefundConsent::needed( array( array( 'gift' => false, 'flagged' => false ) ) ) );
		$this->assertTrue( NoRefundConsent::needed( array( array( 'gift' => false, 'flagged' => false ), array( 'gift' => true, 'flagged' => false ) ) ) );
		$this->assertTrue( NoRefundConsent::needed( array( array( 'gift' => false, 'flagged' => true ) ) ) );
	}

	public function test_consent_is_bound_to_the_gift_and_code_lines() {
		$a = array( 'product_id' => 5, 'variation_id' => 0, 'qty' => 1, 'gift' => true, 'flagged' => false );
		$b = array( 'product_id' => 9, 'variation_id' => 12, 'qty' => 2, 'gift' => false, 'flagged' => true );
		$o = array( 'product_id' => 3, 'variation_id' => 0, 'qty' => 4, 'gift' => false, 'flagged' => false );
		$this->assertSame( '', NoRefundConsent::signature( array( $o ) ) ); // Nothing to consent to.
		$this->assertSame( NoRefundConsent::signature( array( $a, $b ) ), NoRefundConsent::signature( array( $b, $o, $a ) ) ); // Order and other lines do not matter.
		$this->assertNotSame( NoRefundConsent::signature( array( $a ) ), NoRefundConsent::signature( array( $a, $b ) ) ); // A new code product asks again.
		$this->assertNotSame( NoRefundConsent::signature( array( $a ) ), NoRefundConsent::signature( array( array( 'qty' => 2 ) + $a ) ) ); // So does a new quantity.
	}
}
