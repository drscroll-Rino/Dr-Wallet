<?php
/**
 * Shared product picker: canonical scope, old data, junk, variation boxes, groups, and the same answer from every caller.
 */

namespace DrWallet\Tests;

use DrWallet\Admin\AdjustForm;
use DrWallet\Admin\CodeScopeInput;
use DrWallet\Admin\PickerInput;
use DrWallet\Codes\CodeRules;
use DrWallet\Codes\DiscountMath;
use DrWallet\LineItems;
use DrWallet\Money;
use DrWallet\ProductScope;
use DrWallet\Rules\CartLine;
use DrWallet\Rules\RuleConfig;
use DrWallet\Rules\RuleForm;
use DrWallet\Rules\Selector;
use DrWallet\Scope;
use PHPUnit\Framework\TestCase;

class ProductPickerTest extends TestCase {

	/* ---- canonical parse / serialize ---- */

	public function test_parse_gives_the_canonical_shape(): void {
		$s = ProductScope::parse( '{"categories":[7],"products":[12],"variations":{"30":[31,33]},"groups":["vip"]}' );
		$this->assertSame( array( 'categories' => array( 7 ), 'products' => array( 12 ), 'variations' => array( 30 => array( 31, 33 ) ), 'groups' => array( 'vip' ) ), $s );
		$this->assertSame( ProductScope::none(), ProductScope::parse( null ) );
		$this->assertSame( ProductScope::none(), ProductScope::parse( '' ) );
		$this->assertTrue( ProductScope::isEmpty( ProductScope::parse( '{not json' ) ) );
	}

	public function test_old_scope_json_reads_as_the_new_structure(): void {
		$s = ProductScope::parse( '{"products":[5,9],"categories":[2]}' );
		$this->assertSame( array( 'categories' => array( 2 ), 'products' => array( 5, 9 ), 'variations' => array(), 'groups' => array() ), $s );
		// Wallet scope: an old row reads (and re-encodes) exactly as before, with no new key.
		$this->assertSame( array( 'products' => array( 5, 9 ), 'categories' => array( 2 ) ), Scope::decode( '{"products":[5,9],"categories":[2]}' ) );
		$this->assertSame( '{"products":[5,9],"categories":[2]}', Scope::encode( Scope::decode( '{"products":[5,9],"categories":[2]}' ) ) );
		$this->assertNull( Scope::decode( null ), 'no scope = unrestricted' );
	}

	public function test_serialize_round_trip_with_variations(): void {
		$s    = ProductScope::parse( array( 'products' => array( 1 ), 'variations' => array( 30 => array( 31 ) ), 'categories' => array( 4 ), 'groups' => array( 'a' ) ) );
		$json = ProductScope::encode( $s );
		$this->assertSame( '{"products":[1],"categories":[4],"variations":{"30":[31]},"groups":["a"]}', $json );
		$this->assertSame( $s, ProductScope::parse( $json ) );
		$w = Scope::fromInput( array( '30' ), array(), array( 30 => array( '31' ) ) );
		$this->assertSame( array( 'products' => array(), 'categories' => array(), 'variations' => array( 30 => array( 31 ) ) ), $w );
		$this->assertSame( $w, Scope::decode( Scope::encode( $w ) ) );
	}

	public function test_junk_is_ignored_and_never_widens(): void {
		$s = ProductScope::parse(
			array(
				'products'   => array( '12abc', '1e3', -3, 0, 1.5, '7', array( 9 ) ),
				'categories' => 'x',
				'variations' => array( 'x' => array( 1 ), '5' => 'junk', '6' => array( 'a', '-2' ), '8' => array() ),
				'groups'     => array( '', "\x01", array( 'n' ) ),
			)
		);
		$this->assertSame( array( 7, 8 ), $s['products'], 'only plain ids; an empty box = the whole product 8' );
		$this->assertSame( array(), $s['variations'] );
		$this->assertSame( array(), $s['categories'] );
		$this->assertSame( array(), $s['groups'] );
		$this->assertFalse( ProductScope::matches( $s, 6, 61, array() ), 'a box of junk ticks does not become the whole product' );
		$this->assertFalse( ProductScope::matches( $s, 5, 0, array() ) );
		$this->assertFalse( ProductScope::matches( $s, 12, 0, array() ) );
		// A corrupt wallet scope restricts to nothing; an empty one too.
		$this->assertFalse( Scope::matches( Scope::decode( '{broken' ), 1, 0, array( 1 ) ) );
		$this->assertFalse( ProductScope::matches( ProductScope::none(), 1, 2, array( 3 ) ) );
	}

