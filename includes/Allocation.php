<?php
/**
 * Result of an allocation: which batches pay how much.
 *
 * @package DrWallet
 */

namespace DrWallet;

final class Allocation {

	/** @var array[] Each: batch_id(int), currency(string), batch_amount(Money), order_amount(Money), rate(string, optional). */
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

	/** Rate recorded for one line: its own, or the allocation's for lines stored before per-line rates existed. */
	public function lineRate( array $line ): string {
		return isset( $line['rate'] ) && '' !== (string) $line['rate'] ? (string) $line['rate'] : $this->rate;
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
			) + ( isset( $l['rate'] ) ? array( 'rate' => (string) $l['rate'] ) : array() );
		}
		return array(
			'order_currency' => $this->orderCurrency,
			'rate'           => $this->rate,
			'total'          => $this->total->toDecimalString(),
			'lines'          => $lines,
		);
	}

	/**
	 * A stored currency is read back as long as it is a valid code, even if it left the wallet list since: a refund of an
	 * old order must still find its batches.
	 */
	private static function code( string $raw ): string {
		$c = strtoupper( trim( $raw ) );
		if ( Currency::isSupported( $c ) || Currency::isValidCode( $c ) ) {
			return $c;
		}
		throw new \InvalidArgumentException( 'Unsupported currency: ' . $c );
	}

	public static function fromArray( array $data ): self {
		$lines = array();
		foreach ( (array) ( isset( $data['lines'] ) ? $data['lines'] : array() ) as $l ) {
			$lines[] = array(
				'batch_id'     => (int) $l['batch_id'],
				'currency'     => self::code( (string) $l['currency'] ),
				'batch_amount' => Money::fromDecimalString( (string) $l['batch_amount'] ),
				'order_amount' => Money::fromDecimalString( (string) $l['order_amount'] ),
			) + ( isset( $l['rate'] ) && is_scalar( $l['rate'] ) ? array( 'rate' => (string) $l['rate'] ) : array() );
		}
		return new self(
			self::code( (string) ( isset( $data['order_currency'] ) ? $data['order_currency'] : '' ) ),
			$lines,
			isset( $data['rate'] ) ? (string) $data['rate'] : ''
		);
	}
}
