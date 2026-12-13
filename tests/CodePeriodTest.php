<?php
/**
 * Uses per period of a code, and "already redeemed" reasons.
 *
 * @package DrWallet
 */

namespace DrWallet\Tests;

use DrWallet\Codes\CodePeriod;
use DrWallet\Codes\CodeRejected;
use DrWallet\Codes\CodeRules;
use DrWallet\Codes\CodeService;
use DrWallet\Converter;
use DrWallet\Tests\Support\Factory;
use DrWallet\Tests\Support\MemoryCodeStore;
use PHPUnit\Framework\TestCase;

final class CodePeriodTest extends TestCase {

	public function test_windows_follow_the_site_time_zone() {
		// 2026-12-13 23:30 UTC = 2026-12-14 01:30 in Cairo (UTC+2): the Cairo day is the 14th.
		$this->assertSame( array( 'start' => '2026-12-13 22:00:00', 'end' => '2026-12-14 22:00:00' ), CodePeriod::window( 'day', '2026-12-13 23:30:00', 'Africa/Cairo' ) );
		$this->assertSame( array( 'start' => '2026-12-13 00:00:00', 'end' => '2026-12-14 00:00:00' ), CodePeriod::window( 'day', '2026-12-13 23:30:00', 'UTC' ) );
		$this->assertSame( array( 'start' => '2026-12-13 00:00:00', 'end' => '2026-12-14 00:00:00' ), CodePeriod::window( 'day', '2026-12-13 23:30:00', 'not/a zone' ), 'a bad zone falls back to UTC' );
		$this->assertSame( '2026-12-13 22:00:00', CodePeriod::window( 'day', '2026-12-13 23:30:00', '+02:00' )['start'] );
	}

	public function test_week_and_month() {
		// Sunday 2026-12-13. Week starting Monday: Mon 7th to Mon 14th. Starting Sunday: Sun 13th to Sun 20th. Saturday: 12th.
		$this->assertSame( array( 'start' => '2026-12-07 00:00:00', 'end' => '2026-12-14 00:00:00' ), CodePeriod::window( 'week', '2026-12-13 10:00:00', 'UTC', 1 ) );
		$this->assertSame( array( 'start' => '2026-12-13 00:00:00', 'end' => '2026-12-20 00:00:00' ), CodePeriod::window( 'week', '2026-12-13 10:00:00', 'UTC', 0 ) );
		$this->assertSame( '2026-12-12 00:00:00', CodePeriod::window( 'week', '2026-12-13 10:00:00', 'UTC', 6 )['start'] );
		$this->assertSame( array( 'start' => '2026-12-01 00:00:00', 'end' => '2027-01-01 00:00:00' ), CodePeriod::window( 'month', '2026-12-13 10:00:00', 'UTC' ) );
		$this->assertSame( array( 'start' => '2026-01-31 22:00:00', 'end' => '2026-02-28 22:00:00' ), CodePeriod::window( 'month', '2026-02-10 10:00:00', 'Africa/Cairo' ) );
	}

	public function test_rules_and_validation() {
		$this->assertSame( array( 'period' => 'week', 'uses' => 3 ), CodePeriod::of( CodeRules::normalize( array( 'period' => 'week', 'period_uses' => '3' ) ) ) );
		$this->assertNull( CodePeriod::of( CodeRules::normalize( array( 'period' => 'year', 'period_uses' => 3 ) ) ) );
		$this->assertNull( CodePeriod::of( CodeRules::normalize( array() ) ) );
		$this->assertContains( 'Enter how many uses the code allows in each period (1 or more).', CodeRules::validate( 'wallet_credit', CodeRules::normalize( array( 'period' => 'day', 'period_uses' => 0 ) ) ) );
	}

	/** @return array{0:CodeService,1:Factory} */
	private function svc( string &$now ): array {
		$f   = new Factory();
		$cs  = new MemoryCodeStore();
		$n   = 0;
		$now = $f->now;
		$svc = new CodeService(
			$f->ledger,
			$cs,
			array(
				'secret' => static function () {
					return 'test-secret-for-codes-0123456789abcdef';
				},
				'random' => static function ( $bytes ) use ( &$n ) {
					++$n;
					return substr( hash( 'sha256', 'p' . $n, true ) . hash( 'sha256', 'q' . $n, true ), 0, $bytes );
				},
				'can'    => static function ( $uid, $cap ) {
					return 1 === $uid;
				},
				'tz'     => static function () {
					return 'UTC';
				},
			)
		);
		return array( $svc, $f );
	}

