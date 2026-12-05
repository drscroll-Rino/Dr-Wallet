<?php
namespace DrWallet\Tests;

use DrWallet\InvalidOperation;
use DrWallet\NotAuthorized;
use DrWallet\Rules\RuleConfig;
use DrWallet\Rules\RuleForm;
use DrWallet\Rules\RuleService;
use DrWallet\Rules\RuleTypes;
use DrWallet\Tests\Support\Factory;
use DrWallet\Tests\Support\MemoryRuleStore;
use DrWallet\Tests\Support\Rules as R;
use PHPUnit\Framework\TestCase;

class RulesAdminLogicTest extends TestCase {

	private function base( string $type, array $cfg, array $extra = array() ): array {
		return array_merge( array( 'name' => 'Test', 'type' => $type, 'enabled' => '1', 'priority' => '10', 'config' => $cfg ), $extra );
	}

	private function errors( array $in, array $env = array() ): array {
		return RuleConfig::validate( $in, $env )['errors'];
	}

	private function okDiscount(): array {
		return $this->base( 'discount', array( 'selector' => R::sel( 'all' ), 'kind' => 'percent', 'value' => '10' ) );
	}

	public function testValidRuleProducesNormalisedSpec(): void {
		$res = RuleConfig::validate( $this->okDiscount() + array( 'starts_at' => '2026-03-01 10:00', 'days_of_week' => array( '1', '3' ), 'time_from' => '09:00', 'time_to' => '17:30' ) );
		$this->assertSame( array(), $res['errors'] );
		$s = $res['spec'];
		$this->assertSame( '2026-03-01 10:00:00', $s['starts_at'] );
		$this->assertSame( '1,3', $s['days_of_week'] );
		$this->assertSame( 1, $s['enabled'] );
		$this->assertSame( '10.00000000', $s['config']['value'] );
		$this->assertSame( 0, $s['config']['stackable'] );
		$this->assertSame( 0, $s['config']['combine_with_codes'], 'combine_with_codes defaults to 0' );
	}

	public function testPercentAbove100AndNegativeRejected(): void {
		foreach ( array( '100.01', '101', '-5', 'abc', '' ) as $v ) {
			$in = $this->base( 'discount', array( 'selector' => R::sel( 'all' ), 'kind' => 'percent', 'value' => $v ) );
			$this->assertContains( 'A percentage must be between 0 and 100.', $this->errors( $in ), "value $v" );
		}
		$in = $this->base( 'discount', array( 'selector' => R::sel( 'all' ), 'kind' => 'percent', 'value' => '100' ) );
		$this->assertSame( array(), $this->errors( $in ), '100 is allowed' );
		$in = $this->base( 'discount', array( 'selector' => R::sel( 'all' ), 'kind' => 'fixed', 'value' => '-1' ) );
		$this->assertNotEmpty( $this->errors( $in ) );
		$in = $this->base( 'discount', array( 'selector' => R::sel( 'all' ), 'kind' => 'fixed', 'value' => '5', 'max_discount' => '-2' ) );
		$this->assertNotEmpty( $this->errors( $in ) );
	}

	public function testEndsBeforeStartsRejected(): void {
		$in = $this->okDiscount() + array( 'starts_at' => '2026-03-10 10:00:00', 'ends_at' => '2026-03-10 09:59:59' );
		$this->assertContains( 'The end must not be before the start.', $this->errors( $in ) );
		$in = $this->okDiscount() + array( 'starts_at' => '2026-03-10 10:00:00', 'ends_at' => '2026-03-10 10:00:00' );
		$this->assertSame( array(), $this->errors( $in ), 'ends_at >= starts_at is accepted' );
		$in = $this->okDiscount() + array( 'starts_at' => '2026-02-30 10:00:00' );
		$this->assertContains( 'Enter valid dates.', $this->errors( $in ) );
	}

