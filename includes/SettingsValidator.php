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
	 * @param string[]|null $knownGateways Ids of the payment gateways WooCommerce knows. Null skips the existence check
	 *                                     (pure callers); the admin form always passes the real list.
	 * @return array{values:array<string,mixed>,errors:array<string,string>} values keyed by option name
	 *         (`dr_wallet_features` is the full boolean array). Errors keyed by field name.
	 */
	/**
	 * @param string[]|null $currenciesInUse Currencies that hold wallet balances (they cannot be removed from the list).
	 */
	public static function validate( array $in, callable $userLookup, ?array $knownGateways = null, ?array $currenciesInUse = null ): array {
		$v   = array();
		$err = array();

		// Feature toggles: an absent checkbox means off; a value other than 0/1 is an error and nothing is saved.
		$feat = array();
		$sent = isset( $in['features'] ) && is_array( $in['features'] ) ? $in['features'] : array();
		foreach ( array_keys( Features::defaults() ) as $k ) {
			$feat[ $k ] = false;
			if ( ! array_key_exists( $k, $sent ) ) {
				continue;
			}
			if ( ! is_scalar( $sent[ $k ] ) || ! in_array( (string) $sent[ $k ], array( '', '0', '1' ), true ) ) {
				$err[ 'features_' . $k ] = 'A feature switch must be 0 or 1.';
				continue;
			}
			$feat[ $k ] = '1' === (string) $sent[ $k ];
		}
		// Older forms posted these two as separate checkboxes: still honoured, but only when the Features panel itself was
		// not posted (its `rule_types_form` marker); otherwise an unticked panel switch is final and a stray legacy field
		// cannot turn it back on.
		if ( ! array_key_exists( 'rule_types_form', $in ) ) {
			$feat['topup_coupons']        = $feat['topup_coupons'] || 1 === self::flag( $in, 'topup_allow_coupons' );
			$feat['topup_gateway_charge'] = $feat['topup_gateway_charge'] || 1 === self::flag( $in, 'topup_gateway_charge' );
		}
		$v['dr_wallet_features']      = $feat;

		// Per-type discount rule switches (only when the form carries them, so other callers never reset them).
		if ( array_key_exists( 'rule_types_form', $in ) ) {
			$sentTypes = isset( $in['rule_types'] ) && is_array( $in['rule_types'] ) ? $in['rule_types'] : array();
			$types     = array();
			foreach ( Rules\RuleConfig::TYPES as $t ) {
				$types[ $t ] = false;
				if ( ! array_key_exists( $t, $sentTypes ) ) {
					continue;
				}
				if ( ! is_scalar( $sentTypes[ $t ] ) || ! in_array( (string) $sentTypes[ $t ], array( '', '0', '1' ), true ) ) {
					$err[ 'rule_types_' . $t ] = 'A feature switch must be 0 or 1.';
					continue;
				}
				$types[ $t ] = '1' === (string) $sentTypes[ $t ];
			}
			$v['dr_wallet_rule_types'] = $types;
		}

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

		// Wallet currencies and their manual rates (feature `custom_currencies`; the first currency is the rate base).
		$codes = Currency::all();
		if ( ! empty( $feat['custom_currencies'] ) && array_key_exists( 'currencies', $in ) ) {
			$cl      = Currency::cleanList( self::str( $in, 'currencies', '' ) );
			$missing = array_values( array_diff( null === $currenciesInUse ? array() : array_map( 'strtoupper', $currenciesInUse ), $cl['list'] ) );
			if ( ! empty( $cl['bad'] ) ) {
				$err['currencies'] = 'Unknown or not allowed currency codes: ' . implode( ', ', $cl['bad'] );
			} elseif ( empty( $cl['list'] ) ) {
				$err['currencies'] = 'Add at least one currency.';
			} elseif ( ! empty( $missing ) ) {
				$err['currencies'] = 'Currencies that hold balances cannot be removed: ' . implode( ', ', $missing );
			} else {
				$codes                     = $cl['list'];
				$v[ Currency::OPTION ]     = $codes;
			}
			// The manual rates are "units per 1 base": when the first currency changes they no longer mean anything,
			// so they are cleared (conversions are refused until the rates are entered again against the new base).
			$baseChanged = (string) reset( $codes ) !== Currency::base();
			$sentRates   = ( ! $baseChanged && isset( $in['rates'] ) && is_array( $in['rates'] ) ) ? $in['rates'] : array();
			$rates     = array();
			foreach ( array_slice( $codes, 1 ) as $code ) {
				$raw = isset( $sentRates[ $code ] ) && is_scalar( $sentRates[ $code ] ) ? trim( (string) $sentRates[ $code ] ) : '';
				if ( '' === $raw ) {
					continue; // No manual rate: conversions with this currency need FOX, or are refused.
				}
				$m = self::decimal( $raw );
				if ( null === $m || ! $m->isPositive() ) {
					$err[ 'rates_' . $code ] = 'The rate must be a positive decimal.';
					continue;
				}
				$rates[ $code ] = $m->toPlainString();
			}
			$v['dr_wallet_rates'] = $rates;
		}
		// Whatever the switch: a currency that holds balances, withdrawals or codes must stay a wallet currency
		// (turning the switch off falls back to USD and EGP; an import may try the same).
		$finalCodes = empty( $feat['custom_currencies'] ) ? Currency::DEFAULT_LIST : $codes;
		$stranded   = array_values( array_diff( null === $currenciesInUse ? array() : array_map( 'strtoupper', $currenciesInUse ), $finalCodes ) );
		if ( ! empty( $stranded ) && ! isset( $err['currencies'] ) ) {
			$err[ empty( $feat['custom_currencies'] ) ? 'features_custom_currencies' : 'currencies' ] = 'Currencies that hold balances cannot be removed: ' . implode( ', ', $stranded );
		}

		// Rate.
		$source = self::str( $in, 'rate_source', 'manual' );
		if ( ! in_array( $source, array( 'fox', 'manual' ), true ) ) {
			$err['rate_source'] = 'Invalid rate source.';
			$source             = 'manual';
		}
		$v['dr_wallet_rate_source'] = $source;
		$rate                       = self::str( $in, 'usd_egp_rate', '' );
		$keepLegacyRate             = ! empty( $feat['custom_currencies'] ) && ! array_key_exists( 'usd_egp_rate', $in ); // Field hidden: keep it.
		if ( $keepLegacyRate ) {
			// Nothing written: the stored USD/EGP rate stays for when the switch is turned off again.
		} elseif ( '' === $rate ) {
			$v['dr_wallet_usd_egp_rate'] = '';
			if ( 'manual' === $source && empty( $feat['custom_currencies'] ) ) { // Custom currencies use the rates table.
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
		$legacy = strtoupper( self::str( $in, 'legacy_currency', '' ) );
		if ( '' === $legacy ) {
			// "Automatic": stays unset (the shop's own currency is used, and the migration waits when that is unknown).
		} elseif ( ! in_array( $legacy, $codes, true ) ) {
			if ( ! in_array( $legacy, Currency::all(), true ) ) {
				$err['legacy_currency'] = 'Legacy currency must be USD or EGP.';
			} elseif ( function_exists( 'get_option' ) && ! get_option( Plugin::MIGRATION_DONE ) ) {
				// Removed in this same save while old balances still wait to move: they would move as another currency.
				$err['legacy_currency'] = 'The legacy currency cannot leave the list until the old balances have moved to the wallet.';
			}
			$legacy = (string) reset( $codes ); // Otherwise (old balances all moved) it follows the new base.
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

		// Withdrawal gate (same rules as the top-up gate).
		$wmode = self::str( $in, 'withdraw_mode', 'closed' );
		if ( ! in_array( $wmode, array( TopupGate::CLOSED, TopupGate::ALL, TopupGate::SELECTED ), true ) ) {
			$err['withdraw_mode'] = 'Invalid withdrawal mode.';
			$wmode                = TopupGate::CLOSED;
		}
		$v['dr_wallet_withdraw_mode'] = $wmode;
		$wids                         = array();
		$wunknown                     = array();
		foreach ( preg_split( '/[\s,;]+/', self::str( $in, 'withdraw_users', '' ), -1, PREG_SPLIT_NO_EMPTY ) as $tok ) {
			$id = call_user_func( $userLookup, $tok );
			if ( null === $id || $id <= 0 ) {
				$wunknown[] = $tok;
			} else {
				$wids[ $id ] = $id;
			}
		}
		if ( ! empty( $wunknown ) ) {
			$err['withdraw_users'] = 'Unknown users: ' . implode( ', ', $wunknown );
		}
		$v['dr_wallet_withdraw_users'] = array_values( $wids );
		$tmax                        = self::decimal( self::str( $in, 'topup_max', '100000' ) );
		if ( null === $tmax || ! $tmax->isPositive() ) {
			$err['topup_max'] = 'The top-up maximum must be greater than 0.';
			$tmax             = Money::from( '100000' );
		}
		$v['dr_wallet_topup_max'] = $tmax->toPlainString();
		$tmin                     = self::decimal( self::str( $in, 'topup_min', '1' ) );
		if ( null === $tmin ) {
			$err['topup_min'] = 'The top-up minimum must be 0 or more.';
			$tmin             = Money::from( '1' );
		} elseif ( ! isset( $err['topup_max'] ) && $tmin->compare( $tmax ) > 0 ) {
			$err['topup_min'] = 'The top-up minimum cannot be greater than the maximum.';
		}
		$v['dr_wallet_topup_min'] = $tmin->toPlainString() ?: '0';

		// Top-up payment gateways, coupons and gateway charge.
		$gw    = isset( $in['topup_gateways'] ) && is_array( $in['topup_gateways'] ) ? $in['topup_gateways'] : array();
		$ids   = array();
		$badGw = array();
		foreach ( $gw as $g ) {
			if ( ! is_scalar( $g ) || ! preg_match( '/^[A-Za-z0-9_\-]{1,64}$/D', (string) $g ) ) {
				$badGw[] = is_scalar( $g ) ? substr( (string) $g, 0, 40 ) : '?';
				continue;
			}
			$g = (string) $g;
			if ( TopupPolicy::NEVER_GATEWAY === $g || ( null !== $knownGateways && ! in_array( $g, $knownGateways, true ) ) ) {
				$badGw[] = $g;
				continue;
			}
			$ids[ $g ] = $g;
		}
		if ( ! empty( $badGw ) ) {
			$err['topup_gateways'] = 'Unknown or not allowed payment gateways: ' . implode( ', ', $badGw );
		}
		$v['dr_wallet_topup_gateways']       = array_values( empty( $badGw ) ? $ids : array() );
		$v['dr_wallet_topup_allow_coupons']  = $feat['topup_coupons'] ? 1 : 0; // Mirrors the feature switch (legacy option).
		$v['dr_wallet_topup_gateway_charge'] = $feat['topup_gateway_charge'] ? 1 : 0;
		$pct                                 = self::decimal( self::str( $in, 'topup_fee_percent', '0' ) );
		if ( null === $pct || $pct->compare( Money::from( '100' ) ) > 0 ) {
			$err['topup_fee_percent'] = 'The gateway charge percentage must be between 0 and 100.';
			$pct                      = Money::zero();
		}
		$v['dr_wallet_topup_fee_percent'] = $pct->toPlainString() ?: '0';
		$fixed                            = self::decimal( self::str( $in, 'topup_fee_fixed', '0' ) );
		if ( null === $fixed ) {
			$err['topup_fee_fixed'] = 'The fixed gateway charge must be 0 or more.';
			$fixed                  = Money::zero();
		}
		$v['dr_wallet_topup_fee_fixed'] = $fixed->toPlainString() ?: '0';

		// Payment gateway kinds (admin choices over automatic detection): only when the card was posted.
		if ( array_key_exists( 'gateway_kinds_form', $in ) ) {
			$gk = GatewayKinds::cleanOverrides( isset( $in['gateway_kinds'] ) ? $in['gateway_kinds'] : array() );
			if ( ! empty( $gk['bad'] ) ) {
				$err['gateway_kinds'] = 'Unknown payment gateway or kind: ' . implode( ', ', $gk['bad'] );
			} else {
				$v['dr_wallet_gateway_kinds'] = $gk['values'];
			}
		}

		// Wallet action switches (Features panel): absent = off, anything other than 0/1/empty is an error.
		foreach ( array( 'act_signup', 'act_review', 'act_visit', 'act_referral', 'act_sell' ) as $sw ) {
			if ( array_key_exists( $sw, $in ) && ( ! is_scalar( $in[ $sw ] ) || ! in_array( (string) $in[ $sw ], array( '', '0', '1' ), true ) ) ) {
				$err[ $sw ] = 'A feature switch must be 0 or 1.';
			}
		}

		// Wallet actions.
		foreach ( array( 'signup', 'review', 'visit', 'referral' ) as $act ) {
			self::validateAction( $act, $in, $v, $err, $codes );
		}
		$v['dr_wallet_act_review_approved_only'] = array_key_exists( 'act_form', $in ) ? self::flag( $in, 'act_review_approved_only' ) : 1;
		$v['dr_wallet_act_sell']                 = self::flag( $in, 'act_sell' );

		$attempts = self::int( self::str( $in, 'code_attempts_max', '10' ), 1 );
		if ( null === $attempts || $attempts > 1000 ) {
			$err['code_attempts_max'] = 'Attempts must be a whole number from 1 to 1000.';
			$attempts                 = 10;
		}
		$v['dr_wallet_code_attempts_max'] = $attempts;

		$phoneDigits = self::int( self::str( $in, 'phone_digits', '10' ), 6 );
		if ( null === $phoneDigits || $phoneDigits > 15 ) {
			$err['phone_digits'] = 'Phone digits must be a whole number from 6 to 15.';
			$phoneDigits         = 10;
		}
		$v['dr_wallet_phone_digits'] = $phoneDigits;

		$pcDays = self::int( self::str( $in, 'platform_cashback_days', '30' ), 1 );
		if ( null === $pcDays || $pcDays > 3650 ) {
			$err['platform_cashback_days'] = 'Days must be a whole number from 1 to 3650.';
			$pcDays                        = 30;
		}
		$v['dr_wallet_platform_cashback_days'] = $pcDays;

		$ogDays = self::int( self::str( $in, 'order_gift_days', '10' ), 0 );
		if ( null === $ogDays || $ogDays > 3650 ) {
			$err['order_gift_days'] = 'Days must be a whole number from 0 to 3650.';
			$ogDays                 = 10;
		}
		$v['dr_wallet_order_gift_days'] = $ogDays;
		foreach ( array( 'order_gift_products' => 'dr_wallet_order_gift_products', 'order_gift_categories' => 'dr_wallet_order_gift_categories' ) as $field => $opt ) {
			$raw       = isset( $in[ $field ] ) && is_array( $in[ $field ] ) ? $in[ $field ] : array();
			$ids       = array_values( array_unique( array_filter( array_map( 'intval', array_filter( $raw, 'is_scalar' ) ), static function ( $i ) {
				return $i > 0;
			} ) ) );
			$v[ $opt ] = $ids;
		}

		$apiRate = self::int( self::str( $in, 'api_rate_limit', '120' ), 1 );
		if ( null === $apiRate || $apiRate > 10000 ) {
			$err['api_rate_limit'] = 'Requests per minute must be a whole number from 1 to 10000.';
			$apiRate               = 120;
		}
		$v['dr_wallet_api_rate_limit'] = $apiRate;

		foreach ( array( 'code_guard_account_max' => array( 1, 100, 5 ), 'code_guard_account_lock' => array( 1, 10080, 60 ), 'code_guard_group_hours' => array( 1, 720, 24 ), 'code_guard_accounts' => array( 2, 50, 3 ), 'code_guard_site_max' => array( 10, 100000, 200 ) ) as $field => $r ) {
			$n = self::int( self::str( $in, $field, (string) $r[2] ), $r[0] );
			if ( null === $n || $n > $r[1] ) {
				$err[ $field ] = 'Enter a whole number in the allowed range.';
				$n             = $r[2];
			}
			$v[ 'dr_wallet_' . $field ] = $n;
		}
		$v['dr_wallet_code_guard_pause'] = self::flag( $in, 'code_guard_pause' );
		$v['dr_wallet_behind_cloudflare'] = self::flag( $in, 'behind_cloudflare' );

		$connMode = self::str( $in, 'connector_mode', 'control' );
		if ( ! in_array( $connMode, array( 'read', 'control' ), true ) ) {
			$err['connector_mode'] = 'Choose read only or read and control.';
			$connMode              = 'control';
		}
		$v['dr_wallet_connector_mode']        = $connMode;
		$v['dr_wallet_connector_mute_emails'] = self::flag( $in, 'connector_mute_emails' );

		return array(
			'values' => $v,
			'errors' => $err,
		);
	}

	/** Checkbox: absent = off. @return int 0|1 */
	private static function flag( array $in, string $k ): int {
		return isset( $in[ $k ] ) && is_scalar( $in[ $k ] ) && '1' === (string) $in[ $k ] ? 1 : 0;
	}

	/**
	 * One wallet action: switch, amount(s), currency, expiry days. Invalid input is reported and replaced by the
	 * default; an enabled action must pay something.
	 *
	 * @param array $v   Values (by reference).
	 * @param array $err Errors (by reference).
	 */
	private static function validateAction( string $act, array $in, array &$v, array &$err, array $codes = Currency::DEFAULT_LIST ): void {
		$p        = 'act_' . $act;
		$enabled  = self::flag( $in, $p );
		$amounts  = 'referral' === $act ? array( '_referrer_amount', '_referee_amount' ) : array( '_amount' );
		$positive = false;
		$bad      = false;
		foreach ( $amounts as $suffix ) {
			$m = self::decimal( self::str( $in, $p . $suffix, '0' ) );
			if ( null === $m ) {
				$err[ $p . $suffix ] = 'The amount must be 0 or more.';
				$bad                 = true;
				$m                   = Money::zero();
			}
			$positive                         = $positive || $m->isPositive();
			$v[ 'dr_wallet_' . $p . $suffix ] = $m->toPlainString() ?: '0';
		}
		if ( $enabled && ! $positive && ! $bad ) {
			$err[ $p . $amounts[0] ] = 'An enabled action needs an amount greater than 0.';
		}
		$cur = strtoupper( self::str( $in, $p . '_currency', 'USD' ) );
		if ( ! in_array( $cur, $codes, true ) ) {
			if ( ! in_array( $cur, Currency::all(), true ) ) { // A currency removed in this same save just follows the new base.
				$err[ $p . '_currency' ] = 'Choose one of the wallet currencies.';
			}
			$cur                     = (string) reset( $codes );
		}
		$v[ 'dr_wallet_' . $p . '_currency' ] = $cur;
		$days                                 = self::int( self::str( $in, $p . '_expiry_days', '0' ), 0 );
		if ( null === $days ) {
			$err[ $p . '_expiry_days' ] = 'Days must be a whole number, 0 or more (0 = open).';
			$days                       = 0;
		}
		$v[ 'dr_wallet_' . $p . '_expiry_days' ] = $days;
		$v[ 'dr_wallet_' . $p ]                  = $enabled;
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
