<?php
/**
 * Transport-neutral request (built from WP_REST_Request by Rest, or by tests).
 *
 * @package DrWallet
 */

namespace DrWallet\Api;

final class Request {

	/** @var string */
	public $method;
	/** @var string REST route, e.g. `/dr-wallet/v1/me/balance` (no `/wp-json`, no trailing slash). */
	public $route;
	/** @var array Query parameters (URL-decoded). */
	public $query;
	/** @var string Raw body. */
	public $body;
	/** @var array<string,string> Headers keyed by lower-case name. */
	public $headers;
	/** @var array<string,string> Route placeholders, e.g. ['id' => '5']. */
	public $params;

	public function __construct( string $method, string $route, array $query = array(), string $body = '', array $headers = array(), array $params = array() ) {
		$this->method  = strtoupper( $method );
		$this->route   = '/' . trim( $route, '/' );
		$this->query   = $query;
		$this->body    = $body;
		$this->headers = array_change_key_case( $headers, CASE_LOWER );
		$this->params  = $params;
	}

	public function header( string $name ): string {
		$k = strtolower( $name );
		return isset( $this->headers[ $k ] ) && is_string( $this->headers[ $k ] ) ? $this->headers[ $k ] : '';
	}
}
