<?php
namespace DrWallet\Tests;

use DrWallet\Money;
use DrWallet\Rules\Spread;
use DrWallet\Tests\Support\Rules as R;
use PHPUnit\Framework\TestCase;

class RulesEngineTest extends TestCase {

	private function pct( int $id, array $sel, string $v, array $extra = array() ) {
		return R::rule( $id, 'discount', array_merge( array( 'selector' => $sel, 'kind' => 'percent', 'value' => $v ), $extra ) );
	}

	private function total( $res ): string {
		return $res->total()->toDecimalString( 2 );
	}

	private function assertLinesSum( $res ): void {
		foreach ( $res->applied() as $a ) {
			$sum = Money::zero();
			foreach ( $a['lines'] as $m ) {
				$this->assertFalse( $m->isNegative() );
				$sum = $sum->add( $m );
			}
			$this->assertSame( $a['amount']->toDecimalString( 8 ), $sum->toDecimalString( 8 ), 'rule total equals the sum of its lines' );
		}
	}

	public function testPercentWholeStoreVsCategoryVsProduct(): void {
		$cart = R::cart( array(
			array( 'key' => 'a', 'pid' => 1, 'qty' => 2, 'price' => '10.00', 'cats' => array( 5 ) ),
			array( 'key' => 'b', 'pid' => 2, 'qty' => 1, 'price' => '30.00', 'cats' => array( 6 ) ),
		) );
		$this->assertSame( '5.00', $this->total( R::run( array( $this->pct( 1, R::sel( 'all' ), '10' ) ), $cart ) ) );
		$this->assertSame( '2.00', $this->total( R::run( array( $this->pct( 1, R::sel( 'category', array( 5 ) ), '10' ) ), $cart ) ) );
		$this->assertSame( '3.00', $this->total( R::run( array( $this->pct( 1, R::sel( 'product', array( 2 ) ), '10' ) ), $cart ) ) );
		$res = R::run( array( $this->pct( 1, R::sel( 'product', array( 99 ) ), '10' ) ), $cart );
		$this->assertSame( 'no_match', $res->skipReason( 1 ) );
		$this->assertSame( '0.00', $this->total( $res ) );
	}

	public function testGroupSelectionAndVariationMatch(): void {
		$cart = R::cart( array(
			array( 'key' => 'a', 'pid' => 1, 'vid' => 11, 'qty' => 1, 'price' => '20.00' ),
			array( 'key' => 'b', 'pid' => 2, 'qty' => 1, 'price' => '20.00' ),
		) );
		$rule = $this->pct( 1, R::sel( 'group', array( 'vip' ), array( 'vip' => array( 11, 2 ) ) ), '50' );
		$this->assertSame( '20.00', $this->total( R::run( array( $rule ), $cart ) ) );
	}

	public function testPercentRoundsHalfUpPerLineAndSumsMatch(): void {
		$cart = R::cart( array(
			array( 'key' => 'a', 'pid' => 1, 'qty' => 1, 'price' => '0.05' ),
			array( 'key' => 'b', 'pid' => 2, 'qty' => 1, 'price' => '0.05' ),
			array( 'key' => 'c', 'pid' => 3, 'qty' => 1, 'price' => '9.99' ),
		) );
		$res = R::run( array( $this->pct( 1, R::sel( 'all' ), '10' ) ), $cart );
		$this->assertSame( '0.01', $res->lines()['a']->toDecimalString( 2 ) ); // 0.005 -> 0.01.
		$this->assertSame( '1.00', $res->lines()['c']->toDecimalString( 2 ) ); // 0.999 -> 1.00.
		$this->assertSame( '1.02', $this->total( $res ) );
		$this->assertLinesSum( $res );
	}

	public function testFixedIsCappedAtBaseAndSpreadWithoutLosingCents(): void {
		$cart = R::cart( array(
			array( 'key' => 'a', 'pid' => 1, 'qty' => 1, 'price' => '10.00' ),
			array( 'key' => 'b', 'pid' => 2, 'qty' => 1, 'price' => '10.00' ),
			array( 'key' => 'c', 'pid' => 3, 'qty' => 1, 'price' => '10.00' ),
		) );
		$fixed = static function ( string $v ) {
			return R::rule( 1, 'discount', array( 'selector' => R::sel( 'all' ), 'kind' => 'fixed', 'value' => $v ) );
		};
		$res = R::run( array( $fixed( '10.00' ) ), $cart );
		$this->assertSame( '10.00', $this->total( $res ) );
		$this->assertLinesSum( $res );
		$res = R::run( array( $fixed( '500.00' ) ), $cart );
		$this->assertSame( '30.00', $this->total( $res ), 'never above the eligible base' );
		$res = R::run( array( R::rule( 1, 'discount', array( 'selector' => R::sel( 'product', array( 1 ) ), 'kind' => 'fixed', 'value' => '25' ) ) ), $cart );
		$this->assertSame( '10.00', $this->total( $res ), 'capped at the eligible lines only' );
	}

