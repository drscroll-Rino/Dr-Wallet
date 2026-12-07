<?php
namespace DrWallet\Tests;

use DrWallet\ActionCredits;
use DrWallet\Actions;
use DrWallet\ActionSettings;
use DrWallet\Admin\WalletRows;
use DrWallet\FeatureDisabled;
use DrWallet\Features;
use DrWallet\InsufficientBalance;
use DrWallet\Money;
use DrWallet\Referrals;
use DrWallet\SellContent;
use DrWallet\SettingsValidator;
use DrWallet\TopupFees;
use DrWallet\TopupPolicy;
use DrWallet\Tests\Support\Factory;
use DrWallet\Tests\Support\MemoryUnlockStore;
use PHPUnit\Framework\TestCase;

/** Parity with the live legacy wallet site: top-up settings, wallet actions, sell content, wallets list. */
class ParityTest extends TestCase {

	private function lookup(): callable {
		return function ( $t ) {
			return 'bob' === $t ? 7 : null;
		};
	}

	/* ---------------- gateway charge ---------------- */

	/** @dataProvider fees */
	public function test_fee( $amount, $pct, $fixed, string $expected ) {
		$this->assertSame( $expected, TopupFees::compute( $amount, $pct, $fixed )->toDecimalString( 2 ) );
	}

	public function fees(): array {
		return array(
			'percent only'          => array( '100', '2.5', '0', '2.50' ),
			'fixed only'            => array( '100', '0', '3', '3.00' ),
			'both'                  => array( '100', '2.9', '0.30', '3.20' ),
			'zero'                  => array( '100', '0', '0', '0.00' ),
			'half up percent'       => array( '10.10', '0.5', '0', '0.05' ),   // 0.0505 -> 0.05.
			'half up percent up'    => array( '10.30', '0.5', '0', '0.05' ),   // 0.0515 -> 0.05 (2 dp).
			'exact half up'         => array( '0.10', '5', '0', '0.01' ),      // 0.005 -> 0.01.
			'below half'            => array( '0.09', '5', '0', '0.00' ),      // 0.0045 -> 0.00.
			'fixed rounds half up'  => array( '50', '0', '0.005', '0.01' ),
			'fixed 3 decimals down' => array( '50', '0', '1.004', '1.00' ),
			'zero amount'           => array( '0', '5', '1', '0.00' ),
			'garbage'               => array( 'abc', '5', '1', '0.00' ),
			'percent capped at 100' => array( '10', '250', '0', '10.00' ),
		);
	}

	public function test_fee_has_two_decimals() {
		$this->assertSame( '3.20', TopupFees::compute( '100', '2.9', '0.3' )->toDecimalString( 2 ) );
		$this->assertTrue( TopupFees::compute( '33.33', '3', '0' )->equals( Money::from( '1.00' ) ) ); // 0.9999 -> 1.00.
	}

	/* ---------------- top-up policy ---------------- */

	public function test_amount_min_max() {
		$this->assertSame( '', TopupPolicy::amount( '1', '1', '100000' )['error'] );
		$this->assertSame( 'too_small', TopupPolicy::amount( '0.99', '1', '100000' )['error'] );
		$this->assertSame( '', TopupPolicy::amount( '100000', '1', '100000' )['error'] );
		$this->assertSame( 'too_large', TopupPolicy::amount( '100000.01', '1', '100000' )['error'] );
		$this->assertSame( 'invalid', TopupPolicy::amount( '5.005', '1', '100' )['error'] );
		$this->assertSame( 'invalid', TopupPolicy::amount( '0', '0', '100' )['error'] );
		$this->assertSame( 'too_large', TopupPolicy::amount( '5', '1', 'junk' )['error'] ); // Unreadable limit fails closed.
		$this->assertSame( 'too_small', TopupPolicy::amount( '5', 'junk', '100' )['error'] );
		$this->assertNull( TopupPolicy::amount( '0.5', '1', '100' )['amount'] );
		$this->assertSame( '250.5', TopupPolicy::amount( '250.50', '1', '1000' )['amount']->toPlainString() );
	}

	public function test_topup_validate_amount_keeps_old_signature() {
		$this->assertSame( '', \DrWallet\Topup::validateAmount( '5', '10' )['error'] );
		$this->assertSame( 'too_small', \DrWallet\Topup::validateAmount( '5', '10', '6' )['error'] );
	}

