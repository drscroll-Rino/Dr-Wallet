<?php
/**
 * What GiftIssuer needs from the shop for ONE buyer order (WooCommerce in production, a fake in tests).
 *
 * @package DrWallet
 */

namespace DrWallet\Codes;

interface GiftPort {

	/**
	 * Atomically claim the right to issue for this order and set the order's issued marker. False when another
	 * request already claimed it (now or earlier): the caller must then create nothing.
	 */
	public function lock(): bool;

	/**
	 * Unpaid, inactive order on the recipient's account holding the lines (no email is sent yet).
	 *
	 * @param array[] $lines Each: product_id, variation_id, qty.
	 * @return int Order id.
	 * @throws \Throwable When it cannot be created.
	 */
	public function createRecipientOrder( int $recipient, array $lines ): int;

	/** Remove a recipient order created in this run (rollback). */
	public function discardRecipientOrder( int $orderId ): void;

	/**
	 * One single-use gift code for the line.
	 *
	 * @return array{id:int,plain:string} The plaintext exists in memory only.
	 * @throws \Throwable When it cannot be created.
	 */
	public function createCode( array $line ): array;

	/** Disable a code created in this run (rollback). */
	public function disableCode( int $codeId ): void;

	/**
	 * Persist the outcome on the buyer order: marker "done", the sealed codes, the recipient order ids.
	 *
	 * @param array $result orders: array[] (id, recipient, lines); codes: array[] (id, plain, email, product_id, variation_id).
	 * @throws \Throwable When it cannot be saved (everything is then rolled back).
	 */
	public function commit( array $result ): void;

	/** Mark the buyer order as failed (nothing was issued) so a person can retry. No plaintext in $reason. */
	public function fail( string $reason ): void;

	/** After commit: mark the recipient orders paid + processing and send the emails. Never throws. */
	public function activate( array $result ): void;
}
