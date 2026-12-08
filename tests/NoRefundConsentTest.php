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
}
