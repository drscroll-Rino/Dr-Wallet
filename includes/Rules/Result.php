<?php
/**
 * Output of the engine: what was applied (per rule and per line), what was skipped and why, and the shipping adjustment.
 *
 * @package DrWallet
 */

namespace DrWallet\Rules;

use DrWallet\Money;

final class Result {

	/** @var array[] Each: rule_id, name, type, amount (Money), lines (key => Money). Priority order. */
	private $applied = array();
	/** @var array[] Each: rule_id, name, type, reason, detail. */
	private $skipped = array();
	/** @var array<int,string[]> Free-shipping rule id => method ids it covers (empty = every method). */
	private $shipping = array();

	public function addApplied( int $ruleId, string $name, string $type, Money $amount, array $lines ): void {
		$this->applied[] = array( 'rule_id' => $ruleId, 'name' => $name, 'type' => $type, 'amount' => $amount, 'lines' => $lines );
	}

	public function addSkipped( int $ruleId, string $name, string $type, string $reason, string $detail = '' ): void {
		$this->skipped[] = array( 'rule_id' => $ruleId, 'name' => $name, 'type' => $type, 'reason' => $reason, 'detail' => $detail );
	}

	/** @param string[] $methods */
	public function addFreeShipping( int $ruleId, array $methods ): void {
		$this->shipping[ $ruleId ] = array_values( $methods );
	}

	/** @return array[] */
	public function applied(): array {
		return $this->applied;
	}

	/** @return array[] */
	public function skipped(): array {
		return $this->skipped;
	}

	/** @return string|null The skip reason of a rule id, if it was skipped. */
	public function skipReason( int $ruleId ): ?string {
		foreach ( $this->skipped as $s ) {
			if ( $s['rule_id'] === $ruleId ) {
				return $s['reason'];
			}
		}
		return null;
	}

	public function total(): Money {
		$t = Money::zero();
		foreach ( $this->applied as $a ) {
			$t = $t->add( $a['amount'] );
		}
		return $t;
	}

	/** @return array<string,Money> Discount per cart line key (all applied rules together). */
	public function lines(): array {
		$out = array();
		foreach ( $this->applied as $a ) {
			foreach ( $a['lines'] as $k => $m ) {
				$out[ $k ] = isset( $out[ $k ] ) ? $out[ $k ]->add( $m ) : $m;
			}
		}
		return $out;
	}

	/** @return array<int,string[]> */
	public function shippingRules(): array {
		return $this->shipping;
	}

	public function freeShipping(): bool {
		return ! empty( $this->shipping );
	}

	/** Does a free-shipping rule cover this shipping method id (flat_rate, free_shipping, ...)? */
	public function freeForMethod( string $methodId ): bool {
		foreach ( $this->shipping as $methods ) {
			if ( empty( $methods ) || in_array( $methodId, $methods, true ) ) {
				return true;
			}
		}
		return false;
	}

	/** JSON-safe form (session, admin debug, order meta source). */
	public function toArray(): array {
		$applied = array();
		foreach ( $this->applied as $a ) {
			$lines = array();
			foreach ( $a['lines'] as $k => $m ) {
				if ( $m->isPositive() ) {
					$lines[ (string) $k ] = $m->toDecimalString( 2 );
				}
			}
			$applied[] = array( 'rule_id' => $a['rule_id'], 'name' => $a['name'], 'type' => $a['type'], 'amount' => $a['amount']->toDecimalString( 2 ), 'lines' => $lines );
		}
		return array(
			'total'    => $this->total()->toDecimalString( 2 ),
			'applied'  => $applied,
			'skipped'  => $this->skipped,
			'shipping' => array( 'free' => $this->freeShipping(), 'rules' => $this->shipping ),
		);
	}

	/**
	 * What the order stores in `_dr_wallet_rules`: rule ids and amounts (no per-line detail, no skipped list).
	 *
	 * @return array{currency:string,total:string,rules:array[],free_shipping_rules:int[]}
	 */
	public function orderRecord( string $currency ): array {
		$rules = array();
		foreach ( $this->applied as $a ) {
			if ( $a['amount']->isPositive() ) {
				$rules[] = array( 'id' => $a['rule_id'], 'name' => $a['name'], 'type' => $a['type'], 'amount' => $a['amount']->toDecimalString( 2 ) );
			}
		}
		return array(
			'currency'            => $currency,
			'total'               => $this->total()->toDecimalString( 2 ),
			'rules'               => $rules,
			'free_shipping_rules' => array_keys( $this->shipping ),
		);
	}
}
