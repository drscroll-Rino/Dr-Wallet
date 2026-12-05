<?php
namespace DrWallet\Tests;

use DrWallet\FeatureGate;
use DrWallet\Features;
use DrWallet\SettingsValidator;
use PHPUnit\Framework\TestCase;

class FeatureGateTest extends TestCase {

	private function f( array $over = array() ): array {
		return $over + Features::defaults();
	}

	public function test_codes_master_and_types() {
		$this->assertTrue( FeatureGate::codesAllowed( $this->f() ) );
		foreach ( array( 'wallet_credit', 'cart_discount', 'gift_card_game' ) as $t ) {
			$this->assertTrue( FeatureGate::codesAllowed( $this->f(), $t ) );
			$this->assertFalse( FeatureGate::codesAllowed( $this->f( array( 'codes' => false ) ), $t ) );
		}
		$this->assertFalse( FeatureGate::codesAllowed( $this->f( array( 'codes' => false ) ) ) );
		$this->assertFalse( FeatureGate::codesAllowed( $this->f(), 'bogus' ) );
	}

	public function test_codes_one_type_off_only_that_type() {
		$f = $this->f( array( 'codes_gift_cards' => false ) );
		$this->assertFalse( FeatureGate::codesAllowed( $f, 'gift_card_game' ) );
		$this->assertTrue( FeatureGate::codesAllowed( $f, 'wallet_credit' ) );
		$this->assertTrue( FeatureGate::codesAllowed( $f, 'cart_discount' ) );
		$f = $this->f( array( 'codes_wallet_credit' => false ) );
		$this->assertFalse( FeatureGate::codesAllowed( $f, 'wallet_credit' ) );
		$this->assertTrue( FeatureGate::codesAllowed( $f, 'cart_discount' ) );
		$f = $this->f( array( 'codes_cart_discount' => false ) );
		$this->assertFalse( FeatureGate::codesAllowed( $f, 'cart_discount' ) );
		$this->assertTrue( FeatureGate::codesAllowed( $f, 'gift_card_game' ) );
	}

	public function test_partial_payment() {
		$this->assertTrue( FeatureGate::partialPaymentAllowed( $this->f() ) );
		$this->assertFalse( FeatureGate::partialPaymentAllowed( $this->f( array( 'partial_payment' => false ) ) ) );
		$this->assertFalse( FeatureGate::partialPaymentAllowed( $this->f( array( 'wallet_payment' => false ) ) ) );
		$this->assertFalse( FeatureGate::partialPaymentAllowed( array() ) );
	}

	public function test_topup_charge_and_coupons() {
		$this->assertFalse( FeatureGate::topupGatewayChargeAllowed( $this->f() ) );
		$this->assertTrue( FeatureGate::topupGatewayChargeAllowed( $this->f( array( 'topup_gateway_charge' => true ) ) ) );
		$this->assertFalse( FeatureGate::topupCouponsAllowed( $this->f() ) );
		$this->assertTrue( FeatureGate::topupCouponsAllowed( $this->f( array( 'topup_coupons' => true ) ) ) );
	}

	public function test_sell_content() {
		$this->assertTrue( FeatureGate::sellContentAllowed( $this->f(), true ) );
		$this->assertFalse( FeatureGate::sellContentAllowed( $this->f(), false ) );
		$this->assertFalse( FeatureGate::sellContentAllowed( $this->f( array( 'sell_content' => false ) ), true ) );
		$this->assertFalse( FeatureGate::sellContentAllowed( $this->f( array( 'actions' => false ) ), true ) );
	}

	public function test_referrals() {
		$this->assertTrue( FeatureGate::referralsAllowed( $this->f(), true ) );
		$this->assertFalse( FeatureGate::referralsAllowed( $this->f(), false ) );
		$this->assertFalse( FeatureGate::referralsAllowed( $this->f( array( 'actions' => false ) ), true ) );
	}

	/* ---- validator ---- */