	public function testTimesDaysAndPriorityValidation(): void {
		$this->assertContains( 'Times must be valid HH:MM values.', $this->errors( $this->okDiscount() + array( 'time_from' => '25:00', 'time_to' => '10:00' ) ) );
		$this->assertContains( 'Enter both times, or none.', $this->errors( $this->okDiscount() + array( 'time_from' => '09:00' ) ) );
		$this->assertContains( 'The start and end time must differ.', $this->errors( $this->okDiscount() + array( 'time_from' => '09:00', 'time_to' => '09:00' ) ) );
		$this->assertSame( array(), $this->errors( $this->okDiscount() + array( 'time_from' => '22:00', 'time_to' => '02:00' ) ), 'cross-midnight is valid' );
		$this->assertContains( 'Choose valid days of the week.', $this->errors( $this->okDiscount() + array( 'days_of_week' => array( '7' ) ) ) );
		$this->assertContains( 'Priority must be a whole number from 0 to 9999.', $this->errors( array_merge( $this->okDiscount(), array( 'priority' => '-1' ) ) ) );
		$this->assertContains( 'Enter a rule name (up to 120 characters).', $this->errors( array_merge( $this->okDiscount(), array( 'name' => '  ' ) ) ) );
		$this->assertContains( 'Choose a rule type.', $this->errors( array_merge( $this->okDiscount(), array( 'type' => 'nope' ) ) ) );
	}

	public function testTierOrderingRejected(): void {
		$mk = function ( array $tiers, string $kind = 'percent' ) {
			return $this->base( 'qty_tiers', array( 'selector' => R::sel( 'product', array( 1 ) ), 'kind' => $kind, 'tiers' => $tiers ) );
		};
		$t = static function ( $min, $v ) {
			return array( 'min_qty' => $min, 'value' => $v );
		};
		$this->assertSame( array(), $this->errors( $mk( array( $t( '2', '5' ), $t( '5', '10' ) ) ) ) );
		$this->assertContains( 'Tier minimums must be strictly increasing.', $this->errors( $mk( array( $t( '5', '5' ), $t( '2', '10' ) ) ) ) );
		$this->assertContains( 'Tier minimums must be strictly increasing.', $this->errors( $mk( array( $t( '5', '5' ), $t( '5', '10' ) ) ) ), 'equal is not increasing' );
		$this->assertContains( 'A percentage must be between 0 and 100.', $this->errors( $mk( array( $t( '2', '120' ) ) ) ) );
		$this->assertContains( 'Tier minimums must be whole numbers of 1 or more.', $this->errors( $mk( array( $t( '0', '5' ) ) ) ) );
		$this->assertContains( 'Add at least one tier.', $this->errors( $mk( array() ) ) );
		$this->assertContains( 'Each tier needs a minimum and a value.', $this->errors( $mk( array( $t( '', '' ) ) ) ) );
		$this->assertNotEmpty( $this->errors( $mk( array( $t( '2', '-3' ) ), 'fixed_unit' ) ) );
		$cart = $this->base( 'cart_tiers', array( 'basis' => 'subtotal', 'kind' => 'fixed', 'tiers' => array( array( 'min_subtotal' => '100', 'value' => '5' ), array( 'min_subtotal' => '50', 'value' => '9' ) ) ) );
		$this->assertContains( 'Tier minimums must be strictly increasing.', $this->errors( $cart ) );
	}

	public function testTargetsGroupsAndTypeSpecificFields(): void {
		$in = $this->base( 'discount', array( 'selector' => R::sel( 'category', array() ), 'kind' => 'percent', 'value' => '5' ) );
		$this->assertContains( 'List at least one valid ID for the chosen target.', $this->errors( $in ) );
		$in = $this->base( 'discount', array( 'selector' => R::sel( 'group', array( 'nope' ), array( 'vip' => array( 1 ) ) ), 'kind' => 'percent', 'value' => '5' ) );
		$this->assertContains( 'Choose product groups and define them.', $this->errors( $in ) );
		$in = $this->base( 'qty_tiers', array( 'selector' => R::sel( 'all' ), 'kind' => 'percent', 'tiers' => array( array( 'min_qty' => '2', 'value' => '5' ) ) ) );
		$this->assertContains( 'Choose what the rule applies to.', $this->errors( $in ), 'quantity tiers need a product/category/group' );
		$bogo = $this->base( 'bogo', array( 'buy' => R::sel( 'all' ), 'buy_qty' => '0', 'get_same' => '1', 'get_qty' => '1', 'reward' => 'free' ) );
		$this->assertContains( 'Enter a whole number of 1 or more.', $this->errors( $bogo ) );
		$bogo = $this->base( 'bogo', array( 'buy' => R::sel( 'all' ), 'buy_qty' => '1', 'get_same' => '1', 'get_qty' => '1', 'reward' => 'percent', 'percent' => '150' ) );
		$this->assertContains( 'A percentage must be between 0 and 100.', $this->errors( $bogo ) );
		$bundle = $this->base( 'bundle', array( 'mode' => 'products', 'products' => array(), 'price' => '10' ) );
		$this->assertContains( 'Add at least one bundle product.', $this->errors( $bundle ) );
		$bundle = $this->base( 'bundle', array( 'mode' => 'products', 'products' => array( array( 'product_id' => '3', 'qty' => '2' ) ), 'price' => '-1' ) );
		$this->assertNotEmpty( $this->errors( $bundle ) );
		$ship = $this->base( 'free_shipping', array( 'min_subtotal' => '-5' ) );
		$this->assertNotEmpty( $this->errors( $ship ) );
		$this->assertSame( array(), $this->errors( $this->base( 'free_shipping', array( 'min_subtotal' => '', 'methods' => array( 'flat_rate' ) ) ), array( 'methods' => array( 'flat_rate', 'free_shipping' ) ) ) );
		$this->assertContains( 'Unknown shipping method.', $this->errors( $this->base( 'free_shipping', array( 'methods' => array( 'warp' ) ) ), array( 'methods' => array( 'flat_rate' ) ) ) );
	}

