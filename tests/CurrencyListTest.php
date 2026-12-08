<?php
namespace DrWallet\Tests;

use DrWallet\Allocation;
use DrWallet\Allocator;
use DrWallet\Converter;
use DrWallet\Currency;
use DrWallet\LineItems;
use DrWallet\Money;
use DrWallet\RateNotConfigured;
use DrWallet\RateTable;
use DrWallet\Rates\RateResolver;
use DrWallet\Rates\RateProvider;
use DrWallet\SettingsValidator;
use PHPUnit\Framework\TestCase;

/** Custom wallet currencies: list, rate table, conversion between any two, allocation and settings. */
class CurrencyListTest extends TestCase {

	protected function tearDown(): void {
		Currency::override( null );
	}

	private function m( string $v ): Money {
		return Money::fromDecimalString( $v );
	}

	public function test_default_list_is_unchanged() {
		$this->assertSame( array( 'USD', 'EGP' ), Currency::all() );
		$this->assertSame( 'USD', Currency::base() );
	}

	public function test_clean_list_accepts_two_decimal_iso_codes_only() {
		$r = Currency::cleanList( "sar, usd\nEGP;SAR  kwd jpy us1 EURO" );
		$this->assertSame( array( 'SAR', 'USD', 'EGP' ), $r['list'] );
		$this->assertSame( array( 'KWD', 'JPY', 'US1', 'EURO' ), $r['bad'] );
		$this->assertSame( array( 'list' => array(), 'bad' => array() ), Currency::cleanList( null ) );
	}

	public function test_override_changes_what_is_supported() {
		Currency::override( array( 'SAR', 'USD', 'AED' ) );
		$this->assertSame( 'SAR', Currency::base() );
		$this->assertTrue( Currency::isSupported( 'aed' ) );
		$this->assertFalse( Currency::isSupported( 'EGP' ) );
		$this->assertSame( 'AED', Currency::normalize( ' aed ' ) );
		$this->expectException( \InvalidArgumentException::class );
		Currency::normalize( 'EGP' );
	}

	public function test_rate_table_and_pair_rates() {
		$t = new RateTable( 'USD', array( 'EGP' => '50', 'SAR' => '3.75', 'BAD' => '0', 'NO' => 'x' ) );
		$this->assertSame( array( 'USD', 'EGP', 'SAR' ), $t->codes() );
		$this->assertSame( '1', $t->rate( 'USD' )->toPlainString() );
		$this->assertSame( '13.33333333', $t->cross( 'SAR', 'EGP' )->toPlainString() ); // 50 / 3.75, rounded once.
		$this->assertSame( '50', $t->pairRate( 'USD', 'EGP' ) );
		$this->assertSame( '50', $t->pairRate( 'EGP', 'USD' ) ); // Always "EGP per 1 USD", as the ledger stored it before.
		$this->assertSame( '13.33333333', $t->pairRate( 'SAR', 'EGP' ) );
		$this->assertSame( '1', $t->pairRate( 'EGP', 'EGP' ) );
		$this->assertSame( '', $t->pairRate( 'USD', 'AED' ) );
	}

	public function test_converter_keeps_the_old_usd_egp_results() {
		$old = new Converter( $this->m( '48.5' ) );
		$new = new Converter( new RateTable( 'USD', array( 'EGP' => '48.5' ) ) );
		foreach ( array( '1', '0.01', '123.45', '999.99' ) as $a ) {
			$this->assertTrue( $old->convert( $this->m( $a ), 'USD', 'EGP' )->equals( $new->convert( $this->m( $a ), 'USD', 'EGP' ) ) );
			$this->assertTrue( $old->convert( $this->m( $a ), 'EGP', 'USD', true )->equals( $new->convert( $this->m( $a ), 'EGP', 'USD', true ) ) );
		}
		$this->assertSame( '48.5', $old->rateString() );
		$this->assertSame( '48.5', $new->rateString() );
		$this->assertNull( ( new Converter( null ) )->rate() );
	}