	public function test_gateway_allow_list() {
		$avail = array( 'bacs', 'stripe', 'dr_wallet', 'cod' );
		$this->assertSame( array(), TopupPolicy::gateways( $avail, array() ) ); // Empty = none allowed.
		$this->assertSame( array( 'stripe', 'cod' ), TopupPolicy::gateways( $avail, array( 'cod', 'stripe' ) ) );
		$this->assertSame( array(), TopupPolicy::gateways( $avail, array( 'paypal' ) ) );
		$this->assertSame( array( 'stripe' ), TopupPolicy::gateways( $avail, array( 'stripe', 'dr_wallet' ) ) ); // The wallet never pays a top-up.
	}

	public function test_offline_warning() {
		$this->assertSame( array(), TopupPolicy::offlineSelected( array( 'stripe' ) ) );
		$this->assertSame( array( 'bacs', 'cod' ), TopupPolicy::offlineSelected( array( 'bacs', 'stripe', 'cod' ) ) );
	}

	public function test_coupons_on_topup() {
		$this->assertSame( 'refuse', TopupPolicy::coupon( false ) );
		$this->assertSame( 'ok', TopupPolicy::coupon( true ) );
		// On: the discount does not reduce the credit.
		$entered = Money::from( '100' );
		$this->assertSame( '100.00', TopupPolicy::creditAmount( $entered, Money::from( '80' ) )->toDecimalString( 2 ) );
		$this->assertSame( '100.00', TopupPolicy::creditAmount( $entered, Money::from( '100' ) )->toDecimalString( 2 ) );
	}

	public function test_total_check() {
		$amount = Money::from( '100' );
		$fee    = Money::from( '3.2' );
		$this->assertSame( 'ok', TopupPolicy::totalCheck( $amount, $fee, Money::from( '103.2' ), false ) );
		$this->assertSame( 'mismatch', TopupPolicy::totalCheck( $amount, $fee, Money::from( '100' ), false ) ); // Fee missing, coupons off.
		$this->assertSame( 'mismatch', TopupPolicy::totalCheck( $amount, $fee, Money::from( '110' ), true ) );  // Never above.
		$this->assertSame( 'ok', TopupPolicy::totalCheck( $amount, $fee, Money::from( '83.2' ), true ) );      // Discounted.
		$this->assertSame( 'ok', TopupPolicy::totalCheck( $amount, $fee, Money::zero(), true ) );
		$this->assertSame( 'mismatch', TopupPolicy::totalCheck( $amount, $fee, Money::from( '-1' ), true ) );
	}

	public function test_credit_triggers() {
		foreach ( array( 'stripe', 'bacs', 'cod' ) as $g ) {
			$this->assertTrue( TopupPolicy::creditsAt( $g, 'payment_complete' ) );
			$this->assertTrue( TopupPolicy::creditsAt( $g, 'completed' ) );
		}
		$this->assertTrue( TopupPolicy::creditsAt( 'bacs', 'processing' ) );
		$this->assertTrue( TopupPolicy::creditsAt( 'cheque', 'processing' ) );
		$this->assertFalse( TopupPolicy::creditsAt( 'cod', 'processing' ) ); // COD enters processing before any cash exists.
		$this->assertFalse( TopupPolicy::creditsAt( 'stripe', 'processing' ) );
		$this->assertFalse( TopupPolicy::creditsAt( 'bacs', 'on-hold' ) );
	}

	public function test_credit_triggers_follow_the_site_list() {
		$list = array( 'paymob_manual', 'bacs' );
		$this->assertTrue( TopupPolicy::creditsAt( 'paymob_manual', 'processing', $list ) );
		$this->assertFalse( TopupPolicy::creditsAt( 'cheque', 'processing', $list ) ); // Removed by the site.
		$this->assertFalse( TopupPolicy::creditsAt( '', 'processing', array( '' ) ) ); // No method never credits at processing.
		$this->assertFalse( TopupPolicy::creditsAt( 'bacs', 'processing', array() ) );
		$this->assertTrue( TopupPolicy::creditsAt( 'bacs', 'completed', array() ) );
		$this->assertSame( array( 'fawry' ), TopupPolicy::offlineSelected( array( 'fawry', 'stripe' ), array( 'fawry' ) ) );
	}