	public function testConditionValidationUsesAllowLists(): void {
		$env = array( 'countries' => array( 'EG', 'SA' ), 'gateways' => array( 'cod', 'dr_wallet' ), 'roles' => array( 'customer', 'vip' ) );
		$mk  = function ( array $cond ) {
			return $this->base( 'discount', array( 'selector' => R::sel( 'all' ), 'kind' => 'percent', 'value' => '5', 'conditions' => $cond ) );
		};
		$this->assertSame( array(), $this->errors( $mk( array( 'roles' => array( 'vip' ), 'payment_methods' => array( 'cod' ), 'shipping_countries' => array( 'eg' ) ) ), $env ) );
		$this->assertContains( 'Unknown country code.', $this->errors( $mk( array( 'shipping_countries' => array( 'ZZ' ) ) ), $env ) );
		$this->assertContains( 'Unknown country code.', $this->errors( $mk( array( 'shipping_countries' => array( 'EGY' ) ) ), $env ) );
		$this->assertContains( 'Unknown payment method.', $this->errors( $mk( array( 'payment_methods' => array( 'paypal' ) ) ), $env ) );
		$this->assertContains( 'Unknown role.', $this->errors( $mk( array( 'roles' => array( 'ghost' ) ) ), $env ) );
		$this->assertContains( 'Choose a valid currency for the wallet condition.', $this->errors( $mk( array( 'wallet_balance' => array( 'currency' => 'EUR', 'min' => '5' ) ) ), $env ) );
		$this->assertNotEmpty( $this->errors( $mk( array( 'min_lifetime_spend' => '-1' ) ), $env ) );
		$this->assertNotEmpty( $this->errors( $mk( array( 'audience' => 'robots' ) ), $env ) );
	}

	public function testNothingIsSavedWhenAnyFieldFails(): void {
		$f     = new Factory();
		$store = new MemoryRuleStore();
		$svc   = new RuleService( $f->ledger, $store, array( 'can' => static function ( $u ) {
			return 1 === $u;
		} ) );
		$bad = RuleConfig::validate( $this->base( 'discount', array( 'selector' => R::sel( 'all' ), 'kind' => 'percent', 'value' => '999' ) ) );
		$this->assertNotEmpty( $bad['errors'] );
		// The admin only calls create() when errors is empty; the store stays untouched here.
		$this->assertSame( array(), $store->all() );
		$this->assertSame( array(), $f->store->audit );
	}

