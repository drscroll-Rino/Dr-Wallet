<?php
namespace DrWallet\Tests;

use DrWallet\Features;
use PHPUnit\Framework\TestCase;

class FeaturesTest extends TestCase {

	public function test_defaults_and_overrides() {
		$this->assertFalse( Features::resolve( array(), 'topup' ) );
		$this->assertTrue( Features::resolve( array(), 'wallet_payment' ) );
		$this->assertFalse( Features::resolve( '', 'cashback' ) );
		$this->assertTrue( Features::resolve( array( 'topup' => '1' ), 'topup' ) );
		$this->assertFalse( Features::resolve( array( 'wallet_payment' => 'false' ), 'wallet_payment' ) );
		$this->assertFalse( Features::resolve( array( 'bogus' => true ), 'bogus' ) );
		$this->assertFalse( Features::resolve( array(), 'api' ) ); // The application API is opt-in.
		$this->assertTrue( Features::resolve( array( 'api' => '1' ), 'api' ) );
		foreach ( array( 'topup', 'wallet_payment', 'cashback', 'refunds', 'transfers', 'withdrawals', 'expiry', 'expiry_notice' ) as $k ) {
			$this->assertArrayHasKey( $k, Features::defaults() );
		}
	}
}
