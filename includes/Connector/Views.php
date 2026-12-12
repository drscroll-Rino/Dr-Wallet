<?php
/**
 * Shapes returned to the connector (and sent with events). Pure. Amounts are decimal strings with 2 decimals, dates
 * ISO 8601 UTC ("2026-12-12T10:00:00Z"), types are stable codes (TxType).
 *
 * @package DrWallet
 */

namespace DrWallet\Connector;

use DrWallet\Money;

final class Views {

	/** Money string -> 2 decimals ("0.00" when it cannot be read). */
	public static function money( $v ): string {
		try {
			return Money::fromNumeric( (string) $v )->toDecimalString( 2 );
		} catch ( \Throwable $e ) {
			return '0.00';
		}
	}

	/**
	 * A history row just written by the ledger.
	 *
	 * @param array $data user_id, category (credit|debit), mode, amount, currency, details, created_by.
	 */
	public static function newTransaction( int $id, array $data ): array {
		$dir = isset( $data['category'] ) ? (string) $data['category'] : '';
		return array(
			'id'         => $id,
			'user_id'    => (int) ( isset( $data['user_id'] ) ? $data['user_id'] : 0 ),
			'type'       => TxType::of( $dir, isset( $data['mode'] ) ? (string) $data['mode'] : null ),
			'direction'  => 'debit' === $dir ? 'debit' : 'credit',
			'amount'     => self::money( isset( $data['amount'] ) ? $data['amount'] : '0' ),
			'currency'   => strtoupper( (string) ( isset( $data['currency'] ) ? $data['currency'] : '' ) ),
			'source'     => isset( $data['source'] ) ? (string) $data['source'] : null, // Credits: the balance source (platform_cashback, topup...).
			'note'       => self::note( isset( $data['details'] ) ? $data['details'] : '' ),
			'created_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
		);
	}

	/**
	 * A stored history row (both table layouts).
	 *
	 * @param array  $row      Raw row; `date_utc` when the reader converted the date.
	 * @param string $fallback Currency when the table has none.
	 */
	public static function transaction( array $row, string $fallback ): array {
		$dir = \DrWallet\LegacyTx::direction( $row );
		$cur = ! empty( $row['currency'] ) ? strtoupper( (string) $row['currency'] ) : $fallback;
		$at  = isset( $row['date_utc'] ) && '' !== (string) $row['date_utc'] ? $row['date_utc'] : ( isset( $row['date'] ) ? $row['date'] : null );
		return array(
			'id'         => (int) ( isset( $row['transaction_id'] ) ? $row['transaction_id'] : 0 ),
			'user_id'    => (int) ( isset( $row['user_id'] ) ? $row['user_id'] : 0 ),
			'type'       => TxType::ofRow( $row ),
			'direction'  => 'debit' === $dir ? 'debit' : 'credit',
			'amount'     => self::money( isset( $row['amount'] ) ? $row['amount'] : '0' ),
			'currency'   => $cur,
			'note'       => self::note( isset( $row['details'] ) ? $row['details'] : '' ),
			'created_at' => Input::iso( $at ),
		);
	}

	/** One balance part (a batch). @param array $b Batch row. */
	public static function credit( array $b ): array {
		return array(
			'id'         => (int) $b['id'],
			'source'     => (string) $b['source'],
			'currency'   => (string) $b['currency'],
			'amount'     => self::money( $b['amount'] ),
			'remaining'  => self::money( $b['remaining'] ),
			'expires_at' => Input::iso( isset( $b['expires_at'] ) ? $b['expires_at'] : null ),
			'limited'    => ! empty( $b['scope'] ),
			'ref'        => \DrWallet\Ledger::PLATFORM_SOURCE === (string) $b['source'] && isset( $b['reason'] ) ? (string) $b['reason'] : null,
			'created_at' => Input::iso( isset( $b['created_at'] ) ? $b['created_at'] : null ),
		);
	}

	/** @param array $w Withdrawal row. */
	public static function withdrawal( array $w ): array {
		return array(
			'id'           => (int) $w['id'],
			'user_id'      => (int) $w['user_id'],
			'currency'     => (string) $w['currency'],
			'amount'       => self::money( $w['amount'] ),
			'status'       => (string) $w['status'],
			'note'         => (string) ( isset( $w['note'] ) ? $w['note'] : '' ),
			'admin_note'   => (string) ( isset( $w['admin_note'] ) ? $w['admin_note'] : '' ),
			'created_at'   => Input::iso( isset( $w['created_at'] ) ? $w['created_at'] : null ),
			'processed_at' => Input::iso( isset( $w['processed_at'] ) ? $w['processed_at'] : null ),
		);
	}

	/** A code row (never the code itself: only its hash is stored). */
	public static function code( array $r ): array {
		$rules = isset( $r['rules'] ) && is_array( $r['rules'] ) ? $r['rules'] : array();
		return array(
			'id'             => (int) $r['id'],
			'name'           => (string) ( isset( $r['name'] ) ? $r['name'] : '' ),
			'type'           => (string) $r['type'],
			'status'         => (string) $r['status'],
			'value'          => 'gift_card_game' === $r['type'] ? null : self::money( $r['value'] ),
			'discount_kind'  => isset( $r['discount_kind'] ) && '' !== (string) $r['discount_kind'] ? (string) $r['discount_kind'] : null,
			'currency'       => isset( $r['currency'] ) && '' !== (string) $r['currency'] ? (string) $r['currency'] : null,
			'max_uses'       => (int) $r['max_uses'],
			'used_count'     => (int) $r['used_count'],
			'valid_from'     => Input::iso( isset( $r['valid_from'] ) ? $r['valid_from'] : null ),
			'valid_until'    => Input::iso( isset( $r['valid_until'] ) ? $r['valid_until'] : null ),
			'locked_user_id' => empty( $r['locked_user_id'] ) ? null : (int) $r['locked_user_id'],
			'customers'      => \DrWallet\Codes\CodeCustomers::of( $r ),
			'rules'          => $rules,
			'notes'          => (string) ( isset( $r['notes'] ) ? $r['notes'] : '' ),
			'created_at'     => Input::iso( isset( $r['created_at'] ) ? $r['created_at'] : null ),
			'created_by'     => (int) ( isset( $r['created_by'] ) ? $r['created_by'] : 0 ),
		);
	}

	/**
	 * An audit row.
	 *
	 * @param array $row actor_id, action, user_id, payload (array or JSON), created_at.
	 */
	public static function audit( int $id, array $row ): array {
		$payload = isset( $row['payload'] ) ? $row['payload'] : array();
		if ( is_string( $payload ) ) {
			$payload = json_decode( $payload, true );
		}
		$payload = is_array( $payload ) ? $payload : array();
		return array(
			'id'         => $id,
			'action'     => (string) ( isset( $row['action'] ) ? $row['action'] : '' ),
			'user_id'    => empty( $row['user_id'] ) ? null : (int) $row['user_id'],
			'actor_id'   => (int) ( isset( $row['actor_id'] ) ? $row['actor_id'] : 0 ),
			'via'        => isset( $payload['via'] ) ? (string) $payload['via'] : null,
			'data'       => $payload,
			'created_at' => Input::iso( isset( $row['created_at'] ) ? $row['created_at'] : null ),
		);
	}

	private static function note( $v ): string {
		$v = trim( (string) preg_replace( '/\s+/u', ' ', strip_tags( (string) $v ) ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $v, 0, 200, 'UTF-8' ) : substr( $v, 0, 200 );
	}
}
