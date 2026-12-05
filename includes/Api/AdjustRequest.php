<?php
/**
 * Validates the body of `POST /admin/adjust`. Pure: reuses Admin\AdjustForm for every field the admin form has
 * (user, action, currency, amount, reason, expiry, scope) so the API cannot accept what the screen would refuse.
 *
 * @package DrWallet
 */

namespace DrWallet\Api;

use DrWallet\Admin\AdjustForm;
use DrWallet\Money;

final class AdjustRequest {

	const KEY_PATTERN = '/^[\x21-\x7E]{1,128}$/D'; // Printable ASCII, no spaces, 1-128 chars.

	/**
	 * @param array    $body       Decoded JSON object.
	 * @param string   $nowUtc     'Y-m-d H:i:s' UTC.
	 * @param callable $userLookup function(string $id): ?int  existing user id or null (digits only are passed).
	 * @return array{data:?array,errors:array<string,string>}
	 *   data: user_id, op, currency, amount(Money), reason, expires_at(?UTC string), scope(?array), notify(bool), idempotency_key.
	 */
	public static function parse( array $body, string $nowUtc, callable $userLookup ): array {
		$err = array();

		$uid = isset( $body['user_id'] ) ? $body['user_id'] : null;
		$uid = ( is_int( $uid ) && $uid > 0 ) ? (string) $uid : ( is_string( $uid ) && preg_match( '/^[1-9]\d{0,9}$/D', $uid ) ? $uid : '' );

		$key = isset( $body['idempotency_key'] ) ? $body['idempotency_key'] : null;
		if ( ! is_string( $key ) || ! preg_match( self::KEY_PATTERN, $key ) ) {
			$err['idempotency_key'] = 'idempotency_key is required (1-128 printable characters, no spaces).';
		}

		$amount = isset( $body['amount'] ) ? $body['amount'] : null;
		if ( is_int( $amount ) ) {
			$amount = (string) $amount;
		}
		if ( ! is_string( $amount ) ) {
			$amount = '';
			$err['amount'] = 'amount must be a decimal string (up to 8 decimals).';
		}

		$op       = isset( $body['action'] ) && is_string( $body['action'] ) ? $body['action'] : '';
		$currency = isset( $body['currency'] ) && is_string( $body['currency'] ) ? $body['currency'] : '';
		$reason   = isset( $body['reason'] ) && is_string( $body['reason'] ) ? $body['reason'] : '';
		if ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $reason ) : strlen( $reason ) ) > 500 ) {
			$err['reason'] = 'reason must be at most 500 characters.'; // Documented limit: refuse instead of truncating.
		}

		// Expiry: null/absent = open; else a UTC date-time.
		$exp      = array_key_exists( 'expires_at', $body ) ? $body['expires_at'] : null;
		$expLocal = '';
		if ( null !== $exp ) {
			if ( ! is_string( $exp ) || ! preg_match( '/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2}(:\d{2})?)Z?$/', $exp, $m ) ) {
				$err['expires_at'] = 'expires_at must be null or a UTC date-time like 2026-03-01T14:30:00Z.';
			} elseif ( 'add' !== $op ) {
				$err['expires_at'] = 'expires_at is only valid for action "add".';
			} else {
				$expLocal = $m[1] . 'T' . $m[2];
			}
		}

		// Scope: null/absent = none; else {products:[ids], categories:[ids]} with at least one valid id.
		$scopeIn = array( 'products' => array(), 'categories' => array() );
		$scope   = array_key_exists( 'scope', $body ) ? $body['scope'] : null;
		if ( null !== $scope ) {
			if ( ! is_array( $scope ) ) {
				$err['scope'] = 'scope must be null or an object {"products":[ids],"categories":[ids]}.';
			} else {
				foreach ( array( 'products', 'categories' ) as $k ) {
					$list = isset( $scope[ $k ] ) ? $scope[ $k ] : array();
					if ( ! is_array( $list ) ) {
						$err['scope'] = 'scope lists must be arrays of positive integer ids.';
						break;
					}
					foreach ( $list as $v ) {
						if ( ! ( is_int( $v ) && $v > 0 ) && ! ( is_string( $v ) && preg_match( '/^[1-9]\d{0,18}$/', $v ) ) ) {
							$err['scope'] = 'scope lists must be arrays of positive integer ids.';
							break 2;
						}
						$scopeIn[ $k ][] = (string) $v;
					}
				}
				if ( ! isset( $err['scope'] ) && empty( $scopeIn['products'] ) && empty( $scopeIn['categories'] ) ) {
					$err['scope'] = 'scope must list at least one product or category id, or be null.';
				}
			}
		}

		$notify = false;
		if ( array_key_exists( 'notify_customer', $body ) ) {
			if ( ! is_bool( $body['notify_customer'] ) ) {
				$err['notify_customer'] = 'notify_customer must be true or false.';
			} else {
				$notify = $body['notify_customer'];
			}
		}

		$form   = AdjustForm::parse(
			array(
				'user'             => $uid,
				'op'               => $op,
				'currency'         => $currency,
				'amount'           => $amount,
				'reason'           => $reason,
				'token'            => 'api-adjust',
				'expiry_mode'      => '' === $expLocal ? 'open' : 'date',
				'expires_at'       => $expLocal,
				'scope_products'   => $scopeIn['products'],
				'scope_categories' => $scopeIn['categories'],
				'notify'           => $notify ? '1' : '0',
			),
			$nowUtc,
			'UTC',
			$userLookup
		);
		$map = array( 'user' => 'user_id', 'op' => 'action', 'expiry_mode' => 'expires_at', 'token' => 'idempotency_key' );
		foreach ( $form['errors'] as $field => $msg ) {
			$name = isset( $map[ $field ] ) ? $map[ $field ] : $field;
			if ( ! isset( $err[ $name ] ) ) {
				$err[ $name ] = $msg;
			}
		}
		if ( ! empty( $err ) || null === $form['data'] ) {
			return array( 'data' => null, 'errors' => $err );
		}
		$d                    = $form['data'];
		$d['idempotency_key'] = (string) $key;
		unset( $d['token'] );
		return array( 'data' => $d, 'errors' => array() );
	}

	/** Stable hash of what the request asks for (detects an idempotency key reused with a different body). */
	public static function fingerprint( array $d ): string {
		/** @var Money $amount */
		$amount = $d['amount'];
		$scope  = $d['scope'];
		if ( is_array( $scope ) ) {
			sort( $scope['products'] );
			sort( $scope['categories'] );
		}
		return hash(
			'sha256',
			json_encode(
				array(
					(int) $d['user_id'],
					$d['op'],
					$d['currency'],
					$amount->toDecimalString( 8 ),
					$d['reason'],
					$d['expires_at'],
					$scope,
					(bool) $d['notify'],
				)
			)
		);
	}
}
