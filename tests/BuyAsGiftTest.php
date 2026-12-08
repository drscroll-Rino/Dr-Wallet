<?php
namespace DrWallet\Tests;

use DrWallet\Codes\BuyAsGift;
use DrWallet\Codes\GiftPolicy;
use DrWallet\Codes\SecretBox;
use PHPUnit\Framework\TestCase;

class BuyAsGiftTest extends TestCase {

	public function test_phone_key_is_the_last_ten_digits() {
		$this->assertSame( '1012345678', BuyAsGift::phoneKey( '01012345678' ) );
		$this->assertSame( '1012345678', BuyAsGift::phoneKey( '+20 101 234 5678' ) );
		$this->assertSame( '1012345678', BuyAsGift::phoneKey( '0020-10-1234-5678' ) );
		$this->assertSame( '', BuyAsGift::phoneKey( '12345' ) );
		$this->assertSame( '', BuyAsGift::phoneKey( 'abc' ) );
	}

	public function test_phone_key_for_other_countries() {
		// Saudi Arabia / UAE: 9 digits after the country code.
		$this->assertSame( '501234567', BuyAsGift::phoneKey( '+966 50 123 4567', 9 ) );
		$this->assertSame( '501234567', BuyAsGift::phoneKey( '0501234567', 9 ) );
		$this->assertSame( '501234567', BuyAsGift::phoneKey( '00971-50-123-4567', 9 ) );
		// Arabic-Indic digits typed on a phone keyboard.
		$this->assertSame( '1012345678', BuyAsGift::phoneKey( '٠١٠١٢٣٤٥٦٧٨' ) );
		$this->assertSame( '1012345678', BuyAsGift::phoneKey( '۰۱۰۱۲۳۴۵۶۷۸' ) ); // Persian digits.
		// The setting is kept between 6 and 15.
		$this->assertSame( '345678', BuyAsGift::phoneKey( '12345678', 2 ) );
		$this->assertSame( '', BuyAsGift::phoneKey( '12345678', 99 ) );
	}

	public function test_phone_matching_ignores_formatting() {
		$this->assertTrue( GiftPolicy::phoneMatches( '+20 (101) 234-5678', '1012345678' ) );
		$this->assertTrue( GiftPolicy::phoneMatches( '01012345678', '1012345678' ) );
		$this->assertFalse( GiftPolicy::phoneMatches( '01012345679', '1012345678' ) );
		$this->assertFalse( GiftPolicy::phoneMatches( '2345678', '1012345678' ) ); // Shorter than the key.
		$this->assertFalse( GiftPolicy::phoneMatches( '01012345678', '' ) );
		$this->assertSame( '966501234567', GiftPolicy::phoneDigits( '+966 50-123 4567' ) );
	}

	public function test_recipient_uses_the_configured_digits() {
		$byEmail = function () {
			return 0;
		};
		$seen    = array();
		$byPhone = function ( $key ) use ( &$seen ) {
			$seen[] = $key;
			return 42;
		};
		$this->assertSame( array( 'to_user' => 42, 'to_email' => '' ), GiftPolicy::recipient( '+966 50 123 4567', 5, 'me@x.co', $byEmail, $byPhone, 9 ) );
		$this->assertSame( array( '501234567' ), $seen );
	}

	public function test_only_show_and_send_are_modes() {
		$this->assertTrue( BuyAsGift::validMode( 'show' ) );
		$this->assertTrue( BuyAsGift::validMode( 'send' ) );
		$this->assertFalse( BuyAsGift::validMode( 'gift' ) );
		$this->assertFalse( BuyAsGift::validMode( '' ) );
	}

	public function test_secret_box_round_trip_and_tamper_detection() {
		$key    = SecretBox::key( str_repeat( 's', 32 ) );
		$sealed = SecretBox::seal( 'ABCD-EFGH-JKLM', $key );
		$this->assertNotSame( 'ABCD-EFGH-JKLM', $sealed );
		$this->assertSame( 'ABCD-EFGH-JKLM', SecretBox::open( $sealed, $key ) );
		$this->assertNull( SecretBox::open( $sealed, SecretBox::key( str_repeat( 't', 32 ) ) ) );
		$raw       = base64_decode( $sealed, true );
		$raw[20]   = chr( ord( $raw[20] ) ^ 1 );
		$this->assertNull( SecretBox::open( base64_encode( $raw ), $key ) );
		$this->assertNull( SecretBox::open( 'not base64 !!', $key ) );
	}

