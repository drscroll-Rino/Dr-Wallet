<?php
namespace DrWallet\Tests;

use DrWallet\Api\BalanceView;
use DrWallet\Api\Pagination;
use DrWallet\Api\Request;
use DrWallet\Api\TransactionView;
use DrWallet\Tests\Support\ApiHarness;
use PHPUnit\Framework\TestCase;

class ApiReadTest extends TestCase {

	private function h(): ApiHarness {
		return new ApiHarness();
	}

	public function test_disabled_feature_answers_503_for_every_route() {
		$h       = $this->h();
		$h->features = false;
		$key     = $h->key( array( 'balance:read' ) );
		$r       = $h->get( $key, 'me.balance', '/dr-wallet/v1/me/balance', array( 'user_id' => '1' ) );
		$this->assertSame( 503, $r->status );
		$this->assertSame( 'api_disabled', $r->body['error']['code'] );
		// Even an unsigned request gets the same answer (nothing else is evaluated).
		$this->assertSame( 503, $h->call( 'admin.adjust', new Request( 'POST', '/dr-wallet/v1/admin/adjust' ) )->status );
	}

	public function test_balance_response() {
		$h = $this->h();
		$h->factory->credit( 5, 'USD', '10.5' );
		$h->factory->credit( 5, 'USD', '2.005', array( 'actor_id' => 1, 'expires_at' => '2026-02-01 00:00:00', 'scope' => array( 'products' => array( 3, 4 ), 'categories' => array( 9 ) ) ), 'admin' );
		$h->factory->credit( 5, 'EGP', '100' );
		$h->factory->credit( 6, 'USD', '999' );
		// An expired and an exhausted batch must not show up.
		$h->factory->store->insertBatch( array( 'user_id' => 5, 'currency' => 'USD', 'amount' => '50', 'remaining' => '50', 'expires_at' => '2025-12-31 00:00:00', 'scope' => null, 'source' => 'topup', 'status' => 'active' ) );
		$h->factory->store->insertBatch( array( 'user_id' => 5, 'currency' => 'USD', 'amount' => '8', 'remaining' => '0', 'expires_at' => null, 'scope' => null, 'source' => 'topup', 'status' => 'exhausted' ) );

		$key = $h->key( array( 'balance:read' ) );
		$r   = $h->get( $key, 'me.balance', '/dr-wallet/v1/me/balance', array( 'user_id' => '5' ) );
		$this->assertSame( 200, $r->status );
		$this->assertTrue( $r->body['ok'] );
		$d = $r->body['data'];
		$this->assertSame( 5, $d['user_id'] );
		$this->assertSame( '2026-01-01T00:00:00Z', $d['as_of'] );
		$this->assertSame( array( 'USD', 'EGP' ), array_keys( $d['currencies'] ) );
		$usd = $d['currencies']['USD'];
		$this->assertSame( '12.50500000', $usd['total'] );
		$this->assertSame( '12.51', $usd['display'] );
		$this->assertCount( 2, $usd['batches'] );
		$b0 = $usd['batches'][0];
		$this->assertSame( '10.50000000', $b0['remaining'] );
		$this->assertSame( '10.50', $b0['display'] );
		$this->assertNull( $b0['expires_at'] );
		$this->assertSame( array( 'limited' => false, 'products' => 0, 'categories' => 0 ), $b0['scope_summary'] );
		$b1 = $usd['batches'][1];
		$this->assertSame( '2026-02-01T00:00:00Z', $b1['expires_at'] );
		$this->assertSame( 'admin', $b1['source'] );
		$this->assertSame( array( 'limited' => true, 'products' => 2, 'categories' => 1 ), $b1['scope_summary'] );
		$this->assertSame( array( 'id', 'remaining', 'display', 'currency', 'expires_at', 'scope_summary', 'source' ), array_keys( $b1 ) );
		$this->assertSame( '100.00000000', $d['currencies']['EGP']['total'] );
		foreach ( array( 'total', 'display' ) as $k ) {
			$this->assertIsString( $d['currencies']['EGP'][ $k ] );
		}
		// No product/category ids leak.
		$this->assertStringNotContainsString( '"products":[3', (string) json_encode( $d ) );
	}

