<?php
namespace DrWallet\Tests;

use DrWallet\Api\Response;
use DrWallet\Codes\CodeRules;
use DrWallet\Codes\CodeService;
use DrWallet\Tests\Support\ApiHarness;
use PHPUnit\Framework\TestCase;

class AppCodesTest extends TestCase {

	const REDEEM = '/dr-wallet/v1/me/codes/redeem';

	/** Creates one plaintext code of the given rules; returns [code id, plaintext]. */
	private function make( ApiHarness $h, array $rules, string $type = 'wallet_credit' ): array {
		$in = array( 'type' => $type, 'currency' => 'USD', 'value' => '5', 'max_uses' => '1', 'rules' => $rules );
		if ( 'cart_discount' === $type ) {
			$in['discount_kind'] = 'fixed';
			$in['rules']         = array_merge( array( 'apply_to' => 'all' ), $rules );
		}
		$v = CodeService::validateSpec( $in, $h->factory->now );
		$this->assertSame( array(), $v['errors'] );
		$r = $h->codes->create( 1, $v['spec'], 1 );
		return array( $r['ids'][0], $r['codes'][0] );
	}

	private function redeem( ApiHarness $h, array $key, string $code, int $uid = 5 ): Response {
		return $h->post( $key, 'me.codes.redeem', self::REDEEM, array( 'user_id' => $uid, 'code' => $code ) );
	}

	public function test_app_only_flag_is_normalised() {
		$this->assertTrue( CodeRules::normalize( array( 'app_only' => '1' ) )['app_only'] );
		$this->assertTrue( CodeRules::normalize( array( 'app_only' => true ) )['app_only'] );
		$this->assertTrue( CodeRules::normalize( '{"app_only":"on"}' )['app_only'] );
		$this->assertFalse( CodeRules::normalize( array() )['app_only'] );
		$this->assertFalse( CodeRules::normalize( array( 'app_only' => '' ) )['app_only'] );
		$this->assertFalse( CodeRules::normalize( array( 'app_only' => '0' ) )['app_only'] );
		$this->assertFalse( CodeRules::normalize( array( 'app_only' => array( '1' ) ) )['app_only'] );
	}

	public function test_app_key_redeems_an_app_only_wallet_code_once() {
		$h        = new ApiHarness();
		$key      = $h->key( array( 'codes:redeem' ), 'DrSocial' );
		list( , $code ) = $this->make( $h, array( 'app_only' => '1' ) );

		$r = $this->redeem( $h, $key, $code );
		$this->assertSame( 200, $r->status );
		$this->assertSame( 'USD', $r->body['data']['currency'] );

		$h->unix += 2; // A new signed request (an identical one would be refused as a replay).
		$again = $this->redeem( $h, $key, $code );
		$this->assertSame( 422, $again->status );
		$this->assertSame( 'invalid_code', $again->body['error']['code'] );
	}

	public function test_key_without_codes_scope_is_refused() {
		$h   = new ApiHarness();
		$key = $h->key( array( 'balance:read' ) );
		list( , $code ) = $this->make( $h, array() );
		$this->assertSame( 403, $this->redeem( $h, $key, $code )->status );
		$this->assertSame( array(), $h->factory->store->batches );
	}

	public function test_wrong_code_and_unknown_user_get_generic_answers() {
		$h   = new ApiHarness();
		$key = $h->key( array( 'codes:redeem' ) );
		list( , $code ) = $this->make( $h, array() );

		$bad = $this->redeem( $h, $key, 'NOT-A-REAL-CODE' );
		$this->assertSame( 422, $bad->status );
		$this->assertSame( 'Invalid code.', $bad->body['error']['message'] );

		$this->assertSame( 404, $this->redeem( $h, $key, $code, 999 )->status );
		$this->assertSame( 400, $h->post( $key, 'me.codes.redeem', self::REDEEM, array( 'user_id' => 5 ) )->status );
	}

	public function test_gift_and_discount_codes_are_not_redeemed_through_the_api() {
		$h   = new ApiHarness();
		$key = $h->key( array( 'codes:redeem' ) );
		list( , $code ) = $this->make( $h, array(), 'cart_discount' );

		$r = $this->redeem( $h, $key, $code );
		$this->assertSame( 422, $r->status );
		$this->assertSame( 'invalid_code', $r->body['error']['code'] );
	}
}