	public function test_conversion_between_two_non_base_currencies() {
		Currency::override( array( 'USD', 'EGP', 'SAR' ) );
		$c = new Converter( new RateTable( 'USD', array( 'EGP' => '50', 'SAR' => '3.75' ) ) );
		$this->assertSame( '133.33', $c->convert( $this->m( '10' ), 'SAR', 'EGP' )->toDecimalString( 2 ) );
		$this->assertSame( '7.50', $c->convert( $this->m( '100' ), 'EGP', 'SAR' )->toDecimalString( 2 ) );
		$this->assertSame( '37.50', $c->convert( $this->m( '10' ), 'USD', 'SAR' )->toDecimalString( 2 ) );
		$this->assertSame( '2.66', $c->convert( $this->m( '10' ), 'SAR', 'USD', true )->toDecimalString( 2 ) ); // 2.666.. floored.
		$this->assertTrue( $c->canConvert( 'SAR', 'EGP' ) );
	}

	public function test_currency_without_rate_is_not_convertible() {
		Currency::override( array( 'USD', 'EGP', 'AED' ) );
		$c = new Converter( new RateTable( 'USD', array( 'EGP' => '50' ) ) );
		$this->assertFalse( $c->canConvert( 'AED', 'USD' ) );
		$this->assertTrue( $c->canConvert( 'AED', 'AED' ) );
		$this->expectException( RateNotConfigured::class );
		$c->convert( $this->m( '1' ), 'AED', 'EGP' );
	}

	public function test_allocation_records_each_lines_own_rate() {
		Currency::override( array( 'USD', 'EGP', 'SAR' ) );
		$conv    = new Converter( new RateTable( 'USD', array( 'EGP' => '50', 'SAR' => '3.75' ) ) );
		$batches = array(
			array( 'id' => 1, 'currency' => 'SAR', 'remaining' => '3.75', 'expires_at' => '2026-02-01 00:00:00', 'scope' => null, 'status' => 'active' ),
			array( 'id' => 2, 'currency' => 'USD', 'remaining' => '100', 'expires_at' => null, 'scope' => null, 'status' => 'active' ),
		);
		$a = ( new Allocator( $conv ) )->allocate( $batches, 'EGP', $this->m( '100' ), new LineItems( array(), $this->m( '100' ) ), '2026-01-01 00:00:00' );
		$l = $a->lines();
		$this->assertSame( '0.075', $l[0]['rate'] );       // SAR per 1 EGP (batch units per 1 order unit).
		$this->assertSame( '50', $l[1]['rate'] );          // USD -> EGP.
		$this->assertTrue( $a->total()->compare( $this->m( '100' ) ) <= 0 );
		// Stored and read back, every line keeps its rate; a line stored without one falls back to the top-level rate.
		$back = Allocation::fromArray( $a->toArray() );
		$this->assertSame( '0.075', $back->lineRate( $back->lines()[0] ) );
		$old = Allocation::fromArray( array( 'order_currency' => 'EGP', 'rate' => '48', 'lines' => array( array( 'batch_id' => 9, 'currency' => 'USD', 'batch_amount' => '1', 'order_amount' => '48' ) ) ) );
		$this->assertSame( '48', $old->lineRate( $old->lines()[0] ) );
	}

	public function test_rate_resolver_table_per_currency() {
		$fox = new class() implements RateProvider {
			public function rate( string $from, string $to ): ?string {
				return 'SAR' === $to ? '3.75' : null;
			}
		};
		$r = RateResolver::table( 'fox', $fox, array( 'EGP' => '50', 'SAR' => '9' ), array( 'USD', 'EGP', 'SAR', 'AED' ), 'USD' );
		$this->assertSame( '3.75', $r['table']->rate( 'SAR' )->toPlainString() ); // FOX first.
		$this->assertSame( '50', $r['table']->rate( 'EGP' )->toPlainString() );   // Manual fallback.
		$this->assertFalse( $r['table']->has( 'AED' ) );                            // No rate: not convertible.
		$this->assertSame( array( 'EGP' => 'manual', 'SAR' => 'fox', 'AED' => null ), $r['sources'] );
		$m = RateResolver::table( 'manual', $fox, array( 'SAR' => '9' ), array( 'USD', 'SAR' ), 'USD' );
		$this->assertSame( '9', $m['table']->rate( 'SAR' )->toPlainString() );
	}