	public function test_empty_selection_keeps_whole_cart_rules(): void {
		$this->assertNull( Scope::fromInput( array(), array(), array() ), 'no selection = no scope' );
		$this->assertNull( Selector::scope( Selector::make( 'all' ) ) );
		$this->assertTrue( Selector::matches( Selector::make( 'all' ), $this->line( 99, 0, array() ) ) );
		$d = DiscountMath::compute( array( $this->dline( 'a', 99, 0, array() ) ), array( 'apply_to' => 'all' ), 'percent', '10' );
		$this->assertTrue( $d['eligible'] );
		$this->assertNull( CodeRules::scope( CodeRules::normalize( array() ) ) );
	}

	/* ---- matching ---- */

	public function test_matching_variation_parent_category_and_groups(): void {
		$listed = ProductScope::parse( array( 'products' => array( 31 ) ) ); // A variation picked directly in the search.
		$this->assertTrue( ProductScope::matches( $listed, 30, 31, array() ) );
		$this->assertFalse( ProductScope::matches( $listed, 30, 32, array() ) );

		$whole = ProductScope::parse( array( 'products' => array( 30 ) ) );
		$this->assertTrue( ProductScope::matches( $whole, 30, 31, array() ), 'parent without a restriction covers every variation' );
		$this->assertTrue( ProductScope::matches( $whole, 30, 0, array() ) );

		$restricted = ProductScope::parse( array( 'products' => array( 30 ), 'variations' => array( 30 => array( 31, 33 ) ) ) );
		$this->assertTrue( ProductScope::matches( $restricted, 30, 31, array() ) );
		$this->assertTrue( ProductScope::matches( $restricted, 30, 33, array() ) );
		$this->assertFalse( ProductScope::matches( $restricted, 30, 32, array() ), 'only the ticked variations' );
		$this->assertFalse( ProductScope::matches( $restricted, 30, 0, array() ) );
		$this->assertFalse( ProductScope::matches( $restricted, 40, 31, array() ), 'a variation id belongs to its own parent' );

		$cat = ProductScope::parse( array( 'categories' => array( 7 ) ) );
		$this->assertTrue( ProductScope::matches( $cat, 30, 32, array( 5, 7 ) ) );
		$this->assertFalse( ProductScope::matches( $cat, 30, 32, array( 5 ) ) );

		$defs = ProductScope::groupDefs(
			array(
				'vip'  => array( 'categories' => array( 8 ), 'variations' => array( 30 => array( 31 ) ) ),
				'old'  => array( 50, 51 ), // A group stored by the older forms: a plain id list.
				'none' => array(),
			)
		);
		$this->assertArrayNotHasKey( 'none', $defs, 'an empty group is dropped' );
		$g = ProductScope::parse( array( 'groups' => array( 'vip', 'old', 'missing' ) ) );
		$this->assertTrue( ProductScope::matches( $g, 30, 31, array(), $defs ) );
		$this->assertFalse( ProductScope::matches( $g, 30, 32, array(), $defs ) );
		$this->assertTrue( ProductScope::matches( $g, 70, 0, array( 8 ), $defs ) );
		$this->assertTrue( ProductScope::matches( $g, 51, 0, array(), $defs ) );
		$this->assertFalse( ProductScope::matches( $g, 60, 0, array(), $defs ), 'an undefined group matches nothing' );
	}

