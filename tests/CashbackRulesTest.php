<?php
/**
 * Cashback rules for products / categories and the cashback of a discount code (pure parts).
 *
 * @package DrWallet
 */

namespace DrWallet\Tests;

use DrWallet\CashbackRules;
use DrWallet\Codes\CodeRules;
use DrWallet\Codes\CodeService;
use DrWallet\Codes\DiscountMath;
use DrWallet\Money;
use PHPUnit\Framework\TestCase;

final class CashbackRulesTest extends TestCase {

	private static function rule( array $over ): array {
		return CashbackRules::normalize( $over + array( 'id' => 1, 'name' => 'R', 'enabled' => true, 'kind' => 'percent', 'value' => '10' ) );
	}

	private static function line( int $pid, string $total, int $qty = 1, array $cats = array(), int $var = 0 ): array {
		return array( 'product_id' => $pid, 'variation_id' => $var, 'category_ids' => $cats, 'qty' => $qty, 'total' => $total );
	}

	private static function general( bool $on, string $value = '5', string $type = 'percent', string $max = '0' ): array {
		return array( 'on' => $on, 'type' => $type, 'value' => $value, 'max' => $max );
	}

	public function test_validate() {
		$ok = CashbackRules::validate( array( 'name' => 'Games', 'categories' => array( 5 ), 'kind' => 'percent', 'value' => '10', 'max' => '50', 'days' => '30', 'until' => '2027-01-31' ), '2026-12-13' );
		$this->assertSame( array(), $ok['errors'] );
		$this->assertSame( '10.00', $ok['rule']['value'] );
		$this->assertSame( 30, $ok['rule']['days'] );
		$bad = CashbackRules::validate( array( 'name' => '', 'value' => '150', 'until' => '2026-12-01', 'days' => 'x' ), '2026-12-13' );
		foreach ( array( 'Give the cashback rule a name.', 'A percentage cannot exceed 100.', 'The last day cannot be in the past.', 'Days must be a whole number from 0 to 3650.' ) as $m ) {
			$this->assertContains( $m, $bad['errors'] );
		}
		$this->assertContains( 'Enter a valid last day (YYYY-MM-DD).', CashbackRules::validate( array( 'name' => 'a', 'products' => array( 1 ), 'value' => '1', 'until' => '2026-02-30' ), '2026-01-01' )['errors'] );
		$this->assertContains( 'Enter a cashback value greater than 0.', CashbackRules::validate( array( 'name' => 'a', 'products' => array( 1 ), 'value' => '0' ), '2026-01-01' )['errors'] );
	}

	public function test_matching() {
		$r = self::rule( array( 'products' => array( 10, 22 ), 'categories' => array( 7 ) ) );
		$this->assertTrue( CashbackRules::matches( $r, 10, 0, array() ) );
		$this->assertTrue( CashbackRules::matches( $r, 99, 22, array() ), 'a listed variation' );
		$this->assertTrue( CashbackRules::matches( $r, 99, 0, array( 3, 7 ) ), 'a sub-category (the caller passes ancestors)' );
		$this->assertFalse( CashbackRules::matches( $r, 99, 0, array( 3 ) ) );
	}

	public function test_best_rule_per_line_and_general_on_the_rest() {
		$rules = array(
			self::rule( array( 'id' => 1, 'categories' => array( 7 ), 'value' => '10' ) ),
			self::rule( array( 'id' => 2, 'products' => array( 10 ), 'value' => '20' ) ),
			self::rule( array( 'id' => 3, 'products' => array( 10 ), 'kind' => 'fixed', 'value' => '1' ) ),
		);
		$lines = array(
			self::line( 10, '100.00', 2, array( 7 ) ), // rule 2 (20) beats rule 1 (10) and rule 3 (1 x 2).
			self::line( 11, '50.00', 1, array( 7 ) ),  // rule 1.
			self::line( 12, '30.00' ),                // no rule: general.
		);
		$p = CashbackRules::plan( $lines, $rules, self::general( true ), '200.00', '200.00' );
		$this->assertSame( '20.00', $p['rules'][2]->toDecimalString( 2 ) );
		$this->assertSame( '5.00', $p['rules'][1]->toDecimalString( 2 ) );
		$this->assertArrayNotHasKey( 3, $p['rules'] );
		// General: paid 200 - covered 150 = 50 (the 30 line + 20 of shipping / tax) at 5 %.
		$this->assertSame( '2.50', $p['general']->toDecimalString( 2 ) );
		$off = CashbackRules::plan( $lines, $rules, self::general( false ), '200.00', '200.00' );
		$this->assertTrue( $off['general']->isZero(), 'general switched off: rules only' );
	}