	public function test_balance_empty_user_has_both_currencies_at_zero() {
		$d = BalanceView::build( 3, array(), '2026-01-01 00:00:00' );
		$this->assertSame( '0.00000000', $d['currencies']['USD']['total'] );
		$this->assertSame( '0.00', $d['currencies']['EGP']['display'] );
		$this->assertSame( array(), $d['currencies']['EGP']['batches'] );
	}

	public function test_unknown_or_invalid_user() {
		$h   = $this->h();
		$key = $h->key( array( 'balance:read', 'transactions:read' ) );
		$r   = $h->get( $key, 'me.balance', '/dr-wallet/v1/me/balance', array( 'user_id' => '999' ) );
		$this->assertSame( 404, $r->status );
		$this->assertSame( 'not_found', $r->body['error']['code'] );
		foreach ( array( array(), array( 'user_id' => '0' ), array( 'user_id' => 'abc' ), array( 'user_id' => '1 OR 1=1' ) ) as $q ) {
			$this->assertSame( 400, $h->get( $key, 'me.balance', '/dr-wallet/v1/me/balance', $q )->status );
		}
		$this->assertSame( 404, $h->get( $key, 'me.transactions', '/dr-wallet/v1/me/transactions', array( 'user_id' => '999' ) )->status );
	}

	public function test_tampering_user_id_after_signing_is_rejected() {
		$h   = $this->h();
		$key = $h->key( array( 'balance:read' ) );
		$req = $h->request( $key, 'GET', '/dr-wallet/v1/me/balance', array( 'user_id' => '5' ) );
		$req->query['user_id'] = '6';
		$r = $h->call( 'me.balance', $req );
		$this->assertSame( 401, $r->status );
	}

	public function test_transactions_pagination_shape_and_bounds() {
		$h = $this->h();
		for ( $i = 1; $i <= 45; $i++ ) {
			$h->tx->rows[] = array( 'transaction_id' => $i, 'user_id' => 5, 'type' => 0 === $i % 2 ? 'credit' : 'debit', 'amount' => '1.5', 'details' => '<b>Order</b> #' . $i . ' ' . str_repeat( 'x', 300 ), 'date' => '2026-01-01 10:00:00', 'currency' => 'USD', 'deleted' => 0 );
		}
		$h->tx->rows[] = array( 'transaction_id' => 99, 'user_id' => 6, 'type' => 'credit', 'amount' => '1', 'details' => 'other', 'date' => '', 'currency' => 'USD', 'deleted' => 0 );
		$key = $h->key( array( 'transactions:read' ) );
		$r   = $h->get( $key, 'me.transactions', '/dr-wallet/v1/me/transactions', array( 'user_id' => '5', 'page' => '2', 'per_page' => '20' ) );
		$this->assertSame( 200, $r->status );
		$d = $r->body['data'];
		$this->assertSame( 45, $d['total'] );
		$this->assertSame( 3, $d['total_pages'] );
		$this->assertSame( 2, $d['page'] );
		$this->assertCount( 20, $d['items'] );
		$this->assertSame( 25, $d['items'][0]['id'] ); // Newest first: 45..26 on page 1.
		$it = $d['items'][0];
		$this->assertSame( array( 'id', 'category', 'amount', 'currency', 'mode', 'created_at', 'details' ), array_keys( $it ) );
		$this->assertSame( 'debit', $it['category'] );
		$this->assertSame( '1.50000000', $it['amount'] );
		$this->assertNull( $it['mode'] );
		$this->assertLessThanOrEqual( 200, strlen( $it['details'] ) );
		$this->assertStringNotContainsString( '<b>', $it['details'] );

		// Default per_page, last page partial.
		$r = $h->get( $key, 'me.transactions', '/dr-wallet/v1/me/transactions', array( 'user_id' => '5', 'page' => '3' ) );
		$this->assertCount( 5, $r->body['data']['items'] );
		$this->assertSame( 20, $r->body['data']['per_page'] );
		// Out of range pages are empty, not errors.
		$r = $h->get( $key, 'me.transactions', '/dr-wallet/v1/me/transactions', array( 'user_id' => '5', 'page' => '50' ) );
		$this->assertSame( array(), $r->body['data']['items'] );
		// Bounds.
		foreach ( array( '0', '101', '-1', 'x', '1.5' ) as $bad ) {
			$r = $h->get( $key, 'me.transactions', '/dr-wallet/v1/me/transactions', array( 'user_id' => '5', 'per_page' => $bad ) );
			$this->assertSame( 400, $r->status, $bad );
		}
		$this->assertSame( 200, $h->get( $key, 'me.transactions', '/dr-wallet/v1/me/transactions', array( 'user_id' => '5', 'per_page' => '100' ) )->status );
	}

