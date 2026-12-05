<?php
/**
 * Rule conditions (all optional, AND-ed). Pure. check() returns null when every condition holds, else the first failing
 * reason code. Missing customer facts (null) FAIL closed; no payment method chosen yet fails the payment conditions.
 *
 * Reasons: condition_audience, condition_role, condition_customer, condition_first_order, condition_lifetime_spend,
 * condition_payment_unknown, condition_payment_method, condition_wallet_payment, condition_shipping_country,
 * condition_shipping_city, condition_wallet_balance.
 *
 * @package DrWallet
 */

namespace DrWallet\Rules;

use DrWallet\Money;

final class Conditions {

	/**
	 * @param bool $display Storefront preview (product page): checkout-time conditions (payment, shipping) are ignored and
	 *                      unknown customer facts pass, so the tier table is shown whenever it MAY apply.
	 */
	public static function check( array $c, Customer $customer, Context $ctx, bool $display = false ): ?string {
		if ( empty( $c ) ) {
			return null;
		}
		$aud = isset( $c['audience'] ) ? $c['audience'] : 'any';
		if ( ( 'logged_in' === $aud && $customer->isGuest() ) || ( 'guests' === $aud && ! $customer->isGuest() ) ) {
			return 'condition_audience';
		}
		if ( ! empty( $c['roles'] ) && ! array_intersect( $c['roles'], $customer->roles ) ) {
			return 'condition_role';
		}
		if ( ! empty( $c['customer_ids'] ) && ! in_array( $customer->id, $c['customer_ids'], true ) ) {
			return 'condition_customer';
		}
		if ( ! empty( $c['first_order'] ) ) {
			if ( $customer->isGuest() ) {
				return 'condition_first_order'; // A guest's history cannot be verified.
			}
			if ( null === $customer->completed_orders ? ! $display : $customer->completed_orders > 0 ) {
				return 'condition_first_order';
			}
		}
		if ( isset( $c['min_lifetime_spend'] ) && Money::fromDecimalString( (string) $c['min_lifetime_spend'] )->isPositive() ) {
			if ( null === $customer->lifetime_spend ) {
				if ( ! $display ) {
					return 'condition_lifetime_spend';
				}
			} elseif ( $customer->lifetime_spend->compare( Money::fromDecimalString( (string) $c['min_lifetime_spend'] ) ) < 0 ) {
				return 'condition_lifetime_spend';
			}
		}
		$wb = isset( $c['wallet_balance'] ) && is_array( $c['wallet_balance'] ) ? $c['wallet_balance'] : array();
		if ( ! empty( $wb['currency'] ) && Money::fromDecimalString( (string) $wb['min'] )->isPositive() ) {
			$bal = null !== $customer->balances && isset( $customer->balances[ $wb['currency'] ] ) ? $customer->balances[ $wb['currency'] ] : null;
			if ( null === $bal ? ! $display : $bal->compare( Money::fromDecimalString( (string) $wb['min'] ) ) < 0 ) {
				return 'condition_wallet_balance';
			}
		}
		if ( $display ) {
			return null;
		}
		if ( ! empty( $c['payment_methods'] ) || ! empty( $c['wallet_payment_only'] ) ) {
			if ( null === $ctx->payment_method ) {
				return 'condition_payment_unknown';
			}
			if ( ! empty( $c['payment_methods'] ) && ! in_array( $ctx->payment_method, $c['payment_methods'], true ) ) {
				return 'condition_payment_method';
			}
			if ( ! empty( $c['wallet_payment_only'] ) && Context::WALLET_GATEWAY !== $ctx->payment_method ) {
				return 'condition_wallet_payment';
			}
		}
		if ( ! empty( $c['shipping_countries'] ) && ! in_array( $ctx->shipping_country, $c['shipping_countries'], true ) ) {
			return 'condition_shipping_country';
		}
		if ( ! empty( $c['shipping_cities'] ) && ! in_array( RuleConfig::lower( trim( $ctx->shipping_city ) ), array_map( array( RuleConfig::class, 'lower' ), $c['shipping_cities'] ), true ) ) {
			return 'condition_shipping_city';
		}
		return null;
	}

	/**
	 * What customer data the rules need, so the WooCommerce glue only runs the queries that matter.
	 *
	 * @param Rule[] $rules
	 * @return array{orders:bool,spend:bool,balances:bool,payment:bool}
	 */
	public static function needs( array $rules ): array {
		$n = array( 'orders' => false, 'spend' => false, 'balances' => false, 'payment' => false );
		foreach ( $rules as $r ) {
			$c = $r->conditions();
			if ( ! empty( $c['first_order'] ) ) {
				$n['orders'] = true;
			}
			if ( ! empty( $c['min_lifetime_spend'] ) && '0' !== (string) $c['min_lifetime_spend'] ) {
				$n['spend'] = true;
			}
			if ( ! empty( $c['wallet_balance']['currency'] ) ) {
				$n['balances'] = true;
			}
			if ( ! empty( $c['payment_methods'] ) || ! empty( $c['wallet_payment_only'] ) ) {
				$n['payment'] = true;
			}
		}
		return $n;
	}
}
