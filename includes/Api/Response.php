<?php
/**
 * API response envelope: {ok:true,data:...} or {ok:false,error:{code,message[,fields]}}.
 *
 * @package DrWallet
 */

namespace DrWallet\Api;

final class Response {

	/** @var int */
	public $status;
	/** @var array */
	public $body;
	/** @var array<string,string> */
	public $headers;

	public function __construct( int $status, array $body, array $headers = array() ) {
		$this->status  = $status;
		$this->body    = $body;
		$this->headers = $headers;
	}

	public static function ok( array $data, int $status = 200 ): self {
		return new self( $status, array( 'ok' => true, 'data' => $data ) );
	}

	/** @param array<string,string>|null $fields Field => message (validation errors). */
	public static function error( int $status, string $code, string $message, ?array $fields = null, array $headers = array() ): self {
		$err = array( 'code' => $code, 'message' => $message );
		if ( null !== $fields ) {
			$err['fields'] = $fields;
		}
		return new self( $status, array( 'ok' => false, 'error' => $err ), $headers );
	}
}