	public function test_cap_fixed_per_unit_ties_and_disabled() {
		$rules = array(
			self::rule( array( 'id' => 5, 'products' => array( 1 ), 'kind' => 'fixed', 'value' => '3', 'max' => '7' ) ),
			self::rule( array( 'id' => 4, 'products' => array( 1 ), 'kind' => 'fixed', 'value' => '3' ) ),
			self::rule( array( 'id' => 6, 'products' => array( 1 ), 'value' => '90', 'enabled' => false ) ),
		);
		$p = CashbackRules::plan( array( self::line( 1, '40.00', 3 ) ), $rules, self::general( false ), '40.00', '40.00' );
		$this->assertSame( array( 4 ), array_keys( $p['rules'] ), 'a tie goes to the older rule; a disabled rule never pays' );
		$this->assertSame( '9.00', $p['rules'][4]->toDecimalString( 2 ) );
		$capped = CashbackRules::plan( array( self::line( 1, '40.00', 3 ) ), array( $rules[0] ), self::general( false ), '40.00', '40.00' );
		$this->assertSame( '7.00', $capped['rules'][5]->toDecimalString( 2 ), 'the rule cap' );
		$small = CashbackRules::plan( array( self::line( 1, '2.00', 3 ) ), array( $rules[1] ), self::general( false ), '2.00', '2.00' );
		$this->assertSame( '2.00', $small['rules'][4]->toDecimalString( 2 ), 'never more than the line' );
	}

	public function test_wallet_part_earns_nothing() {
		$rules = array( self::rule( array( 'products' => array( 1 ), 'value' => '10' ) ) );
		$half  = CashbackRules::plan( array( self::line( 1, '100.00' ) ), $rules, self::general( false ), '50.00', '100.00' );
		$this->assertSame( '5.00', $half['rules'][1]->toDecimalString( 2 ), 'half paid from the wallet: cashback on the other half' );
		$all = CashbackRules::plan( array( self::line( 1, '100.00' ) ), $rules, self::general( true ), '0', '100.00' );
		$this->assertSame( array(), $all['rules'] );
		$this->assertTrue( $all['general']->isZero() );
	}

	public function test_expiry_is_the_earlier_of_days_and_last_day() {
		$this->assertSame( '2026-01-31 10:00:00', CashbackRules::expiresAt( '2026-01-01 10:00:00', 30, null ) );
		$this->assertSame( '2026-01-10 21:59:59', CashbackRules::expiresAt( '2026-01-01 10:00:00', 30, '2026-01-10 21:59:59' ) );
		$this->assertSame( '2026-01-31 10:00:00', CashbackRules::expiresAt( '2026-01-01 10:00:00', 30, '2026-06-01 21:59:59' ) );
		$this->assertSame( '2026-06-01 21:59:59', CashbackRules::expiresAt( '2026-01-01 10:00:00', 0, '2026-06-01 21:59:59' ) );
		$this->assertNull( CashbackRules::expiresAt( '2026-01-01 10:00:00', 0, null ) );
	}

