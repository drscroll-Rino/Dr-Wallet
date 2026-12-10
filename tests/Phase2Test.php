<?php
namespace DrWallet\Tests;

use DrWallet\Admin\AdjustForm;
use DrWallet\Admin\AuditFormat;
use DrWallet\Admin\NotifyMessage;
use DrWallet\Converter;
use DrWallet\Features;
use DrWallet\RateNotConfigured;
use DrWallet\Rates\FoxRateProvider;
use DrWallet\Rates\ManualRateProvider;
use DrWallet\Rates\RateProvider;
use DrWallet\Rates\RateResolver;
use DrWallet\Settings;
use DrWallet\SettingsValidator;
use DrWallet\TopupGate;
use DrWallet\Tests\Support\Factory;
use PHPUnit\Framework\TestCase;

class FakeProvider implements RateProvider {
	private $r;
	public function __construct( ?string $r ) {
		$this->r = $r;
	}
	public function rate( string $from, string $to ): ?string {
		return $this->r;
	}
}

class Phase2Test extends TestCase {

	private function lookup(): callable {
		return static function ( $tok ) {
			$map = array( '5' => 5, 'bob' => 7, 'bob@x.com' => 7, '9' => 9 );
			return isset( $map[ $tok ] ) ? $map[ $tok ] : null;
		};
	}

	/* ---- rates ---- */

	public function test_fox_available_wins() {
		$r = RateResolver::resolve( 'fox', new FakeProvider( '48.5' ), new FakeProvider( '30' ) );
		$this->assertSame( 'fox', $r['source'] );
		$this->assertSame( '48.5', $r['rate']->toPlainString() );
	}

	public function test_fox_unavailable_falls_back_to_manual() {
		$r = RateResolver::resolve( 'fox', new FakeProvider( null ), new FakeProvider( '30' ) );
		$this->assertSame( 'manual', $r['source'] );
		$this->assertSame( '30', $r['rate']->toPlainString() );
		$r = RateResolver::resolve( 'fox', null, new FakeProvider( '30' ) );
		$this->assertSame( 'manual', $r['source'] );
	}

	public function test_manual_source_ignores_fox() {
		$r = RateResolver::resolve( 'manual', new FakeProvider( '48.5' ), new FakeProvider( '30' ) );
		$this->assertSame( 'manual', $r['source'] );
	}

	public function test_neither_source_throws_and_converter_refuses() {
		$res = RateResolver::resolve( 'fox', new FakeProvider( null ), new FakeProvider( null ) );
		$this->assertNull( $res['rate'] );
		$this->assertNull( $res['source'] );
		$this->expectException( RateNotConfigured::class );
		RateResolver::mustResolve( 'fox', new FakeProvider( '0' ), new FakeProvider( 'abc' ) );
	}

	public function test_converter_without_rate_throws() {
		$this->expectException( RateNotConfigured::class );
		( new Converter( RateResolver::resolve( 'manual', null, new FakeProvider( '' ) )['rate'] ) )->convert( \DrWallet\Money::from( '1' ), 'USD', 'EGP' );
	}

	public function test_default_source() {
		$this->assertSame( 'fox', RateResolver::defaultSource( '', true ) );
		$this->assertSame( 'manual', RateResolver::defaultSource( '', false ) );
		$this->assertSame( 'manual', RateResolver::defaultSource( 'manual', true ) );
		$this->assertSame( 'fox', RateResolver::defaultSource( 'fox', false ) );
		$this->assertSame( 'manual', RateResolver::defaultSource( 'junk', false ) );
	}

	public function test_fox_provider_ratio_from_reader_and_unavailable() {
		$fox = new FoxRateProvider( static function () {
			return array( 'EGP' => '1', 'USD' => '0.02' );
		} );
		$this->assertTrue( $fox->available() );
		$this->assertSame( '50', $fox->rate( 'USD', 'EGP' ) );
		$this->assertSame( '0.02', $fox->rate( 'EGP', 'USD' ) );
		$this->assertSame( '1', $fox->rate( 'USD', 'USD' ) );
		$none = new FoxRateProvider( static function () {
			return null;
		} );
		$this->assertFalse( $none->available() );
		$bad = new FoxRateProvider( static function () {
			return array( 'EGP' => '0', 'USD' => 'x' );
		} );
		$this->assertNull( $bad->rate( 'USD', 'EGP' ) );
	}

