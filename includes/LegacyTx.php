<?php
/**
 * The two layouts of the wallet history table (`woo_wallet_transactions`), read and written the same way. Pure.
 *
 * Old wallet layout (live shops): `type` = credit | debit, `category` = what it was (topup, cashback, purchase,
 * partial_payment, transfer, other...), `mode` = a number (tinyint, always 0). Older variants have only one of
 * `type` / `category`, holding credit | debit. The table this plugin creates has `type`, `category` and a text `mode`.
 *
 * Rule: credit | debit goes in `type` when it exists (else in `category`); `category` (when `type` exists) gets the
 * kind; `mode` is written only when it is a text column. Readers take credit | debit from `type` first, then
 * `category`, and ignore a numeric `mode`.
 *
 * @package DrWallet
 */

namespace DrWallet;

final class LegacyTx {

	/** Kinds that are spending on orders (old wallet names). */
	const SPEND_KINDS = array( 'purchase', 'partial_payment' );

	/** Kind written for a migration credit. */
	const MIGRATION_KIND = 'migration';

	/** Our mode -> the old wallet's category name. */
	const KIND_MAP = array(
		'wallet_topup'     => 'topup',
		'wallet_cashback'  => 'cashback',
		'wallet_payment'   => 'purchase',
		'wallet_transfer'  => 'transfer',
		'wallet_migration' => 'migration',
	);

	/** Category ("kind") for one of our modes: the old wallet's name when there is one, else the mode without `wallet_`. */
	public static function kind( ?string $mode ): string {
		$mode = (string) $mode;
		if ( isset( self::KIND_MAP[ $mode ] ) ) {
			return self::KIND_MAP[ $mode ];
		}
		if ( 0 === strpos( $mode, 'wallet_' ) && strlen( $mode ) > 7 ) {
			return substr( substr( $mode, 7 ), 0, 32 );
		}
		return 'other';
	}

	/**
	 * Row to insert, shaped for this table.
	 *
	 * @param array                $data  Ledger row: category = credit | debit, mode, ...
	 * @param string[]             $cols  Columns of the table.
	 * @param array<string,string> $types Column => SQL type (SHOW COLUMNS `Type`).
	 */
	public static function shape( array $data, array $cols, array $types ): array {
		$dir  = isset( $data['category'] ) ? (string) $data['category'] : '';
		$mode = isset( $data['mode'] ) ? (string) $data['mode'] : null;
		if ( in_array( 'type', $cols, true ) ) {
			$data['type'] = $dir;
			if ( in_array( 'category', $cols, true ) ) {
				$data['category'] = self::kind( $mode );
			}
		}
		if ( array_key_exists( 'mode', $data ) && ( ! in_array( 'mode', $cols, true ) || ! self::isText( isset( $types['mode'] ) ? $types['mode'] : '' ) ) ) {
			unset( $data['mode'] ); // A numeric `mode` (old wallet) keeps its default; a name would be stored as 0.
		}
		return array_intersect_key( $data, array_flip( $cols ) );
	}

	/** credit | debit of a row ('' when neither column says so). */
	public static function direction( array $row ): string {
		foreach ( array( 'type', 'category' ) as $c ) {
			$v = isset( $row[ $c ] ) ? strtolower( trim( (string) $row[ $c ] ) ) : '';
			if ( 'credit' === $v || 'debit' === $v ) {
				return $v;
			}
		}
		return '';
	}

	/** Text mode of a row, or null (missing, empty or a number from the old wallet). */
	public static function mode( array $row ): ?string {
		$v = isset( $row['mode'] ) ? trim( (string) $row['mode'] ) : '';
		return '' === $v || ctype_digit( $v ) ? null : $v;
	}

	/** True for a character column type (varchar, char, text, enum...). */
	public static function isText( string $sqlType ): bool {
		return 1 === preg_match( '/char|text|enum|set\(/i', $sqlType );
	}

	/**
	 * SQL pieces for deposits / spent totals on this table, or null when it cannot tell spending apart (no credit/debit
	 * column, or neither a kind nor a text mode). Constants only; no caller input.
	 *
	 * @param string[]             $cols  Columns of the table.
	 * @param array<string,string> $types Column => SQL type.
	 * @return array{credit:string,debit:string,deposit:string,spent:string}|null
	 */
	public static function totalsSql( array $cols, array $types ): ?array {
		$hasType = in_array( 'type', $cols, true );
		$hasCat  = in_array( 'category', $cols, true );
		$textMode = in_array( 'mode', $cols, true ) && self::isText( isset( $types['mode'] ) ? $types['mode'] : '' );
		// credit|debit from `type`, else from `category`; never one expression mixing both columns (their collations may differ).
		$is = static function ( string $dir ) use ( $hasType, $hasCat ): string {
			if ( $hasType && $hasCat ) {
				return "(type = '" . $dir . "' OR ((type IS NULL OR type NOT IN ('credit','debit')) AND category = '" . $dir . "'))";
			}
			return ( $hasType ? 'type' : 'category' ) . " = '" . $dir . "'";
		};
		if ( ! $hasType && ! $hasCat ) {
			return null;
		}
		$spent   = array();
		$deposit = array();
		if ( $hasType && $hasCat ) {
			$spent[]   = "category IN ('" . implode( "','", self::SPEND_KINDS ) . "')";
			$deposit[] = "(category IS NULL OR category <> '" . self::MIGRATION_KIND . "')";
		}
		if ( $textMode ) {
			$spent[]   = "mode = 'wallet_payment'";
			$deposit[] = "(mode IS NULL OR mode <> 'wallet_migration')";
		}
		if ( empty( $spent ) ) {
			return null;
		}
		return array(
			'credit'  => $is( 'credit' ),
			'debit'   => $is( 'debit' ),
			'deposit' => '(' . implode( ' AND ', $deposit ) . ')',
			'spent'   => '(' . implode( ' OR ', $spent ) . ')',
		);
	}
}