	public function test_two_seals_of_the_same_code_differ() {
		$key = SecretBox::key( str_repeat( 's', 32 ) );
		$this->assertNotSame( SecretBox::seal( 'X', $key ), SecretBox::seal( 'X', $key ) );
	}

	/* ---- quantity cap: 5 per gift line, on the product page and on the cart ---- */

	public function test_the_cap_is_five() {
		$this->assertSame( 5, GiftPolicy::MAX_UNITS );
		$this->assertSame( 5, BuyAsGift::MAX_UNITS );
		$this->assertSame( 5, GiftPolicy::clampQty( 25 ) );
		$this->assertSame( 5, GiftPolicy::clampQty( 10 ) );
		$this->assertSame( 5, GiftPolicy::clampQty( '6' ) );
		$this->assertSame( 4, GiftPolicy::clampQty( 4 ) );
		$this->assertSame( 1, GiftPolicy::clampQty( 0 ) );
		$this->assertSame( 1, GiftPolicy::clampQty( -3 ) );
		$this->assertSame( 1, GiftPolicy::clampQty( 'abc' ) );
	}

	public function test_cart_update_above_five_is_refused_for_a_gift_line() {
		$this->assertTrue( GiftPolicy::qtyAllowed( 1 ) );
		$this->assertTrue( GiftPolicy::qtyAllowed( 5 ) );
		$this->assertFalse( GiftPolicy::qtyAllowed( 6 ) );
		$this->assertFalse( GiftPolicy::qtyAllowed( 25 ) );
		$this->assertFalse( GiftPolicy::qtyAllowed( 0 ) );
	}

	public function test_cart_check_finds_only_gift_lines_over_the_cap() {
		$cart = array(
			'a' => array( 'gift' => true, 'quantity' => 25 ),
			'b' => array( 'gift' => true, 'quantity' => 5 ),
			'c' => array( 'gift' => false, 'quantity' => 25 ), // An ordinary line has no cap.
			'd' => array( 'gift' => true, 'quantity' => 6 ),
		);
		$this->assertSame( array( 'a', 'd' ), GiftPolicy::overLimit( $cart ) );
		$this->assertSame( array(), GiftPolicy::overLimit( array( 'b' => $cart['b'], 'c' => $cart['c'] ) ) );
	}

	public function test_the_cart_hooks_that_enforce_the_cap_are_registered() {
		$src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Codes/BuyAsGift.php' );
		foreach ( array( 'woocommerce_update_cart_validation', 'woocommerce_check_cart_items', 'woocommerce_after_checkout_validation', 'woocommerce_store_api_product_quantity_maximum', 'woocommerce_available_payment_gateways' ) as $hook ) {
			$this->assertStringContainsString( "'" . $hook . "'", $src );
		}
	}

	/* ---- payment: a gift is never payable by cash on delivery ---- */

	public function test_cash_on_delivery_is_removed_when_the_cart_holds_a_gift() {
		$gateways = array( 'cod', 'paymob', 'dr_wallet' );
		$this->assertSame( array( 'paymob', 'dr_wallet' ), GiftPolicy::payableGateways( $gateways, true, GiftPolicy::UNPAID_GATEWAYS ) );
		$this->assertSame( $gateways, GiftPolicy::payableGateways( $gateways, false, GiftPolicy::UNPAID_GATEWAYS ) );
		$this->assertSame( array( 'dr_wallet' ), GiftPolicy::payableGateways( $gateways, true, array( 'cod', 'paymob' ) ) );
		$this->assertContains( 'cod', GiftPolicy::UNPAID_GATEWAYS );
	}

