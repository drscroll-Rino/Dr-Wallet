<?php
namespace DrWallet\Tests;

use DrWallet\WithdrawGate;
use PHPUnit\Framework\TestCase;

class WithdrawGateTest extends TestCase {

	public function test_closed_by_default_and_feature_must_be_on() {
		$closed = array( 'mode' => 'closed', 'users' => array() );
		$this->assertFalse( WithdrawGate::permits( 5, true, $closed ) );
		$this->assertFalse( WithdrawGate::permits( 5, false, array( 'mode' => 'all', 'users' => array() ) ) );
		$this->assertTrue( WithdrawGate::permits( 5, true, array( 'mode' => 'all', 'users' => array() ) ) );
	}

	public function test_selected_customers_only() {
		$s = array( 'mode' => 'selected', 'users' => array( 7, 9 ) );
		$this->assertTrue( WithdrawGate::permits( 7, true, $s ) );
		$this->assertFalse( WithdrawGate::permits( 8, true, $s ) );
		$this->assertFalse( WithdrawGate::permits( 0, true, array( 'mode' => 'all', 'users' => array() ) ) ); // guests never
	}
}