	public function test_wallet_containment_understands_variations(): void {
		$batch = array( 'products' => array(), 'categories' => array(), 'variations' => array( 30 => array( 31 ) ) );
		$this->assertTrue( Scope::containedIn( $batch, array( 'products' => array( 30 ), 'categories' => array() ) ), 'parent listed whole covers it' );
		$this->assertTrue( Scope::containedIn( $batch, array( 'products' => array(), 'categories' => array(), 'variations' => array( 30 => array( 31, 32 ) ) ) ) );
		$this->assertTrue( Scope::containedIn( $batch, array( 'products' => array( 31 ), 'categories' => array() ) ) );
		$this->assertFalse( Scope::containedIn( $batch, array( 'products' => array(), 'categories' => array(), 'variations' => array( 30 => array( 32 ) ) ) ) );
		$this->assertFalse( Scope::containedIn( array( 'products' => array( 30 ), 'categories' => array() ), array( 'products' => array(), 'categories' => array(), 'variations' => array( 30 => array( 31 ) ) ) ), 'a whole product is not inside one variation' );
	}

	/* ---- the variation box ---- */

	public function test_variation_box_no_tick_is_whole_product_ticks_are_only_those(): void {
		$none = PickerInput::scope( array( 'p_products' => array( '30', '10' ) ), 'p' );
		$this->assertSame( array( 30, 10 ), $none['products'] );
		$this->assertSame( array(), $none['variations'] );

		$empty = PickerInput::scope( array( 'p_products' => array( '30' ), 'p_var' => array( '30' => array() ) ), 'p' );
		$this->assertSame( array( 30 ), $empty['products'] );

		$ticks = PickerInput::scope( array( 'p_products' => array( '30', '10' ), 'p_var' => array( '30' => array( '31', '33' ) ) ), 'p' );
		$this->assertSame( array( 10 ), $ticks['products'] );
		$this->assertSame( array( 30 => array( 31, 33 ) ), $ticks['variations'] );
		$this->assertTrue( ProductScope::matches( $ticks, 30, 33, array() ) );
		$this->assertFalse( ProductScope::matches( $ticks, 30, 32, array() ) );

		// The box of a product that was removed from the search no longer counts.
		$gone = PickerInput::scope( array( 'p_products' => array( '10' ), 'p_var' => array( '30' => array( '31' ) ) ), 'p' );
		$this->assertSame( array( 10 ), $gone['products'] );
		$this->assertSame( array(), $gone['variations'] );

		$item = PickerInput::variationItem( 31, ' Color: Red ', ' TS-R ', true );
		$this->assertSame( array( 'id' => 31, 'label' => 'Color: Red', 'sku' => 'TS-R', 'out_of_stock' => true, 'attributes' => 'Color: Red' ), $item );
		$this->assertSame( '#32', PickerInput::variationItem( 32, '', '', false )['label'] );
	}

	public function test_groups_need_unique_names_and_round_trip(): void {
		$raw = array(
			'p_gname'       => array( 'vip', '', 'vip', 'idle' ),
			'p_gcategories' => array( array( '8' ), array(), array( '9' ), array() ),
			'p_gproducts'   => array( array( '30' ), array( '5' ), array(), array() ),
			'p_gvar'        => array( array( '30' => array( '31' ) ) ),
		);
		$g = PickerInput::groups( $raw, 'p' );
		$this->assertSame( array( 'Give each product group a name.', 'Each product group needs a different name.' ), $g['errors'] );
		$this->assertSame( array( 'vip' ), array_keys( $g['groups'] ) );
		$this->assertSame( array( 'categories' => array( 8 ), 'products' => array(), 'variations' => array( 30 => array( 31 ) ), 'groups' => array() ), $g['groups']['vip'] );

		$flat = PickerInput::flat( 'p', array( 'products' => array( 1 ), 'variations' => array( 30 => array( 31 ) ) ), $g['groups'] );
		$this->assertSame( array( 1, 30 ), $flat['p_products'], 'a restricted product stays selected so its box shows' );
		$this->assertSame( $g['groups'], PickerInput::groups( $flat, 'p' )['groups'] );
		$this->assertSame( ProductScope::parse( array( 'products' => array( 1 ), 'variations' => array( 30 => array( 31 ) ) ) ), PickerInput::scope( $flat, 'p' ) );

		$codes = CodeScopeInput::groupErrors( array( 'ids_gname' => array( 'a', 'a' ), 'ids_gproducts' => array( array( '1' ), array( '2' ) ) ) );
		$this->assertSame( array( 'Each product group needs a different name.' ), $codes );
	}

	/* ---- every caller gives the same answer ---- */

