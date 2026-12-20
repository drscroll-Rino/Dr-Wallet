<?php
namespace DrWallet\Tests;

use DrWallet\Features;
use PHPUnit\Framework\TestCase;

class FeaturesTest extends TestCase {

	public function test_defaults_and_overrides() {
		$this->assertFalse( Features::resolve( array(), 'topup' ) );
		$this->assertTrue( Features::resolve( array(), 'wallet_payment' ) );
		$this->assertFalse( Features::resolve( '', 'cashback' ) );
		$this->assertTrue( Features::resolve( array( 'topup' => '1' ), 'topup' ) );
		$this->assertFalse( Features::resolve( array( 'wallet_payment' => 'false' ), 'wallet_payment' ) );
		$this->assertFalse( Features::resolve( array( 'bogus' => true ), 'bogus' ) );
		$this->assertFalse( Features::resolve( array(), 'api' ) ); // The application API is opt-in.
		$this->assertTrue( Features::resolve( array( 'api' => '1' ), 'api' ) );
		foreach ( array( 'topup', 'wallet_payment', 'cashback', 'refunds', 'transfers', 'withdrawals', 'expiry', 'expiry_notice' ) as $k ) {
			$this->assertArrayHasKey( $k, Features::defaults() );
		}
	}

	public function test_existing_defaults_unchanged() {
		$this->assertSame(
			array( 'topup' => false, 'wallet_payment' => true, 'cashback' => false, 'refunds' => true, 'transfers' => false, 'withdrawals' => false, 'expiry' => true, 'expiry_notice' => true, 'discount_rules' => true, 'actions' => true, 'api' => false ),
			array_intersect_key( Features::defaults(), array_flip( array( 'topup', 'wallet_payment', 'cashback', 'refunds', 'transfers', 'withdrawals', 'expiry', 'expiry_notice', 'discount_rules', 'actions', 'api' ) ) )
		);
	}

	public function test_new_keys_defaults() {
		$on  = array( 'codes', 'codes_gift_cards', 'codes_wallet_credit', 'codes_cart_discount', 'partial_payment', 'sell_content' );
		$off = array( 'topup_gateway_charge', 'topup_coupons', 'gateway_autodetect', 'topup_gateways_auto', 'gift_pay_later', 'settings_transfer', 'custom_currencies', 'gift_email_only', 'no_refund_consent', 'platform_cashback', 'cashback_purchase_only', 'wallets_filters', 'gift_order_upfront', 'order_gift', 'codes_customers', 'connector', 'cashback_rules', 'code_cashback', 'code_period_limit', 'code_used_notice', 'code_guard', 'bonus_games' );
		foreach ( $on as $k ) {
			$this->assertTrue( Features::resolve( array(), $k ), $k );
		}
		foreach ( $off as $k ) {
			$this->assertFalse( Features::resolve( array(), $k ), $k );
		}
		$this->assertCount( 43, Features::defaults() );
		$this->assertArrayNotHasKey( 'wallets_tab', Features::defaults() );
		$this->assertArrayNotHasKey( 'migration_tools', Features::defaults() );
	}

	public function test_wallet_page_and_design_are_on_by_default() {
		$this->assertTrue( Features::defaults()['wallet_page'] );
		$this->assertTrue( Features::defaults()['account_design'] );
		$this->assertTrue( Features::defaults()['admin_lang_switch'], 'Arabic / English links: on by default (owner\'s choice)' );
		$this->assertTrue( Features::resolve( array( 'topup' => false ), 'wallet_page' ) ); // An older stored option without the key.
		$this->assertFalse( Features::resolve( array( 'wallet_page' => false ), 'wallet_page' ) ); // Turned off by the shop.
	}
}