	public function testMaxDiscountCap(): void {
		$cart = R::cart( array(
			array( 'key' => 'a', 'pid' => 1, 'qty' => 1, 'price' => '100.00' ),
			array( 'key' => 'b', 'pid' => 2, 'qty' => 1, 'price' => '50.00' ),
		) );
		$res = R::run( array( $this->pct( 1, R::sel( 'all' ), '50', array( 'max_discount' => '30' ) ) ), $cart );
		$this->assertSame( '30.00', $this->total( $res ) );
		$this->assertLinesSum( $res );
	}

	public function testQtyTiersPickHighestTierReached(): void {
		$rule = R::rule( 1, 'qty_tiers', array(
			'selector' => R::sel( 'category', array( 5 ) ),
			'kind'     => 'percent',
			'tiers'    => array( array( 'min_qty' => '3', 'value' => '5' ), array( 'min_qty' => '6', 'value' => '10' ), array( 'min_qty' => '10', 'value' => '20' ) ),
		) );
		$mk = static function ( int $q1, int $q2 ) {
			return R::cart( array(
				array( 'key' => 'a', 'pid' => 1, 'qty' => $q1, 'price' => '10.00', 'cats' => array( 5 ) ),
				array( 'key' => 'b', 'pid' => 2, 'qty' => $q2, 'price' => '10.00', 'cats' => array( 5 ) ),
				array( 'key' => 'c', 'pid' => 3, 'qty' => 5, 'price' => '10.00', 'cats' => array( 9 ) ),
			) );
		};
		$this->assertSame( 'below_min_tier', R::run( array( $rule ), $mk( 1, 1 ) )->skipReason( 1 ) );
		$this->assertSame( '1.50', $this->total( R::run( array( $rule ), $mk( 1, 2 ) ) ), '3 units: 5% of 30' );
		$this->assertSame( '7.00', $this->total( R::run( array( $rule ), $mk( 3, 4 ) ) ), '7 units (summed over lines): 10% of 70' );
		$this->assertSame( '24.00', $this->total( R::run( array( $rule ), $mk( 6, 6 ) ) ), '12 units: 20% of 120' );
	}

	public function testQtyTiersFixedPerUnitCappedAtLine(): void {
		$rule = R::rule( 1, 'qty_tiers', array(
			'selector' => R::sel( 'product', array( 1 ) ),
			'kind'     => 'fixed_unit',
			'tiers'    => array( array( 'min_qty' => '2', 'value' => '3' ), array( 'min_qty' => '5', 'value' => '20' ) ),
		) );
		$cart = R::cart( array( array( 'key' => 'a', 'pid' => 1, 'qty' => 2, 'price' => '10.00' ) ) );
		$this->assertSame( '6.00', $this->total( R::run( array( $rule ), $cart ) ) );
		$cart = R::cart( array( array( 'key' => 'a', 'pid' => 1, 'qty' => 5, 'price' => '10.00' ) ) );
		$this->assertSame( '50.00', $this->total( R::run( array( $rule ), $cart ) ), '20 per unit is capped at the unit price' );
	}

