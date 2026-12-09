<?php
/**
 * Shape of one `GET /me/transactions` item. Pure; tolerant of the legacy wallet column variants
 * (`category` or `type`; `currency`, `mode`, `date` may be absent).
 *
 * @package DrWallet
 */

namespace DrWallet\Api;

use DrWallet\Money;

final class TransactionView {

	const DETAILS_MAX = 200;

	/**
	 * @param array    $row     Raw row.
	 * @param string[] $columns Columns that exist in the table.
	 * @param string   $fallbackCurrency Currency to report when the table has no currency column.
	 */
	public static function row( array $row, array $columns, string $fallbackCurrency ): array {
		// credit | debit: `type` first (old wallet layout: `category` holds the kind), then `category`.
		$cat = \DrWallet\LegacyTx::direction( $row );
		if ( '' === $cat ) {
			foreach ( array( 'category', 'type' ) as $c ) {
				if ( in_array( $c, $columns, true ) && isset( $row[ $c ] ) && '' !== (string) $row[ $c ] ) {
					$cat = strtolower( (string) $row[ $c ] );
					break;
				}
			}
		}
		try {
			$amount = Money::fromNumeric( isset( $row['amount'] ) ? (string) $row['amount'] : '0' )->toDecimalString( 8 );
		} catch ( \InvalidArgumentException $e ) {
			$amount = '0.00000000';
		}
		$details = isset( $row['details'] ) ? (string) $row['details'] : '';
		$details = trim( (string) preg_replace( '/\s+/u', ' ', strip_tags( $details ) ) );
		$details = function_exists( 'mb_substr' ) ? mb_substr( $details, 0, self::DETAILS_MAX ) : substr( $details, 0, self::DETAILS_MAX );
		$cur     = in_array( 'currency', $columns, true ) && ! empty( $row['currency'] ) ? strtoupper( (string) $row['currency'] ) : $fallbackCurrency;
		return array(
			'id'         => (int) ( isset( $row['transaction_id'] ) ? $row['transaction_id'] : 0 ),
			'category'   => 'credit' === $cat ? 'credit' : ( 'debit' === $cat ? 'debit' : $cat ),
			'amount'     => $amount,
			'currency'   => $cur,
			'mode'       => in_array( 'mode', $columns, true ) ? \DrWallet\LegacyTx::mode( $row ) : null, // The old wallet's numeric mode is not a mode.
			'created_at' => isset( $row['date'] ) ? (string) $row['date'] : null,
			'details'    => $details,
		);
	}
}
