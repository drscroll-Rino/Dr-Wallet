<?php
namespace DrWallet\Tests;

use DrWallet\Api\AdjustRequest;
use DrWallet\Api\Policy;
use DrWallet\Tests\Support\ApiHarness;
use PHPUnit\Framework\TestCase;

class ApiAdminTest extends TestCase {

	const ADJUST = '/dr-wallet/v1/admin/adjust';

	private function body( array $over = array() ): array {
		return array_merge(
			array(
				'user_id'         => 5,
				'action'          => 'add',
				'currency'        => 'USD',
				'amount'          => '10.50',
				'reason'          => 'Goodwill',
				'expires_at'      => null,
				'scope'           => null,
				'notify_customer' => false,
				'idempotency_key' => 'idem-0001',
			),
			$over
		);
	}

	private function adjust( ApiHarness $h, array $key, array $over = array() ) {
		return $h->post( $key, 'admin.adjust', self::ADJUST, $this->body( $over ) );
	}

	private function writer( ApiHarness $h ): array {
		return $h->key( array( 'admin:write' ), 'DrSocial' );
	}

	public function test_policy() {
		$this->assertTrue( Policy::allows( array( 'admin:write' ), 'admin.adjust' ) );
		$this->assertTrue( Policy::allows( array( 'admin:write' ), 'admin.withdrawal_decide' ) );
		$this->assertFalse( Policy::allows( array( 'balance:read', 'transactions:read', 'company:read' ), 'admin.adjust' ) );
		$this->assertFalse( Policy::allows( array( 'admin:write' ), 'me.balance' ) );
		$this->assertTrue( Policy::allows( array( 'balance:read' ), 'me.balance' ) );
		$this->assertFalse( Policy::allows( array( 'admin:write' ), 'no.such.route' ) );
		$this->assertFalse( Policy::allows( array(), 'me.balance' ) );
		$this->assertSame( array( 'balance:read', 'admin:write' ), Policy::parse( ' admin:write ,balance:read,evil,balance:read' ) );
	}

	public function test_key_without_admin_write_cannot_adjust() {
		$h   = new ApiHarness();
		$key = $h->key( array( 'balance:read', 'transactions:read', 'company:read' ) );
		$r   = $this->adjust( $h, $key );
		$this->assertSame( 403, $r->status );
		$this->assertSame( 'forbidden', $r->body['error']['code'] );
		$this->assertSame( array(), $h->factory->store->batches );
		$d = $h->post( $key, 'admin.withdrawal_decide', '/dr-wallet/v1/admin/withdrawals/1/decide', array( 'decision' => 'approve' ), array( 'id' => '1' ) );
		$this->assertSame( 403, $d->status );
	}

	public function test_add_credits_through_the_ledger_with_the_api_actor() {
		$h   = new ApiHarness();
		$key = $this->writer( $h );
		$r   = $this->adjust( $h, $key, array( 'reason' => 'Goodwill', 'expires_at' => '2026-03-01T00:00:00Z', 'scope' => array( 'products' => array( 4 ), 'categories' => array() ) ) );
		$this->assertSame( 200, $r->status, json_encode( $r->body ) );
		$d = $r->body['data'];
		$this->assertSame( 'add', $d['action'] );
		$this->assertSame( '10.50000000', $d['amount'] );
		$this->assertSame( '10.50', $d['balance']['display'] );
		$this->assertFalse( $d['replayed'] );
		$this->assertIsInt( $d['batch_id'] );
		$b = $h->factory->store->batches[ $d['batch_id'] ];
		$this->assertSame( 'admin', $b['source'] );
		$this->assertSame( '2026-03-01 00:00:00', $b['expires_at'] );
		$this->assertSame( array( 'products' => array( 4 ), 'categories' => array() ), $b['scope'] );
		$this->assertSame( 0, $b['created_by'] ); // Never a fake WordPress user id.
		$audit = $h->factory->store->audit[0];
		$this->assertSame( 'credit_admin', $audit['action'] );
		$this->assertSame( 0, $audit['actor_id'] );
		$this->assertSame( 'api:' . $key['key_id'], $audit['payload']['actor'] );
		$this->assertSame( 0, $h->factory->store->transactions[ $d['transaction_id'] ]['created_by'] );
	}