	public function test_gateway_id_list_from_filter() {
		$def = array( 'bacs', 'cheque' );
		$this->assertSame( $def, TopupPolicy::idList( null, $def ) );
		$this->assertSame( $def, TopupPolicy::idList( 'bacs', $def ) );
		$this->assertSame( array(), TopupPolicy::idList( array(), $def ) ); // A site may empty the list on purpose.
		$this->assertSame( array( 'cod', 'fawry' ), TopupPolicy::idList( array( ' cod ', 'fawry', 'cod', '', 7, null, array( 'x' ), 'dr_wallet' ), $def ) );
		// Deny-lists (gift unpaid gateways) keep the wallet gateway when a site lists it.
		$this->assertSame( array( 'cod', 'dr_wallet' ), TopupPolicy::idList( array( 'cod', 'dr_wallet' ), array( 'cod' ), false ) );
		$this->assertSame( array(), TopupPolicy::idList( array( 'fawry' => true ), $def ) ); // Keyed flags are not ids.
	}

	/* ---------------- settings validation ---------------- */

	private function base(): array {
		return array( 'topup_max' => '5000', 'topup_min' => '2', 'rate_source' => 'manual', 'usd_egp_rate' => '48', 'act_form' => '1' );
	}

	public function test_defaults_and_valid() {
		$r = SettingsValidator::validate( $this->base() + array(
			'topup_gateways'       => array( 'stripe', 'bacs' ),
			'topup_allow_coupons'  => '1',
			'topup_gateway_charge' => '1',
			'topup_fee_percent'    => '2.9',
			'topup_fee_fixed'      => '0.30',
			'act_signup'           => '1', 'act_signup_amount' => '5', 'act_signup_currency' => 'egp', 'act_signup_expiry_days' => '30',
			'act_referral'         => '1', 'act_referral_referrer_amount' => '2', 'act_referral_referee_amount' => '0', 'act_referral_currency' => 'USD',
			'act_sell'             => '1',
		), $this->lookup(), array( 'stripe', 'bacs', 'cod' ) );
		$this->assertSame( array(), $r['errors'] );
		$v = $r['values'];
		$this->assertSame( '2', $v['dr_wallet_topup_min'] );
		$this->assertSame( array( 'stripe', 'bacs' ), $v['dr_wallet_topup_gateways'] );
		$this->assertSame( 1, $v['dr_wallet_topup_allow_coupons'] );
		$this->assertSame( '2.9', $v['dr_wallet_topup_fee_percent'] );
		$this->assertSame( '0.3', $v['dr_wallet_topup_fee_fixed'] );
		$this->assertSame( 'EGP', $v['dr_wallet_act_signup_currency'] );
		$this->assertSame( 30, $v['dr_wallet_act_signup_expiry_days'] );
		$this->assertSame( 1, $v['dr_wallet_act_referral'] );
		$this->assertSame( 0, $v['dr_wallet_act_review'] );   // Absent switch = off.
		$this->assertSame( 0, $v['dr_wallet_act_review_approved_only'] ); // Form sent without the box = off.
		$this->assertSame( 1, $v['dr_wallet_act_sell'] );
	}

	public function test_untouched_input_gets_safe_defaults() {
		$v = SettingsValidator::validate( array(), $this->lookup() )['values'];
		$this->assertSame( '1', $v['dr_wallet_topup_min'] );
		$this->assertSame( '100000', $v['dr_wallet_topup_max'] );
		$this->assertSame( array(), $v['dr_wallet_topup_gateways'] );
		$this->assertSame( 0, $v['dr_wallet_topup_allow_coupons'] );
		$this->assertSame( 0, $v['dr_wallet_topup_gateway_charge'] );
		$this->assertSame( 0, $v['dr_wallet_act_signup'] );
		$this->assertSame( 1, $v['dr_wallet_act_review_approved_only'] );
	}

	/** @dataProvider badNew */
	public function test_new_settings_rejected( array $extra, string $errKey ) {
		$r = SettingsValidator::validate( $extra + $this->base(), $this->lookup(), array( 'stripe', 'bacs' ) );
		$this->assertArrayHasKey( $errKey, $r['errors'] );
	}