	public function testServiceCrudAuditAndCapability(): void {
		$f     = new Factory();
		$store = new MemoryRuleStore();
		$svc   = new RuleService( $f->ledger, $store, array( 'can' => static function ( $u, $cap ) {
			return 1 === $u && 'manage_woocommerce' === $cap;
		} ) );
		$spec  = RuleConfig::validate( $this->okDiscount() )['spec'];

		try {
			$svc->create( 2, $spec );
			$this->fail( 'non-admin must be refused' );
		} catch ( NotAuthorized $e ) {
			$this->assertSame( array(), $store->all() );
		}

		$id = $svc->create( 1, $spec );
		$this->assertSame( 'Test', $store->get( $id )['name'] );
		$this->assertSame( 1, $store->get( $id )['created_by'] );

		$spec2         = $spec;
		$spec2['name'] = 'Renamed';
		$svc->update( 1, $id, $spec2 );
		$this->assertSame( 'Renamed', $store->get( $id )['name'] );

		$svc->setEnabled( 1, $id, false );
		$this->assertSame( 0, $store->get( $id )['enabled'] );
		$svc->setEnabled( 1, $id, true );
		$svc->setPriority( 1, $id, 3 );
		$this->assertSame( 3, $store->get( $id )['priority'] );
		$svc->delete( 1, $id );
		$this->assertNull( $store->get( $id ) );

		$actions = array_column( array_filter( $f->store->audit, static function ( $r ) {
			return 0 === strpos( $r['action'], 'rule_' );
		} ), 'action' );
		$this->assertSame( array( 'rule_created', 'rule_updated', 'rule_disabled', 'rule_enabled', 'rule_priority_changed', 'rule_deleted' ), array_values( $actions ) );
		$updated = null;
		foreach ( $f->store->audit as $row ) {
			if ( 'rule_updated' === $row['action'] ) {
				$updated = is_array( $row['payload'] ) ? $row['payload'] : json_decode( $row['payload'], true );
			}
		}
		$this->assertSame( array( 'name' ), $updated['changed'] );
	}

	public function testServiceRefusesTypeChangeBadPriorityAndUnknownRule(): void {
		$f     = new Factory();
		$store = new MemoryRuleStore();
		$svc   = new RuleService( $f->ledger, $store, array( 'can' => static function ( $u ) {
			return 1 === $u;
		} ) );
		$id   = $svc->create( 1, RuleConfig::validate( $this->okDiscount() )['spec'] );
		$ship = RuleConfig::validate( $this->base( 'free_shipping', array() ) )['spec'];
		try {
			$svc->update( 1, $id, $ship );
			$this->fail( 'type change must be refused' );
		} catch ( InvalidOperation $e ) {
			$this->assertSame( 'discount', $store->get( $id )['type'] );
		}
		$this->expectException( InvalidOperation::class );
		$svc->setPriority( 1, $id, 10000 );
	}

	public function testServiceUnknownRule(): void {
		$f   = new Factory();
		$svc = new RuleService( $f->ledger, new MemoryRuleStore(), array( 'can' => static function () {
			return true;
		} ) );
		$this->expectException( InvalidOperation::class );
		$svc->delete( 1, 99 );
	}

	public function testRuleTypesResolve(): void {
		$all = RuleTypes::resolve( array() );
		$this->assertSame( RuleConfig::TYPES, array_keys( $all ) );
		$this->assertNotContains( false, $all );
		$m = RuleTypes::resolve( array( 'bogo' => '0', 'bundle' => false, 'discount' => '1' ) );
		$this->assertFalse( $m['bogo'] );
		$this->assertFalse( $m['bundle'] );
		$this->assertTrue( $m['discount'] );
		$this->assertTrue( $m['qty_tiers'] );
		$this->assertTrue( RuleTypes::resolve( 'junk' )['bogo'] );
	}

	public function testFormParsingAndEndToEndThroughEngine(): void {
		$post = array(
			'name' => 'Bulk tees', 'type' => 'qty_tiers', 'enabled' => '1', 'priority' => '5',
			'starts_at' => '2026-03-01T08:30', 'ends_at' => '', 'time_from' => '', 'time_to' => '',
			'sel_target' => 'category', 'sel_ids' => '5, 6', 'kind' => 'percent', 'tiers' => "3:5\n6, 10\n\n",
			'c_audience' => 'any', 'c_countries' => array( 'EG' ), 'c_cities' => "Cairo\nGiza",
		);
		$out = RuleForm::fromPost( $post );
		$this->assertSame( array(), $out['errors'] );
		$this->assertSame( '2026-03-01 08:30:00', $out['input']['starts_at'] );
		$res = RuleConfig::validate( $out['input'], array( 'countries' => array( 'EG' ) ) );
		$this->assertSame( array(), $res['errors'] );
		$this->assertSame( array( 5, 6 ), $res['spec']['config']['selector']['ids'] );
		$this->assertSame( array( array( 'min_qty' => '3', 'value' => '5.00000000' ), array( 'min_qty' => '6', 'value' => '10.00000000' ) ), $res['spec']['config']['tiers'] );
		$this->assertSame( array( 'cairo', 'giza' ), array_map( 'strtolower', $res['spec']['config']['conditions']['shipping_cities'] ) );
	}

