<?php
namespace DrWallet\Tests;

use DrWallet\Admin\AdjustForm;
use DrWallet\Admin\CodeFormFields;
use DrWallet\Admin\CodeScopeInput;
use DrWallet\Codes\CodeRules;
use DrWallet\Codes\CodeService;
use DrWallet\Codes\GiftProduct;
use PHPUnit\Framework\TestCase;

class CodeFormTest extends TestCase {

	private function info( array $o = array() ): array {
		return array_merge( array( 'id' => 7, 'type' => 'simple', 'status' => 'publish', 'parent_id' => 0, 'parent_status' => '', 'stock_status' => 'instock' ), $o );
	}

	/* ---- field map ---- */

	public function test_field_map_per_type(): void {
		$wallet = CodeFormFields::for( 'wallet_credit' );
		foreach ( array( 'count', 'value', 'currency', 'max_uses', 'valid_from', 'valid_until', 'locked_user', 'batch_expiry_days' ) as $f ) {
			$this->assertContains( $f, $wallet );
		}
		foreach ( array( 'discount_kind', 'product_id', 'usage_limit_per_user', 'apply_to', 'min_amount' ) as $f ) {
			$this->assertNotContains( $f, $wallet );
		}
		$gift = CodeFormFields::for( 'gift_card_game' );
		foreach ( array( 'count', 'product_id', 'max_uses', 'valid_from', 'valid_until', 'locked_user' ) as $f ) {
			$this->assertContains( $f, $gift );
		}
		foreach ( array( 'value', 'currency', 'discount_kind', 'batch_expiry_days', 'apply_to' ) as $f ) {
			$this->assertNotContains( $f, $gift );
		}
		$disc = CodeFormFields::for( 'cart_discount' );
		foreach ( array( 'discount_kind', 'value', 'currency', 'usage_limit_per_user', 'target', 'apply_to', 'mode', 'ids_products', 'ids_categories', 'group_name', 'min_amount', 'max_items', 'order_rule', 'nth', 'ordinals' ) as $f ) {
			$this->assertContains( $f, $disc );
		}
		$this->assertNotContains( 'product_id', $disc );
		$this->assertNotContains( 'batch_expiry_days', $disc );
		// A percent discount keeps its (optional) currency: the min/max amount rules are in it.
		$this->assertContains( 'currency', CodeFormFields::for( 'cart_discount', 'percent' ) );
		$this->assertContains( 'currency', CodeFormFields::for( 'cart_discount', 'fixed' ) );
		$this->assertSame( array(), CodeFormFields::for( 'nope' ) );
		$this->assertSame( 'wallet_credit cart_discount', CodeFormFields::typesFor( 'value' ) );
		$this->assertSame( 'gift_card_game', CodeFormFields::typesFor( 'product_id' ) );
	}

	public function test_filter_drops_other_types_fields(): void {
		$raw = array( 'type' => 'gift_card_game', 'token' => 't', 'value' => '50', 'currency' => 'USD', 'discount_kind' => 'fixed', 'batch_expiry_days' => '30', 'product_id' => '7', 'max_uses' => '2' );
		$out = CodeFormFields::filter( 'gift_card_game', 'fixed', $raw );
		$this->assertSame( array( 'type' => 'gift_card_game', 'token' => 't', 'product_id' => '7', 'max_uses' => '2' ), $out );
		$this->assertArrayNotHasKey( 'batch_expiry_days', CodeFormFields::filter( 'cart_discount', 'percent', $raw ) );
		$this->assertArrayHasKey( 'currency', CodeFormFields::filter( 'cart_discount', 'percent', $raw ) );
		$this->assertArrayNotHasKey( 'product_id', CodeFormFields::filter( 'wallet_credit', '', $raw ) );
		$this->assertArrayNotHasKey( 'max_uses', CodeFormFields::filter( 'nope', '', $raw ) );
	}