	private function validate( array $in ): array {
		return SettingsValidator::validate( $in + array( 'rate_source' => 'fox' ), static function () {
			return null;
		} );
	}

	public function test_validator_accepts_0_and_1_for_every_new_key() {
		$keys = array( 'codes', 'codes_gift_cards', 'codes_wallet_credit', 'codes_cart_discount', 'partial_payment', 'topup_gateway_charge', 'topup_coupons', 'sell_content' );
		foreach ( $keys as $k ) {
			foreach ( array( '1' => true, '0' => false ) as $val => $expect ) {
				$r = $this->validate( array( 'features' => array( $k => $val ) ) );
				$this->assertArrayNotHasKey( 'features_' . $k, $r['errors'], $k );
				$this->assertSame( $expect, $r['values']['dr_wallet_features'][ $k ], $k );
			}
		}
	}

	public function test_validator_rejects_junk_for_every_new_key() {
		$keys = array( 'codes', 'codes_gift_cards', 'codes_wallet_credit', 'codes_cart_discount', 'partial_payment', 'topup_gateway_charge', 'topup_coupons', 'sell_content' );
		foreach ( $keys as $k ) {
			foreach ( array( 'yes', '2', 'on', array( '1' ) ) as $junk ) {
				$r = $this->validate( array( 'features' => array( $k => $junk ) ) );
				$this->assertArrayHasKey( 'features_' . $k, $r['errors'], $k );
			}
		}
	}

	public function test_bad_field_means_errors_so_nothing_is_saved() {
		$r = $this->validate( array( 'features' => array( 'codes' => '1', 'sell_content' => 'maybe' ) ) );
		$this->assertNotEmpty( $r['errors'] ); // Admin::handle_settings saves only when errors is empty.
	}

	public function test_topup_switches_mirror_legacy_options() {
		$r = $this->validate( array( 'features' => array( 'topup_coupons' => '1' ) ) );
		$this->assertSame( 1, $r['values']['dr_wallet_topup_allow_coupons'] );
		$this->assertSame( 0, $r['values']['dr_wallet_topup_gateway_charge'] );
	}

	public function test_rule_types_validated_only_when_form_present() {
		$this->assertArrayNotHasKey( 'dr_wallet_rule_types', $this->validate( array() )['values'] );
		$r = $this->validate( array( 'rule_types_form' => '1', 'rule_types' => array( 'bogo' => '1', 'bundle' => '0' ) ) );
		$this->assertSame( array(), $r['errors'] );
		$this->assertTrue( $r['values']['dr_wallet_rule_types']['bogo'] );
		$this->assertFalse( $r['values']['dr_wallet_rule_types']['bundle'] );
		$this->assertFalse( $r['values']['dr_wallet_rule_types']['discount'] );
		$bad = $this->validate( array( 'rule_types_form' => '1', 'rule_types' => array( 'bogo' => 'x' ) ) );
		$this->assertArrayHasKey( 'rule_types_bogo', $bad['errors'] );
	}

	public function test_legacy_topup_fields_cannot_override_the_features_panel() {
		$r = $this->validate( array( 'rule_types_form' => '1', 'topup_allow_coupons' => '1', 'topup_gateway_charge' => '1' ) );
		$this->assertFalse( $r['values']['dr_wallet_features']['topup_coupons'] );
		$this->assertFalse( $r['values']['dr_wallet_features']['topup_gateway_charge'] );
		$this->assertSame( 0, $r['values']['dr_wallet_topup_allow_coupons'] );
		$this->assertSame( 0, $r['values']['dr_wallet_topup_gateway_charge'] );
	}

	public function test_action_switches_reject_junk() {
		foreach ( array( 'act_signup', 'act_review', 'act_visit', 'act_referral', 'act_sell' ) as $k ) {
			$this->assertArrayHasKey( $k, $this->validate( array( $k => 'yes' ) )['errors'], $k );
			$this->assertArrayNotHasKey( $k, $this->validate( array( $k => '0' ) )['errors'], $k );
		}
	}
}
