<?php
/**
 * Eligible-amount calculator used by the Allocator.
 *
 * @package DrWallet
 */

namespace DrWallet;

interface Eligibility {

	/**
	 * Amount (order currency) a batch with this scope may still pay for.
	 *
	 * @param array|null $scope Normalised scope or null (unrestricted).
	 */
	public function eligible( ?array $scope ): Money;

	/**
	 * Mark an amount as covered so overlapping scopes cannot pay for the same item twice.
	 *
	 * @param array|null $scope  Normalised scope or null.
	 * @param Money      $amount Amount covered (order currency).
	 */
	public function consume( ?array $scope, Money $amount ): void;
}
