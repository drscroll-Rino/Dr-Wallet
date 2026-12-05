<?php
/**
 * Parses the manual add/deduct form into ledger parameters. Pure (user lookup injected).
 *
 * @package DrWallet
 */

namespace DrWallet\Admin;

use DrWallet\Currency;
use DrWallet\Money;
use DrWallet\Scope;
use DrWallet\SettingsValidator;

final class AdjustForm {

	/**
	 * @param array    $in         Unslashed form input.
	 * @param string   $nowUtc     'Y-m-d H:i:s' UTC.
	 * @param string   $timezone   Site timezone name or offset (e.g. "Africa/Cairo", "+02:00") the date picker is in.
	 * @param callable $userLookup function(string $token): ?int.
	 * @return array{data:?array,errors:array<string,string>}
	 *   data: user_id, op (add|deduct), currency, amount(Money), reason, expires_at(?string UTC; add only),
	 *   scope(?array), notify(bool), token.
	 */
	public static function parse( array $in, string $nowUtc, string $timezone, callable $userLookup ): array {
		$err = array();

		$userRaw = self::s( $in, 'user' );
		$userId  = '' === $userRaw ? null : call_user_func( $userLookup, $userRaw );
		if ( null === $userId || $userId <= 0 ) {
			$err['user'] = 'Choose an existing customer.';
		}

		$op = self::s( $in, 'op' );
		if ( ! in_array( $op, array( 'add', 'deduct' ), true ) ) {
			$err['op'] = 'Choose add or deduct.';
		}

		$currency = strtoupper( self::s( $in, 'currency' ) );
		if ( ! Currency::isSupported( $currency ) ) {
			$err['currency'] = 'Currency must be USD or EGP.';
		}

		$amount = SettingsValidator::decimal( self::s( $in, 'amount' ) );
		if ( null === $amount || ! $amount->isPositive() ) {
			$err['amount'] = 'Enter an amount greater than 0 (up to 8 decimals).';
		}

		$reason = self::s( $in, 'reason' );
		if ( '' === $reason ) {
			$err['reason'] = 'A reason is required.';
		} elseif ( function_exists( 'mb_substr' ) ) {
			$reason = mb_substr( $reason, 0, 500 );
		} else {
			$reason = substr( $reason, 0, 500 );
		}

		$token = self::s( $in, 'token' );
		if ( ! preg_match( '/^[A-Za-z0-9-]{8,64}$/', $token ) ) {
			$err['token'] = 'Invalid form token; reload the page.';
		}

		// Expiry: the choice is required (default "open" is pre-selected by the form).
		$expires = null;
		$mode    = self::s( $in, 'expiry_mode' );
		if ( ! in_array( $mode, array( 'open', 'date' ), true ) ) {
			$err['expiry_mode'] = 'Choose open or a date.';
		} elseif ( 'date' === $mode && 'add' === $op ) {
			$expires = self::toUtc( self::s( $in, 'expires_at' ), $timezone );
			if ( null === $expires ) {
				$err['expires_at'] = 'Enter a valid expiry date and time.';
			} elseif ( strcmp( $expires, $nowUtc ) <= 0 ) {
				$err['expires_at'] = 'The expiry must be in the future.';
			}
		}

		$products = array_merge( self::listify( isset( $in['scope_products'] ) ? $in['scope_products'] : array() ), self::listify( self::s( $in, 'scope_product_ids' ) ) );
		$catsRaw  = isset( $in['scope_categories'] ) ? $in['scope_categories'] : array();
		// Only plain positive integers count ("12abc" or "1e3" must not become product 12 or 1000).
		$scope    = Scope::fromInput( self::digits( $products ), self::digits( self::listify( $catsRaw ) ) );
		// Scope ids were entered but none is valid: refuse instead of silently widening to "no scope"
		// (an unscoped credit, or a deduct that may hit every batch).
		if ( null === $scope ) {
			foreach ( array_merge( $products, self::listify( $catsRaw ) ) as $tok ) {
				if ( ! is_scalar( $tok ) || '' !== trim( (string) $tok ) ) {
					$err['scope'] = 'Enter valid product or category IDs, or leave the scope empty.';
					break;
				}
			}
		}

		if ( ! empty( $err ) ) {
			return array( 'data' => null, 'errors' => $err );
		}
		return array(
			'data'   => array(
				'user_id'    => (int) $userId,
				'op'         => $op,
				'currency'   => $currency,
				'amount'     => $amount,
				'reason'     => $reason,
				'expires_at' => 'add' === $op ? $expires : null,
				'scope'      => $scope,
				'notify'     => isset( $in['notify'] ) && '1' === (string) $in['notify'],
				'token'      => $token,
			),
			'errors' => array(),
		);
	}

	/** "2026-03-01T14:30" (or with space) in $timezone -> UTC 'Y-m-d H:i:s', null if invalid. */
	public static function toUtc( string $local, string $timezone ): ?string {
		$local = trim( $local );
		if ( ! preg_match( '/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})(:\d{2})?$/', $local, $m ) ) {
			return null;
		}
		try {
			$tz = new \DateTimeZone( '' === $timezone ? 'UTC' : $timezone );
			$d  = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $m[1] . ' ' . $m[2] . ':' . ( isset( $m[3] ) ? substr( $m[3], 1 ) : '00' ), $tz );
		} catch ( \Exception $e ) {
			return null;
		}
		$errs = \DateTimeImmutable::getLastErrors();
		if ( false === $d || ( is_array( $errs ) && ( $errs['warning_count'] > 0 || $errs['error_count'] > 0 ) ) ) {
			return null;
		}
		return $d->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	private static function s( array $in, string $k ): string {
		return isset( $in[ $k ] ) && is_scalar( $in[ $k ] ) ? trim( (string) $in[ $k ] ) : '';
	}

	/** @return string[] The tokens that are plain digit strings (the rest is dropped). */
	private static function digits( array $list ): array {
		$out = array();
		foreach ( $list as $tok ) {
			if ( is_scalar( $tok ) && ctype_digit( trim( (string) $tok ) ) ) {
				$out[] = trim( (string) $tok );
			}
		}
		return $out;
	}

	/** @param mixed $raw @return array */
	private static function listify( $raw ): array {
		if ( is_string( $raw ) ) {
			return preg_split( '/[\s,]+/', trim( $raw ), -1, PREG_SPLIT_NO_EMPTY );
		}
		return is_array( $raw ) ? $raw : array();
	}
}