	public function test_code_cashback_rules_and_validation() {
		$r = CodeRules::normalize( array( 'cashback_kind' => 'percent', 'cashback_value' => '5', 'cashback_max' => '20', 'cashback_days' => 14, 'cashback_until' => '2027-01-31' ) );
		$this->assertTrue( CodeRules::hasCashback( $r ) );
		$this->assertSame( '2027-01-31', $r['cashback_until'] );
		$this->assertFalse( CodeRules::hasCashback( CodeRules::normalize( array() ) ) );
		$this->assertSame( '', CodeRules::normalize( array( 'cashback_until' => 'soon' ) )['cashback_until'] );
		$now = '2026-12-13 10:00:00';
		// Cashback only: no discount value needed.
		$v = CodeService::validateSpec( array( 'type' => 'cart_discount', 'value' => '', 'discount_kind' => '', 'max_uses' => '1', 'rules' => array( 'cashback_kind' => 'percent', 'cashback_value' => '5' ) ), $now );
		$this->assertSame( array(), $v['errors'] );
		$this->assertSame( '0.00000000', $v['spec']['value'] );
		// Without cashback the discount value is still required.
		$this->assertContains( 'Enter a value greater than 0 (up to 8 decimals).', CodeService::validateSpec( array( 'type' => 'cart_discount', 'value' => '', 'discount_kind' => 'percent', 'max_uses' => '1', 'rules' => array() ), $now )['errors'] );
		$this->assertContains( 'The last day cannot be in the past.', CodeService::validateSpec( array( 'type' => 'cart_discount', 'value' => '10', 'discount_kind' => 'percent', 'max_uses' => '1', 'rules' => array( 'cashback_kind' => 'percent', 'cashback_value' => '5', 'cashback_until' => '2026-01-01' ) ), $now )['errors'] );
		$this->assertContains( 'A fixed cashback needs a currency.', CodeService::validateSpec( array( 'type' => 'cart_discount', 'value' => '10', 'discount_kind' => 'percent', 'max_uses' => '1', 'rules' => array( 'cashback_kind' => 'fixed', 'cashback_value' => '5' ) ), $now )['errors'] );
		$this->assertContains( 'A percentage cannot exceed 100.', CodeService::validateSpec( array( 'type' => 'cart_discount', 'value' => '10', 'discount_kind' => 'percent', 'max_uses' => '1', 'rules' => array( 'cashback_kind' => 'percent', 'cashback_value' => '150' ) ), $now )['errors'] );
		// Other code types never keep cashback fields.
		$w = CodeService::validateSpec( array( 'type' => 'wallet_credit', 'value' => '5', 'currency' => 'USD', 'max_uses' => '1', 'rules' => array( 'cashback_kind' => 'percent', 'cashback_value' => '5' ) ), $now );
		$this->assertSame( '', $w['spec']['rules']['cashback_kind'] );
	}

	public function test_zero_discount_is_eligible_only_when_allowed() {
		$lines = array( array( 'key' => 'a', 'product_id' => 1, 'variation_id' => 0, 'category_ids' => array(), 'qty' => 1, 'unit_price' => '80.00', 'line_total' => '80.00' ) );
		$no    = DiscountMath::compute( $lines, array(), 'percent', '0' );
		$this->assertFalse( $no['eligible'] );
		$yes = DiscountMath::compute( $lines, array(), 'percent', '0', array( 'allow_zero' => true ) );
		$this->assertTrue( $yes['eligible'] );
		$this->assertTrue( $yes['amount']->isZero() );
		$this->assertSame( '80.00', $yes['eligible_subtotal']->toDecimalString( 2 ) );
		$min = DiscountMath::compute( $lines, array( 'min_amount' => '100' ), 'percent', '0', array( 'allow_zero' => true ) );
		$this->assertFalse( $min['eligible'], 'the code rules still apply' );
	}

	public function test_flat_general_cashback_is_not_paid_on_shipping_alone() {
		$rule  = self::rule( array( 'products' => array( 1 ) ) );
		$all   = CashbackRules::plan( array( self::line( 1, '100' ) ), array( $rule ), self::general( true, '5', 'fixed' ), '120', '120' );
		$this->assertTrue( $all['general']->isZero(), 'every product has a rule: no flat cashback for the shipping' );
		$some  = CashbackRules::plan( array( self::line( 1, '100' ), self::line( 2, '50' ) ), array( $rule ), self::general( true, '5', 'fixed' ), '150', '150' );
		$this->assertSame( '5.00', $some['general']->toDecimalString( 2 ), 'a product without a rule: the flat cashback as before' );
		$pct   = CashbackRules::plan( array( self::line( 1, '100' ) ), array( $rule ), self::general( true, '10' ), '120', '120' );
		$this->assertSame( '2.00', $pct['general']->toDecimalString( 2 ), 'a percent still pays on shipping / tax' );
	}

	private static function fl( int $pid, string $total, int $qty = 1, array $cats = array() ): array {
		return array( 'product_id' => $pid, 'variation_id' => 0, 'category_ids' => $cats, 'qty' => $qty, 'total' => $total );
	}

