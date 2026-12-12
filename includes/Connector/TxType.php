<?php
/**
 * Stable transaction type codes for the connector (Social shows its own text for each). Pure.
 *
 * A history row says credit|debit and a kind: our `mode` (wallet_topup, wallet_payment...) or, in the old wallet's
 * table layout, the kind name in `category` (topup, purchase, partial_payment...). Both map to one code below.
 *
 * @package DrWallet
 */

namespace DrWallet\Connector;

final class TxType {

	/** Every code this can return. */
	const CODES = array(
		'topup', 'cashback', 'cashback_cancel', 'purchase', 'refund', 'transfer_in', 'transfer_out',
		'withdrawal_hold', 'withdrawal_refund', 'expiry', 'admin_credit', 'admin_debit', 'content_unlock',
		'migration', 'code_credit', 'gift_card', 'signup', 'review', 'visit', 'referral', 'other_credit', 'other_debit',
	);

	/**
	 * @param string      $direction credit|debit.
	 * @param string|null $kind      Our mode (wallet_...) or the old wallet's kind name; null/'' = unknown.
	 */
	public static function of( string $direction, ?string $kind ): string {
		$debit = 'debit' === strtolower( $direction );
		$k     = strtolower( trim( (string) $kind ) );
		if ( 0 === strpos( $k, 'wallet_' ) ) {
			$k = substr( $k, 7 );
		}
		switch ( $k ) {
			case 'topup':
				return 'topup';
			case 'cashback':
				return $debit ? 'cashback_cancel' : 'cashback';
			case 'cashback_cancel':
				return 'cashback_cancel';
			case 'payment':
			case 'purchase':
			case 'partial_payment':
				return 'purchase';
			case 'refund':
				return 'refund';
			case 'transfer':
				return $debit ? 'transfer_out' : 'transfer_in';
			case 'withdrawal':
				return $debit ? 'withdrawal_hold' : 'withdrawal_refund';
			case 'expired':
			case 'expiry':
				return 'expiry';
			case 'admin_credit':
				return 'admin_credit';
			case 'admin_debit':
				return 'admin_debit';
			case 'content_unlock':
				return 'content_unlock';
			case 'migration':
				return 'migration';
			case 'coupon':
				return 'code_credit';
			case 'gift_card':
				return 'gift_card';
			case 'signup':
			case 'review':
			case 'visit':
			case 'referral':
				return $k;
		}
		return $debit ? 'other_debit' : 'other_credit';
	}

	/**
	 * Type of a stored history row (both table layouts).
	 *
	 * @param array $row Raw row (type, category, mode).
	 */
	public static function ofRow( array $row ): string {
		$dir  = \DrWallet\LegacyTx::direction( $row );
		$mode = \DrWallet\LegacyTx::mode( $row );
		$kind = $mode;
		if ( null === $kind ) {
			// The old layout: `type` = credit|debit and `category` = the kind.
			$t = isset( $row['type'] ) ? strtolower( (string) $row['type'] ) : '';
			if ( in_array( $t, array( 'credit', 'debit' ), true ) && isset( $row['category'] ) ) {
				$kind = (string) $row['category'];
			}
		}
		return self::of( '' === $dir ? 'credit' : $dir, $kind );
	}
}