	public function test_admin_screen_path_is_unchanged_and_still_requires_the_capability() {
		$h = new ApiHarness();
		$this->expectException( \DrWallet\NotAuthorized::class );
		$h->factory->ledger->credit( 5, 'USD', '1', 'admin', array( 'idempotency_key' => 'k', 'actor_id' => 0 ) );
	}

	public function test_forged_api_actor_label_does_not_bypass_the_capability() {
		$h = new ApiHarness();
		$this->expectException( \DrWallet\NotAuthorized::class );
		$h->factory->ledger->credit( 5, 'USD', '1', 'admin', array( 'idempotency_key' => 'k', 'actor_id' => 0, 'api_actor' => 'api:nothex' ) );
	}

	public function test_malformed_api_actor_is_refused_even_with_an_admin_actor_id() {
		$h = new ApiHarness();
		foreach ( array( 'api:nothex', 'api:' . str_repeat( 'a', 32 ) . "\n", 'API:' . str_repeat( 'a', 32 ) ) as $label ) {
			try {
				$h->factory->ledger->credit( 5, 'USD', '1', 'admin', array( 'idempotency_key' => 'k-' . md5( $label ), 'actor_id' => 1, 'api_actor' => $label ) );
				$this->fail( 'Accepted forged label ' . json_encode( $label ) );
			} catch ( \DrWallet\NotAuthorized $e ) {
				$this->assertSame( array(), $h->factory->store->batches );
			}
		}
	}

	public function test_reason_longer_than_500_is_refused_not_truncated() {
		$h   = new ApiHarness();
		$key = $this->writer( $h );
		$r   = $this->adjust( $h, $key, array( 'reason' => str_repeat( 'r', 501 ) ) );
		$this->assertSame( 400, $r->status );
		$this->assertArrayHasKey( 'reason', $r->body['error']['fields'] );
		$h->unix += 1;
		$this->assertSame( 200, $this->adjust( $h, $key, array( 'reason' => str_repeat( 'r', 500 ) ) )->status );
	}

	public function test_idempotent_replay_returns_the_same_result_and_writes_once() {
		$h   = new ApiHarness();
		$key = $this->writer( $h );
		$a   = $this->adjust( $h, $key, array( 'notify_customer' => true ) );
		$h->unix += 1;
		$b = $this->adjust( $h, $key, array( 'notify_customer' => true ) );
		$this->assertSame( 200, $b->status );
		$this->assertTrue( $b->body['data']['replayed'] );
		$da = $a->body['data'];
		$db = $b->body['data'];
		unset( $da['replayed'], $db['replayed'] );
		$this->assertSame( $da, $db );
		$this->assertCount( 1, $h->factory->store->batches );
		$this->assertCount( 1, $h->factory->store->transactions );
		$this->assertCount( 1, $h->notified ); // Customer mailed once.
		$this->assertSame( '10.50', $b->body['data']['balance']['display'] );
	}

	public function test_same_key_with_a_different_body_is_a_409() {
		$h   = new ApiHarness();
		$key = $this->writer( $h );
		$this->assertSame( 200, $this->adjust( $h, $key )->status );
		foreach ( array( array( 'amount' => '11' ), array( 'user_id' => 6 ), array( 'action' => 'deduct' ), array( 'reason' => 'Other' ) ) as $over ) {
			$h->unix += 1;
			$r = $this->adjust( $h, $key, $over );
			$this->assertSame( 409, $r->status, json_encode( $over ) );
			$this->assertSame( 'idempotency_conflict', $r->body['error']['code'] );
		}
		$this->assertCount( 1, $h->factory->store->batches );
	}