	/** @return array<string,array{0:int,1:int,2:int[]}> key => product, variation, categories */
	private function cart(): array {
		return array(
			'simple'   => array( 10, 0, array( 7 ) ),
			'var31'    => array( 30, 31, array( 8 ) ),
			'var32'    => array( 30, 32, array( 8 ) ),
			'other'    => array( 40, 0, array( 9 ) ),
			'var51'    => array( 50, 51, array( 9 ) ),
		);
	}

	private function line( int $pid, int $vid, array $cats, string $key = 'k' ): CartLine {
		return new CartLine( array( 'key' => $key, 'product_id' => $pid, 'variation_id' => $vid, 'category_ids' => $cats, 'qty' => 1, 'line_total' => '10' ) );
	}

	private function dline( string $key, int $pid, int $vid, array $cats ): array {
		return array( 'key' => $key, 'product_id' => $pid, 'variation_id' => $vid, 'category_ids' => $cats, 'qty' => 1, 'unit_price' => '10', 'line_total' => '10' );
	}

	/** @return string[] Keys matched by the rules selector, the code discount and the wallet scope (must be equal). */
	private function answers( array $selector, array $codeRules, array $walletScope ): array {
		$sel  = array();
		$code = array();
		$wal  = array();
		$all  = array();
		foreach ( $this->cart() as $k => $c ) {
			if ( Selector::matches( $selector, $this->line( $c[0], $c[1], $c[2], $k ) ) ) {
				$sel[] = $k;
			}
			$items = new LineItems( array( array( 'product_id' => $c[0], 'variation_id' => $c[1], 'category_ids' => $c[2], 'amount' => '10' ) ), Money::zero() );
			if ( $items->eligible( $walletScope )->isPositive() ) {
				$wal[] = $k;
			}
			$all[] = $this->dline( $k, $c[0], $c[1], $c[2] );
		}
		$d = DiscountMath::compute( $all, $codeRules + array( 'target' => 'product', 'mode' => 'include' ), 'percent', '100' );
		foreach ( $d['lines'] as $k => $m ) {
			if ( $m->isPositive() ) {
				$code[] = (string) $k;
			}
		}
		$this->assertSame( $sel, $code, 'rules selector vs code discount' );
		$this->assertSame( $sel, $wal, 'rules selector vs wallet scope' );
		return $sel;
	}

	public function test_rules_codes_and_wallet_agree_on_every_line(): void {
		$e = array();
		// Products: simple 10 whole + variable 30 limited to variation 31.
		$sel = Selector::parse( array( 'target' => 'product', 'ids' => array( 10, 30 ), 'variations' => array( 30 => array( 31 ) ) ), true, $e );
		$this->assertSame( array(), $e );
		$this->assertSame( array( 'simple', 'var31' ), $this->answers(
			$sel,
			array( 'apply_to' => 'products', 'ids' => array( 10, 30 ), 'variations' => array( 30 => array( 31 ) ) ),
			Scope::fromInput( array( 10, 30 ), array(), array( 30 => array( 31 ) ) )
		) );
		// Whole variable product.
		$sel = Selector::parse( array( 'target' => 'product', 'ids' => array( 30 ) ), true, $e );
		$this->assertSame( array( 'var31', 'var32' ), $this->answers( $sel, array( 'apply_to' => 'products', 'ids' => array( 30 ) ), Scope::fromInput( array( 30 ), array() ) ) );
		// Categories.
		$sel = Selector::parse( array( 'target' => 'category', 'ids' => array( 7, 9 ) ), true, $e );
		$this->assertSame( array( 'simple', 'other', 'var51' ), $this->answers( $sel, array( 'apply_to' => 'categories', 'ids' => array( 7, 9 ) ), Scope::fromInput( array(), array( 7, 9 ) ) ) );
		$this->assertSame( array(), $e );
	}

