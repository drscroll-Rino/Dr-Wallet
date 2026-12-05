<?php
namespace DrWallet\Tests;

use DrWallet\Cashback;
use PHPUnit\Framework\TestCase;

class CashbackTest extends TestCase {

	private function c( $total, $type, $value, $max = '0' ): string {
		return Cashback::compute( $total, $type, $value, $max )->toDecimalString( 2 );
	}

	public function test_percent() {
		$this->assertSame( '5.00', $this->c( '100', 'percent', '5' ) );
		$this->assertSame( '1.67', $this->c( '33.33', 'percent', '5' ) ); // 1.6665 -> 1.67.
	}

	public function test_percent_rounds_half_up() {
		$this->assertSame( '0.01', $this->c( '0.10', 'percent', '5' ) );  // 0.005 -> 0.01.
		$this->assertSame( '0.00', $this->c( '0.09', 'percent', '5' ) );  // 0.0045 -> 0.00.
		$this->assertSame( '2.50', $this->c( '50', 'percent', '5' ) );
		$this->assertSame( '3.75', $this->c( '75', 'percent', '5' ) );
	}

	public function test_fixed() {
		$this->assertSame( '10.00', $this->c( '200', 'fixed', '10' ) );
		$this->assertSame( '10.01', $this->c( '200', 'fixed', '10.005' ) );
		// Never more than the order total.
		$this->assertSame( '4.00', $this->c( '4', 'fixed', '10' ) );
	}

	public function test_cap() {
		$this->assertSame( '20.00', $this->c( '1000', 'percent', '5', '20' ) );
		$this->assertSame( '50.00', $this->c( '1000', 'percent', '5', '0' ) ); // 0 = no cap.
		$this->assertSame( '5.00', $this->c( '1000', 'fixed', '10', '5' ) );
		$this->assertSame( '1.00', $this->c( '20', 'percent', '5', '5' ) );
	}

	public function test_zero_and_invalid() {
		$this->assertSame( '0.00', $this->c( '0', 'percent', '5' ) );
		$this->assertSame( '0.00', $this->c( '100', 'percent', '0' ) );
		$this->assertSame( '0.00', $this->c( '100', 'fixed', '0' ) );
		$this->assertSame( '0.00', $this->c( '-5', 'percent', '5' ) );
		$this->assertSame( '0.00', $this->c( '100', 'bogus', '5' ) );
		$this->assertSame( '0.00', $this->c( 'abc', 'percent', '5' ) );
	}
}
