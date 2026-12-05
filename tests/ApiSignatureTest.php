<?php
namespace DrWallet\Tests;

use DrWallet\Api\Signature;
use PHPUnit\Framework\TestCase;

class ApiSignatureTest extends TestCase {

	const KEY_ID = '0123456789abcdef0123456789abcdef';
	const SECRET = 'example-secret';
	const NOW    = 1767225600;

	private $keys = array();
	private $seen = array();

	protected function setUp(): void {
		$this->keys = array(
			self::KEY_ID => array( 'secret' => self::SECRET, 'status' => 'active', 'scopes' => array( 'balance:read' ) ),
		);
		$this->seen = array();
	}

	private function verify( array $over = array(), ?int $now = null ): array {
		$body = '{"a":1}';
		$path = '/dr-wallet/v1/admin/adjust';
		$ts   = (string) self::NOW;
		$req  = array(
			'method'    => 'POST',
			'path'      => $path,
			'body'      => $body,
			'key_id'    => self::KEY_ID,
			'timestamp' => $ts,
			'signature' => Signature::sign( self::SECRET, 'POST', $path, $ts, $body ),
		);
		return Signature::verify(
			array_merge( $req, $over ),
			function ( $id ) {
				return isset( $this->keys[ $id ] ) ? $this->keys[ $id ] : null;
			},
			function ( $nonce ) {
				if ( isset( $this->seen[ $nonce ] ) ) {
					return true;
				}
				$this->seen[ $nonce ] = true;
				return false;
			},
			null === $now ? self::NOW : $now
		);
	}

	public function test_canonical_string_golden() {
		$this->assertSame(
			"POST\n/dr-wallet/v1/admin/adjust\n1767225600\n015abd7f5cc57a2dd94b7590f04ad8084273905ee33ec5cebeae62276a97f862",
			Signature::canonical( 'post', '/dr-wallet/v1/admin/adjust', '1767225600', '{"a":1}' )
		);
		// Empty body (GET) hashes the empty string.
		$this->assertSame(
			"GET\n/dr-wallet/v1/me/balance?user_id=5\n1767225600\ne3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855",
			Signature::canonical( 'GET', '/dr-wallet/v1/me/balance?user_id=5', '1767225600', '' )
		);
	}

	public function test_signature_golden_value() {
		$this->assertSame(
			'44d7b399f96a7cba425f380074a30acb921f52341e99e737b301c466bbcb8369',
			Signature::sign( self::SECRET, 'POST', '/dr-wallet/v1/admin/adjust', '1767225600', '{"a":1}' )
		);
	}

	public function test_canonical_query_and_path() {
		$this->assertSame( '', Signature::canonicalQuery( array() ) );
		$this->assertSame( 'a=1&b=x%20y&c=%26', Signature::canonicalQuery( array( 'c' => '&', 'b' => 'x y', 'a' => 1, 'arr' => array( 1 ) ) ) );
		$this->assertSame( '/dr-wallet/v1/me/balance', Signature::pathWithQuery( '/dr-wallet/v1/me/balance/', array() ) );
		$this->assertSame( '/dr-wallet/v1/me/balance?user_id=7', Signature::pathWithQuery( 'dr-wallet/v1/me/balance', array( 'user_id' => '7' ) ) );
	}

	public function test_valid() {
		$r = $this->verify();
		$this->assertTrue( $r['ok'] );
		$this->assertSame( array( 'balance:read' ), $r['key']['scopes'] );
	}

	public function test_signature_header_is_case_insensitive_hex() {
		$sig = strtoupper( Signature::sign( self::SECRET, 'POST', '/dr-wallet/v1/admin/adjust', (string) self::NOW, '{"a":1}' ) );
		$this->assertTrue( $this->verify( array( 'signature' => $sig ) )['ok'] );
	}

	public function test_wrong_secret() {
		$sig = Signature::sign( 'another-secret', 'POST', '/dr-wallet/v1/admin/adjust', (string) self::NOW, '{"a":1}' );
		$r   = $this->verify( array( 'signature' => $sig ) );
		$this->assertFalse( $r['ok'] );
		$this->assertSame( 'bad_signature', $r['reason'] );
	}

	public function test_tampered_body() {
		$r = $this->verify( array( 'body' => '{"a":2}' ) );
		$this->assertFalse( $r['ok'] );
		$this->assertSame( 'bad_signature', $r['reason'] );
	}

	public function test_tampered_path_and_query_and_method() {
		$this->assertSame( 'bad_signature', $this->verify( array( 'path' => '/dr-wallet/v1/admin/other' ) )['reason'] );
		$this->assertSame( 'bad_signature', $this->verify( array( 'path' => '/dr-wallet/v1/admin/adjust?user_id=2' ) )['reason'] );
		$this->assertSame( 'bad_signature', $this->verify( array( 'method' => 'GET' ) )['reason'] );
	}

	public function test_stale_and_future_timestamps() {
		$ts = (string) ( self::NOW - 301 );
		$r  = $this->verify( array( 'timestamp' => $ts, 'signature' => Signature::sign( self::SECRET, 'POST', '/dr-wallet/v1/admin/adjust', $ts, '{"a":1}' ) ) );
		$this->assertSame( 'stale', $r['reason'] );
		$ts = (string) ( self::NOW + 301 );
		$r  = $this->verify( array( 'timestamp' => $ts, 'signature' => Signature::sign( self::SECRET, 'POST', '/dr-wallet/v1/admin/adjust', $ts, '{"a":1}' ) ) );
		$this->assertSame( 'future', $r['reason'] );
		// Exactly on the boundary is accepted.
		$ts = (string) ( self::NOW - 300 );
		$this->assertTrue( $this->verify( array( 'timestamp' => $ts, 'signature' => Signature::sign( self::SECRET, 'POST', '/dr-wallet/v1/admin/adjust', $ts, '{"a":1}' ) ) )['ok'] );
	}

	public function test_replay_is_rejected_but_a_bad_signature_does_not_poison_the_cache() {
		$this->assertFalse( $this->verify( array( 'signature' => str_repeat( 'a', 64 ) ) )['ok'] );
		$this->assertSame( array(), $this->seen );
		$this->assertTrue( $this->verify()['ok'] );
		$r = $this->verify();
		$this->assertFalse( $r['ok'] );
		$this->assertSame( 'replay', $r['reason'] );
	}

	public function test_revoked_and_unknown_key() {
		$this->keys[ self::KEY_ID ]['status'] = 'revoked';
		$this->assertSame( 'revoked', $this->verify()['reason'] );
		$this->assertSame( 'unknown_key', $this->verify( array( 'key_id' => str_repeat( 'f', 32 ) ) )['reason'] );
	}

	public function test_missing_and_malformed_headers() {
		foreach ( array( 'key_id', 'timestamp', 'signature' ) as $h ) {
			$this->assertSame( 'missing_headers', $this->verify( array( $h => null ) )['reason'], $h );
			$this->assertSame( 'missing_headers', $this->verify( array( $h => '' ) )['reason'], $h );
		}
		$this->assertSame( 'malformed_headers', $this->verify( array( 'timestamp' => '12.5' ) )['reason'] );
		$this->assertSame( 'malformed_headers', $this->verify( array( 'signature' => 'zz' ) )['reason'] );
		$this->assertSame( 'malformed_headers', $this->verify( array( 'key_id' => 'short' ) )['reason'] );
		$this->assertSame( 'malformed_headers', $this->verify( array( 'key_id' => self::KEY_ID . "\n" ) )['reason'] );
	}
}
