<?php
namespace DrWallet\Tests\Support;

use DrWallet\Api\Handler;
use DrWallet\Api\Keys;
use DrWallet\Api\Request;
use DrWallet\Api\Response;
use DrWallet\Api\Signature;

/**
 * Whole API pipeline on in-memory stores with a controllable clock. Users 1..9 exist.
 * The "site secret" is generated per instance from random_bytes (nothing secret-like is committed).
 */
class ApiHarness {

	public $factory;
	public $keyStore;
	public $keys;
	public $cache;
	public $tx;
	public $handler;
	public $codes;
	public $unix;
	public $features  = true;
	public $rateLimit = 120;
	public $codesAllowed = true;
	public $attemptsMax  = 5;
	public $notified  = array();
	public $log       = array();

	public function __construct() {
		$this->factory  = new Factory();
		$this->unix     = strtotime( $this->factory->now . ' UTC' );
		$this->keyStore = new MemoryKeyStore();
		$site           = bin2hex( random_bytes( 32 ) );
		$this->keys     = new Keys(
			$this->keyStore,
			static function () use ( $site ) {
				return $site;
			},
			function () {
				return gmdate( 'Y-m-d H:i:s', $this->unix );
			}
		);
		$this->cache    = new ArrayCache();
		$this->tx       = new FakeTxReader();
		$this->codes    = new \DrWallet\Codes\CodeService(
			$this->factory->ledger,
			new MemoryCodeStore(),
			array(
				'secret' => static function () {
					return str_repeat( 'k', 32 );
				},
				'random' => static function ( $bytes ) {
					return random_bytes( $bytes );
				},
				'can'    => static function () {
					return true;
				},
			)
		);
		$this->handler  = new Handler(
			array(
				'codes'         => $this->codes,
					'codes_allowed' => function () {
						return $this->codesAllowed;
					},
					'throttle'      => new \DrWallet\Codes\AttemptThrottle(
						function ( string $k ) {
							return $this->cache->get( 'throttle:' . $k );
						},
						function ( string $k, array $v, int $ttl ) {
							$this->cache->set( 'throttle:' . $k, $v, $ttl );
						},
						function () {
							return $this->unix;
						},
						$this->attemptsMax,
						\DrWallet\Codes\RateLimiter::DEFAULT_WINDOW
					),
				'features'    => function () {
					return $this->features;
				},
				'keys'        => $this->keys,
				'cache'       => $this->cache,
				'clock'       => function () {
					return $this->unix;
				},
				'rate_limit'  => function () {
					return $this->rateLimit;
				},
				'ledger'      => $this->factory->ledger,
				'store'       => $this->factory->store,
				'tx_reader'   => $this->tx,
				'user_exists' => static function ( int $id ) {
					return $id >= 1 && $id <= 9;
				},
				'notifier'    => function ( array $d ) {
					$this->notified[] = $d;
				},
				'logger'      => function ( string $m ) {
					$this->log[] = $m;
				},
			)
		);
	}

	/** @return array{key_id:string,secret:string,id:int} */
	public function key( array $scopes, string $label = 'test' ): array {
		return $this->keys->create( $label, $scopes, 1 );
	}

	public function request( array $key, string $method, string $route, array $query = array(), string $body = '', array $params = array(), ?int $timestamp = null ): Request {
		$ts  = (string) ( null === $timestamp ? $this->unix : $timestamp );
		$sig = Signature::sign( $key['secret'], $method, Signature::pathWithQuery( $route, $query ), $ts, $body );
		return new Request(
			$method,
			$route,
			$query,
			$body,
			array(
				'X-DrWallet-Key-Id'    => $key['key_id'],
				'X-DrWallet-Timestamp' => $ts,
				'X-DrWallet-Signature' => $sig,
			),
			$params
		);
	}

	public function call( string $routeId, Request $r ): Response {
		return $this->handler->handle( $routeId, $r );
	}

	public function get( array $key, string $routeId, string $route, array $query = array() ): Response {
		return $this->call( $routeId, $this->request( $key, 'GET', $route, $query ) );
	}

	public function post( array $key, string $routeId, string $route, array $body, array $params = array() ): Response {
		return $this->call( $routeId, $this->request( $key, 'POST', $route, array(), (string) json_encode( $body ), $params ) );
	}
}