	public function test_hidden_fields_cannot_change_the_result(): void {
		$now = '2026-01-01 00:00:00';
		$raw = array( 'type' => 'gift_card_game', 'value' => '99', 'currency' => 'USD', 'discount_kind' => 'fixed', 'batch_expiry_days' => '30', 'usage_limit_per_user' => '3', 'apply_to' => 'products' );
		$f   = CodeFormFields::filter( 'gift_card_game', 'fixed', $raw );
		$v   = CodeService::validateSpec(
			array( 'type' => 'gift_card_game', 'value' => isset( $f['value'] ) ? $f['value'] : '', 'currency' => isset( $f['currency'] ) ? $f['currency'] : '', 'rules' => array( 'product_id' => 7, 'batch_expiry_days' => isset( $f['batch_expiry_days'] ) ? $f['batch_expiry_days'] : '0', 'usage_limit_per_user' => isset( $f['usage_limit_per_user'] ) ? $f['usage_limit_per_user'] : '0' ) ),
			$now
		);
		$this->assertSame( array(), $v['errors'] );
		$this->assertSame( '0.00000000', $v['spec']['value'] );
		$this->assertNull( $v['spec']['currency'] );
		$this->assertSame( 0, $v['spec']['rules']['batch_expiry_days'] );
		$this->assertSame( 0, $v['spec']['rules']['usage_limit_per_user'] );
	}

	/* ---- picker ---- */

	public function test_picker_parsing(): void {
		$this->assertSame( 12, GiftProduct::parsePicker( '12' ) );
		$this->assertSame( 12, GiftProduct::parsePicker( ' 12 ' ) );
		$this->assertSame( 12, GiftProduct::parsePicker( array( '12', '13' ) ) );
		foreach ( array( '', '0', '-3', 'abc', '1.5', '12abc', array(), null, false, array( array( 1 ) ), '1234567890123' ) as $bad ) {
			$this->assertSame( 0, GiftProduct::parsePicker( $bad ) );
		}
	}

	public function test_gift_product_validation(): void {
		$r = GiftProduct::resolve( 7, $this->info() );
		$this->assertSame( array( 'errors' => array(), 'product_id' => 7, 'variation_id' => 0 ), $r );
		$r = GiftProduct::resolve( 9, $this->info( array( 'id' => 9, 'type' => 'variation', 'parent_id' => 7, 'parent_status' => 'publish' ) ) );
		$this->assertSame( array( 'errors' => array(), 'product_id' => 7, 'variation_id' => 9 ), $r );
		$this->assertSame( 'A gift card needs a product.', GiftProduct::resolve( 0, null )['errors'][0] );
		$this->assertSame( 'The chosen product was not found.', GiftProduct::resolve( 7, null )['errors'][0] );
		$this->assertSame( 'The chosen product was not found.', GiftProduct::resolve( 7, $this->info( array( 'id' => 8 ) ) )['errors'][0] );
		foreach ( array( 'draft', 'private', 'trash' ) as $st ) {
			$this->assertSame( 'The chosen product is not published.', GiftProduct::resolve( 7, $this->info( array( 'status' => $st ) ) )['errors'][0] );
		}
		$this->assertSame( 'The chosen product is not published.', GiftProduct::resolve( 9, $this->info( array( 'id' => 9, 'type' => 'variation', 'parent_id' => 7, 'parent_status' => 'draft' ) ) )['errors'][0] );
		$this->assertNotEmpty( GiftProduct::resolve( 9, $this->info( array( 'id' => 9, 'type' => 'variation', 'parent_id' => 0 ) ) )['errors'] );
		$this->assertSame( 'Choose a specific variation of this product.', GiftProduct::resolve( 7, $this->info( array( 'type' => 'variable' ) ) )['errors'][0] );
		$this->assertNotEmpty( GiftProduct::resolve( 7, $this->info( array( 'type' => 'grouped' ) ) )['errors'] );
		$this->assertSame( 0, GiftProduct::resolve( 7, null )['product_id'] );
	}

