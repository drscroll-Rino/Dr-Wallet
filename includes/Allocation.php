<?php
/**
 * Result of an allocation: which batches pay how much.
 *
 * @package DrWallet
 */

namespace DrWallet;

final class Allocation {

	/** @var array[] Each: batch_id(int), currency(string), batch_amount(Money), order_amount(Money). */
	private $lines;

	/** @var Money */
	private $total;

	/** @var string */
	private $orderCurrency;

	/** @var string */
	private $rate;

	public function __construct( string $orderCurrency, array $lines, string $rate = '' ) {
		$this->orderCurrency = $orderCurrency;
		$this->lines         = $lines;
		$this->rate          = $rate;
		$total               = Money::zero();
		foreach ( $lines as $l ) {
			$total = $total->add( $l['order_amount'] );
		}
		$this->total = $total;
	}

	/** Total covered, in order currency. */
	public function total(): Money {
		return $this->total;
	}

	public function orderCurrency(): string {
		return $this->orderCurrency;
	}

	/** @return array[] */
	public function lines(): array {
		return $this->lines;
	}

	public function isEmpty(): bool {
		return array() === $this->lines;
	}

	/** JSON-safe form stored in order meta `_dr_wallet_allocation`. */
	public function toArray(): array {
		$lines = array();
		foreach ( $this->lines as $l ) {
			$lines[] = array(
				'batch_id'     => (int) $l['batch_id'],
				'currency'     => $l['currency'],
				'batch_amount' => $l['batch_amount']->toDecimalString(),
				'order_amount' => $l['order_amount']->toDecimalString(),
			);
		}
		return array(
			'order_currency' => $this->orderCurrency,
			'rate'           => $this->rate,
			'total'          => $this->total->toDecimalString(),
			'lines'          => $lines,
		);
	}

	public static function fromArray( array $data ): self {
		$lines = array();
		foreach ( (array) ( isset( $data['lines'] ) ? $data['lines'] : array() ) as $l ) {
			$lines[] = array(
				'batch_id'     => (int) $l['batch_id'],
				'currency'     => Currency::normalize( (string) $l['currency'] ),
				'batch_amount' => Money::fromDecimalString( (string) $l['batch_amount'] ),
				'order_amount' => Money::fromDecimalString( (string) $l['order_amount'] ),
			);
		}
		return new self(
			Currency::normalize( (string) ( isset( $data['order_currency'] ) ? $data['order_currency'] : '' ) ),
			$lines,
			isset( $data['rate'] ) ? (string) $data['rate'] : ''
		);
	}
}
