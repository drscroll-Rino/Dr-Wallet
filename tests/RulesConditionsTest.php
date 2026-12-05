<?php
namespace DrWallet\Tests;

use DrWallet\Money;
use DrWallet\Rules\Conditions;
use DrWallet\Rules\Context;
use DrWallet\Rules\Customer;
use DrWallet\Tests\Support\Rules as R;
use PHPUnit\Framework\TestCase;

class RulesConditionsTest extends TestCase {

	private function cart() {
		return R::cart( array( array( 'key' => 'a', 'pid' => 1, 'qty' => 1, 'price' => '100.00' ) ) );
	}

	/** Engine run of one 10% whole-store rule with the given conditions; returns the skip reason or null when it applied. */
	private function reason( array $cond, ?Customer $cust = null, array $ctx = array() ): ?string {
		$rule = R::rule( 1, 'discount', array( 'selector' => R::sel( 'all' ), 'kind' => 'percent', 'value' => '10', 'conditions' => $cond ) );
		$res  = R::run( array( $rule ), $this->cart(), $ctx, $cust );
		return $res->skipReason( 1 );
	}

	public function testNoConditionsApplies(): void {
		$this->assertNull( $this->reason( array() ) );
	}

	public function testRole(): void {
		$this->assertNull( $this->reason( array( 'roles' => array( 'wholesaler', 'vip' ) ), new Customer( 5, array( 'customer', 'vip' ) ) ) );
		$this->assertSame( 'condition_role', $this->reason( array( 'roles' => array( 'vip' ) ), new Customer( 5, array( 'customer' ) ) ) );
		$this->assertSame( 'condition_role', $this->reason( array( 'roles' => array( 'vip' ) ) ), 'guests have no role' );
	}

	public function testSpecificCustomersAndAudience(): void {
		$this->assertNull( $this->reason( array( 'customer_ids' => array( 5, 9 ) ), new Customer( 9 ) ) );
		$this->assertSame( 'condition_customer', $this->reason( array( 'customer_ids' => array( 5, 9 ) ), new Customer( 6 ) ) );
		$this->assertSame( 'condition_audience', $this->reason( array( 'audience' => 'logged_in' ) ) );
		$this->assertNull( $this->reason( array( 'audience' => 'logged_in' ), new Customer( 1 ) ) );
		$this->assertSame( 'condition_audience', $this->reason( array( 'audience' => 'guests' ), new Customer( 1 ) ) );
		$this->assertNull( $this->reason( array( 'audience' => 'guests' ) ) );
	}

	public function testFirstOrderOnly(): void {
		$this->assertNull( $this->reason( array( 'first_order' => 1 ), new Customer( 5, array(), 0 ) ) );
		$this->assertSame( 'condition_first_order', $this->reason( array( 'first_order' => 1 ), new Customer( 5, array(), 2 ) ) );
		$this->assertSame( 'condition_first_order', $this->reason( array( 'first_order' => 1 ), new Customer( 5 ) ), 'unknown history fails closed' );
		$this->assertSame( 'condition_first_order', $this->reason( array( 'first_order' => 1 ) ), 'a guest cannot be verified' );
	}

	public function testLifetimeSpendThreshold(): void {
		$c = static function ( string $spend ) {
			return new Customer( 5, array(), 3, Money::fromDecimalString( $spend ) );
		};
		$cond = array( 'min_lifetime_spend' => '500' );
		$this->assertSame( 'condition_lifetime_spend', $this->reason( $cond, $c( '499.99' ) ) );
		$this->assertNull( $this->reason( $cond, $c( '500.00' ) ), 'threshold is inclusive' );
		$this->assertSame( 'condition_lifetime_spend', $this->reason( $cond, new Customer( 5, array(), 3 ) ), 'unknown spend fails closed' );
	}

	public function testPaymentMethodMissingMeansNotApplied(): void {
		$cond = array( 'payment_methods' => array( 'cod', 'bacs' ) );
		$this->assertSame( 'condition_payment_unknown', $this->reason( $cond ), 'no gateway chosen yet' );
		$this->assertSame( 'condition_payment_unknown', $this->reason( $cond, null, array( 'payment_method' => '' ) ) );
		$this->assertNull( $this->reason( $cond, null, array( 'payment_method' => 'cod' ) ) );
		$this->assertSame( 'condition_payment_method', $this->reason( $cond, null, array( 'payment_method' => 'stripe' ) ) );
	}