	public function badNew(): array {
		return array(
			'min negative'        => array( array( 'topup_min' => '-1' ), 'topup_min' ),
			'min text'            => array( array( 'topup_min' => 'abc' ), 'topup_min' ),
			'min above max'       => array( array( 'topup_min' => '6000' ), 'topup_min' ),
			'unknown gateway'     => array( array( 'topup_gateways' => array( 'stripe', 'ghost' ) ), 'topup_gateways' ),
			'wallet gateway'      => array( array( 'topup_gateways' => array( 'dr_wallet' ) ), 'topup_gateways' ),
			'weird gateway id'    => array( array( 'topup_gateways' => array( 'a b;drop' ) ), 'topup_gateways' ),
			'percent 101'         => array( array( 'topup_fee_percent' => '101' ), 'topup_fee_percent' ),
			'percent negative'    => array( array( 'topup_fee_percent' => '-1' ), 'topup_fee_percent' ),
			'fixed negative'      => array( array( 'topup_fee_fixed' => '-0.5' ), 'topup_fee_fixed' ),
			'fixed text'          => array( array( 'topup_fee_fixed' => 'x' ), 'topup_fee_fixed' ),
			'signup amount text'  => array( array( 'act_signup_amount' => 'abc' ), 'act_signup_amount' ),
			'signup on no amount' => array( array( 'act_signup' => '1', 'act_signup_amount' => '0' ), 'act_signup_amount' ),
			'review currency'     => array( array( 'act_review_currency' => 'EUR' ), 'act_review_currency' ),
			'visit days'          => array( array( 'act_visit_expiry_days' => '-3' ), 'act_visit_expiry_days' ),
			'referral both zero'  => array( array( 'act_referral' => '1' ), 'act_referral_referrer_amount' ),
			'referral referee'    => array( array( 'act_referral_referee_amount' => '-2' ), 'act_referral_referee_amount' ),
		);
	}

	public function test_min_equal_max_is_fine_and_gateway_check_skipped_without_list() {
		$r = SettingsValidator::validate( array( 'topup_min' => '5000', 'topup_max' => '5000', 'topup_gateways' => array( 'anything' ), 'rate_source' => 'fox' ), $this->lookup() );
		$this->assertArrayNotHasKey( 'topup_min', $r['errors'] );
		$this->assertArrayNotHasKey( 'topup_gateways', $r['errors'] );
	}

	public function test_invalid_gateway_list_is_not_kept() {
		$r = SettingsValidator::validate( array( 'topup_gateways' => array( 'stripe', 'ghost' ), 'rate_source' => 'fox' ), $this->lookup(), array( 'stripe' ) );
		$this->assertSame( array(), $r['values']['dr_wallet_topup_gateways'] );
		$this->assertNotEmpty( $r['errors'] ); // The admin handler saves nothing when errors exist.
	}

	public function test_actions_feature_default_on() {
		$this->assertTrue( Features::defaults()['actions'] );
		$d = ActionSettings::defaults();
		foreach ( array( 'signup', 'review', 'visit', 'referral', 'sell' ) as $a ) {
			$this->assertSame( 0, $d[ 'dr_wallet_act_' . $a ] );
		}
		$this->assertSame( 1, $d['dr_wallet_act_review_approved_only'] );
	}

	public function test_action_settings_read() {
		$opts = array(
			'dr_wallet_act_signup' => '1', 'dr_wallet_act_signup_amount' => '5', 'dr_wallet_act_signup_currency' => 'egp', 'dr_wallet_act_signup_expiry_days' => '-4',
			'dr_wallet_act_referral' => 1, 'dr_wallet_act_referral_referrer_amount' => '3', 'dr_wallet_act_referral_referee_amount' => 'junk', 'dr_wallet_act_referral_currency' => 'XXX',
		);
		$get = function ( $n, $d = null ) use ( $opts ) {
			return array_key_exists( $n, $opts ) ? $opts[ $n ] : $d;
		};
		$s = ActionSettings::read( 'signup', $get );
		$this->assertTrue( $s['enabled'] );
		$this->assertSame( '5', $s['amount']->toPlainString() );
		$this->assertSame( 'EGP', $s['currency'] );
		$this->assertSame( 0, $s['expiry_days'] );
		$r = ActionSettings::read( 'referral', $get );
		$this->assertSame( '3', $r['amount']->toPlainString() );
		$this->assertTrue( $r['referee_amount']->isZero() ); // Unreadable = zero.
		$this->assertSame( 'USD', $r['currency'] );
		$this->assertFalse( ActionSettings::read( 'visit', $get )['enabled'] );
		$this->assertTrue( ActionSettings::read( 'review', $get )['approved_only'] ); // Default.
	}