	public function testFormReportsBadLinesInsteadOfDroppingThem(): void {
		$post = array( 'type' => 'qty_tiers', 'name' => 'x', 'sel_target' => 'product', 'sel_ids' => '1, abc', 'kind' => 'percent', 'tiers' => "3:5\nnonsense line here" );
		$out  = RuleForm::fromPost( $post );
		$this->assertContains( 'IDs must be positive whole numbers separated by commas.', $out['errors'] );
		$res = RuleConfig::validate( $out['input'] );
		$this->assertContains( 'Each tier needs a minimum and a value.', $res['errors'] );
	}

	public function testBundleAndGroupTextParsing(): void {
		$this->assertSame( array( array( 'product_id' => '3', 'qty' => '2' ), array( 'product_id' => '4', 'qty' => '1' ) ), RuleForm::products( "3:2\n4" ) );
		$this->assertSame( array( 'vip' => array( 1, 2 ), 'b' => array( 9 ) ), RuleForm::groups( "vip: 1, 2\nb:9\nbad line\nempty:" ) );
	}

	public function testTestLinesParsing(): void {
		$ok = RuleForm::testLines( "12, 2, 9.50\n13 1 20\n" );
		$this->assertSame( array(), $ok['errors'] );
		$this->assertSame( array( array( 'product_id' => 12, 'qty' => 2, 'price' => '9.50' ), array( 'product_id' => 13, 'qty' => 1, 'price' => '20.00' ) ), $ok['lines'] );
		$this->assertNotEmpty( RuleForm::testLines( '12, 0, 5' )['errors'] );
		$this->assertNotEmpty( RuleForm::testLines( 'x, 1, 5' )['errors'] );
		$this->assertNotEmpty( RuleForm::testLines( '12, 1, -5' )['errors'] );
		$this->assertNotEmpty( RuleForm::testLines( '' )['errors'] );
	}

	public function testFlatRoundTripKeepsEveryTypeIdentical(): void {
		$cases = array(
			array( 'discount', array( 'selector' => R::sel( 'group', array( 'vip' ), array( 'vip' => array( 4, 5 ) ) ), 'kind' => 'percent', 'value' => '12.5', 'max_discount' => '40', 'stackable' => 1, 'conditions' => array( 'roles' => array( 'vip' ), 'shipping_countries' => array( 'EG' ), 'shipping_cities' => array( 'Cairo' ), 'min_lifetime_spend' => '250', 'wallet_balance' => array( 'currency' => 'EGP', 'min' => '100' ), 'wallet_payment_only' => 1 ) ) ),
			array( 'qty_tiers', array( 'selector' => R::sel( 'category', array( 3 ) ), 'kind' => 'fixed_unit', 'tiers' => array( array( 'min_qty' => '2', 'value' => '1.5' ), array( 'min_qty' => '9', 'value' => '4' ) ) ) ),
			array( 'cart_tiers', array( 'basis' => 'subtotal', 'kind' => 'percent', 'max_discount' => '25', 'tiers' => array( array( 'min_subtotal' => '99.5', 'value' => '5' ) ) ) ),
			array( 'bogo', array( 'buy' => R::sel( 'product', array( 1 ) ), 'buy_qty' => 2, 'get_same' => 0, 'get' => R::sel( 'category', array( 8 ) ), 'get_qty' => 1, 'reward' => 'percent', 'percent' => '50', 'max_applications' => 3 ) ),
			array( 'bundle', array( 'mode' => 'products', 'products' => array( array( 'product_id' => 3, 'qty' => 2 ), array( 'product_id' => 4, 'qty' => 1 ) ), 'price' => '45.5' ) ),
			array( 'free_shipping', array( 'min_subtotal' => '75', 'methods' => array( 'flat_rate' ) ) ),
		);
		foreach ( $cases as $c ) {
			$in    = $this->base( $c[0], $c[1], array( 'starts_at' => '2026-03-01 10:00:00', 'days_of_week' => array( '1', '2' ), 'time_from' => '22:00', 'time_to' => '02:00' ) );
			$first = RuleConfig::validate( $in );
			$this->assertSame( array(), $first['errors'], $c[0] );
			$flat  = RuleForm::toFlat( $first['spec'] );
			$again = RuleConfig::validate( RuleForm::fromPost( $flat )['input'] );
			$this->assertSame( array(), $again['errors'], $c[0] . ' round trip' );
			$this->assertSame( $first['spec'], $again['spec'], $c[0] . ' round trip identical' );
		}
	}
}
