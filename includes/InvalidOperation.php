<?php
/**
 * The operation is not valid in the current state (self transfer, withdrawal not pending, ...).
 *
 * @package DrWallet
 */

namespace DrWallet;

class InvalidOperation extends WalletException {
}