	/* ---------------- referrals ---------------- */

	public function test_referral_eligible() {
		$this->assertTrue( Referrals::eligible( 5, 9, false ) );
		$this->assertFalse( Referrals::eligible( 9, 9, false ) );   // Self.
		$this->assertFalse( Referrals::eligible( 0, 9, false ) );   // Missing referrer.
		$this->assertFalse( Referrals::eligible( -1, 9, false ) );
		$this->assertFalse( Referrals::eligible( 5, 9, true ) );    // Already credited.
		$this->assertFalse( Referrals::eligible( 5, 0, false ) );
		$this->assertSame( 'self', Referrals::reason( 9, 9, false ) );
		$this->assertSame( 'missing_referrer', Referrals::reason( 0, 9, false ) );
		$this->assertSame( 'already_credited', Referrals::reason( 5, 9, true ) );
		$this->assertSame( 'ok', Referrals::reason( 5, 9, false ) );
	}

	public function test_referral_cookie() {
		$c = Referrals::encodeCookie( 42, 'secret' );
		$this->assertSame( 42, Referrals::decodeCookie( $c, 'secret' ) );
		$this->assertSame( 0, Referrals::decodeCookie( $c, 'other' ) );
		$this->assertSame( 0, Referrals::decodeCookie( '43' . substr( $c, 2 ), 'secret' ) ); // Edited id.
		foreach ( array( '', '42', '42.', 'abc.def', '0.' . str_repeat( 'a', 16 ), "42.\n" ) as $bad ) {
			$this->assertSame( 0, Referrals::decodeCookie( $bad, 'secret' ), $bad );
		}
	}

	public function test_referral_ref_parsing_and_codes() {
		$this->assertSame( array( 'type' => 'id', 'value' => '17' ), Referrals::parseRef( ' 17 ' ) );
		$this->assertSame( 'none', Referrals::parseRef( '0' )['type'] );
		$this->assertSame( 'none', Referrals::parseRef( '-5' )['type'] );
		$this->assertSame( 'none', Referrals::parseRef( "1' OR 1=1" )['type'] );
		$this->assertSame( array( 'type' => 'code', 'value' => 'ABCD2345' ), Referrals::parseRef( 'abcd2345' ) );
		$this->assertSame( 'id', Referrals::parseRef( '23456789' )['type'] ); // All digits is an id, never a code.
		for ( $i = 0; $i < 25; $i++ ) {
			$code = Referrals::generateCode();
			$this->assertMatchesRegularExpression( '/^[A-HJ-NP-Z2-9]{8}$/', $code );
			$this->assertSame( 'code', Referrals::parseRef( $code )['type'] );
		}
	}

	/* ---------------- action helpers ---------------- */

	public function test_action_keys_and_decisions() {
		$this->assertSame( 'signup:7', Actions::signupKey( 7 ) );
		$this->assertSame( 'review:7:55', Actions::reviewKey( 7, 55 ) );
		$this->assertSame( 'visit:7:2026-01-01', Actions::visitKey( 7, '2026-01-01' ) );
		$this->assertSame( 'referral:referrer:9', Actions::referralKey( 'referrer', 9 ) );
		$this->assertSame( 'referral:referee:9', Actions::referralKey( 'referee', 9 ) );
		$this->assertTrue( Actions::visitDue( '', '2026-01-01' ) );
		$this->assertTrue( Actions::visitDue( '2025-12-31', '2026-01-01' ) );
		$this->assertFalse( Actions::visitDue( '2026-01-01', '2026-01-01' ) );
		$this->assertFalse( Actions::visitDue( '', 'garbage' ) );
		// Reviews.
		$this->assertTrue( Actions::reviewQualifies( true, 'approved', 0, 7 ) );
		$this->assertFalse( Actions::reviewQualifies( true, 'hold', 0, 7 ) );
		$this->assertTrue( Actions::reviewQualifies( false, 'hold', 0, 7 ) );
		$this->assertFalse( Actions::reviewQualifies( false, 'spam', 0, 7 ) );
		$this->assertFalse( Actions::reviewQualifies( false, 'trash', 0, 7 ) );
		$this->assertFalse( Actions::reviewQualifies( true, 'approved', 3, 7 ) ); // Reply.
		$this->assertFalse( Actions::reviewQualifies( true, 'approved', 0, 0 ) ); // Guest.
		$this->assertSame( 'approved', Actions::commentStatus( 1 ) );
		$this->assertSame( 'hold', Actions::commentStatus( 0 ) );
		$this->assertSame( 'hold', Actions::commentStatus( 'unapproved' ) );
		$this->assertSame( 'spam', Actions::commentStatus( 'spam' ) );
		$this->assertSame( 'trash', Actions::commentStatus( 'trash' ) );
	}