	public function test_high_rates_never_overflow_the_cross_factor() {
		Currency::override( array( 'USD', 'EGP', 'NGN' ) );
		$c = new Converter( new RateTable( 'USD', array( 'EGP' => '50', 'NGN' => '1500' ) ) );
		$this->assertTrue( $c->canConvert( 'EGP', 'NGN' ) );
		$this->assertSame( '3000.00', $c->convert( $this->m( '100' ), 'EGP', 'NGN' )->toDecimalString( 2 ) );
		$this->assertSame( '30', \DrWallet\Rates\RateMath::ratio( $this->m( '1500' ), $this->m( '50' ) )->toPlainString() );
		$this->assertSame( '0.33333333', \DrWallet\Rates\RateMath::ratio( $this->m( '1' ), $this->m( '3' ) )->toPlainString() );
		$this->assertSame( '0.66666667', \DrWallet\Rates\RateMath::ratio( $this->m( '2' ), $this->m( '3' ) )->toPlainString() );
		$this->assertSame( '0.66666666', \DrWallet\Rates\RateMath::ratio( $this->m( '2' ), $this->m( '3' ), true )->toPlainString() );
	}

	public function test_floor_conversion_between_non_base_currencies_never_over_covers() {
		Currency::override( array( 'USD', 'EGP', 'SAR' ) );
		$c = new Converter( new RateTable( 'USD', array( 'EGP' => '50.35', 'SAR' => '3.75' ) ) );
		// 18205.62 EGP is worth 1355.92999.. SAR: truncated, never 1355.93.
		$this->assertSame( '1355.92', $c->convert( $this->m( '18205.62' ), 'EGP', 'SAR', true )->toDecimalString( 2 ) );
	}

	public function test_a_batch_outside_the_list_is_skipped_not_fatal() {
		$conv    = new Converter( $this->m( '50' ) );
		$batches = array(
			array( 'id' => 1, 'currency' => 'SAR', 'remaining' => '100', 'expires_at' => null, 'scope' => null, 'status' => 'active' ),
			array( 'id' => 2, 'currency' => 'USD', 'remaining' => '5', 'expires_at' => null, 'scope' => null, 'status' => 'active' ),
		);
		$a = ( new Allocator( $conv ) )->allocate( $batches, 'USD', $this->m( '10' ), new LineItems( array(), $this->m( '10' ) ), '2026-01-01 00:00:00' );
		$this->assertCount( 1, $a->lines() );
		$this->assertSame( 2, $a->lines()[0]['batch_id'] );
		// An old allocation in a currency that left the list can still be read (its refund must find its batches).
		$old = Allocation::fromArray( array( 'order_currency' => 'SAR', 'rate' => '', 'lines' => array( array( 'batch_id' => 1, 'currency' => 'SAR', 'batch_amount' => '1', 'order_amount' => '1' ) ) ) );
		$this->assertSame( 'SAR', $old->orderCurrency() );
	}

	public function test_switching_off_with_balances_outside_usd_egp_is_refused() {
		$in = array( 'topup_max' => '5000', 'topup_min' => '2', 'rate_source' => 'manual', 'usd_egp_rate' => '48', 'features' => array( 'custom_currencies' => '0' ) );
		$r  = SettingsValidator::validate( $in, function () {
			return null;
		}, null, array( 'USD', 'SAR' ) );
		$this->assertArrayHasKey( 'features_custom_currencies', $r['errors'] );
		$this->assertStringContainsString( 'SAR', $r['errors']['features_custom_currencies'] );
	}

	public function test_changing_the_base_clears_the_manual_rates() {
		$r = $this->validate( array( 'currencies' => 'EGP, USD, SAR', 'rates' => array( 'USD' => '0.02', 'SAR' => '3.75' ) ) );
		$this->assertSame( array( 'EGP', 'USD', 'SAR' ), $r['values']['dr_wallet_currencies'] );
		$this->assertSame( array(), $r['values']['dr_wallet_rates'] ); // 3.75 was "per 1 USD": meaningless against EGP.
	}