	public function test_idempotency_keys_are_scoped_per_api_key() {
		$h  = new ApiHarness();
		$k1 = $this->writer( $h );
		$k2 = $this->writer( $h );
		$this->assertSame( 200, $this->adjust( $h, $k1 )->status );
		$this->assertFalse( $this->adjust( $h, $k2 )->body['data']['replayed'] );
		$this->assertCount( 2, $h->factory->store->batches );
	}

	public function test_deduct_uses_scope_filter_rule_and_reports_insufficient_balance() {
		$h   = new ApiHarness();
		$key = $this->writer( $h );
		$h->factory->credit( 5, 'USD', '20' ); // Unscoped.
		$h->factory->credit( 5, 'USD', '5', array( 'actor_id' => 1, 'scope' => array( 'products' => array( 4 ), 'categories' => array() ) ), 'admin' );
		// Scoped deduct only touches batches contained in the filter: the 5 scoped, not the 20 unscoped.
		$r = $this->adjust( $h, $key, array( 'action' => 'deduct', 'amount' => '8', 'scope' => array( 'products' => array( 4 ), 'categories' => array() ), 'idempotency_key' => 'idem-d1' ) );
		$this->assertSame( 409, $r->status );
		$this->assertSame( 'insufficient_balance', $r->body['error']['code'] );
		$this->assertSame( '25.00000000', $h->factory->ledger->balance( 5, 'USD' )->toDecimalString() );
		$r = $this->adjust( $h, $key, array( 'action' => 'deduct', 'amount' => '3', 'scope' => array( 'products' => array( 4 ), 'categories' => array() ), 'idempotency_key' => 'idem-d2' ) );
		$this->assertSame( 200, $r->status, json_encode( $r->body ) );
		$this->assertSame( '22.00000000', $h->factory->ledger->balance( 5, 'USD' )->toDecimalString() );
		$this->assertNull( $r->body['data']['batch_id'] );
		$this->assertCount( 1, $r->body['data']['batches'] );
		$this->assertSame( 'admin_debit', end( $h->factory->store->audit )['action'] );
		$this->assertSame( 'api:' . $key['key_id'], end( $h->factory->store->audit )['payload']['actor'] );
		// Unscoped deduct hits every batch (spending order).
		$r = $this->adjust( $h, $key, array( 'action' => 'deduct', 'amount' => '22', 'idempotency_key' => 'idem-d3' ) );
		$this->assertSame( 200, $r->status );
		$this->assertSame( '0.00000000', $h->factory->ledger->balance( 5, 'USD' )->toDecimalString() );
	}

	/** @dataProvider invalidBodies */
	public function test_validation_errors( array $over, string $field ) {
		$h   = new ApiHarness();
		$key = $this->writer( $h );
		$r   = $this->adjust( $h, $key, $over );
		$this->assertSame( 400, $r->status, json_encode( $r->body ) );
		$this->assertSame( 'validation_failed', $r->body['error']['code'] );
		$this->assertArrayHasKey( $field, $r->body['error']['fields'] );
		$this->assertSame( array(), $h->factory->store->batches );
		$this->assertSame( array(), $h->factory->store->operations );
	}