	public function test_out_of_stock_decision(): void {
		$this->assertTrue( GiftProduct::outOfStock( $this->info( array( 'stock_status' => 'outofstock' ) ) ) );
		$this->assertFalse( GiftProduct::outOfStock( $this->info( array( 'stock_status' => 'instock' ) ) ) );
		$this->assertFalse( GiftProduct::outOfStock( $this->info( array( 'stock_status' => 'onbackorder' ) ) ) );
		$this->assertFalse( GiftProduct::outOfStock( null ) );
		// Out of stock never blocks the save.
		$this->assertSame( array(), GiftProduct::resolve( 7, $this->info( array( 'stock_status' => 'outofstock' ) ) )['errors'] );
	}

	public function test_describe_reads_a_product_object(): void {
		$p = new class() {
			public function get_id() { return 9; }
			public function get_type() { return 'variation'; }
			public function get_status() { return 'publish'; }
			public function get_parent_id() { return 7; }
			public function get_stock_status() { return 'outofstock'; }
		};
		$parent = new class() {
			public function get_status() { return 'publish'; }
		};
		$info = GiftProduct::describe( $p, $parent );
		$this->assertSame( array( 'id' => 9, 'type' => 'variation', 'status' => 'publish', 'parent_id' => 7, 'parent_status' => 'publish', 'stock_status' => 'outofstock' ), $info );
		$this->assertSame( 7, GiftProduct::resolve( 9, $info )['product_id'] );
	}

	public function test_old_codes_with_plain_product_id_keep_working(): void {
		$old = CodeRules::normalize( '{"product_id":5}' );
		$this->assertSame( 0, $old['variation_id'] );
		$this->assertSame( 5, GiftProduct::targetId( $old ) );
		$new = CodeRules::normalize( array( 'product_id' => 7, 'variation_id' => 9 ) );
		$this->assertSame( 9, GiftProduct::targetId( $new ) );
		$this->assertSame( 7, $new['product_id'] );
		$this->assertSame( 0, GiftProduct::targetId( array() ) );
	}

	/* ---- scope pickers ---- */

	public function test_scope_ints_and_ids(): void {
		$this->assertSame( array( 3, 5 ), CodeScopeInput::ints( array( '3', '5', '3', 'x', '0', '-1' ) ) );
		$this->assertSame( array( 1, 2, 3 ), CodeScopeInput::ints( '1, 2;3 x' ) );
		$this->assertSame( array( 4, 9 ), CodeScopeInput::ids( 'products', array( 'ids_products' => array( '4' ), 'ids' => '9, 4' ) ) );
		$this->assertSame( array( 6 ), CodeScopeInput::ids( 'categories', array( 'ids_categories' => array( '6' ), 'ids_products' => array( '1' ) ) ) );
		$this->assertSame( array(), CodeScopeInput::ids( 'all', array( 'ids_products' => array( '1' ), 'ids' => '5' ) ) );
	}

	public function test_scope_groups_new_and_legacy(): void {
		$raw = array(
			'group_name'     => array( 0 => 'vip', 1 => '', 2 => 'empty', 3 => 'vip' ),
			'group_products' => array( 0 => array( '12', '15' ), 1 => array( '1' ), 2 => array(), 3 => array( '20', '12' ) ),
		);
		// Groups are now canonical scopes; the older blocks still merge a repeated name, as they did.
		$g = static function ( array $products ): array {
			return array( 'categories' => array(), 'products' => $products, 'variations' => array(), 'groups' => array() );
		};
		$this->assertSame( array( 'vip' => $g( array( 12, 15, 20 ) ) ), CodeScopeInput::groups( $raw ) );
		$this->assertSame( array( 'vip' ), CodeScopeInput::ids( 'groups', $raw ) );
		// Legacy textarea and names list (older form / scripted posts) still convert to the same structure.
		$legacy = array( 'groups' => "vip: 12, 15\nsale: 3", 'ids' => 'vip, sale' );
		$this->assertSame( array( 'vip' => $g( array( 12, 15 ) ), 'sale' => $g( array( 3 ) ) ), CodeScopeInput::groups( $legacy ) );
		$this->assertSame( array( 'vip', 'sale' ), CodeScopeInput::ids( 'groups', $legacy ) );
		$rules = CodeRules::normalize( array( 'apply_to' => 'groups', 'ids' => CodeScopeInput::ids( 'groups', $raw ), 'groups' => CodeScopeInput::groups( $raw ) ) );
		$this->assertSame( array(), CodeRules::validate( 'cart_discount', $rules ) );
	}

