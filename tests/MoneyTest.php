<?php
namespace DrWallet\Tests;

use DrWallet\Converter;
use DrWallet\Money;
use DrWallet\RateNotConfigured;
use DrWallet\Settings;
use PHPUnit\Framework\TestCase;

class MoneyTest extends TestCase {

	public function test_parse_and_format_roundtrip() {
		$this->assertSame( '12.50000000', Money::fromDecimalString( '12.5' )->toDecimalString() );
		$this->assertSame( 1250000000, Money::fromDecimalString( '12.5' )->units() );
		$this->assertSame( '0.00000001', Money::fromDecimalString( '0.00000001' )->toDecimalString() );
		$this->assertSame( '-3.20', Money::fromDecimalString( '-3.2' )->toDecimalString( 2 ) );
		$this->assertSame( '12.5', Money::fromDecimalString( '12.50000000' )->toPlainString() );
		$this->assertSame( '100', Money::fromDecimalString( '100' )->toPlainString() );
		$this->assertSame( '0', Money::zero()->toPlainString() );
	}

	public function test_rejects_garbage() {
		foreach ( array( '', 'abc', '1.123456789', '1,5', '.5', '1e3' ) as $bad ) {
			try {
				Money::fromDecimalString( $bad );
				$this->fail( 'accepted ' . $bad );
			} catch ( \InvalidArgumentException $e ) {
				$this->addToAssertionCount( 1 );
			}
		}
	}

	public function test_lenient_legacy_parse() {
		$this->assertSame( '7.00', Money::fromNumeric( '7' )->toDecimalString( 2 ) );
		$this->assertSame( '0.00', Money::fromNumeric( '1.0E-12' )->toDecimalString( 2 ) );
		$this->assertSame( '12.34567891', Money::fromNumeric( '12.345678912' )->toDecimalString() );
	}

	public function test_integer_arithmetic_has_no_float_drift() {
		$a = Money::fromDecimalString( '0.1' );
		$b = Money::fromDecimalString( '0.2' );
		$this->assertTrue( $a->add( $b )->equals( Money::fromDecimalString( '0.3' ) ) );
		$this->assertSame( 0, $a->add( $b )->compare( Money::fromDecimalString( '0.3' ) ) );
		$this->assertSame( 1, $b->compare( $a ) );
		$this->assertSame( '-0.10', $a->sub( $b )->toDecimalString( 2 ) );
		$this->assertTrue( Money::min( $a, $b )->equals( $a ) );
		$this->assertTrue( Money::max( $a, $b )->equals( $b ) );
	}

	public function test_round_half_up_two_decimals() {
		$this->assertSame( '1.01', Money::fromDecimalString( '1.005' )->toDecimalString( 2 ) );
		$this->assertSame( '1.00', Money::fromDecimalString( '1.004999' )->toDecimalString( 2 ) );
		$this->assertSame( '0.51', Money::fromDecimalString( '0.505' )->round2()->toDecimalString( 2 ) );
		$this->assertSame( '-0.51', Money::fromDecimalString( '-0.505' )->round2()->toDecimalString( 2 ) );
	}

	public function test_usd_to_egp_conversion_half_up() {
		$rate = Money::fromDecimalString( '50.5' );
		$c    = new Converter( $rate );
		$this->assertSame( '505.00', $c->convert( Money::fromDecimalString( '10' ), 'USD', 'EGP' )->toDecimalString( 2 ) );
		// 0.01 * 50.5 = 0.505 -> 0.51 (half-up).
		$this->assertSame( '0.51', $c->convert( Money::fromDecimalString( '0.01' ), 'USD', 'EGP' )->toDecimalString( 2 ) );
		// 1.00 * 50.004 = 50.004 -> 50.00.
		$c2 = new Converter( Money::fromDecimalString( '50.004' ) );
		$this->assertSame( '50.00', $c2->convert( Money::fromDecimalString( '1' ), 'USD', 'EGP' )->toDecimalString( 2 ) );
	}

	public function test_egp_to_usd_conversion_half_up() {
		$c = new Converter( Money::fromDecimalString( '50' ) );
		$this->assertSame( '2.00', $c->convert( Money::fromDecimalString( '100' ), 'EGP', 'USD' )->toDecimalString( 2 ) );
		// 0.25 EGP / 50 = 0.005 USD -> 0.01.
		$this->assertSame( '0.01', $c->convert( Money::fromDecimalString( '0.25' ), 'EGP', 'USD' )->toDecimalString( 2 ) );
		// 1 / 3 = 0.3333 -> 0.33 ; 2 / 3 = 0.6666 -> 0.67.
		$c3 = new Converter( Money::fromDecimalString( '3' ) );
		$this->assertSame( '0.33', $c3->convert( Money::fromDecimalString( '1' ), 'EGP', 'USD' )->toDecimalString( 2 ) );
		$this->assertSame( '0.67', $c3->convert( Money::fromDecimalString( '2' ), 'EGP', 'USD' )->toDecimalString( 2 ) );
	}

	public function test_floor_conversion_never_exceeds_exact_value() {
		$c = new Converter( Money::fromDecimalString( '3' ) );
		$this->assertSame( '0.66', $c->convert( Money::fromDecimalString( '2' ), 'EGP', 'USD', true )->toDecimalString( 2 ) );
		$this->assertSame( '0.00', $c->convert( Money::fromDecimalString( '0.0299' ), 'EGP', 'USD', true )->toDecimalString( 2 ) );
		$this->assertSame( '0.03', ( new Converter( Money::fromDecimalString( '0.5' ) ) )->convert( Money::fromDecimalString( '0.0699' ), 'USD', 'EGP', true )->toDecimalString( 2 ) );
		$this->assertSame( '1.23', Money::fromDecimalString( '1.23999999' )->floor2()->toDecimalString( 2 ) );
	}

	public function test_large_amounts_do_not_overflow() {
		$c = new Converter( Money::fromDecimalString( '48.7512' ) );
		$this->assertSame( '4875120.00', $c->convert( Money::fromDecimalString( '100000' ), 'USD', 'EGP' )->toDecimalString( 2 ) );
		$this->assertSame( '100000.00', $c->convert( Money::fromDecimalString( '4875120' ), 'EGP', 'USD' )->toDecimalString( 2 ) );
	}

	public function test_same_currency_is_identity_and_needs_no_rate() {
		$c = new Converter( null );
		$m = Money::fromDecimalString( '12.345' );
		$this->assertSame( $m, $c->convert( $m, 'usd', 'USD' ) );
	}

	public function test_rate_not_configured_is_thrown() {
		foreach ( array( null, Money::zero(), Money::fromDecimalString( '-1' ) ) as $rate ) {
			$c = new Converter( $rate );
			try {
				$c->convert( Money::fromDecimalString( '1' ), 'USD', 'EGP' );
				$this->fail( 'no exception' );
			} catch ( RateNotConfigured $e ) {
				$this->addToAssertionCount( 1 );
			}
		}
	}

	public function test_settings_rate_parsing() {
		$this->assertNull( Settings::parseRate( '' ) );
		$this->assertNull( Settings::parseRate( '0' ) );
		$this->assertNull( Settings::parseRate( 'abc' ) );
		$this->assertNull( Settings::parseRate( false ) );
		$this->assertSame( '50.25', Settings::parseRate( '50.25' )->toPlainString() );
	}

	public function test_unsupported_currency_rejected() {
		$this->expectException( \InvalidArgumentException::class );
		( new Converter( Money::fromDecimalString( '2' ) ) )->convert( Money::fromDecimalString( '1' ), 'USD', 'EUR' );
	}
}
