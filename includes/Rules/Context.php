<?php
/**
 * Everything around the cart that the engine needs: the rules, "now" (in the site time zone), the payment method chosen so
 * far, the shipping destination, and what the Phase 3 discount code already took.
 *
 * @package DrWallet
 */

namespace DrWallet\Rules;

use DrWallet\Money;

final class Context {

	const WALLET_GATEWAY = 'dr_wallet';

	/** @var Rule[] */
	public $rules;
	/** @var \DateTimeImmutable */
	public $now;
	/** @var string|null Chosen gateway id; null = not chosen yet (payment conditions then do not match). */
	public $payment_method;
	/** @var string Upper-case ISO country or ''. */
	public $shipping_country;
	/** @var string */
	public $shipping_city;
	/** @var bool A Phase 3 cart discount code is applied to this cart. */
	public $code_applied;
	/** @var Money What that code takes (already a negative fee). */
	public $code_discount;
	/** @var array<string,bool>|null type => enabled; null = every type enabled. */
	public $enabled_types;

	/**
	 * @param Rule[] $rules
	 * @param array  $o payment_method, shipping_country, shipping_city, code_applied, code_discount (Money), enabled_types.
	 */
	public function __construct( array $rules, \DateTimeImmutable $now, array $o = array() ) {
		$this->rules            = array_values( $rules );
		$this->now              = $now;
		$pm                     = isset( $o['payment_method'] ) ? trim( (string) $o['payment_method'] ) : '';
		$this->payment_method   = '' === $pm ? null : $pm;
		$this->shipping_country = strtoupper( trim( (string) ( isset( $o['shipping_country'] ) ? $o['shipping_country'] : '' ) ) );
		$this->shipping_city    = trim( (string) ( isset( $o['shipping_city'] ) ? $o['shipping_city'] : '' ) );
		$this->code_applied     = ! empty( $o['code_applied'] );
		$this->code_discount    = isset( $o['code_discount'] ) && $o['code_discount'] instanceof Money ? $o['code_discount'] : Money::zero();
		$this->enabled_types    = isset( $o['enabled_types'] ) && is_array( $o['enabled_types'] ) ? $o['enabled_types'] : null;
	}

	public function typeEnabled( string $type ): bool {
		return null === $this->enabled_types || ! empty( $this->enabled_types[ $type ] );
	}
}
