<?php
/**
 * The USD/EGP rate is unset or not positive, so a cross-currency conversion cannot be done.
 *
 * @package DrWallet
 */

namespace DrWallet;

class RateNotConfigured extends WalletException {
}