	public function testCartTiersBySubtotalItemsAndQty(): void {
		$cart = R::cart( array(
			array( 'key' => 'a', 'pid' => 1, 'qty' => 3, 'price' => '20.00' ),
			array( 'key' => 'b', 'pid' => 2, 'qty' => 1, 'price' => '40.00' ),
		) ); // subtotal 100, 2 items, 4 qty.
		$sub = R::rule( 1, 'cart_tiers', array( 'basis' => 'subtotal', 'kind' => 'percent', 'tiers' => array( array( 'min_subtotal' => '50', 'value' => '5' ), array( 'min_subtotal' => '100', 'value' => '10' ), array( 'min_subtotal' => '200', 'value' => '30' ) ) ) );
		$this->assertSame( '10.00', $this->total( R::run( array( $sub ), $cart ) ), 'boundary: exactly 100 reaches the 100 tier' );
		$items = R::rule( 1, 'cart_tiers', array( 'basis' => 'items', 'kind' => 'fixed', 'tiers' => array( array( 'min_items' => '2', 'value' => '7' ), array( 'min_items' => '3', 'value' => '9' ) ) ) );
		$this->assertSame( '7.00', $this->total( R::run( array( $items ), $cart ) ) );
		$qty = R::rule( 1, 'cart_tiers', array( 'basis' => 'qty', 'kind' => 'percent', 'max_discount' => '5', 'tiers' => array( array( 'min_qty' => '4', 'value' => '50' ) ) ) );
		$res = R::run( array( $qty ), $cart );
		$this->assertSame( '5.00', $this->total( $res ), 'cap' );
		$this->assertLinesSum( $res );
		$none = R::rule( 1, 'cart_tiers', array( 'basis' => 'qty', 'kind' => 'percent', 'tiers' => array( array( 'min_qty' => '5', 'value' => '50' ) ) ) );
		$this->assertSame( 'below_min_tier', R::run( array( $none ), $cart )->skipReason( 1 ) );
	}

	private function bogo( array $o ) {
		return R::rule( 1, 'bogo', array_merge( array( 'buy' => R::sel( 'all' ), 'buy_qty' => 1, 'get_same' => 1, 'get_qty' => 1, 'reward' => 'free' ), $o ) );
	}

	public function testBogoSameSetCheapestFree(): void {
		$cart = R::cart( array(
			array( 'key' => 'a', 'pid' => 1, 'qty' => 1, 'price' => '30.00' ),
			array( 'key' => 'b', 'pid' => 2, 'qty' => 1, 'price' => '10.00' ),
			array( 'key' => 'c', 'pid' => 3, 'qty' => 1, 'price' => '20.00' ),
		) );
		$res = R::run( array( $this->bogo( array() ) ), $cart );
		$this->assertSame( '10.00', $this->total( $res ), 'buy 1 get 1: of 3 units one application, the cheapest is free' );
		$cart4 = R::cart( array(
			array( 'key' => 'a', 'pid' => 1, 'qty' => 2, 'price' => '30.00' ),
			array( 'key' => 'b', 'pid' => 2, 'qty' => 2, 'price' => '10.00' ),
		) );
		$this->assertSame( '20.00', $this->total( R::run( array( $this->bogo( array() ) ), $cart4 ) ), 'two applications: both 10.00 units' );
		$this->assertSame( '10.00', $this->total( R::run( array( $this->bogo( array( 'max_applications' => 1 ) ) ), $cart4 ) ) );
		$buy2 = R::run( array( $this->bogo( array( 'buy_qty' => 2 ) ) ), $cart4 );
		$this->assertSame( '10.00', $this->total( $buy2 ), 'buy 2 get 1 of 4 units: one application' );
	}

	public function testBogoPercentAndDifferentSets(): void {
		$cart = R::cart( array(
			array( 'key' => 'a', 'pid' => 1, 'qty' => 2, 'price' => '50.00', 'cats' => array( 1 ) ),
			array( 'key' => 'b', 'pid' => 2, 'qty' => 3, 'price' => '8.00', 'cats' => array( 2 ) ),
		) );
		$rule = $this->bogo( array( 'buy' => R::sel( 'category', array( 1 ) ), 'buy_qty' => 2, 'get_same' => 0, 'get' => R::sel( 'category', array( 2 ) ), 'get_qty' => 1, 'reward' => 'percent', 'percent' => '50' ) );
		$res  = R::run( array( $rule ), $cart );
		$this->assertSame( '4.00', $this->total( $res ), 'buy 2 of A, get 1 of B at 50% (one application)' );
		$this->assertArrayHasKey( 'b', $res->lines() );
		$only = R::cart( array( array( 'key' => 'a', 'pid' => 1, 'qty' => 2, 'price' => '50.00', 'cats' => array( 1 ) ) ) );
		$this->assertSame( 'bogo_not_met', R::run( array( $rule ), $only )->skipReason( 1 ) );
	}

	public function testBogoTieBreakIsDeterministic(): void {
		$cart = R::cart( array(
			array( 'key' => 'a', 'pid' => 1, 'qty' => 1, 'price' => '10.00' ),
			array( 'key' => 'b', 'pid' => 2, 'qty' => 1, 'price' => '10.00' ),
		) );
		$res = R::run( array( $this->bogo( array() ) ), $cart );
		$this->assertSame( array( 'a' ), array_keys( $res->lines() ), 'equal prices: the earlier cart line is rewarded' );
	}