	public function test_manual_provider_both_directions() {
		$m = new ManualRateProvider( '50' );
		$this->assertSame( '50', $m->rate( 'USD', 'EGP' ) );
		$this->assertSame( '0.02', $m->rate( 'EGP', 'USD' ) );
		$this->assertNull( ( new ManualRateProvider( '' ) )->rate( 'USD', 'EGP' ) );
		$this->assertNull( ( new ManualRateProvider( '-3' ) )->rate( 'USD', 'EGP' ) );
	}

	/* ---- gate ---- */

	public function test_topup_gate() {
		$this->assertFalse( TopupGate::allows( 5, array( 'mode' => 'closed', 'users' => array( 5 ) ) ) );
		$this->assertFalse( TopupGate::allows( 5, array() ) );
		$this->assertFalse( TopupGate::allows( 5, array( 'mode' => 'bogus', 'users' => array( 5 ) ) ) );
		$this->assertTrue( TopupGate::allows( 5, array( 'mode' => 'all' ) ) );
		$this->assertFalse( TopupGate::allows( 0, array( 'mode' => 'all' ) ) );
		$this->assertTrue( TopupGate::allows( 5, array( 'mode' => 'selected', 'users' => array( '5', 6 ) ) ) );
		$this->assertFalse( TopupGate::allows( 7, array( 'mode' => 'selected', 'users' => array( 5, 6 ) ) ) );
		$this->assertFalse( TopupGate::allows( 7, array( 'mode' => 'selected' ) ) );
		$this->assertFalse( TopupGate::permits( 5, false, array( 'mode' => 'all' ) ) );
		$this->assertTrue( TopupGate::permits( 5, true, array( 'mode' => 'all' ) ) );
		$this->assertFalse( Features::defaults()['topup'] );
		$this->assertFalse( Features::resolve( array(), 'topup' ) );
	}

	/* ---- settings validation ---- */

	private function good(): array {
		return array(
			'topup_mode' => 'selected', 'topup_users' => "bob, 5\n9", 'rate_source' => 'manual', 'usd_egp_rate' => '48.5',
			'legacy_currency' => 'EGP', 'expiry_notice_hours' => '24', 'cashback_type' => 'percent', 'cashback_value' => '5',
			'cashback_max' => '100', 'cashback_expiry_days' => '30', 'refund_expiry_days' => '0', 'withdraw_min' => '10',
			'topup_max' => '5000', 'topup_expiry_days' => '0', 'features' => array( 'topup' => '1', 'cashback' => '1' ),
		);
	}

	public function test_settings_valid() {
		$r = SettingsValidator::validate( $this->good(), $this->lookup() );
		$this->assertSame( array(), $r['errors'] );
		$v = $r['values'];
		$this->assertSame( array( 7, 5, 9 ), $v['dr_wallet_topup_users'] );
		$this->assertSame( '48.5', $v['dr_wallet_usd_egp_rate'] );
		$this->assertSame( 24, $v['dr_wallet_expiry_notice_hours'] );
		$this->assertTrue( $v['dr_wallet_features']['topup'] );
		$this->assertFalse( $v['dr_wallet_features']['refunds'] ); // Absent checkbox = off.
		$this->assertCount( 32, $v['dr_wallet_features'] );
		$this->assertSame( 120, $v['dr_wallet_api_rate_limit'] );
		$this->assertSame( 30, $v['dr_wallet_platform_cashback_days'] ); // Not submitted (older form / import): one month.
	}

	public function test_settings_topup_off_when_not_submitted() {
		$r = SettingsValidator::validate( array(), $this->lookup() );
		$this->assertFalse( $r['values']['dr_wallet_features']['topup'] );
		$this->assertSame( 'closed', $r['values']['dr_wallet_topup_mode'] );
	}

	/** @dataProvider badSettings */
	public function test_settings_errors( string $field, $value, string $errKey ) {
		$in           = $this->good();
		$in[ $field ] = $value;
		$r            = SettingsValidator::validate( $in, $this->lookup() );
		$this->assertArrayHasKey( $errKey, $r['errors'] );
	}

