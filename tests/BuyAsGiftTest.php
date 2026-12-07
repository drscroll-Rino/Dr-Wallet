<?php
namespace DrWallet\Tests;

use DrWallet\Codes\BuyAsGift;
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
}