	public function testBundleLeftoversNotDiscounted(): void {
		$rule = R::rule( 1, 'bundle', array( 'mode' => 'products', 'products' => array( array( 'product_id' => 1, 'qty' => 1 ), array( 'product_id' => 2, 'qty' => 2 ) ), 'price' => '40.00' ) );
		$cart = R::cart( array(
			array( 'key' => 'a', 'pid' => 1, 'qty' => 3, 'price' => '30.00' ),
			array( 'key' => 'b', 'pid' => 2, 'qty' => 5, 'price' => '10.00' ),
			array( 'key' => 'c', 'pid' => 9, 'qty' => 1, 'price' => '99.00' ),
		) );
		// times = min(3/1, 5/2) = 2 -> consumed 2xA (60) + 4xB (40) = 100, bundle price 80 -> discount 20.
		$res = R::run( array( $rule ), $cart );
		$this->assertSame( '20.00', $this->total( $res ) );
		$this->assertArrayNotHasKey( 'c', $res->lines() );
		$this->assertLinesSum( $res );
		$incomplete = R::cart( array( array( 'key' => 'a', 'pid' => 1, 'qty' => 3, 'price' => '30.00' ) ) );
		$this->assertSame( 'bundle_incomplete', R::run( array( $rule ), $incomplete )->skipReason( 1 ) );
	}

	public function testBundleSetModeAndNotCheaper(): void {
		$rule = R::rule( 1, 'bundle', array( 'mode' => 'set', 'set' => R::sel( 'category', array( 3 ) ), 'count' => 3, 'price' => '25.00' ) );
		$cart = R::cart( array(
			array( 'key' => 'a', 'pid' => 1, 'qty' => 4, 'price' => '10.00', 'cats' => array( 3 ) ),
			array( 'key' => 'b', 'pid' => 2, 'qty' => 3, 'price' => '12.00', 'cats' => array( 3 ) ),
		) ); // 7 units -> 2 bundles of 3 use the 6 cheapest: 4x10 + 2x12 = 64; price 50 -> 14.
		$res = R::run( array( $rule ), $cart );
		$this->assertSame( '14.00', $this->total( $res ) );
		$this->assertLinesSum( $res );
		$dear = R::rule( 1, 'bundle', array( 'mode' => 'set', 'set' => R::sel( 'all' ), 'count' => 2, 'price' => '100.00' ) );
		$this->assertSame( 'bundle_not_cheaper', R::run( array( $dear ), $cart )->skipReason( 1 ) );
	}

	public function testFreeShippingFlagsAndMinSubtotal(): void {
		$rule = R::rule( 1, 'free_shipping', array( 'min_subtotal' => '50', 'methods' => array( 'flat_rate' ) ) );
		$big  = R::cart( array( array( 'key' => 'a', 'pid' => 1, 'qty' => 1, 'price' => '50.00' ) ) );
		$res  = R::run( array( $rule ), $big );
		$this->assertTrue( $res->freeShipping() );
		$this->assertTrue( $res->freeForMethod( 'flat_rate' ) );
		$this->assertFalse( $res->freeForMethod( 'local_pickup' ) );
		$this->assertSame( '0.00', $this->total( $res ) );
		$small = R::cart( array( array( 'key' => 'a', 'pid' => 1, 'qty' => 1, 'price' => '49.99' ) ) );
		$res   = R::run( array( $rule ), $small );
		$this->assertFalse( $res->freeShipping() );
		$this->assertSame( 'below_min_subtotal', $res->skipReason( 1 ) );
		$all = R::rule( 2, 'free_shipping', array( 'methods' => array() ) );
		$this->assertTrue( R::run( array( $all ), $small )->freeForMethod( 'anything' ) );
	}

	public function testNonStackableSkipsLaterNonStackable(): void {
		$cart = R::cart( array( array( 'key' => 'a', 'pid' => 1, 'qty' => 1, 'price' => '100.00' ) ) );
		$r1   = $this->pct( 1, R::sel( 'all' ), '10' );
		$r2   = $this->pct( 2, R::sel( 'all' ), '20' );
		$res  = R::run( array( $r2, $r1 ), $cart ); // Passed out of order: priority decides.
		$this->assertSame( '10.00', $this->total( $res ) );
		$this->assertSame( 'not_stackable', $res->skipReason( 2 ) );
	}

