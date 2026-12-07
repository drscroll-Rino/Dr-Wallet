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
		$this->assertFalse( $r->body['data']['replayed'] );
		$this->assertSame( '5.00', $h->factory->ledger->balance( 5, 'USD' )->toDecimalString( 2 ) );

		// The app did not get the answer and sends the request again: the ORIGINAL success, and no second credit.
		$h->unix += 2; // A new signed request (an identical one would be refused as a replay).
		$again = $this->redeem( $h, $key, $code );
		$this->assertSame( 200, $again->status );
		$this->assertTrue( $again->body['data']['replayed'] );
		$this->assertSame( $r->body['data']['amount'], $again->body['data']['amount'] );
		$this->assertSame( 'USD', $again->body['data']['currency'] );
		$this->assertSame( '5.00', $h->factory->ledger->balance( 5, 'USD' )->toDecimalString( 2 ) );

		// Another customer trying the used code gets the generic refusal.
		$h->unix += 2;
		$other = $this->redeem( $h, $key, $code, 6 );
		$this->assertSame( 422, $other->status );
		$this->assertSame( 'invalid_code', $other->body['error']['code'] );
		$this->assertSame( '0.00', $h->factory->ledger->balance( 6, 'USD' )->toDecimalString( 2 ) );
	}

	public function test_retry_is_not_answered_while_codes_are_switched_off() {
		$h   = new ApiHarness();
		$key = $h->key( array( 'codes:redeem' ) );
		list( , $code ) = $this->make( $h, array() );
		$this->assertSame( 200, $this->redeem( $h, $key, $code )->status );
		$h->codesAllowed = false;
		$h->unix        += 2;
		$this->assertSame( 422, $this->redeem( $h, $key, $code )->status );
	}

	public function test_idempotency_key_stops_a_second_credit_on_a_code_usable_many_times() {
		$h   = new ApiHarness();
		$key = $h->key( array( 'codes:redeem' ) );
		list( , $code ) = $this->make( $h, array(), 'wallet_credit' );
		$h->codes->edit( 1, 1, null, 0 ); // Unlimited uses: without a key every request is a new redemption.
		$send = function ( string $idem, string $c ) use ( $h, $key ) {
			$h->unix += 2;
			return $h->post( $key, 'me.codes.redeem', self::REDEEM, array( 'user_id' => 5, 'code' => $c, 'idempotency_key' => $idem ) );
		};
		$first = $send( 'req-0001-abc', $code );
		$this->assertSame( 200, $first->status );
		$this->assertFalse( $first->body['data']['replayed'] );
		$retry = $send( 'req-0001-abc', $code );
		$this->assertSame( 200, $retry->status );
		$this->assertTrue( $retry->body['data']['replayed'] );
		$this->assertSame( '5.00', $h->factory->ledger->balance( 5, 'USD' )->toDecimalString( 2 ) );

		// The same key for another code is a client bug, not a replay.
		$this->assertSame( 409, $send( 'req-0001-abc', 'SOME-OTHER-CODE' )->status );
		// A new key is a new redemption.
		$this->assertSame( 200, $send( 'req-0002-abc', $code )->status );
		$this->assertSame( '10.00', $h->factory->ledger->balance( 5, 'USD' )->toDecimalString( 2 ) );
		// A malformed key is refused before anything happens.
		$this->assertSame( 400, $send( 'short', $code )->status );
		$h->unix += 2;
		$this->assertSame( 400, $h->post( $key, 'me.codes.redeem', self::REDEEM, array( 'user_id' => 5, 'code' => $code, 'idempotency_key' => 12345678 ) )->status );
	}

	public function test_failed_attempts_are_throttled_per_user() {
		$h   = new ApiHarness(); // attemptsMax = 5.
		$key = $h->key( array( 'codes:redeem' ) );
		list( , $code ) = $this->make( $h, array() );
		for ( $i = 0; $i < 5; $i++ ) {
			$h->unix += 2;
			$this->assertSame( 422, $this->redeem( $h, $key, 'WRONG-CODE-' . $i )->status );
		}
		$h->unix += 2;
		$blocked  = $this->redeem( $h, $key, $code ); // Even the right code waits now.
		$this->assertSame( 429, $blocked->status );
		$this->assertSame( 'too_many_attempts', $blocked->body['error']['code'] );
		$this->assertArrayHasKey( 'Retry-After', $blocked->headers );
		$this->assertSame( '0.00', $h->factory->ledger->balance( 5, 'USD' )->toDecimalString( 2 ) );

		// Another customer is not affected (the bucket is per user, as on the website).
		$h->unix += 2;
		list( , $code2 ) = $this->make( $h, array() );
		$this->assertSame( 200, $this->redeem( $h, $key, $code2, 6 )->status );

		// After the window the customer can redeem again.
		$h->unix += \DrWallet\Codes\RateLimiter::DEFAULT_WINDOW + 1;
		$this->assertSame( 200, $this->redeem( $h, $key, $code )->status );
	}

	public function test_successes_and_retries_do_not_count_as_failures() {
		$h   = new ApiHarness();
		$key = $h->key( array( 'codes:redeem' ) );
		list( , $code ) = $this->make( $h, array() );
		for ( $i = 0; $i < 8; $i++ ) {
			$h->unix += 2;
			$this->assertSame( 200, $this->redeem( $h, $key, $code )->status );
		}
		$this->assertSame( '5.00', $h->factory->ledger->balance( 5, 'USD' )->toDecimalString( 2 ) );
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