	public function test_refusal_reasons() {
		$line = array( 'gift' => array( 'mode' => 'show' ) );
		$ok   = array( 'buyer' => 5, 'paid' => true, 'method' => 'paymob', 'unpaid' => array( 'cod' ), 'lines' => array( $line ) );
		$this->assertNull( GiftPolicy::refusal( $ok ) );
		$this->assertSame( 'unpaid', GiftPolicy::refusal( array( 'paid' => false ) + $ok ) );
		$this->assertSame( 'unpaid_gateway', GiftPolicy::refusal( array( 'method' => 'cod' ) + $ok ) );
		$this->assertSame( 'guest', GiftPolicy::refusal( array( 'buyer' => 0 ) + $ok ) );
		$this->assertSame( 'no_gift', GiftPolicy::refusal( array( 'lines' => array() ) + $ok ) );
	}

	public function test_admin_confirmation_answers_for_a_gateway_that_collects_nothing() {
		$line = array( 'gift' => array( 'mode' => 'show' ) );
		$cod  = array( 'buyer' => 5, 'paid' => true, 'method' => 'cod', 'unpaid' => array( 'cod' ), 'lines' => array( $line ) );
		$this->assertSame( 'unpaid_gateway', GiftPolicy::refusal( $cod ) );
		$this->assertSame( 'unpaid_gateway', GiftPolicy::refusal( array( 'confirmed' => false ) + $cod ) );
		$this->assertNull( GiftPolicy::refusal( array( 'confirmed' => true ) + $cod ) );
		// Confirmation never skips the other checks: the order must still be paid (Processing) and have a buyer.
		$this->assertSame( 'unpaid', GiftPolicy::refusal( array( 'confirmed' => true, 'paid' => false ) + $cod ) );
		$this->assertSame( 'guest', GiftPolicy::refusal( array( 'confirmed' => true, 'buyer' => 0 ) + $cod ) );
	}

	public function test_unpaid_gift_orders_are_kept_only_when_pay_later_is_on() {
		$this->assertFalse( GiftPolicy::keepUnpaid( true, true, true ) );
		$this->assertTrue( GiftPolicy::keepUnpaid( true, false, true ) );  // Switch off: WooCommerce decides, as before.
		$this->assertTrue( GiftPolicy::keepUnpaid( true, true, false ) );  // Ordinary order: untouched.
		$this->assertFalse( GiftPolicy::keepUnpaid( false, false, false ) );
	}

	public function test_email_only_needs_an_email_and_the_confirmation() {
		$this->assertSame( 'not_email', GiftPolicy::emailOnlyRefusal( '01012345678', true ) );
		$this->assertSame( 'not_email', GiftPolicy::emailOnlyRefusal( '  ', true ) );
		$this->assertSame( 'not_confirmed', GiftPolicy::emailOnlyRefusal( 'friend@example.com', false ) );
		$this->assertNull( GiftPolicy::emailOnlyRefusal( ' friend@example.com ', true ) );
	}

	public function test_send_lines_without_confirmation_must_be_added_again() {
		$this->assertTrue( GiftPolicy::lacksEmailConfirmation( array( 'mode' => 'send', 'to_user' => 5 ) ) );
		$this->assertFalse( GiftPolicy::lacksEmailConfirmation( array( 'mode' => 'send', 'to_email' => 'a@b.co', 'confirmed_at' => '2026-12-08 10:00:00' ) ) );
		$this->assertFalse( GiftPolicy::lacksEmailConfirmation( array( 'mode' => 'show' ) ) ); // Nothing is sent: no warning needed.
		$this->assertFalse( GiftPolicy::lacksEmailConfirmation( null ) );
	}

	public function test_recipient_label_is_one_short_line() {
		$this->assertSame( 'a@b.co', GiftPolicy::recipientLabel( "  a@b.co \n" ) );
		$this->assertSame( '010 1234 5678', GiftPolicy::recipientLabel( "010\t1234   5678" ) );
		$this->assertSame( 100, mb_strlen( GiftPolicy::recipientLabel( str_repeat( 'ب', 300 ) ), 'UTF-8' ) );
	}

	/* ---- who receives what ---- */

