<?php
/**
 * WordPress glue: registers the `dr-wallet/v1` routes and converts WP_REST_Request / Response.
 *
 * Authentication is NOT a WordPress permission callback: every route uses `__return_true` and the Handler
 * performs feature flag, HMAC verification, rate limit and scope check BEFORE any endpoint code runs, so that
 * every failure uses the one JSON envelope (a WP_Error from a permission callback would not).
 * NOT unit-tested (needs WordPress); the pipeline itself is covered through Handler.
 *
 * @package DrWallet
 */

namespace DrWallet\Api;

final class Rest {

	const NAMESPACE = 'dr-wallet/v1';

	/** @var callable fn(): Handler */
	private $handler;

	public function __construct( callable $handler ) {
		$this->handler = $handler;
	}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	public function routes(): void {
		$routes = array(
			array( '/me/balance', 'GET', 'me.balance' ),
			array( '/me/transactions', 'GET', 'me.transactions' ),
			array( '/company', 'GET', 'company' ),
			array( '/me/codes/redeem', 'POST', 'me.codes.redeem' ),
			array( '/admin/adjust', 'POST', 'admin.adjust' ),
			array( '/admin/withdrawals/(?P<id>\d+)/decide', 'POST', 'admin.withdrawal_decide' ),
		);
		foreach ( $routes as $r ) {
			$id = $r[2];
			register_rest_route(
				self::NAMESPACE,
				$r[0],
				array(
					'methods'             => $r[1],
					'callback'            => function ( $request ) use ( $id ) {
						return $this->dispatch( $id, $request );
					},
					'permission_callback' => '__return_true', // See class doc: the Handler authenticates.
				)
			);
		}
	}

	/** @param \WP_REST_Request $request */
	public function dispatch( string $routeId, $request ) {
		$query = (array) $request->get_query_params();
		unset( $query['rest_route'] ); // Present with plain permalinks; it is not part of the signed query.
		$headers = array();
		foreach ( array( 'X-DrWallet-Key-Id', 'X-DrWallet-Timestamp', 'X-DrWallet-Signature' ) as $h ) {
			$v = $request->get_header( $h );
			if ( is_string( $v ) ) {
				$headers[ $h ] = $v;
			}
		}
		$res  = call_user_func( $this->handler )->handle(
			$routeId,
			new Request( (string) $request->get_method(), (string) $request->get_route(), $query, (string) $request->get_body(), $headers, (array) $request->get_url_params() )
		);
		$out = new \WP_REST_Response( $res->body, $res->status );
		$out->header( 'Cache-Control', 'no-store' );
		foreach ( $res->headers as $k => $v ) {
			$out->header( $k, $v );
		}
		return $out;
	}
}