	/* ---------------- action idempotency (ledger) ---------------- */

	private function credits( Factory $f, bool $on = true ): ActionCredits {
		return new ActionCredits( $f->ledger, function ( $feature ) use ( $on ) {
			return $on && 'actions' === $feature;
		} );
	}

	public function test_signup_credits_once() {
		$f = new Factory();
		$c = $this->credits( $f );
		$a = $c->grant( 'signup', 7, Actions::signupKey( 7 ), 'USD', Money::from( '5' ), 0, 'Welcome' );
		$b = $c->grant( 'signup', 7, Actions::signupKey( 7 ), 'USD', Money::from( '5' ), 0, 'Welcome' );
		$this->assertSame( $a['batch_id'], $b['batch_id'] );
		$this->assertSame( '5.00', $f->ledger->balance( 7, 'USD' )->toDecimalString( 2 ) );
		$this->assertCount( 1, $f->store->batches );
		$this->assertSame( 'signup', array_values( $f->store->batches )[0]['source'] );
		$this->assertSame( 'action_signup', $f->store->audit[0]['action'] ); // Audit row written.
	}

	public function test_review_once_per_user_and_product() {
		$f = new Factory();
		$c = $this->credits( $f );
		foreach ( array( 55, 55, 56 ) as $p ) {
			$c->grant( 'review', 7, Actions::reviewKey( 7, $p ), 'EGP', Money::from( '10' ), 0, 'Review' );
		}
		$c->grant( 'review', 8, Actions::reviewKey( 8, 55 ), 'EGP', Money::from( '10' ), 0, 'Review' );
		$this->assertSame( '20.00', $f->ledger->balance( 7, 'EGP' )->toDecimalString( 2 ) ); // Products 55 and 56 once each.
		$this->assertSame( '10.00', $f->ledger->balance( 8, 'EGP' )->toDecimalString( 2 ) );
	}

	public function test_visit_once_per_day() {
		$f = new Factory();
		$c = $this->credits( $f );
		for ( $i = 0; $i < 3; $i++ ) {
			$c->grant( 'visit', 7, Actions::visitKey( 7, '2026-01-01' ), 'USD', Money::from( '0.5' ), 0, 'Visit' );
		}
		$this->assertSame( '0.50', $f->ledger->balance( 7, 'USD' )->toDecimalString( 2 ) );
		$c->grant( 'visit', 7, Actions::visitKey( 7, '2026-01-02' ), 'USD', Money::from( '0.5' ), 0, 'Visit' );
		$this->assertSame( '1.00', $f->ledger->balance( 7, 'USD' )->toDecimalString( 2 ) );
	}

	public function test_referral_credits_each_side_once() {
		$f = new Factory();
		$c = $this->credits( $f );
		for ( $i = 0; $i < 2; $i++ ) {
			$c->grant( 'referral', 5, Actions::referralKey( 'referrer', 9 ), 'USD', Money::from( '3' ), 0, 'Referrer' );
			$c->grant( 'referral', 9, Actions::referralKey( 'referee', 9 ), 'USD', Money::from( '2' ), 0, 'Referee' );
		}
		$this->assertSame( '3.00', $f->ledger->balance( 5, 'USD' )->toDecimalString( 2 ) );
		$this->assertSame( '2.00', $f->ledger->balance( 9, 'USD' )->toDecimalString( 2 ) );
	}

