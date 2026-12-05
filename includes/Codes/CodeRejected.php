<?php
/**
 * A code cannot be used right now. `reason` is for logs/admin only; customers always see one generic message.
 *
 * @package DrWallet
 */

namespace DrWallet\Codes;

use DrWallet\WalletException;

class CodeRejected extends WalletException {

	/** @var string */
	public $reason;

	public function __construct( string $reason ) {
		parent::__construct( 'Code rejected: ' . $reason );
		$this->reason = $reason;
	}
}