	public function test_balance_scope_from_select_only_and_legacy_text_fallback(): void {
		$base   = array( 'user' => 'bob', 'op' => 'add', 'currency' => 'usd', 'amount' => '5', 'reason' => 'x', 'expiry_mode' => 'open', 'token' => 'abcdef123456' );
		$lookup = static function ( $t ) {
			return 'bob' === $t ? 7 : null;
		};
		// New form: only the selects are posted (no text field).
		$r = AdjustForm::parse( $base + array( 'scope_products' => array( '8', '12' ), 'scope_categories' => array( '3' ) ), '2026-01-01 00:00:00', 'UTC', $lookup );
		$this->assertSame( array(), $r['errors'] );
		$this->assertSame( array( 'products' => array( 8, 12 ), 'categories' => array( 3 ) ), $r['data']['scope'] );
		// Older posts with the text field still work and merge.
		$r = AdjustForm::parse( $base + array( 'scope_products' => array( '8' ), 'scope_product_ids' => '9, 10' ), '2026-01-01 00:00:00', 'UTC', $lookup );
		$this->assertSame( array( 8, 9, 10 ), $r['data']['scope']['products'] );
	}

	public function test_unnamed_group_is_refused_and_long_names_stay_utf8(): void {
		$this->assertTrue( CodeScopeInput::hasUnnamedGroup( array( 'group_name' => array( 'vip', ' ' ), 'group_products' => array( array( '1' ), array( '2' ) ) ) ) );
		$this->assertFalse( CodeScopeInput::hasUnnamedGroup( array( 'group_name' => array( 'vip', '' ), 'group_products' => array( array( '1' ), array() ) ) ) );
		$long = str_repeat( 'مجموعة', 20 );
		$g    = CodeScopeInput::groups( array( 'group_name' => array( $long ), 'group_products' => array( array( '4' ) ) ) );
		$name = (string) array_keys( $g )[0];
		$this->assertSame( 1, preg_match( '//u', $name ) );
		$this->assertSame( 60, mb_strlen( $name, 'UTF-8' ) );
		$legacy = CodeRules::parseGroups( $long . ': 4' );
		$this->assertSame( 1, preg_match( '//u', (string) array_keys( $legacy )[0] ) );
	}

	public function test_balance_scope_ids_must_be_plain_integers(): void {
		$base   = array( 'user' => 'bob', 'op' => 'deduct', 'currency' => 'usd', 'amount' => '5', 'reason' => 'x', 'expiry_mode' => 'open', 'token' => 'abcdef123456' );
		$lookup = static function ( $t ) {
			return 'bob' === $t ? 7 : null;
		};
		$r = AdjustForm::parse( $base + array( 'scope_product_ids' => '12abc, 1e3' ), '2026-01-01 00:00:00', 'UTC', $lookup );
		$this->assertArrayHasKey( 'scope', $r['errors'] );
		$r = AdjustForm::parse( $base + array( 'scope_products' => array( '8', '9x' ) ), '2026-01-01 00:00:00', 'UTC', $lookup );
		$this->assertSame( array( 'products' => array( 8 ), 'categories' => array() ), $r['data']['scope'] );
	}
}
