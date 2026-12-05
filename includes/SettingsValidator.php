<?php
/**
 * Validates the settings form. Pure: user lookup is injected.
 *
 * @package DrWallet
 */

namespace DrWallet;

final class SettingsValidator {

	/**
	 * @param array    $in         Unslashed raw input (the form's fields).
	 * @param callable $userLookup function(string $token): ?int  id/login/email -> existing user id or null.
	 * @return array{values:array<string,mixed>,errors:array<string,string>} values keyed by option name
	 *         (`dr_wallet_features` is the full boolean array). Errors keyed by field name.
	 */
	public static function validate( array $in, callable $userLookup ): array {
		$v   = array();
		$err = array();

		// Feature toggles: an absent checkbox means off.
		$feat = array();
		$sent = isset( $in['features'] ) && is_array( $in['features'] ) ? $in['features'] : array();
		foreach ( array_keys( Features::defaults() ) as $k ) {
			$feat[ $k ] = isset( $sent[ $k ] ) && '1' === (string) $sent[ $k ];
		}
		$v['dr_wallet_features'] = $feat;

		// Top-up gate.
		$mode = self::str( $in, 'topup_mode', 'closed' );
		if ( ! in_array( $mode, array( TopupGate::CLOSED, TopupGate::ALL, TopupGate::SELECTED ), true ) ) {
			$err['topup_mode'] = 'Invalid top-up mode.';
			$mode              = TopupGate::CLOSED;
		}
		$v['dr_wallet_topup_mode'] = $mode;
		$ids                       = array();
		$unknown                   = array();
		foreach ( preg_split( '/[\s,;]+/', self::str( $in, 'topup_users', '' ), -1, PREG_SPLIT_NO_EMPTY ) as $tok ) {
			$id = call_user_func( $userLookup, $tok );
			if ( null === $id || $id <= 0 ) {
				$unknown[] = $tok;
			} else {
				$ids[ $id ] = $id;
			}
		}
		if ( ! empty( $unknown ) ) {
			$err['topup_users'] = 'Unknown users: ' . implode( ', ', $unknown );
		}
		$v['dr_wallet_topup_users'] = array_values( $ids );

		// Rate.
		$source = self::str( $in, 'rate_source', 'manual' );
		if ( ! in_array( $source, array( 'fox', 'manual' ), true ) ) {
			$err['rate_source'] = 'Invalid rate source.';
			$source             = 'manual';
		}
		$v['dr_wallet_rate_source'] = $source;
		$rate                       = self::str( $in, 'usd_egp_rate', '' );
		if ( '' === $rate ) {
			$v['dr_wallet_usd_egp_rate'] = '';
			if ( 'manual' === $source ) {
				$err['usd_egp_rate'] = 'A rate greater than 0 is required when the source is manual.';
			}
		} else {
			$m = self::decimal( $rate );
			if ( null === $m || ! $m->isPositive() ) {
				$err['usd_egp_rate']         = 'The rate must be a positive decimal.';
				$v['dr_wallet_usd_egp_rate'] = '';
			} else {
				$v['dr_wallet_usd_egp_rate'] = $m->toPlainString();
			}
		}
		$legacy = strtoupper( self::str( $in, 'legacy_currency', 'USD' ) );
		if ( ! Currency::isSupported( $legacy ) ) {
			$err['legacy_currency'] = 'Legacy currency must be USD or EGP.';
			$legacy                 = 'USD';
		}
		$v['dr_wallet_legacy_currency'] = $legacy;

		$hours = self::int( self::str( $in, 'expiry_notice_hours', '48' ), 1 );
		if ( null === $hours ) {
			$err['expiry_notice_hours'] = 'Hours must be a whole number of at least 1.';
			$hours                      = 48;
		}
		$v['dr_wallet_expiry_notice_hours'] = $hours;

		// Cashback.
		$ctype = self::str( $in, 'cashback_type', 'percent' );
		if ( ! in_array( $ctype, array( 'percent', 'fixed' ), true ) ) {
			$err['cashback_type'] = 'Cashback type must be percent or fixed.';
			$ctype                = 'percent';
		}
		$v['dr_wallet_cashback_type'] = $ctype;
		$cval                         = self::decimal( self::str( $in, 'cashback_value', '0' ) );
		if ( null === $cval || $cval->isNegative() || ( 'percent' === $ctype && $cval->compare( Money::from( '100' ) ) > 0 ) ) {
			$err['cashback_value'] = 'percent' === $ctype ? 'Cashback must be between 0 and 100.' : 'Cashback must be 0 or more.';
			$cval                  = Money::zero();
		}
		$v['dr_wallet_cashback_value'] = $cval->toPlainString() ?: '0';
		$cmax                          = self::decimal( self::str( $in, 'cashback_max', '0' ) );
		if ( null === $cmax || $cmax->isNegative() ) {
			$err['cashback_max'] = 'The cap must be 0 or more (0 = no cap).';
			$cmax                = Money::zero();
		}
		$v['dr_wallet_cashback_max'] = $cmax->toPlainString() ?: '0';
		foreach ( array(
			'cashback_expiry_days' => 'dr_wallet_cashback_expiry_days',
			'refund_expiry_days'   => 'dr_wallet_refund_expiry_days',
			'topup_expiry_days'    => 'dr_wallet_topup_expiry_days',
		) as $field => $opt ) {
			$d = self::int( self::str( $in, $field, '0' ), 0 );
			if ( null === $d ) {
				$err[ $field ] = 'Days must be a whole number, 0 or more (0 = open).';
				$d             = 0;
			}
			$v[ $opt ] = $d;
		}
		$wmin = self::decimal( self::str( $in, 'withdraw_min', '0' ) );
		if ( null === $wmin || $wmin->isNegative() ) {
			$err['withdraw_min'] = 'The minimum must be 0 or more.';
			$wmin                = Money::zero();
		}
		$v['dr_wallet_withdraw_min'] = $wmin->toPlainString() ?: '0';
		$tmax                        = self::decimal( self::str( $in, 'topup_max', '10000' ) );
		if ( null === $tmax || ! $tmax->isPositive() ) {
			$err['topup_max'] = 'The top-up maximum must be greater than 0.';
			$tmax             = Money::from( '10000' );
		}
		$v['dr_wallet_topup_max'] = $tmax->toPlainString();

		$attempts = self::int( self::str( $in, 'code_attempts_max', '10' ), 1 );
		if ( null === $attempts || $attempts > 1000 ) {
			$err['code_attempts_max'] = 'Attempts must be a whole number from 1 to 1000.';
			$attempts                 = 10;
		}
		$v['dr_wallet_code_attempts_max'] = $attempts;

		$apiRate = self::int( self::str( $in, 'api_rate_limit', '120' ), 1 );
		if ( null === $apiRate || $apiRate > 10000 ) {
			$err['api_rate_limit'] = 'Requests per minute must be a whole number from 1 to 10000.';
			$apiRate               = 120;
		}
		$v['dr_wallet_api_rate_limit'] = $apiRate;

		return array(
			'values' => $v,
			'errors' => $err,
		);
	}

	/** Strict positive-scale decimal (digits, optional . and up to 8 decimals, no sign/exponent). */
	public static function decimal( string $raw ): ?Money {
		$raw = trim( $raw );
		if ( ! preg_match( '/^\d{1,8}(\.\d{1,8})?$/', $raw ) ) {
			return null;
		}
		return Money::fromDecimalString( $raw );
	}

	private static function int( string $raw, int $min ): ?int {
		$raw = trim( $raw );
		if ( ! preg_match( '/^\d{1,6}$/', $raw ) ) {
			return null;
		}
		$n = (int) $raw;
		return $n >= $min ? $n : null;
	}

	private static function str( array $in, string $k, string $default ): string {
		return isset( $in[ $k ] ) && is_scalar( $in[ $k ] ) ? trim( (string) $in[ $k ] ) : $default;
	}
}