	public function badSettings(): array {
		return array(
			'rate zero'       => array( 'usd_egp_rate', '0', 'usd_egp_rate' ),
			'rate negative'   => array( 'usd_egp_rate', '-1', 'usd_egp_rate' ),
			'rate text'       => array( 'usd_egp_rate', 'abc', 'usd_egp_rate' ),
			'rate empty man'  => array( 'usd_egp_rate', '', 'usd_egp_rate' ),
			'hours zero'      => array( 'expiry_notice_hours', '0', 'expiry_notice_hours' ),
			'hours text'      => array( 'expiry_notice_hours', '1.5', 'expiry_notice_hours' ),
			'percent 101'     => array( 'cashback_value', '101', 'cashback_value' ),
			'cashback neg'    => array( 'cashback_value', '-1', 'cashback_value' ),
			'max neg'         => array( 'cashback_max', '-5', 'cashback_max' ),
			'days neg'        => array( 'refund_expiry_days', '-1', 'refund_expiry_days' ),
			'pc days zero'    => array( 'platform_cashback_days', '0', 'platform_cashback_days' ),
			'pc days big'     => array( 'platform_cashback_days', '3651', 'platform_cashback_days' ),
			'min neg'         => array( 'withdraw_min', '-1', 'withdraw_min' ),
			'topup max zero'  => array( 'topup_max', '0', 'topup_max' ),
			'mode bad'        => array( 'topup_mode', 'everyone', 'topup_mode' ),
			'unknown user'    => array( 'topup_users', 'bob, ghost', 'topup_users' ),
			'legacy bad'      => array( 'legacy_currency', 'EUR', 'legacy_currency' ),
			'cb type bad'     => array( 'cashback_type', 'x', 'cashback_type' ),
			'source bad'      => array( 'rate_source', 'x', 'rate_source' ),
		);
	}

	public function test_fixed_cashback_may_exceed_100_and_fox_source_allows_empty_rate() {
		$in                   = $this->good();
		$in['cashback_type']  = 'fixed';
		$in['cashback_value'] = '250';
		$in['rate_source']    = 'fox';
		$in['usd_egp_rate']   = '';
		$this->assertSame( array(), SettingsValidator::validate( $in, $this->lookup() )['errors'] );
	}

	/* ---- adjust form ---- */

	private function form( array $o = array() ): array {
		return $o + array(
			'user' => 'bob', 'op' => 'add', 'currency' => 'usd', 'amount' => '12.50', 'reason' => 'Goodwill',
			'expiry_mode' => 'open', 'token' => 'abcdef123456', 'scope_categories' => array( '3', '3', 'x' ), 'scope_products' => array( '8' ),
			'scope_product_ids' => '9, 10',
		);
	}

	public function test_adjust_form_ok() {
		$r = AdjustForm::parse( $this->form(), '2026-01-01 00:00:00', 'UTC', $this->lookup() );
		$this->assertSame( array(), $r['errors'] );
		$d = $r['data'];
		$this->assertSame( 7, $d['user_id'] );
		$this->assertSame( 'USD', $d['currency'] );
		$this->assertSame( '12.5', $d['amount']->toPlainString() );
		$this->assertNull( $d['expires_at'] );
		$this->assertFalse( $d['notify'] );
		$this->assertSame( array( 'products' => array( 8, 9, 10 ), 'categories' => array( 3 ) ), $d['scope'] );
	}

	public function test_adjust_form_date_converted_to_utc_and_notify() {
		$r = AdjustForm::parse( $this->form( array( 'expiry_mode' => 'date', 'expires_at' => '2026-03-01T14:30', 'notify' => '1', 'scope_categories' => array(), 'scope_products' => array(), 'scope_product_ids' => '' ) ), '2026-01-01 00:00:00', 'Africa/Cairo', $this->lookup() );
		$this->assertSame( array(), $r['errors'] );
		$this->assertSame( '2026-03-01 12:30:00', $r['data']['expires_at'] );
		$this->assertTrue( $r['data']['notify'] );
		$this->assertNull( $r['data']['scope'] );
	}

	public function test_adjust_form_deduct_ignores_expiry() {
		$r = AdjustForm::parse( $this->form( array( 'op' => 'deduct', 'expiry_mode' => 'date', 'expires_at' => '2026-03-01T14:30' ) ), '2026-01-01 00:00:00', 'UTC', $this->lookup() );
		$this->assertNull( $r['data']['expires_at'] );
	}

	/** @dataProvider badForms */
	public function test_adjust_form_errors( array $override, string $key ) {
		$r = AdjustForm::parse( $this->form( $override ), '2026-01-01 00:00:00', 'UTC', $this->lookup() );
		$this->assertNull( $r['data'] );
		$this->assertArrayHasKey( $key, $r['errors'] );
	}