	public function invalidBodies(): array {
		return array(
			'no key'            => array( array( 'idempotency_key' => '' ), 'idempotency_key' ),
			'key too long'      => array( array( 'idempotency_key' => str_repeat( 'k', 129 ) ), 'idempotency_key' ),
			'key with space'    => array( array( 'idempotency_key' => 'a b' ), 'idempotency_key' ),
			'key not string'    => array( array( 'idempotency_key' => 12345678 ), 'idempotency_key' ),
			'bad action'        => array( array( 'action' => 'set' ), 'action' ),
			'bad currency'      => array( array( 'currency' => 'EUR' ), 'currency' ),
			'zero amount'       => array( array( 'amount' => '0' ), 'amount' ),
			'negative amount'   => array( array( 'amount' => '-5' ), 'amount' ),
			'float amount'      => array( array( 'amount' => 1.5 ), 'amount' ),
			'too many decimals' => array( array( 'amount' => '1.123456789' ), 'amount' ),
			'huge amount'       => array( array( 'amount' => '123456789' ), 'amount' ),
			'exponent amount'   => array( array( 'amount' => '1e3' ), 'amount' ),
			'no reason'         => array( array( 'reason' => '  ' ), 'reason' ),
			'past expiry'       => array( array( 'expires_at' => '2025-01-01T00:00:00Z' ), 'expires_at' ),
			'garbage expiry'    => array( array( 'expires_at' => 'tomorrow' ), 'expires_at' ),
			'offset expiry'     => array( array( 'expires_at' => '2027-01-01T00:00:00+02:00' ), 'expires_at' ),
			'expiry on deduct'  => array( array( 'action' => 'deduct', 'expires_at' => '2027-01-01T00:00:00Z' ), 'expires_at' ),
			'empty scope'       => array( array( 'scope' => array( 'products' => array(), 'categories' => array() ) ), 'scope' ),
			'junk scope ids'    => array( array( 'scope' => array( 'products' => array( 5, 'abc' ) ) ), 'scope' ),
			'scope not object'  => array( array( 'scope' => 'all' ), 'scope' ),
			'notify not bool'   => array( array( 'notify_customer' => 'yes' ), 'notify_customer' ),
			'user not int'      => array( array( 'user_id' => 'abc' ), 'user_id' ),
		);
	}

	public function test_unknown_user_is_a_generic_404_and_body_must_be_a_json_object() {
		$h   = new ApiHarness();
		$key = $this->writer( $h );
		$r   = $this->adjust( $h, $key, array( 'user_id' => 999 ) );
		$this->assertSame( 404, $r->status );
		$this->assertSame( 'not_found', $r->body['error']['code'] );
		foreach ( array( '', 'nope', '[1,2]', '"x"' ) as $raw ) {
			$req = $h->request( $key, 'POST', self::ADJUST, array(), $raw );
			$this->assertSame( 400, $h->call( 'admin.adjust', $req )->status, $raw );
			$h->unix += 1;
		}
	}

	public function test_errors_never_leak_internals() {
		$h = new ApiHarness();
		$h->factory->store->failOn = 'insertBatch';
		$key = $this->writer( $h );
		$r   = $this->adjust( $h, $key );
		$this->assertSame( 500, $r->status );
		$this->assertSame( 'server_error', $r->body['error']['code'] );
		$this->assertStringNotContainsString( 'boom', json_encode( $r->body ) );
		$this->assertNotEmpty( $h->log ); // The detail goes to the log only.
	}

	public function test_fingerprint_ignores_scope_order() {
		$base = array( 'user_id' => 5, 'op' => 'add', 'currency' => 'USD', 'amount' => \DrWallet\Money::from( '1' ), 'reason' => 'r', 'expires_at' => null, 'notify' => false );
		$a    = AdjustRequest::fingerprint( $base + array( 'scope' => array( 'products' => array( 2, 1 ), 'categories' => array() ) ) );
		$b    = AdjustRequest::fingerprint( $base + array( 'scope' => array( 'products' => array( 1, 2 ), 'categories' => array() ) ) );
		$this->assertSame( $a, $b );
	}

	/* ------------------------------ withdrawals ------------------------------ */

	private function withdrawal( ApiHarness $h, int $user = 5, string $amount = '4' ): int {
		$h->factory->credit( $user, 'USD', '10' );
		$res = $h->factory->ledger->requestWithdrawal( $user, 'USD', $amount, array( 'idempotency_key' => 'w-' . $user . '-' . $amount ) );
		return $res['withdrawal_id'];
	}