	public function test_pagination_parse() {
		$this->assertSame( array( 'page' => 1, 'per_page' => 20 ), Pagination::parse( null, null ) );
		$this->assertSame( array( 'page' => 3, 'per_page' => 100 ), Pagination::parse( '3', '100' ) );
		$this->assertNull( Pagination::parse( '0', null ) );
		$this->assertNull( Pagination::parse( null, '101' ) );
		$this->assertNull( Pagination::parse( array( 1 ), null ) );
	}

	public function test_transaction_view_tolerates_column_variants() {
		$row = array( 'transaction_id' => '8', 'user_id' => 5, 'type' => 'CREDIT', 'amount' => '2', 'details' => ' a   b ', 'date' => '2026-01-01 00:00:00' );
		$v   = TransactionView::row( $row, array( 'transaction_id', 'user_id', 'type', 'amount', 'details', 'date' ), 'EGP' );
		$this->assertSame( 'credit', $v['category'] );
		$this->assertSame( 'EGP', $v['currency'] );
		$this->assertSame( 'a b', $v['details'] );
		$row['mode'] = 'wallet_admin_credit';
		$v           = TransactionView::row( $row, array( 'transaction_id', 'category', 'mode', 'amount' ), 'USD' );
		$this->assertSame( 'wallet_admin_credit', $v['mode'] );
	}

	public function test_company_is_a_501_placeholder() {
		$h   = $this->h();
		$key = $h->key( array( 'company:read' ) );
		$r   = $h->get( $key, 'company', '/dr-wallet/v1/company', array( 'user_id' => '5' ) );
		$this->assertSame( 501, $r->status );
		$this->assertSame( 'not_implemented', $r->body['error']['code'] );
		// Still requires its scope.
		$other = $h->key( array( 'balance:read' ) );
		$this->assertSame( 403, $h->get( $other, 'company', '/dr-wallet/v1/company', array( 'user_id' => '5' ) )->status );
	}

	public function test_scope_enforced_on_read_endpoints() {
		$h   = $this->h();
		$key = $h->key( array( 'transactions:read' ) );
		$r   = $h->get( $key, 'me.balance', '/dr-wallet/v1/me/balance', array( 'user_id' => '5' ) );
		$this->assertSame( 403, $r->status );
		$this->assertSame( 'forbidden', $r->body['error']['code'] );
	}