	public function test_rules_and_codes_agree_on_groups(): void {
		$defs = array(
			'vip' => array( 'categories' => array( 7 ), 'variations' => array( 30 => array( 32 ) ) ),
			'old' => array( 51 ),
		);
		$e   = array();
		$sel = Selector::parse( array( 'target' => 'group', 'ids' => array( 'vip', 'old' ), 'groups' => $defs ), true, $e );
		$this->assertSame( array(), $e );
		$code = CodeRules::normalize( array( 'apply_to' => 'groups', 'ids' => array( 'vip', 'old' ), 'groups' => $defs, 'target' => 'product' ) );
		$this->assertSame( array(), CodeRules::validate( 'cart_discount', $code ) );
		$want = array();
		foreach ( $this->cart() as $k => $c ) {
			$a = Selector::matches( $sel, $this->line( $c[0], $c[1], $c[2], $k ) );
			$b = ! empty( CodeRules::groupsForProduct( $code, $c[0], $c[1], $c[2] ) );
			$this->assertSame( $a, $b, $k );
			if ( $a ) {
				$want[] = $k;
			}
		}
		$this->assertSame( array( 'simple', 'var32', 'var51' ), $want );
		$all = array();
		foreach ( $this->cart() as $k => $c ) {
			$all[] = $this->dline( $k, $c[0], $c[1], $c[2] );
		}
		$this->assertSame( '30.00', DiscountMath::compute( $all, $code, 'percent', '100' )['eligible_subtotal']->toDecimalString( 2 ) );
	}

	/* ---- callers' parsers ---- */

	public function test_code_rules_store_variations_and_accept_a_restriction_only(): void {
		$raw   = array( 'ids_products' => array( '30' ), 'ids_var' => array( '30' => array( '31' ) ) );
		$rules = CodeRules::normalize(
			array(
				'apply_to'   => 'products',
				'ids'        => CodeScopeInput::ids( 'products', $raw ),
				'variations' => CodeScopeInput::variations( 'products', $raw ),
			)
		);
		$this->assertSame( array(), $rules['ids'] );
		$this->assertSame( array( 30 => array( 31 ) ), $rules['variations'] );
		$this->assertSame( array(), CodeRules::validate( 'cart_discount', $rules ), 'a product limited to variations is a valid restriction' );
		$this->assertSame( $rules, CodeRules::normalize( json_decode( (string) json_encode( $rules ), true ) ), 'stored JSON reads back the same' );
		$this->assertSame( array(), CodeRules::normalize( array( 'apply_to' => 'categories', 'variations' => array( 30 => array( 31 ) ) ) )['variations'] );
	}

	public function test_rule_form_round_trips_variations_and_groups(): void {
		$post = array(
			'name' => 'Shirts', 'type' => 'discount', 'enabled' => '1', 'priority' => '3', 'kind' => 'percent', 'value' => '10',
			'sel_target' => 'product', 'sel_products' => array( '10', '30' ), 'sel_var' => array( '30' => array( '31' ) ),
			'sel_categories' => array( '99' ), // Hidden pane: ignored for a product target.
		);
		$out = RuleForm::fromPost( $post );
		$this->assertSame( array(), $out['errors'] );
		$res = RuleConfig::validate( $out['input'] );
		$this->assertSame( array(), $res['errors'] );
		$this->assertSame( Selector::make( 'product', array( 10 ), array( 30 => array( 31 ) ) ), $res['spec']['config']['selector'] );
		$again = RuleConfig::validate( RuleForm::fromPost( RuleForm::toFlat( $res['spec'] ) )['input'] );
		$this->assertSame( $res['spec'], $again['spec'] );

		$post = array(
			'name' => 'G', 'type' => 'discount', 'kind' => 'percent', 'value' => '5', 'sel_target' => 'group',
			'sel_gname' => array( 'vip' ), 'sel_gcategories' => array( array( '4' ) ), 'sel_gproducts' => array( array( '30' ) ), 'sel_gvar' => array( array( '30' => array( '32' ) ) ),
		);
		$res = RuleConfig::validate( RuleForm::fromPost( $post )['input'] );
		$this->assertSame( array(), $res['errors'] );
		$this->assertSame( array( 'vip' ), $res['spec']['config']['selector']['ids'] );
		$again = RuleConfig::validate( RuleForm::fromPost( RuleForm::toFlat( $res['spec'] ) )['input'] );
		$this->assertSame( $res['spec'], $again['spec'] );

		$dup = RuleForm::fromPost( $post + array( 'sel_groups' => 'vip: 1' ) );
		$this->assertContains( 'Each product group needs a different name.', $dup['errors'] );
	}

