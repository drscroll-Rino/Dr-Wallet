<?php
/**
 * The discount rule engine. PURE: the cart, the customer, the context (rules, now, payment method, destination, code) go
 * in; a Result comes out. No WordPress, no database, no clock.
 *
 * Order: rules by priority (lower first, then id). For each rule the gates run in this order and the FIRST failing one is
 * the recorded skip reason: invalid_config, disabled, type_disabled, outside_window, code_applied, condition_*,
 * not_stackable; then the type's math (no_match, below_min_tier, bogo_not_met, bundle_incomplete, bundle_not_cheaper,
 * below_min_subtotal, zero_discount).
 *
 * Stacking: once a NON-stackable rule applied, later non-stackable rules are skipped (`not_stackable`); stackable rules
 * keep combining. A later rule works on what is LEFT of every line (line total minus the discounts so far), so no line
 * goes below zero and a rule never discounts more than its eligible base. When a Phase 3 code is applied and the rule is
 * allowed to combine with codes, the rules together can never take more than the cart holds after the code.
 *
 * @package DrWallet
 */

namespace DrWallet\Rules;

use DrWallet\Money;

final class Engine {

	public static function evaluate( CartSnapshot $cart, Customer $customer, Context $ctx ): Result {
		$rules = $ctx->rules;
		usort(
			$rules,
			static function ( Rule $a, Rule $b ) {
				return array( $a->priority, $a->id ) <=> array( $b->priority, $b->id );
			}
		);
		$work = array();
		foreach ( $cart->lines() as $k => $l ) {
			$work[ $k ] = array( 'line' => $l, 'rem' => $l->line_total );
		}
		$subtotal = $cart->subtotal();
		$result   = new Result();
		$blocked  = false; // A non-stackable rule has applied.

		foreach ( $rules as $rule ) {
			$gate = self::gate( $rule, $customer, $ctx, $blocked );
			if ( null !== $gate ) {
				$result->addSkipped( $rule->id, $rule->name, $rule->type, $gate[0], $gate[1] );
				continue;
			}
			$cfg = $rule->config;
			try {
				if ( 'free_shipping' === $rule->type ) {
					if ( Money::fromDecimalString( $cfg['min_subtotal'] )->isPositive() && $subtotal->compare( Money::fromDecimalString( $cfg['min_subtotal'] ) ) < 0 ) {
						$result->addSkipped( $rule->id, $rule->name, $rule->type, 'below_min_subtotal' );
						continue;
					}
					$result->addFreeShipping( $rule->id, $cfg['methods'] );
					$result->addApplied( $rule->id, $rule->name, $rule->type, Money::zero(), array() );
					$blocked = $blocked || ! $rule->stackable();
					continue;
				}
				$lines = self::calc( $rule, $work );
				if ( is_array( $lines ) ) {
					$lines = self::fitCode( $lines, $work, $ctx );
				}
			} catch ( \Throwable $e ) {
				$result->addSkipped( $rule->id, $rule->name, $rule->type, 'error', get_class( $e ) );
				continue;
			}
			if ( ! is_array( $lines ) || empty( $lines ) ) {
				$result->addSkipped( $rule->id, $rule->name, $rule->type, is_string( $lines ) ? $lines : 'zero_discount' );
				continue;
			}
			$total = Money::zero();
			foreach ( $lines as $k => $m ) {
				$work[ $k ]['rem'] = $work[ $k ]['rem']->sub( $m );
				$total             = $total->add( $m );
			}
			$result->addApplied( $rule->id, $rule->name, $rule->type, $total, $lines );
			$blocked = $blocked || ! $rule->stackable();
		}
		return $result;
	}

	/** @return array{0:string,1:string}|null [reason, detail] of the first failing gate. */
	private static function gate( Rule $rule, Customer $customer, Context $ctx, bool $blocked ): ?array {
		if ( ! $rule->enabled ) {
			return array( 'disabled', '' );
		}
		if ( ! $rule->valid ) {
			return array( 'invalid_config', '' );
		}
		if ( ! $ctx->typeEnabled( $rule->type ) ) {
			return array( 'type_disabled', '' );
		}
		$st = Windows::status( $rule, $ctx->now );
		if ( Windows::ACTIVE !== $st ) {
			return array( 'outside_window', $st );
		}
		if ( $ctx->code_applied && ! $rule->combineWithCodes() ) {
			return array( 'code_applied', '' );
		}
		$c = Conditions::check( $rule->conditions(), $customer, $ctx );
		if ( null !== $c ) {
			return array( $c, '' );
		}
		if ( $blocked && ! $rule->stackable() ) {
			return array( 'not_stackable', '' );
		}
		return null;
	}

	/** @return array|string */
	private static function calc( Rule $rule, array $work ) {
		switch ( $rule->type ) {
			case 'discount':
				return Calc::discount( $rule->config, $work );
			case 'qty_tiers':
				return Calc::qtyTiers( $rule->config, $work );
			case 'cart_tiers':
				return Calc::cartTiers( $rule->config, $work );
			case 'bogo':
				return Calc::bogo( $rule->config, $work );
			case 'bundle':
				return Calc::bundle( $rule->config, $work );
		}
		return 'invalid_config';
	}

	/**
	 * With a code applied, never take more than the cart still holds after the code's own discount.
	 *
	 * @param array<string,Money> $lines
	 * @return array<string,Money>|string
	 */
	private static function fitCode( array $lines, array $work, Context $ctx ) {
		if ( ! $ctx->code_applied || ! $ctx->code_discount->isPositive() ) {
			return $lines;
		}
		$left = Money::zero();
		foreach ( $work as $row ) {
			$left = $left->add( $row['rem'] );
		}
		$room = Money::max( Money::zero(), $left->sub( $ctx->code_discount ) )->floor2(); // Never round the room up.
		$sum  = Money::zero();
		foreach ( $lines as $m ) {
			$sum = $sum->add( $m );
		}
		if ( $sum->compare( $room ) <= 0 ) {
			return $lines;
		}
		$fit = array_filter(
			Spread::proportional( $lines, $room ),
			static function ( Money $m ) {
				return $m->isPositive();
			}
		);
		return empty( $fit ) ? 'zero_discount' : $fit;
	}
}