	private function decide( ApiHarness $h, array $key, $id, array $body ) {
		return $h->post( $key, 'admin.withdrawal_decide', '/dr-wallet/v1/admin/withdrawals/' . $id . '/decide', $body, array( 'id' => (string) $id ) );
	}

	public function test_withdrawal_approve_and_reject_use_the_api_actor() {
		$h   = new ApiHarness();
		$key = $this->writer( $h );
		$id  = $this->withdrawal( $h );
		$r   = $this->decide( $h, $key, $id, array( 'decision' => 'approve', 'note' => 'paid' ) );
		$this->assertSame( 200, $r->status, json_encode( $r->body ) );
		$this->assertSame( 'approved', $r->body['data']['status'] );
		$w = $h->factory->store->withdrawals[ $id ];
		$this->assertSame( 0, $w['processed_by'] );
		$this->assertSame( 'paid', $w['admin_note'] );
		$audit = end( $h->factory->store->audit );
		$this->assertSame( 'withdrawal_approved', $audit['action'] );
		$this->assertSame( 'api:' . $key['key_id'], $audit['payload']['actor'] );
		$this->assertSame( '6.00000000', $h->factory->ledger->balance( 5, 'USD' )->toDecimalString() );

		$id2 = $this->withdrawal( $h, 6, '3' );
		$h->unix += 1;
		$r = $this->decide( $h, $key, $id2, array( 'decision' => 'reject', 'note' => 'no' ) );
		$this->assertSame( 'rejected', $r->body['data']['status'] );
		$this->assertSame( '10.00000000', $h->factory->ledger->balance( 6, 'USD' )->toDecimalString() ); // Refunded.
		$this->assertSame( 'api:' . $key['key_id'], $h->factory->store->audit[ count( $h->factory->store->audit ) - 2 ]['payload']['actor'] );
	}

	public function test_withdrawal_replay_same_decision_ok_other_decision_409_unknown_404_invalid_400() {
		$h   = new ApiHarness();
		$key = $this->writer( $h );
		$id  = $this->withdrawal( $h );
		$this->assertSame( 200, $this->decide( $h, $key, $id, array( 'decision' => 'reject' ) )->status );
		$h->unix += 1;
		$this->assertSame( 200, $this->decide( $h, $key, $id, array( 'decision' => 'reject' ) )->status );
		$this->assertSame( '10.00000000', $h->factory->ledger->balance( 5, 'USD' )->toDecimalString() ); // Refunded once only.
		$h->unix += 1;
		$r = $this->decide( $h, $key, $id, array( 'decision' => 'approve' ) );
		$this->assertSame( 409, $r->status );
		$h->unix += 1;
		$this->assertSame( 404, $this->decide( $h, $key, 12345, array( 'decision' => 'approve' ) )->status );
		$h->unix += 1;
		$this->assertSame( 400, $this->decide( $h, $key, $id, array( 'decision' => 'maybe' ) )->status );
		$h->unix += 1;
		$this->assertSame( 400, $this->decide( $h, $key, $id, array( 'decision' => 'approve', 'note' => str_repeat( 'n', 501 ) ) )->status );
	}

	public function test_api_rate_limit_setting_validation() {
		$lookup = static function ( $t ) {
			return null;
		};
		$ok = \DrWallet\SettingsValidator::validate( array( 'api_rate_limit' => '300' ), $lookup );
		$this->assertSame( 300, $ok['values']['dr_wallet_api_rate_limit'] );
		$this->assertArrayNotHasKey( 'api_rate_limit', $ok['errors'] );
		foreach ( array( '0', '10001', 'x', '-5' ) as $bad ) {
			$r = \DrWallet\SettingsValidator::validate( array( 'api_rate_limit' => $bad ), $lookup );
			$this->assertArrayHasKey( 'api_rate_limit', $r['errors'], $bad );
			$this->assertSame( 120, $r['values']['dr_wallet_api_rate_limit'] );
		}
	}
}