	public function testStackableCombineOnRemainingAmountAndNeverNegative(): void {
		$cart = R::cart( array( array( 'key' => 'a', 'pid' => 1, 'qty' => 1, 'price' => '100.00' ) ) );
		$s1   = $this->pct( 1, R::sel( 'all' ), '50', array( 'stackable' => 1 ) );
		$s2   = $this->pct( 2, R::sel( 'all' ), '50', array( 'stackable' => 1 ) );
		$res  = R::run( array( $s1, $s2 ), $cart );
		$this->assertSame( '75.00', $this->total( $res ), 'second works on the remaining 50.00' );
		$fixed = R::rule( 3, 'discount', array( 'selector' => R::sel( 'all' ), 'kind' => 'fixed', 'value' => '80', 'stackable' => 1 ) );
		$res   = R::run( array( $s1, $s2, $fixed ), $cart );
		$this->assertSame( '100.00', $this->total( $res ), 'fixed is limited to what is left' );
		foreach ( $res->lines() as $m ) {
			$this->assertFalse( $m->isNegative() );
		}
		$this->assertLinesSum( $res );
		$nonstack = $this->pct( 4, R::sel( 'all' ), '10' );
		$res      = R::run( array( $s1, $nonstack ), $cart );
		$this->assertSame( '55.00', $this->total( $res ), 'stackable then one non-stackable' );
	}

	public function testPriorityTieBrokenByIdAndTotalNeverAboveSubtotal(): void {
		$cart  = R::cart( array(
			array( 'key' => 'a', 'pid' => 1, 'qty' => 3, 'price' => '3.33' ),
			array( 'key' => 'b', 'pid' => 2, 'qty' => 1, 'price' => '0.01' ),
		) );
		$rules = array();
		for ( $i = 1; $i <= 5; $i++ ) {
			$rules[] = R::rule( $i, 'discount', array( 'selector' => R::sel( 'all' ), 'kind' => 'percent', 'value' => '37.5', 'stackable' => 1 ), array( 'priority' => 1 ) );
		}
		$res = R::run( $rules, $cart );
		$this->assertTrue( $res->total()->compare( $cart->subtotal() ) <= 0 );
		$this->assertSame( array( 1, 2, 3, 4, 5 ), array_column( $res->applied(), 'rule_id' ) );
		$this->assertLinesSum( $res );
	}

	public function testCodeAppliedSkipsUnlessCombineAndNeverExceedsCart(): void {
		$cart = R::cart( array( array( 'key' => 'a', 'pid' => 1, 'qty' => 1, 'price' => '100.00' ) ) );
		$r    = $this->pct( 1, R::sel( 'all' ), '10' );
		$res  = R::run( array( $r ), $cart, array( 'code_applied' => true, 'code_discount' => Money::fromDecimalString( '20' ) ) );
		$this->assertSame( 'code_applied', $res->skipReason( 1 ) );
		$this->assertSame( '0.00', $this->total( $res ) );
		$c = $this->pct( 1, R::sel( 'all' ), '90', array( 'combine_with_codes' => 1 ) );
		$res = R::run( array( $c ), $cart, array( 'code_applied' => true, 'code_discount' => Money::fromDecimalString( '40' ) ) );
		$this->assertSame( '60.00', $this->total( $res ), '90 would be taken but the code already took 40: only 60 is left' );
		$res = R::run( array( $c ), $cart, array( 'code_applied' => true, 'code_discount' => Money::fromDecimalString( '100' ) ) );
		$this->assertSame( 'zero_discount', $res->skipReason( 1 ) );
		$res = R::run( array( $c ), $cart );
		$this->assertSame( '90.00', $this->total( $res ), 'no code: normal' );
	}

	public function testDisabledTypeDisabledInvalidAndWindowReasons(): void {
		$cart = R::cart( array( array( 'key' => 'a', 'pid' => 1, 'qty' => 1, 'price' => '100.00' ) ) );
		$cfg  = array( 'selector' => R::sel( 'all' ), 'kind' => 'percent', 'value' => '10' );
		$res  = R::run( array( R::rule( 1, 'discount', $cfg, array( 'enabled' => 0 ) ) ), $cart );
		$this->assertSame( 'disabled', $res->skipReason( 1 ) );
		$res = R::run( array( R::rule( 1, 'discount', $cfg ) ), $cart, array( 'enabled_types' => array( 'discount' => false ) ) );
		$this->assertSame( 'type_disabled', $res->skipReason( 1 ) );
		$res = R::run( array( R::rule( 1, 'discount', array_merge( $cfg, array( 'value' => '150' ) ) ) ), $cart );
		$this->assertSame( 'invalid_config', $res->skipReason( 1 ), 'unsound stored config is not guessed at' );
		$res = R::run( array( R::rule( 1, 'discount', $cfg, array( 'ends_at' => '2026-03-10 12:00:00' ) ) ), $cart );
		$this->assertSame( 'outside_window', $res->skipReason( 1 ) );
		$res = R::run( array( R::rule( 1, 'discount', $cfg, array( 'ends_at' => '2026-03-10 12:00:01' ) ) ), $cart );
		$this->assertSame( '10.00', $this->total( $res ) );
	}

