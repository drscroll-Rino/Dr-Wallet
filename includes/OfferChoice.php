<?php
/**
 * One offer per order (feature `one_offer`): which discount and which cashback an order gets. Pure (no WordPress).
 *
 * An offer is array{key:string,label:string,amount:string}. Only offers worth something count. The customer's own
 * choice wins while it is still on offer; otherwise the offer worth the most (ties: the first one listed).
 *
 * @package DrWallet
 */

namespace DrWallet;

final class OfferChoice {

	/** Cashback offers. */
	const CASHBACK_CODE    = 'code';
	const CASHBACK_RULES   = 'rules';
	const CASHBACK_GENERAL = 'general';

	/**
	 * @param array[]     $offers Offers (key, label, amount).
	 * @param string|null $wanted The customer's choice, if any.
	 * @return string|null The chosen key; null when nothing is on offer.
	 */
	public static function pick( array $offers, ?string $wanted ): ?string {
		$best    = null;
		$bestAmt = null;
		foreach ( self::worth( $offers ) as $o ) {
			if ( null !== $wanted && $o['key'] === $wanted ) {
				return $wanted;
			}
			$amt = Money::fromNumeric( (string) $o['amount'] );
			if ( null === $bestAmt || $amt->compare( $bestAmt ) > 0 ) {
				$best    = $o['key'];
				$bestAmt = $amt;
			}
		}
		return $best;
	}

	/**
	 * The offers worth something, each key once.
	 *
	 * @return array[]
	 */
	public static function worth( array $offers ): array {
		$out  = array();
		$seen = array();
		foreach ( $offers as $o ) {
			if ( ! is_array( $o ) || ! isset( $o['key'], $o['amount'] ) || isset( $seen[ (string) $o['key'] ] ) ) {
				continue;
			}
			try {
				$amt = Money::fromNumeric( (string) $o['amount'] );
			} catch ( \Throwable $e ) {
				continue;
			}
			if ( $amt->isPositive() ) {
				$seen[ (string) $o['key'] ] = true;
				$out[]                      = array(
					'key'    => (string) $o['key'],
					'label'  => isset( $o['label'] ) ? (string) $o['label'] : (string) $o['key'],
					'amount' => $amt->toDecimalString( 2 ),
				);
			}
		}
		return $out;
	}

	/** Is this discount key a WooCommerce coupon? */
	public static function isCoupon( ?string $key ): bool {
		return null !== $key && 0 === strpos( $key, 'coupon:' );
	}

	/**
	 * Which order cashback parts are paid under a stored choice: code (the discount code's cashback), rules (cashback
	 * rules) and general (the general cashback). '' = no choice stored (the feature was off): everything, as before.
	 *
	 * @return array{code:bool,rules:bool,general:bool}
	 */
	public static function cashbackParts( string $pick ): array {
		if ( '' === $pick ) {
			return array( 'code' => true, 'rules' => true, 'general' => true );
		}
		return array(
			'code'    => self::CASHBACK_CODE === $pick,
			'rules'   => self::CASHBACK_RULES === $pick,
			'general' => self::CASHBACK_GENERAL === $pick,
		);
	}
}
