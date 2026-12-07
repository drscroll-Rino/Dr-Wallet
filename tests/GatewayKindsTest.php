<?php
namespace DrWallet\Tests;

use DrWallet\GatewayKinds;
use DrWallet\SettingsValidator;
use DrWallet\TopupPolicy;
use PHPUnit\Framework\TestCase;

/** Automatic payment-gateway classification (pure part). */
class GatewayKindsTest extends TestCase {

	private function kind( string $id, array $chain = array(), array $titles = array() ): array {
		return GatewayKinds::detect( $id, $chain, $titles );
	}

	public function test_core_gateways_are_sure() {
		$this->assertSame( array( 'kind' => 'cash', 'sure' => true ), $this->kind( 'cod', array( 'WC_Gateway_COD' ) ) );
		$this->assertSame( array( 'kind' => 'manual', 'sure' => true ), $this->kind( 'bacs', array( 'WC_Gateway_BACS' ) ) );
		$this->assertSame( array( 'kind' => 'manual', 'sure' => true ), $this->kind( 'cheque', array( 'WC_Gateway_Cheque' ) ) );
	}

	public function test_subclass_of_core_inherits_kind() {
		// A third-party "COD with fee" plugin extending the core class, under its own id and a neutral title.
		$this->assertSame( array( 'kind' => 'cash', 'sure' => true ), $this->kind( 'acme_pay', array( 'Acme\\Gateway', '\\WC_Gateway_COD', 'WC_Payment_Gateway' ), array( 'Acme' ) ) );
		$this->assertSame( array( 'kind' => 'manual', 'sure' => true ), $this->kind( 'x', array( 'X', 'WC_Gateway_BACS' ) ) );
	}

	public function test_core_id_without_core_class() {
		$this->assertSame( array( 'kind' => 'cash', 'sure' => true ), $this->kind( 'COD', array( 'Custom_Cod' ) ) );
	}

	public function test_guesses_from_words_are_not_sure() {
		$this->assertSame( array( 'kind' => 'cash', 'sure' => false ), $this->kind( 'cash_collect', array( 'X' ) ) );
		$this->assertSame( array( 'kind' => 'cash', 'sure' => false ), $this->kind( 'x1', array( 'X' ), array( 'Pay upon delivery' ) ) );
		$this->assertSame( array( 'kind' => 'cash', 'sure' => false ), $this->kind( 'x2', array( 'X' ), array( 'الدفع عند الاستلام' ) ) );
		$this->assertSame( array( 'kind' => 'cash', 'sure' => false ), $this->kind( 'x3', array( 'X' ), array( 'Pay at store' ) ) );
		$this->assertSame( array( 'kind' => 'manual', 'sure' => false ), $this->kind( 'instapay', array( 'X' ) ) );
		$this->assertSame( array( 'kind' => 'manual', 'sure' => false ), $this->kind( 'x4', array( 'X' ), array( 'تحويل بنكي' ) ) );
		$this->assertSame( array( 'kind' => 'online', 'sure' => false ), $this->kind( 'paymob', array( 'Paymob_Gateway' ), array( 'Paymob', 'Credit card' ) ) );
		$this->assertSame( array( 'kind' => 'online', 'sure' => false ), $this->kind( 'stripe', array( 'WC_Stripe' ), array( 'Stripe Checkout' ) ) );
	}

	public function test_more_cash_spellings() {
		foreach ( array(
			array( 'invoice', array() ),
			array( 'purchase_order', array() ),
			array( 'cashondelivery', array() ),
			array( 'x', array( 'C.O.D.' ) ),
			array( 'x', array( 'Pay on arrival' ) ),
			array( 'x', array( 'Paiement à la livraison' ) ),
			array( 'x', array( 'الدفع عند التوصيل' ) ),
			array( 'x', array( 'الدفع عند الباب' ) ),
			array( 'x', array( 'الدفع عند الإستلام' ) ),
			array( 'x', array( 'الدفع عند الأستلام' ) ),
			array( 'x', array( 'دفع عند استلام الطلب' ) ),
		) as $c ) {
			$this->assertSame( 'cash', $this->kind( $c[0], array( 'X' ), $c[1] )['kind'], $c[0] . ' ' . implode( ' ', $c[1] ) );
		}
	}

	public function test_cash_wins_over_manual_and_words_are_whole() {
		// Both meanings: the safer one (cash) wins.
		$this->assertSame( 'cash', $this->kind( 'bank_cash', array( 'X' ) )['kind'] );
		// "cod" inside another word is not cash on delivery; "checkout" is not "check".
		$this->assertSame( 'online', $this->kind( 'qrcode_pay', array( 'X' ), array( 'Checkout' ) )['kind'] );
	}

