<?php
/**
 * Internal: the usage number read before locking is stale; the caller re-reads and retries.
 *
 * @package DrWallet
 */

namespace DrWallet\Codes;

use DrWallet\WalletException;

class CodeConflict extends WalletException {
}
