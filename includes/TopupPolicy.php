<?php
/**
 * Pure top-up decisions: amount limits, gateway allow-list, coupons, credit check, credit triggers.
 * The WooCommerce glue (Topup) only gathers the facts and applies these answers.
 *
 * @package DrWallet
 */

namespace DrWallet;

final class TopupPolicy {

	/** The wallet gateway can never pay a top-up (it would turn scoped/expiring balance into fresh open credit). */
	const NEVER_GATEWAY = 'dr_wallet';

	/**
	 * Default gateways where nothing is collected online: the order is credited when an admin moves it on.
	 * Sites extend it through the filter `dr_wallet_offline_gateways` (Topup::offlineGateways()).
	 */
	const OFFLINE = array( 'bacs', 'cheque', 'cod' );

	/**
	 * Default gateways whose `processing` status means "an admin confirmed the money" (never cash on delivery, which enters
	 * processing before any cash exists). Filter: `dr_wallet_topup_processing_gateways` (Topup::processingGateways()).
	 */
	const PROCESSING_CONFIRMS = array( 'bacs', 'cheque' );

	/**
	 * A gateway-id list from a filter: strings only, trimmed, non-empty, unique. Anything that is not an array falls back to
	 * the default, so a broken filter cannot empty or widen a list by accident.
	 *
	 * @param mixed    $raw        Filter result.
	 * @param string[] $fallback   Default list.
	 * @param bool     $dropWallet Remove the wallet gateway (lists that would mark it as an offline / confirmed payment).
	 *                             Keep false for deny-lists, where a site may deliberately list the wallet gateway.
	 * @return string[]
	 */
	public static function idList( $raw, array $fallback, bool $dropWallet = true ): array {
		if ( ! is_array( $raw ) ) {
			return array_values( $fallback );
		}
		$out = array();
		foreach ( $raw as $id ) {
			if ( ! is_string( $id ) ) {
				continue;
			}
			$id = trim( $id );
			if ( '' !== $id && ! ( $dropWallet && self::NEVER_GATEWAY === $id ) && ! in_array( $id, $out, true ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/**
	 * Amount the customer typed against the configured limits (same numbers in every currency, no conversion).
	 *
	 * @return array{amount:?Money,error:string} error: ''|invalid|too_small|too_large. An unreadable limit fails closed.
	 */
	public static function amount( string $raw, string $min, string $max ): array {
		$m = SettingsValidator::decimal( $raw );
		if ( null === $m || ! $m->isPositive() ) {
			return array( 'amount' => null, 'error' => 'invalid' );
		}
		if ( ! $m->equals( Money::fromDecimalString( $m->toDecimalString( 2 ) ) ) ) {
			return array( 'amount' => null, 'error' => 'invalid' ); // The order fee has 2 decimals; never round the credit.
		}
		$lo = SettingsValidator::decimal( $min );
		if ( null === $lo || $m->compare( $lo ) < 0 ) {
			return array( 'amount' => null, 'error' => 'too_small' );
		}
		$hi = SettingsValidator::decimal( $max );
		if ( null === $hi || $m->compare( $hi ) > 0 ) {
			return array( 'amount' => null, 'error' => 'too_large' );
		}
		return array( 'amount' => $m, 'error' => '' );
	}

	/**
	 * Payment gateways offered on a top-up order: the available ones that the admin allowed. Empty allow-list = none.
	 *
	 * @param string[] $availableIds Ids WooCommerce would offer.
	 * @param string[] $allowedIds   dr_wallet_topup_gateways.
	 * @return string[] Ids to keep, in the original order.
	 */
	public static function gateways( array $availableIds, array $allowedIds ): array {
		$out = array();
		foreach ( $availableIds as $id ) {
			if ( self::NEVER_GATEWAY !== $id && in_array( $id, $allowedIds, true ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/**
	 * @param string[] $allowedIds Selected gateways.
	 * @param string[] $offline    Offline gateway ids (default OFFLINE).
	 * @return string[] The offline ones (the settings screen warns about them).
	 */
	public static function offlineSelected( array $allowedIds, array $offline = self::OFFLINE ): array {
		return array_values( array_intersect( $allowedIds, $offline ) );
	}

	/**
	 * Coupons on a top-up. Off: every coupon / code is refused. On: allowed (the discount only lowers what is paid).
	 *
	 * @return string 'ok'|'refuse'
	 */
	public static function coupon( bool $allowCoupons ): string {
		return $allowCoupons ? 'ok' : 'refuse';
	}

	/**
	 * Amount to credit: ALWAYS the full amount the customer entered, whatever was paid (a coupon discount becomes free wallet
	 * credit; the gateway charge is paid on top and never credited).
	 */
	public static function creditAmount( Money $entered, Money $paid ): Money {
		return $entered;
	}

	/**
	 * Does the order total match the stored top-up request?
	 *
	 * @param Money $amount       Entered amount.
	 * @param Money $fee          Gateway charge stored with the request.
	 * @param Money $orderTotal   Current order total.
	 * @param bool  $couponsStored Coupons were allowed when the order was created.
	 * @return string 'ok'|'mismatch'
	 */
	public static function totalCheck( Money $amount, Money $fee, Money $orderTotal, bool $couponsStored ): string {
		$expected = $amount->add( $fee );
		if ( $orderTotal->equals( $expected ) ) {
			return 'ok';
		}
		if ( $couponsStored && ! $orderTotal->isNegative() && $orderTotal->compare( $expected ) < 0 ) {
			return 'ok'; // A discount lowered the price; the credit stays the full amount.
		}
		return 'mismatch';
	}

	/**
	 * Which order events may credit a top-up. `payment_complete` and `completed` always. `processing` only for the offline
	 * gateways where an admin reaches it after confirming the money (bacs, cheque): cash on delivery enters `processing`
	 * automatically before any cash is collected, so it is credited at `completed` only.
	 *
	 * @param string[] $processingConfirms Gateways whose processing status confirms the money (default PROCESSING_CONFIRMS).
	 */
	public static function creditsAt( string $gatewayId, string $event, array $processingConfirms = self::PROCESSING_CONFIRMS ): bool {
		if ( 'payment_complete' === $event || 'completed' === $event ) {
			return true;
		}
		return 'processing' === $event && '' !== $gatewayId && in_array( $gatewayId, $processingConfirms, true );
	}
}