	public function test_action_expiry_and_feature_switch() {
		$f = new Factory();
		$this->credits( $f )->grant( 'signup', 7, 'signup:7', 'USD', Money::from( '1' ), 10, 'x' );
		$this->assertSame( '2026-01-11 00:00:00', array_values( $f->store->batches )[0]['expires_at'] );
		$this->expectException( FeatureDisabled::class );
		$this->credits( $f, false )->grant( 'signup', 8, 'signup:8', 'USD', Money::from( '1' ), 0, 'x' );
	}

	public function test_action_off_writes_nothing() {
		$f = new Factory();
		try {
			$this->credits( $f, false )->grant( 'visit', 8, 'visit:8:2026-01-01', 'USD', Money::from( '1' ), 0, 'x' );
			$this->fail( 'must throw' );
		} catch ( FeatureDisabled $e ) {
			$this->assertSame( array(), $f->store->batches );
			$this->assertSame( array(), $f->store->operations );
		}
	}

	public function test_unknown_action_source_refused() {
		$f = new Factory();
		$this->expectException( \InvalidArgumentException::class );
		$this->credits( $f )->grant( 'admin', 8, 'k', 'USD', Money::from( '1' ), 0, 'x' );
	}

	/* ---------------- sell content ---------------- */

	public function test_sell_decision() {
		$price = Money::from( '5' );
		$this->assertSame( 'login', SellContent::decision( false, false, Money::from( '100' ), $price ) );
		$this->assertSame( 'login', SellContent::decision( false, true, Money::from( '100' ), $price ) );
		$this->assertSame( 'unlocked', SellContent::decision( true, true, Money::zero(), $price ) );
		$this->assertSame( 'insufficient', SellContent::decision( true, false, Money::from( '4.99' ), $price ) );
		$this->assertSame( 'show_unlock', SellContent::decision( true, false, Money::from( '5' ), $price ) );
		$this->assertSame( 'show_unlock', SellContent::decision( true, false, Money::from( '50' ), $price ) );
	}

	public function test_sell_price_parse_and_key() {
		$this->assertSame( '5', SellContent::parsePrice( '5' )->toPlainString() );
		$this->assertSame( '5.5', SellContent::parsePrice( '5.50' )->toPlainString() );
		foreach ( array( '', '0', '-1', 'abc', '5.005', '1e3' ) as $bad ) {
			$this->assertNull( SellContent::parsePrice( $bad ), $bad );
		}
		$this->assertSame( 'sell:12:0:7', SellContent::key( 12, 0, 7 ) );
	}

	private function sell( Factory $f, ?MemoryUnlockStore $u = null ): array {
		$u = $u ? $u : new MemoryUnlockStore();
		return array( new SellContent( $f->ledger, $u ), $u );
	}

	public function test_unlock_debits_once_and_records() {
		$f = new Factory();
		$f->credit( 7, 'USD', '20' );
		list( $s, $u ) = $this->sell( $f );
		$this->assertFalse( $s->isUnlocked( 7, 12, 0 ) );
		$this->assertSame( 'unlocked', $s->unlock( 7, 12, 0, 'USD', Money::from( '5' ) ) );
		$this->assertSame( 'unlocked', $s->unlock( 7, 12, 0, 'USD', Money::from( '5' ) ) ); // Double click / replay.
		$this->assertSame( '15.00', $f->ledger->balance( 7, 'USD' )->toDecimalString( 2 ) );
		$this->assertTrue( $s->isUnlocked( 7, 12, 0 ) );
		$this->assertFalse( $s->isUnlocked( 7, 12, 1 ) );   // Another block.
		$this->assertFalse( $s->isUnlocked( 8, 12, 0 ) );   // Another user.
		$this->assertArrayHasKey( 'sell:12:0:7', $u->rows );
		$this->assertSame( 'sell_unlock', end( $f->store->audit )['action'] );
	}

	public function test_unlock_even_if_unlock_row_lost_does_not_debit_twice() {
		$f = new Factory();
		$f->credit( 7, 'USD', '20' );
		list( $s, $u ) = $this->sell( $f );
		$s->unlock( 7, 12, 0, 'USD', Money::from( '5' ) );
		$u->rows = array(); // Row deleted by hand: the ledger key still prevents a second debit.
		$s->unlock( 7, 12, 0, 'USD', Money::from( '5' ) );
		$this->assertSame( '15.00', $f->ledger->balance( 7, 'USD' )->toDecimalString( 2 ) );
	}

