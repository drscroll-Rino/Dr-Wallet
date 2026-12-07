<?php
namespace DrWallet\Tests;

use DrWallet\SettingsTransfer;
use DrWallet\SettingsValidator;
use PHPUnit\Framework\TestCase;

/** Settings export / import (pure part). */
class SettingsTransferTest extends TestCase {

	private function form(): array {
		return array(
			'topup_mode'         => 'all',
			'topup_users'        => 'alice, bob',
			'withdraw_users'     => '7',
			'topup_max'          => '5000',
			'topup_min'          => '2',
			'rate_source'        => 'manual',
			'usd_egp_rate'       => '48',
			'features'           => array( 'topup' => '1', 'cashback' => '0' ),
			'topup_gateways'     => array( 'paymob', 'bacs' ),
			'gateway_kinds'      => array( 'paymob' => 'online' ),
			'gateway_kinds_form' => '1',
			'act_form'           => '1',
		);
	}

	public function test_pack_never_carries_customer_lists() {
		$doc = SettingsTransfer::pack( $this->form(), '0.1.0', '2026-12-07T00:00:00+00:00' );
		$this->assertSame( 'dr-wallet-settings', $doc['format'] );
		$this->assertSame( 1, $doc['version'] );
		$this->assertArrayNotHasKey( 'topup_users', $doc['settings'] );
		$this->assertArrayNotHasKey( 'withdraw_users', $doc['settings'] );
		$this->assertSame( array( 'paymob', 'bacs' ), $doc['settings']['topup_gateways'] );
		$this->assertSame( array( 'paymob' => 'online' ), $doc['settings']['gateway_kinds'] );
	}

	public function test_round_trip() {
		$json = json_encode( SettingsTransfer::pack( $this->form(), '0.1.0', 'now' ) );
		$back = SettingsTransfer::unpack( $json );
		$this->assertSame( '', $back['error'] );
		$this->assertSame( '48', $back['settings']['usd_egp_rate'] );
		$this->assertSame( array( 'topup' => '1', 'cashback' => '0' ), $back['settings']['features'] );
	}

	public function test_unpack_refuses_what_is_not_a_settings_file() {
		$this->assertSame( 'not_json', SettingsTransfer::unpack( 'hello' )['error'] );
		$this->assertSame( 'wrong_format', SettingsTransfer::unpack( '{"format":"other","version":1,"settings":{"a":"1"}}' )['error'] );
		$this->assertSame( 'wrong_format', SettingsTransfer::unpack( '{"format":"dr-wallet-settings","settings":{"a":"1"}}' )['error'] );
		$this->assertSame( 'wrong_format', SettingsTransfer::unpack( '{"format":"dr-wallet-settings","version":"1","settings":{"a":"1"}}' )['error'] );
		$this->assertSame( 'newer_version', SettingsTransfer::unpack( '{"format":"dr-wallet-settings","version":2,"settings":{"a":"1"}}' )['error'] );
		$this->assertSame( 'empty', SettingsTransfer::unpack( '{"format":"dr-wallet-settings","version":1,"settings":{"topup_users":"x"}}' )['error'] );
		$this->assertSame( 'too_large', SettingsTransfer::unpack( str_repeat( ' ', SettingsTransfer::MAX_BYTES + 1 ) )['error'] );
		// A BOM from a text editor is fine.
		$this->assertSame( '', SettingsTransfer::unpack( "\xEF\xBB\xBF" . '{"format":"dr-wallet-settings","version":1,"settings":{"topup_max":"9"}}' )['error'] );
	}

	public function test_clean_drops_bad_names_and_shapes() {
		$c = SettingsTransfer::clean(
			array(
				'Topup_Max'      => '1',            // Upper case: not a form field.
				'x-y'            => '1',
				'topup_max'      => 9000,           // Scalars become strings.
				'cashback_value' => array( '1' ),   // Not a list field: dropped.
				'features'       => 'yes',          // A list field that is not a list: dropped.
				'rule_types'     => array( 'cashback' => true, 'bad key!' => '1', 'deep' => array( '1' ) ),
				'withdraw_users' => '1,2',
				'flag'           => false,
			)
		);
		$this->assertSame( array( 'topup_max' => '9000', 'rule_types' => array( 'cashback' => '1' ), 'flag' => '0' ), $c );
	}

	public function test_merge_keeps_this_sites_customer_lists_and_missing_fields() {
		$current = array( 'topup_users' => 'carol', 'topup_max' => '100', 'topup_min' => '1', 'features' => array( 'topup' => '0' ) );
		$merged  = SettingsTransfer::merge( $current, array( 'topup_max' => '5000', 'topup_users' => 'mallory', 'features' => array( 'topup' => '1' ) ) );
		$this->assertSame( 'carol', $merged['topup_users'] );
		$this->assertSame( '5000', $merged['topup_max'] );
		$this->assertSame( '1', $merged['topup_min'] );
		$this->assertSame( array( 'topup' => '1' ), $merged['features'] );
	}

	public function test_switch_maps_merge_key_by_key() {
		// A file from an older version does not know `gift_pay_later`: this site's value stays.
		$current = array( 'features' => array( 'topup' => '0', 'gift_pay_later' => '1', 'codes' => '1' ) );
		$merged  = SettingsTransfer::merge( $current, array( 'features' => array( 'topup' => '1', 'codes' => '0' ) ) );
		$this->assertSame( array( 'topup' => '1', 'codes' => '0', 'gift_pay_later' => '1' ), $merged['features'] );
		// A plain list is replaced as a whole.
		$merged = SettingsTransfer::merge( array( 'topup_gateways' => array( 'bacs', 'cod' ) ), array( 'topup_gateways' => array( 'paymob' ) ) );
		$this->assertSame( array( 'paymob' ), $merged['topup_gateways'] );
	}

	public function test_unknown_gateways_are_dropped_not_fatal() {
		$r = SettingsTransfer::dropUnknownGateways( array( 'topup_gateways' => array( 'paymob', 'stripe', 'bacs' ) ), array( 'bacs', 'paymob' ) );
		$this->assertSame( array( 'paymob', 'bacs' ), $r['form']['topup_gateways'] );
		$this->assertSame( array( 'stripe' ), $r['dropped'] );
	}

	public function test_imported_form_goes_through_the_same_validator() {
		$lookup = function () {
			return null;
		};
		$doc = SettingsTransfer::unpack( json_encode( array( 'format' => 'dr-wallet-settings', 'version' => 1, 'settings' => array( 'topup_max' => '-5', 'topup_min' => '2', 'rate_source' => 'manual', 'usd_egp_rate' => '48' ) ) ) );
		$res = SettingsValidator::validate( SettingsTransfer::merge( array(), $doc['settings'] ), $lookup );
		$this->assertArrayHasKey( 'topup_max', $res['errors'] ); // Refused exactly like the form would refuse it.
	}
}