	public function test_stored_rule_with_old_groups_and_unused_groups_never_widens_on_save(): void {
		$row  = array( 'name' => 'x', 'type' => 'discount', 'priority' => 1, 'config' => array( 'selector' => array( 'target' => 'group', 'ids' => array( 'vip' ), 'groups' => array( 'vip' => array( 4 ), 'unused' => array( 9 ) ) ), 'kind' => 'percent', 'value' => '5' ) );
		$flat = RuleForm::toFlat( $row );
		$this->assertSame( array( 'vip' ), $flat['sel_gname'] );
		$res = RuleConfig::validate( RuleForm::fromPost( $flat )['input'] );
		$this->assertSame( array( 'vip' ), array_keys( $res['spec']['config']['selector']['groups'] ) );
		$this->assertSame( array( 4 ), $res['spec']['config']['selector']['groups']['vip']['products'] );
	}

	public function test_bundle_and_sample_rows_from_pickers(): void {
		$this->assertSame(
			array( array( 'product_id' => '31', 'qty' => '2' ), array( 'product_id' => '4', 'qty' => '1' ) ),
			RuleForm::bundleRows( array( 'bundle_pid' => array( '31', '', '4' ), 'bundle_qty' => array( '2', '5', '' ) ) )
		);
		$ok = RuleForm::testRows( array( 'test_pid' => array( '12', '', '31' ), 'test_qty' => array( '2', '1', '' ), 'test_price' => array( '9.5', '', '20' ) ) );
		$this->assertSame( array(), $ok['errors'] );
		$this->assertSame( array( array( 'product_id' => 12, 'qty' => 2, 'price' => '9.50' ), array( 'product_id' => 31, 'qty' => 1, 'price' => '20.00' ) ), $ok['lines'] );
		$this->assertNotEmpty( RuleForm::testRows( array( 'test_pid' => array( '12' ), 'test_qty' => array( '1' ), 'test_price' => array( '' ) ) )['errors'] );
		$this->assertNotEmpty( RuleForm::testRows( array( 'test_pid' => array( '1, 2' ), 'test_qty' => array( '1' ), 'test_price' => array( '3' ) ) )['errors'], 'a value cannot shift the fields' );
	}

	public function test_balance_form_scope_picker(): void {
		$base   = array( 'user' => 'bob', 'op' => 'add', 'currency' => 'usd', 'amount' => '5', 'reason' => 'x', 'expiry_mode' => 'open', 'token' => 'abcdef123456' );
		$lookup = static function ( $t ) {
			return 'bob' === $t ? 7 : null;
		};
		$r = AdjustForm::parse( $base + array( 'scope_target' => 'product', 'scope_products' => array( '30', '10' ), 'scope_var' => array( '30' => array( '31' ), '77' => array( '78' ) ), 'scope_categories' => array( '3' ) ), '2026-01-01 00:00:00', 'UTC', $lookup );
		$this->assertSame( array(), $r['errors'] );
		$this->assertSame( array( 'products' => array( 10 ), 'categories' => array(), 'variations' => array( 30 => array( 31 ) ) ), $r['data']['scope'] );
		$r = AdjustForm::parse( $base + array( 'scope_target' => 'category', 'scope_products' => array( '30' ), 'scope_categories' => array( '3' ) ), '2026-01-01 00:00:00', 'UTC', $lookup );
		$this->assertSame( array( 'products' => array(), 'categories' => array( 3 ) ), $r['data']['scope'] );
		$r = AdjustForm::parse( $base + array( 'scope_target' => 'all', 'scope_products' => array( '30' ) ), '2026-01-01 00:00:00', 'UTC', $lookup );
		$this->assertNull( $r['data']['scope'] );
		$r = AdjustForm::parse( $base + array( 'scope_target' => 'product' ), '2026-01-01 00:00:00', 'UTC', $lookup );
		$this->assertArrayHasKey( 'scope', $r['errors'], 'a chosen list with nothing in it never widens to "no scope"' );
		$r = AdjustForm::parse( $base + array( 'scope_target' => 'everything' ), '2026-01-01 00:00:00', 'UTC', $lookup );
		$this->assertArrayHasKey( 'scope', $r['errors'] );
	}
}