	public function test_unlock_insufficient_writes_nothing() {
		$f = new Factory();
		$f->credit( 7, 'USD', '3' );
		list( $s, $u ) = $this->sell( $f );
		$this->assertSame( 'insufficient', $s->unlock( 7, 12, 0, 'USD', Money::from( '5' ) ) );
		$this->assertSame( '3.00', $f->ledger->balance( 7, 'USD' )->toDecimalString( 2 ) );
		$this->assertSame( array(), $u->rows );
		$this->assertFalse( $s->isUnlocked( 7, 12, 0 ) );
		// Wrong currency does not count either.
		$this->assertSame( 'insufficient', $s->unlock( 7, 12, 0, 'EGP', Money::from( '1' ) ) );
	}

	public function test_unlock_never_spends_scoped_credit() {
		$f = new Factory();
		$f->credit( 7, 'USD', '50', array( 'scope' => array( 'products' => array( 99 ), 'categories' => array() ) ) );
		$this->assertTrue( $f->ledger->unscopedBalance( 7, 'USD' )->isZero() );
		list( $s ) = $this->sell( $f );
		$this->assertSame( 'insufficient', $s->unlock( 7, 12, 0, 'USD', Money::from( '5' ) ) );
		$this->assertSame( '50.00', $f->ledger->balance( 7, 'USD' )->toDecimalString( 2 ) );
	}

	public function test_admin_preview_logged_once() {
		$f = new Factory();
		list( $s ) = $this->sell( $f );
		$s->logPreview( 1, 12, 0 );
		$s->logPreview( 1, 12, 0 );
		$actions = array_column( $f->store->audit, 'action' );
		$this->assertSame( 1, count( array_keys( $actions, 'sell_preview_free', true ) ) );
		$this->assertSame( array(), $f->store->batches ); // No money moved.
	}

	/* ---------------- wallets list ---------------- */

	public function test_wallet_rows_format() {
		$r = WalletRows::format( array(
			'user_id' => '12', 'user_login' => 'ali', 'user_email' => 'ali@example.com',
			'usd_balance' => '10.5', 'egp_balance' => '0.00000000', 'deposits_usd' => '100', 'deposits_egp' => '250.456', 'spent_usd' => '89.5',
		) );
		$this->assertSame( 12, $r['id'] );
		$this->assertSame( 'ali', $r['username'] );
		$this->assertSame( '10.50', $r['usd_balance'] );
		$this->assertSame( '0.00', $r['egp_balance'] );
		$this->assertSame( '100.00', $r['deposits_usd'] );
		$this->assertSame( '250.46', $r['deposits_egp'] );
		$this->assertSame( '89.50', $r['spent_usd'] );
		$this->assertSame( '0.00', $r['spent_egp'] ); // Missing = 0.
		$this->assertTrue( $r['active'] );
	}

	public function test_wallet_rows_empty_and_garbage() {
		$r = WalletRows::format( array( 'user_id' => 3, 'usd_balance' => 'oops', 'egp_balance' => null ) );
		$this->assertSame( '0.00', $r['usd_balance'] );
		$this->assertSame( '0.00', $r['egp_balance'] );
		$this->assertFalse( $r['active'] );
		$this->assertSame( '', $r['email'] );
		$this->assertSame( 0, WalletRows::format( array() )['id'] );
	}

	public function test_wallet_rows_sort_whitelist() {
		$this->assertSame( array( 'usd_balance', 'ASC' ), array( WalletRows::sort( 'usd_asc' )['column'], WalletRows::sort( 'usd_asc' )['dir'] ) );
		$this->assertSame( 'DESC', WalletRows::sort( 'egp_desc' )['dir'] );
		$this->assertSame( 'egp_balance', WalletRows::sort( 'egp_desc' )['column'] );
		foreach ( array( '', 'usd', 'id; DROP TABLE x', 'usd_asc,1', 'EGP_DESC' ) as $bad ) {
			$this->assertSame( 'u.ID', WalletRows::sort( $bad )['column'], $bad );
			$this->assertSame( '', WalletRows::sort( $bad )['key'] );
		}
		$this->assertSame( 50, WalletRows::PER_PAGE );
	}
}