	public function test_resolve_admin_choice_wins_and_counts_as_confirmed() {
		$detected = array(
			'cod'       => array( 'kind' => 'cash', 'sure' => true ),
			'paymob'    => array( 'kind' => 'online', 'sure' => false ),
			'instapay'  => array( 'kind' => 'manual', 'sure' => false ),
			'dr_wallet' => array( 'kind' => 'online', 'sure' => true ),
			'weird'     => array( 'kind' => 'nonsense', 'sure' => true ),
		);
		$k = GatewayKinds::resolve( $detected, array( 'paymob' => 'online', 'gone' => 'manual', 'bad' => 'x' ) );
		$this->assertSame( array( 'kind' => 'online', 'confirmed' => true ), $k['paymob'] );
		$this->assertSame( array( 'kind' => 'manual', 'confirmed' => false ), $k['instapay'] );
		$this->assertSame( array( 'kind' => 'manual', 'confirmed' => true ), $k['gone'] ); // Uninstalled, still known.
		$this->assertSame( array( 'kind' => 'cash', 'confirmed' => false ), $k['weird'] ); // Unknown kind -> safest.
		$this->assertArrayNotHasKey( 'dr_wallet', $k );
		$this->assertArrayNotHasKey( 'bad', $k );
	}

	public function test_unconfirmed_guesses_never_credit_or_gift() {
		$l = GatewayKinds::lists(
			array(
				'cod'      => array( 'kind' => 'cash', 'confirmed' => true ),
				'bacs'     => array( 'kind' => 'manual', 'confirmed' => true ),
				'instapay' => array( 'kind' => 'manual', 'confirmed' => false ),
				'paymob'   => array( 'kind' => 'online', 'confirmed' => false ),
				'stripe'   => array( 'kind' => 'online', 'confirmed' => true ),
			)
		);
		$this->assertSame( array( 'stripe' ), $l['online'] ); // Only confirmed online gateways join top-up automatically.
		$this->assertSame( array( 'cod', 'bacs', 'instapay' ), $l['offline'] );
		$this->assertSame( array( 'bacs' ), $l['processing'] ); // A guessed "manual" is not credited at Processing.
		$this->assertSame( array( 'cod', 'instapay', 'paymob' ), $l['unpaid'] ); // Guesses block gifts until confirmed.
		$this->assertFalse( TopupPolicy::creditsAt( 'instapay', 'processing', $l['processing'] ) );
		$this->assertTrue( TopupPolicy::creditsAt( 'bacs', 'processing', $l['processing'] ) );
	}

	public function test_topup_allowed() {
		$this->assertSame( array( 'bacs' ), GatewayKinds::topupAllowed( array( 'bacs' ), array( 'stripe' ), false ) );
		$this->assertSame( array( 'bacs', 'stripe', 'paymob' ), GatewayKinds::topupAllowed( array( 'bacs', 'stripe' ), array( 'stripe', 'paymob', 'dr_wallet', '' ), true ) );
	}

	public function test_clean_overrides() {
		$r = GatewayKinds::cleanOverrides( array( 'paymob' => 'online', 'bacs' => 'auto', 'x' => '' ) );
		$this->assertSame( array( 'paymob' => 'online' ), $r['values'] );
		$this->assertSame( array(), $r['bad'] );
		$r = GatewayKinds::cleanOverrides( array( 'ok' => 'cash', 'bad id' => 'online', 'dr_wallet' => 'cash', 'y' => 'free', 'z' => array( 'online' ) ) );
		$this->assertSame( array( 'ok' => 'cash' ), $r['values'] );
		$this->assertSame( array( 'bad id', 'dr_wallet', 'y', 'z' ), $r['bad'] );
		$this->assertSame( array( 'values' => array(), 'bad' => array() ), GatewayKinds::cleanOverrides( 'nope' ) );
		// An odd id left on "automatic" never blocks a save; real ids with dots / colons are accepted.
		$r = GatewayKinds::cleanOverrides( array( 'pay u' => 'auto', str_repeat( 'x', 200 ) => '', 'pay.u' => 'online', 'ns:cod' => 'cash' ) );
		$this->assertSame( array( 'pay.u' => 'online', 'ns:cod' => 'cash' ), $r['values'] );
		$this->assertSame( array(), $r['bad'] );
	}

	public function test_settings_save_only_with_the_card_and_refuses_bad_input() {
		$lookup = function () {
			return null;
		};
		$base = array( 'topup_max' => '5000', 'topup_min' => '2', 'rate_source' => 'manual', 'usd_egp_rate' => '48' );
		$r    = SettingsValidator::validate( $base, $lookup );
		$this->assertArrayNotHasKey( 'dr_wallet_gateway_kinds', $r['values'] ); // Other forms never reset the choices.
		$r = SettingsValidator::validate( $base + array( 'gateway_kinds_form' => '1', 'gateway_kinds' => array( 'paymob' => 'online', 'cod' => 'auto' ) ), $lookup );
		$this->assertSame( array( 'paymob' => 'online' ), $r['values']['dr_wallet_gateway_kinds'] );
		$r = SettingsValidator::validate( $base + array( 'gateway_kinds_form' => '1', 'gateway_kinds' => array( 'paymob' => 'free' ) ), $lookup );
		$this->assertArrayHasKey( 'gateway_kinds', $r['errors'] );
		$this->assertArrayNotHasKey( 'dr_wallet_gateway_kinds', $r['values'] );
	}
}
