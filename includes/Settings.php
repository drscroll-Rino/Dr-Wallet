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
			'dr_wallet_rate_source'             => '',
			'dr_wallet_withdraw_min'            => '0',
			'dr_wallet_withdraw_mode'           => 'closed',
			'dr_wallet_withdraw_users'          => array(),
			'dr_wallet_topup_mode'              => 'closed',
			'dr_wallet_topup_users'             => array(),
			'dr_wallet_topup_min'               => '1',
			'dr_wallet_topup_max'               => '100000',
			'dr_wallet_topup_gateways'          => array(),
			'dr_wallet_gateway_kinds'           => array(),
			'dr_wallet_topup_allow_coupons'     => 0,
			'dr_wallet_topup_gateway_charge'    => 0,
			'dr_wallet_topup_fee_percent'       => '0',
			'dr_wallet_topup_fee_fixed'         => '0',
			'dr_wallet_topup_expiry_days'       => 0,
			'dr_wallet_code_attempts_max'       => 10,
			'dr_wallet_phone_digits'            => 10,
			'dr_wallet_platform_cashback_days'  => 30,
			'dr_wallet_order_gift_days'         => 10,
			'dr_wallet_order_gift_products'     => array(),
			'dr_wallet_order_gift_categories'   => array(),
			'dr_wallet_rule_types'              => array(),
			'dr_wallet_api_rate_limit'          => 120,
			'dr_wallet_connector_mode'          => 'control',
			'dr_wallet_code_guard_account_max'  => 5,
			'dr_wallet_code_guard_account_lock' => 60,
			'dr_wallet_code_guard_group_hours'  => 24,
			'dr_wallet_code_guard_accounts'     => 3,
			'dr_wallet_behind_cloudflare'       => 0,
			'dr_wallet_code_guard_site_max'     => 200,
			'dr_wallet_code_guard_pause'        => 0,
			'dr_wallet_connector_mute_emails'   => 0,
		) + ActionSettings::defaults();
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

	/** The FOX provider (null reader result => unavailable). */
	public static function fox_provider(): Rates\FoxRateProvider {
		return new Rates\FoxRateProvider();
	}

	/** Requested rate source: stored `fox`|`manual`, else fox when available, else manual. */
	public static function rate_source(): string {
		return Rates\RateResolver::defaultSource( get_option( 'dr_wallet_rate_source', '' ), self::fox_provider()->available() );
	}

	/**
	 * Rate in force right now and where it came from.
	 *
	 * @return array{rate:?Money,source:?string,requested:string}
	 */
	public static function rate_info(): array {
		$requested = self::rate_source();
		$res       = Rates\RateResolver::resolve(
			$requested,
			self::fox_provider(),
			new Rates\ManualRateProvider( get_option( 'dr_wallet_usd_egp_rate', '' ) )
		);
		$res['requested'] = $requested;
		return $res;
	}

	/** Manual rates option (custom currencies): code => units per 1 base currency. */
	const RATES_OPTION = 'dr_wallet_rates';

	/** @return array<string,string> Manual rates for custom currencies (the historic USD/EGP value fills EGP when unset). */
	public static function manual_rates(): array {
		$stored = get_option( self::RATES_OPTION, null );
		$never  = null === $stored; // Rates never saved: the historic USD/EGP value fills EGP (a blank saved EGP stays blank).
		$out    = array();
		foreach ( is_array( $stored ) ? $stored : array() as $code => $rate ) {
			if ( is_scalar( $rate ) && Currency::isValidCode( strtoupper( (string) $code ) ) ) {
				$out[ strtoupper( (string) $code ) ] = (string) $rate;
			}
		}
		if ( $never && Currency::USD === Currency::base() && ! isset( $out[ Currency::EGP ] ) ) {
			$out[ Currency::EGP ] = (string) get_option( 'dr_wallet_usd_egp_rate', '' );
		}
		return $out;
	}

	/**
	 * Rates of every wallet currency in force right now. With custom currencies off this is exactly the historic
	 * USD/EGP rate.
	 *
	 * @return array{table:RateTable,sources:array<string,?string>}
	 */
	public static function rate_table_info(): array {
		if ( ! Features::enabled( 'custom_currencies' ) ) {
			$info = self::rate_info();
			return array( 'table' => RateTable::usdEgp( $info['rate'] ), 'sources' => array( Currency::EGP => $info['source'] ) );
		}
		return Rates\RateResolver::table( self::rate_source(), self::fox_provider(), self::manual_rates(), Currency::all(), Currency::base() );
	}

	/** EGP per 1 USD from the selected source (fox -> manual fallback), null when none is available. */
	public static function usd_egp_rate(): ?Money {
		return self::rate_info()['rate'];
	}

	/** Who may request a withdrawal (same shape as topup_gate()). */
	public static function withdraw_gate(): array {
		$mode  = (string) get_option( 'dr_wallet_withdraw_mode', 'closed' );
		$users = get_option( 'dr_wallet_withdraw_users', array() );
		return array(
			'mode'  => $mode,
			'users' => is_array( $users ) ? array_values( array_filter( array_map( 'intval', $users ) ) ) : array(),
		);
	}

	public static function withdraw_min(): string {
		return (string) get_option( 'dr_wallet_withdraw_min', '0' );
	}

	/** @return array{mode:string,users:int[]} */
	public static function topup_gate(): array {
		$mode  = (string) get_option( 'dr_wallet_topup_mode', 'closed' );
		$users = get_option( 'dr_wallet_topup_users', array() );
		return array(
			'mode'  => $mode,
			'users' => is_array( $users ) ? array_values( array_filter( array_map( 'intval', $users ) ) ) : array(),
		);
	}

	public static function topup_min(): string {
		return (string) get_option( 'dr_wallet_topup_min', '1' );
	}

	public static function topup_max(): string {
		return (string) get_option( 'dr_wallet_topup_max', '100000' );
	}

	/** @return string[] Gateway ids allowed for top-up orders (empty = none, top-up cannot be paid). */
	public static function topup_gateways(): array {
		$v = get_option( 'dr_wallet_topup_gateways', array() );
		return is_array( $v ) ? array_values( array_unique( array_filter( array_map( 'strval', $v ) ) ) ) : array();
	}

	/**
	 * Feature map where the two top-up switches fall back to their legacy options: sites saved before the switches existed
	 * keep the old value until the Settings form is saved once (the form writes both).
	 *
	 * @return array<string,bool>
	 */
	public static function feature_map(): array {
		return self::featureMap();
	}

	private static function featureMap(): array {
		$stored = get_option( Features::OPTION, array() );
		$map    = Features::all();
		foreach ( array(
			'topup_coupons'        => 'dr_wallet_topup_allow_coupons',
			'topup_gateway_charge' => 'dr_wallet_topup_gateway_charge',
		) as $key => $legacy ) {
			if ( ! ( is_array( $stored ) && array_key_exists( $key, $stored ) ) ) {
				$map[ $key ] = (bool) (int) get_option( $legacy, 0 );
			}
		}
		return $map;
	}

	public static function topup_allow_coupons(): bool {
		return FeatureGate::topupCouponsAllowed( self::featureMap() );
	}

	/** @return array{enabled:bool,percent:string,fixed:string} */
	public static function topup_fee(): array {
		return array(
			'enabled' => FeatureGate::topupGatewayChargeAllowed( self::featureMap() ),
			'percent' => (string) get_option( 'dr_wallet_topup_fee_percent', '0' ),
			'fixed'   => (string) get_option( 'dr_wallet_topup_fee_fixed', '0' ),
		);
	}

	/** @return array<string,mixed> One wallet action's settings (see ActionSettings). */
	public static function action( string $name ): array {
		return ActionSettings::read( $name, 'get_option' );
	}

	public static function topup_expiry_days(): int {
		return max( 0, (int) get_option( 'dr_wallet_topup_expiry_days', 0 ) );
	}

	/** Failed code attempts allowed per IP and per user inside 15 minutes. */
	public static function code_attempts_max(): int {
		return max( 1, min( 1000, (int) get_option( 'dr_wallet_code_attempts_max', 10 ) ) );
	}

	/** Trailing digits that identify a phone number (gift recipient lookup). Default 10 (Egypt). */
	/** Life of platform cashback sent without its own expiry date (days, 1-3650, default 30). */
	public static function platform_cashback_days(): int {
		return max( 1, min( 3650, (int) get_option( 'dr_wallet_platform_cashback_days', 30 ) ) );
	}

	/** Connector access: 'control' (read and change, the default) or 'read' (read only). */
	public static function connector_mode(): string {
		return 'read' === get_option( 'dr_wallet_connector_mode', 'control' ) ? 'read' : 'control';
	}

	/** True when the connector is on and Social sends the customer messages instead of the wallet's own emails. */
	public static function mute_customer_emails(): bool {
		return Features::enabled( 'connector' ) && 1 === (int) get_option( 'dr_wallet_connector_mute_emails', 0 );
	}

	/** @return array{account_max:int,account_lock_minutes:int,group_lock_hours:int,accounts:int,site_max:int,pause:bool} Code guessing protection (feature `code_guard`). */
	public static function code_guard(): array {
		return array(
			'account_max'          => max( 1, min( 100, (int) get_option( 'dr_wallet_code_guard_account_max', 5 ) ) ),
			'account_lock_minutes' => max( 1, min( 10080, (int) get_option( 'dr_wallet_code_guard_account_lock', 60 ) ) ),
			'group_lock_hours'     => max( 1, min( 720, (int) get_option( 'dr_wallet_code_guard_group_hours', 24 ) ) ),
			'accounts'             => max( 2, min( 50, (int) get_option( 'dr_wallet_code_guard_accounts', 3 ) ) ),
			'site_max'             => max( 10, min( 100000, (int) get_option( 'dr_wallet_code_guard_site_max', 200 ) ) ),
			'pause'                => 1 === (int) get_option( 'dr_wallet_code_guard_pause', 0 ),
		);
	}

	public static function phone_digits(): int {
		return max( 6, min( 15, (int) get_option( 'dr_wallet_phone_digits', 10 ) ) );
	}

	/** API requests allowed per key and minute (default 120). */
	public static function api_rate_limit(): int {
		return max( 1, min( 10000, (int) get_option( 'dr_wallet_api_rate_limit', 120 ) ) );
	}

	/** Converter bound to the rate at this very moment. */
	public static function converter(): Converter {
		return new Converter( self::rate_table_info()['table'] );
	}

	/** Currency mirrored into the legacy `_current_woo_wallet_balance` meta. */
	public static function legacy_currency(): string {
		$stored = strtoupper( (string) get_option( 'dr_wallet_legacy_currency', '' ) );
		if ( Currency::isSupported( $stored ) ) {
			return $stored;
		}
		$store = self::store_currency();
		return Currency::isSupported( $store ) ? $store : Currency::base();
	}

	/**
	 * The shop's own currency, read from the option and NOT through the `woocommerce_currency` filter (a currency
	 * switcher returns the visitor's currency there).
	 */
	public static function store_currency(): string {
		return strtoupper( (string) get_option( 'woocommerce_currency', '' ) );
	}

	/** The legacy balances' currency is known: saved by the admin, or the shop's own currency is a wallet currency. */
	public static function legacy_currency_known(): bool {
		return Currency::isSupported( strtoupper( (string) get_option( 'dr_wallet_legacy_currency', '' ) ) ) || Currency::isSupported( self::store_currency() );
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