	public function test_the_hidden_legacy_rate_is_kept_while_custom_currencies_are_on() {
		$in = array( 'topup_max' => '5000', 'topup_min' => '2', 'rate_source' => 'manual', 'features' => array( 'custom_currencies' => '1' ), 'currencies' => 'USD, EGP' );
		$r  = SettingsValidator::validate( $in, function () {
			return null;
		} );
		$this->assertArrayNotHasKey( 'dr_wallet_usd_egp_rate', $r['values'] );
		$this->assertArrayNotHasKey( 'usd_egp_rate', $r['errors'] );
	}

	private function validate( array $extra, ?array $inUse = null ): array {
		$in = $extra + array( 'topup_max' => '5000', 'topup_min' => '2', 'rate_source' => 'manual', 'usd_egp_rate' => '48', 'features' => array( 'custom_currencies' => '1' ) );
		return SettingsValidator::validate( $in, function () {
			return null;
		}, null, $inUse );
	}

	public function test_settings_save_the_list_and_rates() {
		$r = $this->validate( array( 'currencies' => 'usd, egp, sar', 'rates' => array( 'EGP' => '50', 'SAR' => '3.75', 'XXX' => '1' ) ) );
		$this->assertSame( array(), $r['errors'] );
		$this->assertSame( array( 'USD', 'EGP', 'SAR' ), $r['values']['dr_wallet_currencies'] );
		$this->assertSame( array( 'EGP' => '50', 'SAR' => '3.75' ), $r['values']['dr_wallet_rates'] );
	}

	public function test_settings_refuse_bad_codes_empty_lists_and_removing_used_currencies() {
		$this->assertArrayHasKey( 'currencies', $this->validate( array( 'currencies' => 'USD, KWD' ) )['errors'] );
		$this->assertArrayHasKey( 'currencies', $this->validate( array( 'currencies' => '' ) )['errors'] );
		$r = $this->validate( array( 'currencies' => 'USD, SAR' ), array( 'USD', 'EGP' ) );
		$this->assertArrayHasKey( 'currencies', $r['errors'] );
		$this->assertStringContainsString( 'EGP', $r['errors']['currencies'] );
		$this->assertArrayHasKey( 'rates_SAR', $this->validate( array( 'currencies' => 'USD, SAR', 'rates' => array( 'SAR' => '-1' ) ) )['errors'] );
	}

	public function test_action_currency_may_use_a_currency_added_in_the_same_save() {
		$r = $this->validate( array( 'currencies' => 'USD, EGP, SAR', 'act_signup' => '1', 'act_signup_amount' => '5', 'act_signup_currency' => 'sar' ) );
		$this->assertArrayNotHasKey( 'act_signup_currency', $r['errors'] );
		$this->assertSame( 'SAR', $r['values']['dr_wallet_act_signup_currency'] );
	}

	public function test_replacing_a_currency_in_one_save_moves_the_selects_to_the_new_base() {
		$r = $this->validate( array( 'currencies' => 'SAR', 'legacy_currency' => 'USD', 'act_signup_currency' => 'USD' ) );
		$this->assertArrayNotHasKey( 'legacy_currency', $r['errors'] );
		$this->assertArrayNotHasKey( 'act_signup_currency', $r['errors'] );
		$this->assertSame( 'SAR', $r['values']['dr_wallet_legacy_currency'] );
		$this->assertSame( 'SAR', $r['values']['dr_wallet_act_signup_currency'] );
		$this->assertArrayHasKey( 'legacy_currency', $this->validate( array( 'currencies' => 'SAR', 'legacy_currency' => 'XYZ' ) )['errors'] );
	}

	public function test_switch_off_never_writes_the_list() {
		$in = array( 'topup_max' => '5000', 'topup_min' => '2', 'rate_source' => 'manual', 'usd_egp_rate' => '48', 'currencies' => 'SAR' );
		$r  = SettingsValidator::validate( $in, function () {
			return null;
		} );
		$this->assertArrayNotHasKey( 'dr_wallet_currencies', $r['values'] );
	}
}