	public function badForms(): array {
		return array(
			'no user'      => array( array( 'user' => 'ghost' ), 'user' ),
			'no reason'    => array( array( 'reason' => '  ' ), 'reason' ),
			'zero amount'  => array( array( 'amount' => '0' ), 'amount' ),
			'neg amount'   => array( array( 'amount' => '-2' ), 'amount' ),
			'text amount'  => array( array( 'amount' => '1e3' ), 'amount' ),
			'bad currency' => array( array( 'currency' => 'EUR' ), 'currency' ),
			'bad op'       => array( array( 'op' => 'zero' ), 'op' ),
			'no expiry'    => array( array( 'expiry_mode' => '' ), 'expiry_mode' ),
			'past expiry'  => array( array( 'expiry_mode' => 'date', 'expires_at' => '2025-01-01T00:00' ), 'expires_at' ),
			'junk expiry'  => array( array( 'expiry_mode' => 'date', 'expires_at' => 'tomorrow' ), 'expires_at' ),
			'bad token'    => array( array( 'token' => '!!' ), 'token' ),
			'junk scope'   => array( array( 'scope_categories' => array( 'x' ), 'scope_products' => array( '0' ), 'scope_product_ids' => 'abc' ), 'scope' ),
		);
	}

	/* ---- notify + audit ---- */

	public function test_notify_message_builder() {
		$t = array(
			'add_subject' => '%s added', 'deduct_subject' => '%s deducted',
			'add_body' => "Hi %1\$s, %2\$s added at %3\$s", 'deduct_body' => "Hi %1\$s, %2\$s deducted at %3\$s",
			'expiry_line' => 'Expires %s', 'reason_line' => 'Reason: %s', 'balance_line' => 'Balance: %s',
		);
		$m = NotifyMessage::build( $t, array( 'op' => 'add', 'name' => "Ali\r\nBcc: x", 'amount' => '10.00', 'currency' => 'USD', 'site' => 'Shop', 'reason' => 'gift', 'expires_local' => '2026-03-01 14:30', 'balance' => '15.00' ) );
		$this->assertSame( '10.00 USD added', $m['subject'] );
		$this->assertSame( "Hi Ali Bcc: x, 10.00 USD added at Shop\nExpires 2026-03-01 14:30\nReason: gift\nBalance: 15.00 USD", $m['body'] );
		$d = NotifyMessage::build( $t, array( 'op' => 'deduct', 'name' => 'Ali', 'amount' => '3.00', 'currency' => 'EGP', 'site' => 'Shop', 'reason' => '', 'expires_local' => '2026-03-01', 'balance' => null ) );
		$this->assertSame( '3.00 EGP deducted', $d['subject'] );
		$this->assertSame( 'Hi Ali, 3.00 EGP deducted at Shop', $d['body'] );
	}

	public function test_audit_summary() {
		$this->assertSame( '', AuditFormat::summary( null ) );
		$this->assertSame( 'currency=USD, amount=5, scope={"products":[1]}', AuditFormat::summary( '{"currency":"USD","amount":"5","reason":null,"scope":{"products":[1]}}' ) );
		$this->assertSame( 10, strlen( AuditFormat::summary( str_repeat( 'a', 50 ), 10 ) ) - 2 );
	}

	public function test_withdraw_minimum_enforced() {
		$f                                  = new Factory();
		$f->options['dr_wallet_withdraw_min'] = '10';
		$f->credit( 3, 'USD', '50' );
		$this->expectException( \DrWallet\InvalidOperation::class );
		$f->ledger->requestWithdrawal( 3, 'USD', '5', array( 'idempotency_key' => 'wm1' ) );
	}

	public function test_topup_amount_validation() {
		$ok = \DrWallet\Topup::validateAmount( '250.50', '10000' );
		$this->assertSame( '250.5', $ok['amount']->toPlainString() );
		$this->assertSame( 'too_large', \DrWallet\Topup::validateAmount( '10000.01', '10000' )['error'] );
		$this->assertSame( '10000', \DrWallet\Topup::validateAmount( '10000', '10000' )['amount']->toPlainString() );
		$this->assertSame( 'invalid', \DrWallet\Topup::validateAmount( '10.005', '10000' )['error'] );
		$this->assertSame( 'too_large', \DrWallet\Topup::validateAmount( '5', 'junk' )['error'] );
		foreach ( array( '0', '-1', 'abc', '', '1e3', '1,5' ) as $bad ) {
			$this->assertSame( 'invalid', \DrWallet\Topup::validateAmount( $bad, '10000' )['error'], $bad );
		}
	}
}
