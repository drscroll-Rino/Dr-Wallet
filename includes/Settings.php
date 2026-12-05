<?php
/**
 * Typed access to plugin options (all prefixed `dr_wallet_`).
 *
 * @package DrWallet
 */

namespace DrWallet;

final class Settings {

	/** @return array<string,mixed> Option defaults, applied on activation if missing. */
	public static function defaults(): array {
		return array(
			'dr_wallet_usd_egp_rate'            => '',
			'dr_wallet_legacy_currency'         => '',
			'dr_wallet_features'                => Features::defaults(),
			'dr_wallet_expiry_notice_hours'     => 48,
			'dr_wallet_cashback_type'           => 'percent',
			'dr_wallet_cashback_value'          => '0',
			'dr_wallet_cashback_max'            => '0',
			'dr_wallet_cashback_expiry_days'    => 0,
			'dr_wallet_refund_expiry_days'      => 0,
		);
	}

	/**
	 * Pure parser: EGP per 1 USD, null if unset or <= 0.
	 *
	 * @param mixed $raw Raw option value.
	 */
	public static function parseRate( $raw ): ?Money {
		if ( ! is_string( $raw ) && ! is_int( $raw ) && ! is_float( $raw ) ) {
			return null;
		}
		try {
			$m = Money::fromNumeric( (string) $raw );
		} catch ( \InvalidArgumentException $e ) {
			return null;
		}
		return $m->isPositive() ? $m : null;
	}

	public static function usd_egp_rate(): ?Money {
		return self::parseRate( get_option( 'dr_wallet_usd_egp_rate', '' ) );
	}

	/** Converter bound to the rate at this very moment. */
	public static function converter(): Converter {
		return new Converter( self::usd_egp_rate() );
	}

	/** Currency mirrored into the legacy `_current_woo_wallet_balance` meta. */
	public static function legacy_currency(): string {
		$stored = strtoupper( (string) get_option( 'dr_wallet_legacy_currency', '' ) );
		if ( Currency::isSupported( $stored ) ) {
			return $stored;
		}
		$store = function_exists( 'get_woocommerce_currency' ) ? strtoupper( (string) get_woocommerce_currency() ) : '';
		return Currency::isSupported( $store ) ? $store : Currency::USD;
	}

	public static function expiry_notice_hours(): int {
		return max( 1, (int) get_option( 'dr_wallet_expiry_notice_hours', 48 ) );
	}

	public static function refund_expiry_days(): int {
		return max( 0, (int) get_option( 'dr_wallet_refund_expiry_days', 0 ) );
	}

	/** @return array{type:string,value:string,max:string,expiry_days:int} */
	public static function cashback(): array {
		$type = (string) get_option( 'dr_wallet_cashback_type', 'percent' );
		return array(
			'type'        => in_array( $type, array( 'percent', 'fixed' ), true ) ? $type : 'percent',
			'value'       => (string) get_option( 'dr_wallet_cashback_value', '0' ),
			'max'         => (string) get_option( 'dr_wallet_cashback_max', '0' ),
			'expiry_days' => max( 0, (int) get_option( 'dr_wallet_cashback_expiry_days', 0 ) ),
		);
	}
}