	public function testSpreadNeverCreatesOrLosesCents(): void {
		for ( $n = 1; $n <= 7; $n++ ) {
			$w = array();
			for ( $i = 0; $i < $n; $i++ ) {
				$w[ 'k' . $i ] = Money::fromDecimalString( (string) ( 3 + $i * 1.37 ) );
			}
			foreach ( array( '0.01', '1.00', '2.99', '10.00', '999.00' ) as $amt ) {
				$out = Spread::proportional( $w, Money::fromDecimalString( $amt ) );
				$sum = Money::zero();
				$cap = Money::zero();
				foreach ( $out as $k => $m ) {
					$sum = $sum->add( $m );
					$cap = $cap->add( $w[ $k ]->floor2() );
					$this->assertTrue( $m->compare( $w[ $k ] ) <= 0 );
				}
				$this->assertSame( Money::min( Money::fromDecimalString( $amt ), $cap )->toDecimalString( 2 ), $sum->toDecimalString( 2 ) );
			}
		}
	}

	public function testResultOrderRecordAndToArray(): void {
		$cart = R::cart( array( array( 'key' => 'a', 'pid' => 1, 'qty' => 1, 'price' => '100.00' ) ) );
		$res  = R::run( array( $this->pct( 7, R::sel( 'all' ), '10' ), R::rule( 8, 'free_shipping', array( 'stackable' => 1 ) ) ), $cart );
		$rec  = $res->orderRecord( 'USD' );
		$this->assertSame( 'USD', $rec['currency'] );
		$this->assertSame( '10.00', $rec['total'] );
		$this->assertSame( 7, $rec['rules'][0]['id'] );
		$this->assertSame( '10.00', $rec['rules'][0]['amount'] );
		$this->assertSame( array( 8 ), $rec['free_shipping_rules'] );
		$arr = $res->toArray();
		$this->assertSame( '10.00', $arr['total'] );
		$this->assertSame( '10.00', $arr['applied'][0]['lines']['a'] );
		$this->assertNotNull( json_encode( $arr ) );
	}

	public function testBundleNeverConsumesTheSameUnitTwice(): void {
		// Parent 10 and its variation 11 both listed: one unit of variation 11 must not fill both slots.
		$b    = R::rule( 1, 'bundle', array( 'mode' => 'products', 'products' => array( array( 'product_id' => 10, 'qty' => 1 ), array( 'product_id' => 11, 'qty' => 1 ) ), 'price' => '10' ) );
		$one  = R::cart( array( array( 'key' => 'a', 'pid' => 10, 'vid' => 11, 'qty' => 1, 'price' => '30.00' ) ) );
		$this->assertSame( 'bundle_incomplete', R::run( array( $b ), $one )->skipReason( 1 ) );
		$two  = R::cart( array( array( 'key' => 'a', 'pid' => 10, 'vid' => 11, 'qty' => 2, 'price' => '30.00' ) ) );
		$res  = R::run( array( $b ), $two );
		$this->assertSame( '50.00', $this->total( $res ) ); // 60 - 10, one bundle.
		$this->assertLinesSum( $res );
	}

	public function testSubCentLineTotalsAndCapsNeverRoundUp(): void {
		$cart = new \DrWallet\Rules\CartSnapshot( array( array( 'key' => 'x', 'product_id' => 1, 'qty' => 1, 'line_total' => '10.005' ) ) );
		$res  = R::run( array( $this->pct( 1, R::sel( 'all' ), '100' ) ), $cart );
		$this->assertSame( '10.00000000', $res->total()->toDecimalString( 8 ) );
		$cart = R::cart( array( array( 'key' => 'a', 'pid' => 1, 'qty' => 1, 'price' => '100.00' ) ) );
		$res  = R::run( array( $this->pct( 1, R::sel( 'all' ), '50', array( 'max_discount' => '9.995' ) ) ), $cart );
		$this->assertSame( '9.99000000', $res->total()->toDecimalString( 8 ) );
	}
}