	public function test_a_gift_choice_needs_a_known_mode() {
		$this->assertTrue( GiftPolicy::isGift( array( 'mode' => 'show' ) ) );
		$this->assertTrue( GiftPolicy::isGift( array( 'mode' => 'send', 'to_user' => 6 ) ) );
		$this->assertFalse( GiftPolicy::isGift( array( 'to_user' => 6 ) ) ); // No mode: not a notice, not a gift.
		$this->assertFalse( GiftPolicy::isGift( array( 'mode' => 'other' ) ) );
		$this->assertFalse( GiftPolicy::isGift( '' ) );
		$this->assertFalse( GiftPolicy::isGift( null ) );
	}

	public function test_action_per_line() {
		$this->assertSame( 'show', GiftPolicy::action( array( 'mode' => 'show' ), 5 ) );
		$this->assertSame( 'show', GiftPolicy::action( array( 'mode' => 'show', 'to_user' => 6, 'to_email' => 'a@b.co' ), 5 ) );
		$this->assertSame( 'order', GiftPolicy::action( array( 'mode' => 'send', 'to_user' => 6 ), 5 ) );
		$this->assertSame( 'show', GiftPolicy::action( array( 'mode' => 'send', 'to_user' => 5 ), 5 ), 'never an order for the buyer' );
		$this->assertSame( 'email', GiftPolicy::action( array( 'mode' => 'send', 'to_user' => 0, 'to_email' => 'a@b.co' ), 5 ) );
		$this->assertSame( 'show', GiftPolicy::action( array( 'mode' => 'send', 'to_user' => 0, 'to_email' => 'not-an-email' ), 5 ) );
		$this->assertSame( 'show', GiftPolicy::action( array( 'mode' => 'send' ), 5 ) );
		$this->assertSame( 'show', GiftPolicy::action( array(), 5 ) );
	}

	private function recipient( string $raw ) {
		$byEmail = static function ( string $email ): int {
			$known = array( 'sara@example.com' => 6, 'me@example.com' => 5, 'alias-of-me@example.com' => 5 );
			return isset( $known[ $email ] ) ? $known[ $email ] : 0;
		};
		$byPhone = static function ( string $key ): int {
			$known = array( '1012345678' => 6, '1055555555' => 5 );
			return isset( $known[ $key ] ) ? $known[ $key ] : 0;
		};
		return GiftPolicy::recipient( $raw, 5, 'Me@Example.com', $byEmail, $byPhone );
	}

	public function test_registered_recipient_by_email_or_phone() {
		$this->assertSame( array( 'to_user' => 6, 'to_email' => '' ), $this->recipient( ' Sara@Example.com ' ) );
		$this->assertSame( array( 'to_user' => 6, 'to_email' => '' ), $this->recipient( '+20 101 234 5678' ) );
	}

	public function test_an_email_without_an_account_is_accepted_like_a_registered_one() {
		$unknown    = $this->recipient( 'friend@example.com' );
		$registered = $this->recipient( 'sara@example.com' );
		$this->assertSame( array( 'to_user' => 0, 'to_email' => 'friend@example.com' ), $unknown );
		// Both are accepted, so the form cannot be used to learn whether an email has an account.
		$this->assertNotNull( $unknown );
		$this->assertNotNull( $registered );
	}

	public function test_every_refusal_is_the_same_answer() {
		$refused = array(
			'unknown phone'      => '01099999999',
			'that is you: phone' => '01055555555',
			'that is you: email' => 'me@example.com',
			'your other email'   => 'alias-of-me@example.com',
			'too short'          => '12345',
			'empty'              => '   ',
			'bad email'          => 'not@@an-email',
		);
		foreach ( $refused as $case => $raw ) {
			$this->assertNull( $this->recipient( $raw ), $case );
		}
		// And the page shows ONE message for all of them: no "not found" / "that is you" wording is left.
		$src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Codes/BuyAsGift.php' );
		$this->assertStringNotContainsString( 'could not find a registered customer', $src );
		$this->assertStringNotContainsString( 'cannot send the gift to yourself', $src );
		$this->assertSame( 1, substr_count( $src, 'We could not use that email or phone number for the gift.' ) );
	}
}