	public function test_code_filters_combine() {
		$lines = array( self::fl( 1, '100', 1, array( 7 ) ), self::fl( 2, '50', 2, array( 8 ) ) );
		$r     = self::rule( array( 'rules' => array( 'apply_to' => 'categories', 'ids' => array( 7 ), 'target' => 'product', 'min_amount' => '80', 'order_rule' => 'nth_order', 'nth' => 1 ) ) );
		$first = CashbackRules::plan( $lines, array( $r ), self::general( false ), '150', '150', array( 'completed_orders' => 0, 'user_id' => 5 ) );
		$this->assertSame( '10.00', $first['rules'][1]->toDecimalString( 2 ), 'category 7, its products >= 80, first order: 10 % of 100' );
		$second = CashbackRules::plan( $lines, array( $r ), self::general( false ), '150', '150', array( 'completed_orders' => 1, 'user_id' => 5 ) );
		$this->assertSame( array(), $second['rules'], 'not the first order' );
		$low = self::rule( array( 'rules' => array( 'apply_to' => 'categories', 'ids' => array( 7 ), 'target' => 'product', 'min_amount' => '120' ) ) );
		$this->assertSame( array(), CashbackRules::plan( $lines, array( $low ), self::general( false ), '150', '150', array( 'completed_orders' => 0 ) )['rules'], 'matching products below the minimum' );
		$cart = self::rule( array( 'rules' => array( 'apply_to' => 'categories', 'ids' => array( 7 ), 'target' => 'cart', 'min_amount' => '120' ) ) );
		$this->assertSame( '10.00', CashbackRules::plan( $lines, array( $cart ), self::general( false ), '150', '150', array( 'completed_orders' => 0 ) )['rules'][1]->toDecimalString( 2 ), 'whole order 150 >= 120; cashback on the category only' );
		$excl = self::rule( array( 'rules' => array( 'apply_to' => 'categories', 'ids' => array( 7 ), 'mode' => 'exclude' ) ) );
		$this->assertSame( '5.00', CashbackRules::plan( $lines, array( $excl ), self::general( false ), '150', '150', array( 'completed_orders' => 0 ) )['rules'][1]->toDecimalString( 2 ), 'everything except category 7: 10 % of 50' );
		$ret = self::rule( array( 'rules' => array( 'order_rule' => 'returning' ) ) );
		$this->assertSame( array(), CashbackRules::plan( $lines, array( $ret ), self::general( false ), '150', '150', array( 'completed_orders' => 0 ) )['rules'], 'a new customer is not returning' );
		$this->assertArrayHasKey( 1, CashbackRules::plan( $lines, array( $ret ), self::general( false ), '150', '150', array( 'completed_orders' => 3 ) )['rules'] );
		$who = self::rule( array( 'rules' => array( 'customers' => array( 9 ) ) ) );
		$this->assertSame( array(), CashbackRules::plan( $lines, array( $who ), self::general( false ), '150', '150', array( 'completed_orders' => 0, 'user_id' => 5 ) )['rules'], 'not a chosen customer' );
		$this->assertArrayHasKey( 1, CashbackRules::plan( $lines, array( $who ), self::general( false ), '150', '150', array( 'completed_orders' => 0, 'user_id' => 9 ) )['rules'] );
		$items = self::rule( array( 'rules' => array( 'min_items' => 4 ) ) );
		$this->assertSame( array(), CashbackRules::plan( $lines, array( $items ), self::general( false ), '150', '150', array() )['rules'], '3 items < 4' );
		$this->assertSame( array(), CashbackRules::plan( $lines, array( self::rule( array() ) ), self::general( false ), '150', '150', array( 'blocked' => array( 1 ) ) )['rules'], 'cap reached' );
	}