	public function testGatewayBasedWalletCondition(): void {
		$cond = array( 'wallet_payment_only' => 1 );
		$this->assertSame( 'condition_payment_unknown', $this->reason( $cond ) );
		$this->assertSame( 'condition_wallet_payment', $this->reason( $cond, null, array( 'payment_method' => 'cod' ) ) );
		$this->assertNull( $this->reason( $cond, null, array( 'payment_method' => Context::WALLET_GATEWAY ) ) );
		$this->assertSame( 'dr_wallet', Context::WALLET_GATEWAY );
	}

	public function testShippingCountryAndCity(): void {
		$cond = array( 'shipping_countries' => array( 'EG', 'SA' ), 'shipping_cities' => array( 'Cairo', 'Giza' ) );
		$this->assertNull( $this->reason( $cond, null, array( 'shipping_country' => 'eg', 'shipping_city' => ' cairo ' ) ) );
		$this->assertSame( 'condition_shipping_country', $this->reason( $cond, null, array( 'shipping_country' => 'US', 'shipping_city' => 'Cairo' ) ) );
		$this->assertSame( 'condition_shipping_country', $this->reason( $cond ), 'no destination yet' );
		$this->assertSame( 'condition_shipping_city', $this->reason( $cond, null, array( 'shipping_country' => 'EG', 'shipping_city' => 'Aswan' ) ) );
		$this->assertNull( $this->reason( array( 'shipping_countries' => array( 'EG' ) ), null, array( 'shipping_country' => 'EG', 'shipping_city' => 'Aswan' ) ), 'cities are optional' );
	}

	public function testWalletBalanceThreshold(): void {
		$bal  = static function ( string $usd, string $egp ) {
			return new Customer( 5, array(), null, null, array( 'USD' => Money::fromDecimalString( $usd ), 'EGP' => Money::fromDecimalString( $egp ) ) );
		};
		$cond = array( 'wallet_balance' => array( 'currency' => 'USD', 'min' => '50' ) );
		$this->assertSame( 'condition_wallet_balance', $this->reason( $cond, $bal( '49.99', '9999' ) ) );
		$this->assertNull( $this->reason( $cond, $bal( '50.00', '0' ) ) );
		$egp = array( 'wallet_balance' => array( 'currency' => 'EGP', 'min' => '1000' ) );
		$this->assertNull( $this->reason( $egp, $bal( '0', '1000' ) ) );
		$this->assertSame( 'condition_wallet_balance', $this->reason( $egp, new Customer( 5 ) ), 'balances not loaded fails closed' );
		$this->assertSame( 'condition_wallet_balance', $this->reason( $cond ), 'guest has no wallet' );
	}

	public function testConditionsAreAnded(): void {
		$cond = array( 'roles' => array( 'vip' ), 'first_order' => 1 );
		$this->assertSame( 'condition_first_order', $this->reason( $cond, new Customer( 5, array( 'vip' ), 1 ) ) );
		$this->assertNull( $this->reason( $cond, new Customer( 5, array( 'vip' ), 0 ) ) );
	}

	public function testDisplayModeIgnoresCheckoutOnlyConditions(): void {
		$ctx  = new Context( array(), new \DateTimeImmutable( '2026-03-10 12:00:00' ) );
		$cond = array( 'payment_methods' => array( 'cod' ), 'shipping_countries' => array( 'EG' ), 'first_order' => 1 );
		$this->assertNull( Conditions::check( $cond, new Customer( 5 ), $ctx, true ) );
		$this->assertSame( 'condition_first_order', Conditions::check( $cond, new Customer( 5, array(), 4 ), $ctx, true ) );
		$this->assertSame( 'condition_payment_unknown', Conditions::check( $cond, new Customer( 5, array(), 0 ), $ctx, false ) );
	}

	public function testNeeds(): void {
		$rules = array(
			R::rule( 1, 'discount', array( 'selector' => R::sel( 'all' ), 'kind' => 'percent', 'value' => '1', 'conditions' => array( 'first_order' => 1 ) ) ),
			R::rule( 2, 'discount', array( 'selector' => R::sel( 'all' ), 'kind' => 'percent', 'value' => '1', 'conditions' => array( 'wallet_payment_only' => 1, 'min_lifetime_spend' => '10' ) ) ),
		);
		$this->assertSame( array( 'orders' => true, 'spend' => true, 'balances' => false, 'payment' => true ), Conditions::needs( $rules ) );
		$this->assertSame( array( 'orders' => false, 'spend' => false, 'balances' => false, 'payment' => false ), Conditions::needs( array() ) );
	}
}
