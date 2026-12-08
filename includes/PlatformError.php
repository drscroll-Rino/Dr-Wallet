<?php
/**
 * A refused platform-credit call, with the error code returned to the caller.
 *
 * @package DrWallet
 */

namespace DrWallet;

class PlatformError extends WalletException {

	/** @var string */
	public $errorCode;

	public function __construct( string $code, string $message ) {
		parent::__construct( $message );
		$this->errorCode = $code;
	}
}