	public function test_a_full_day_stops_the_code_for_everyone_and_says_why() {
		$now = '';
		list( $svc, $f ) = $this->svc( $now );
		$v = CodeService::validateSpec( array( 'type' => 'wallet_credit', 'currency' => 'USD', 'value' => '1', 'max_uses' => '0', 'rules' => array( 'period' => 'day', 'period_uses' => 2 ) ), $f->now );
		$this->assertSame( array(), $v['errors'] );
		$r    = $svc->create( 1, $v['spec'], 1 );
		$id   = $r['ids'][0];
		$code = $r['codes'][0];
		$svc->redeemWallet( $id, 7 );
		$svc->redeemWallet( $id, 8 );
		$this->assertNull( $svc->lookupUsable( $code, 9 ) );
		$look = $svc->lookupReason( $code, 9 );
		$this->assertSame( 'period_limit', $look['reason'] );
		$this->assertNotNull( $svc->periodEnd( $look['row'] ) );
		try {
			$svc->redeemWallet( $id, 9 );
			$this->fail( 'third use of the day' );
		} catch ( CodeRejected $e ) {
			$this->assertSame( 'period_limit', $e->reason );
		}
		$this->assertSame( 'unknown', $svc->lookupReason( 'NOPE-NOPE', 9 )['reason'] );
	}

	public function test_used_code_reason_and_issued_codes_never_get_a_period() {
		$now = '';
		list( $svc, $f ) = $this->svc( $now );
		$v = CodeService::validateSpec( array( 'type' => 'wallet_credit', 'currency' => 'USD', 'value' => '1', 'max_uses' => '1' ), $f->now );
		$r = $svc->create( 1, $v['spec'], 1 );
		$svc->redeemWallet( $r['ids'][0], 7 );
		$this->assertSame( 'used_up', $svc->lookupReason( $r['codes'][0], 8 )['reason'], 'a used code is reported as used, not unknown' );
		// A code issued for a customer's purchase (system) is single use and never carries a period limit.
		$g = CodeService::validateSpec( array( 'type' => 'gift_card_game', 'max_uses' => '1', 'rules' => array( 'product_id' => 5, 'period' => 'day', 'period_uses' => 9 ) ), $f->now );
		$s = $svc->create( 7, $g['spec'], 1, true );
		$this->assertNull( CodePeriod::of( $svc->getCode( $s['ids'][0] )['rules'] ) );
		$this->assertSame( 1, (int) $svc->getCode( $s['ids'][0] )['max_uses'] );
	}

	public function test_discount_code_full_period_is_not_permanent() {
		$now = '';
		list( $svc, $f ) = $this->svc( $now );
		$v     = CodeService::validateSpec( array( 'type' => 'cart_discount', 'currency' => 'USD', 'value' => '10', 'discount_kind' => 'percent', 'max_uses' => '0', 'rules' => array( 'period' => 'month', 'period_uses' => 1 ) ), $f->now );
		$r     = $svc->create( 1, $v['spec'], 1 );
		$lines = array( array( 'key' => 'a', 'product_id' => 1, 'variation_id' => 0, 'category_ids' => array(), 'qty' => 1, 'unit_price' => '50.00', 'line_total' => '50.00' ) );
		$this->assertTrue( $svc->evaluateDiscount( $svc->getCode( $r['ids'][0] ), 7, $lines, 'USD', new Converter( null ), 0 )['eligible'] );
		$svc->applyDiscount( $r['ids'][0], 7, 100, \DrWallet\Money::fromDecimalString( '5' ), 'USD' );
		$ev = $svc->evaluateDiscount( $svc->getCode( $r['ids'][0] ), 8, $lines, 'USD', new Converter( null ), 0 );
		$this->assertFalse( $ev['eligible'] );
		$this->assertSame( 'period_limit', $ev['reason'] );
		$this->assertNotContains( 'period_limit', \DrWallet\Codes\Redeem::PERMANENT, 'the saved code stays saved for next period' );
		$svc->releaseDiscount( $r['ids'][0], 7, 100 );
		$this->assertTrue( $svc->evaluateDiscount( $svc->getCode( $r['ids'][0] ), 8, $lines, 'USD', new Converter( null ), 0 )['eligible'], 'a use given back frees the period' );
	}
}