	public function test_all_auth_failures_look_identical_and_never_reveal_the_reason() {
		$h    = $this->h();
		$key  = $h->key( array( 'balance:read' ) );
		$q    = array( 'user_id' => '5' );
		$good = $h->request( $key, 'GET', '/dr-wallet/v1/me/balance', $q );
		$cases = array();
		$cases['missing'] = new Request( 'GET', '/dr-wallet/v1/me/balance', $q );
		$bad              = $h->request( $key, 'GET', '/dr-wallet/v1/me/balance', $q );
		$bad->headers['x-drwallet-signature'] = str_repeat( 'a', 64 );
		$cases['bad_sig'] = $bad;
		$cases['stale']   = $h->request( $key, 'GET', '/dr-wallet/v1/me/balance', $q, '', array(), $h->unix - 1000 );
		$cases['unknown'] = $h->request( array( 'key_id' => str_repeat( 'e', 32 ), 'secret' => 'x' ), 'GET', '/dr-wallet/v1/me/balance', $q );
		$bodies = array();
		foreach ( $cases as $c ) {
			$r = $h->call( 'me.balance', $c );
			$this->assertSame( 401, $r->status );
			$bodies[] = json_encode( $r->body );
		}
		$this->assertCount( 1, array_unique( $bodies ) );
		// A good request still works and its replay is refused with the same generic answer.
		$this->assertSame( 200, $h->call( 'me.balance', $good )->status );
		$replay = $h->call( 'me.balance', $good );
		$this->assertSame( 401, $replay->status );
		$this->assertSame( $bodies[0], json_encode( $replay->body ) );
		$this->assertContains( 'auth failed: replay', $h->log );
	}

	public function test_revoked_key_is_refused() {
		$h   = $this->h();
		$key = $h->key( array( 'balance:read' ) );
		$this->assertSame( 200, $h->get( $key, 'me.balance', '/dr-wallet/v1/me/balance', array( 'user_id' => '5' ) )->status );
		$h->keys->revoke( $key['id'] );
		$h->unix += 1;
		$this->assertSame( 401, $h->get( $key, 'me.balance', '/dr-wallet/v1/me/balance', array( 'user_id' => '5' ) )->status );
	}

	public function test_rate_limit_per_key() {
		$h            = $this->h();
		$h->rateLimit = 3;
		$a            = $h->key( array( 'balance:read' ) );
		$b            = $h->key( array( 'balance:read' ) );
		for ( $i = 0; $i < 3; $i++ ) {
			$r = $h->call( 'me.balance', $h->request( $a, 'GET', '/dr-wallet/v1/me/balance', array( 'user_id' => (string) ( $i + 1 ) ) ) );
			$this->assertSame( 200, $r->status );
		}
		$r = $h->get( $a, 'me.balance', '/dr-wallet/v1/me/balance', array( 'user_id' => '4' ) );
		$this->assertSame( 429, $r->status );
		$this->assertSame( 'rate_limited', $r->body['error']['code'] );
		$this->assertArrayHasKey( 'Retry-After', $r->headers );
		// Another key is unaffected; the window slides.
		$this->assertSame( 200, $h->get( $b, 'me.balance', '/dr-wallet/v1/me/balance', array( 'user_id' => '1' ) )->status );
		$h->unix += 61;
		$this->assertSame( 200, $h->get( $a, 'me.balance', '/dr-wallet/v1/me/balance', array( 'user_id' => '1' ) )->status );
	}

	public function test_keys_secret_is_derived_not_stored_and_list_hides_salt() {
		$h   = $this->h();
		$key = $h->key( array( 'balance:read', 'bogus' ), '  My   label ' );
		$this->assertSame( array( 'balance:read' ), $key['scopes'] );
		$row = $h->keyStore->rows[ $key['id'] ];
		$this->assertStringNotContainsString( $key['secret'], json_encode( $row ) );
		$this->assertSame( 32, strlen( $key['key_id'] ) );
		$this->assertSame( 64, strlen( $key['secret'] ) );
		foreach ( $h->keys->all() as $r ) {
			$this->assertArrayNotHasKey( 'secret_salt', $r );
		}
		$this->expectException( \InvalidArgumentException::class );
		$h->keys->create( 'x', array( 'bogus' ), 1 );
	}
}