	public function test_fixed_per_order_is_shared_and_lines_fall_to_the_next_rule() {
		$lines = array( self::fl( 1, '100' ), self::fl( 2, '50' ) );
		$order = self::rule( array( 'kind' => 'fixed_order', 'value' => '15' ) );
		$plan  = CashbackRules::plan( $lines, array( $order ), self::general( false ), '150', '150', array() );
		$this->assertSame( '15.00', $plan['rules'][1]->toDecimalString( 2 ), 'one amount for the order' );
		$first = self::rule( array( 'id' => 2, 'value' => '20', 'rules' => array( 'order_rule' => 'nth_order', 'nth' => 1 ) ) );
		$both  = CashbackRules::plan( $lines, array( self::rule( array() ), $first ), self::general( false ), '150', '150', array( 'completed_orders' => 4 ) );
		$this->assertSame( array( 1 ), array_keys( $both['rules'] ), 'the first-order rule does not apply: the other rule pays' );
		$this->assertSame( '15.00', $both['rules'][1]->toDecimalString( 2 ) );
		$v = CashbackRules::validate( array( 'name' => 'a', 'value' => '5', 'rules' => array( 'apply_to' => 'categories' ), 'period' => 'day' ), '2026-01-01' );
		$this->assertContains( 'List at least one ID for the chosen restriction.', $v['errors'] );
		$this->assertContains( 'Enter how many orders the rule gives cashback to in each period (1 or more).', $v['errors'] );
		$all = CashbackRules::validate( array( 'name' => 'Everything', 'value' => '5' ), '2026-01-01' );
		$this->assertSame( array(), $all['errors'], 'no filter: every order' );
	}

	public function test_review_fixes_caps_rounding_and_paid_share() {
		$one = array( self::fl( 1, '100' ) );
		$a   = self::rule( array( 'id' => 1, 'value' => '20', 'max' => '5' ) );
		$b   = self::rule( array( 'id' => 2, 'value' => '10' ) );
		$p   = CashbackRules::plan( $one, array( $a, $b ), self::general( false ), '100', '100', array() );
		$this->assertSame( array( 2 ), array_keys( $p['rules'] ), '20% capped at 5 loses to 10% = 10' );
		$this->assertSame( '10.00', $p['rules'][2]->toDecimalString( 2 ) );
		$three = array( self::fl( 1, '33.33' ), self::fl( 2, '33.33' ), self::fl( 3, '33.34' ) );
		$fo    = self::rule( array( 'kind' => 'fixed_order', 'value' => '10' ) );
		$this->assertSame( '10.00', CashbackRules::plan( $three, array( $fo ), self::general( false ), '100', '100', array() )['rules'][1]->toDecimalString( 2 ), 'no lost cent' );
		$seven = array();
		for ( $i = 1; $i <= 7; $i++ ) {
			$seven[] = self::fl( $i, '0.33' );
		}
		$this->assertSame( '0.23', CashbackRules::plan( $seven, array( self::rule( array() ) ), self::general( false ), '2.31', '2.31', array() )['rules'][1]->toDecimalString( 2 ), 'rounded once' );
		// A discount fee: line 100, discount 30, shipping 10, paid 80, "gross" (before the discount) 110.
		$disc = CashbackRules::plan( $one, array( self::rule( array() ) ), self::general( false ), '80', '110', array() );
		$this->assertSame( '7.27', $disc['rules'][1]->toDecimalString( 2 ), '10% of the paid share of the line' );
		$all = CashbackRules::plan( $one, array( self::rule( array( 'value' => '100' ) ) ), self::general( false ), '80', '110', array() );
		$this->assertLessThanOrEqual( 0, $all['rules'][1]->compare( \DrWallet\Money::fromDecimalString( '80' ) ), 'never more than what was paid' );
		// Fixed amounts follow the part paid outside the wallet (10% of 350 paid outside).
		$w = CashbackRules::plan( array( self::fl( 1, '350', 2 ) ), array( self::rule( array( 'kind' => 'fixed_order', 'value' => '10' ) ) ), self::general( false ), '35', '350', array() );
		$this->assertSame( '1.00', $w['rules'][1]->toDecimalString( 2 ) );
		$v = CashbackRules::validate( array( 'name' => 'a', 'value' => '5', 'per_customer' => 'abc', 'period' => 'year', 'rules' => array( 'min_amount' => '1,000' ) ), '2026-01-01' );
		$this->assertContains( 'Amounts must be numbers with at most 2 decimals.', $v['errors'] );
		$this->assertContains( 'Counts must be whole numbers (0 or more).', $v['errors'] );
		$this->assertContains( 'Choose a day, a week or a month.', $v['errors'] );
	}
}
