<?php
/**
 * Customer facts for conditions. `null` means "not loaded / unknown": a condition that needs it then FAILS (fail closed).
 *
 * @package DrWallet
 */

namespace DrWallet\Rules;

use DrWallet\Money;

final class Customer {

	/** @var int 0 = guest. */
	public $id;
	/** @var string[] */
	public $roles;
	/** @var int|null Completed orders. */
	public $completed_orders;
	/** @var Money|null Sum of completed order totals in the store currency. */
	public $lifetime_spend;
	/** @var array<string,Money>|null Wallet balances by currency. */
	public $balances;

	/**
	 * @param string[]              $roles
	 * @param array<string,Money>|null $balances
	 */
	public function __construct( int $id = 0, array $roles = array(), ?int $completedOrders = null, ?Money $lifetimeSpend = null, ?array $balances = null ) {
		$this->id               = max( 0, $id );
		$this->roles            = array_values( array_map( 'strval', $roles ) );
		$this->completed_orders = $completedOrders;
		$this->lifetime_spend   = $lifetimeSpend;
		$this->balances         = $balances;
	}

	public function isGuest(): bool {
		return $this->id <= 0;
	}
}
