<?php
/**
 * Option names, defaults and normalised reading of the wallet actions (signup, review, visit, referral, sell).
 * Pure: the option reader is injected so it can be tested without WordPress.
 *
 * @package DrWallet
 */

namespace DrWallet;

final class ActionSettings {

	const ACTIONS = array( 'signup', 'review', 'visit', 'referral', 'sell' );

	/** @return array<string,mixed> Option defaults (every switch off). */
	public static function defaults(): array {
		return array(
			'dr_wallet_act_signup'                    => 0,
			'dr_wallet_act_signup_amount'             => '0',
			'dr_wallet_act_signup_currency'           => 'USD',
			'dr_wallet_act_signup_expiry_days'        => 0,
			'dr_wallet_act_review'                    => 0,
			'dr_wallet_act_review_amount'             => '0',
			'dr_wallet_act_review_currency'           => 'USD',
			'dr_wallet_act_review_expiry_days'        => 0,
			'dr_wallet_act_review_approved_only'       => 1,
			'dr_wallet_act_visit'                     => 0,
			'dr_wallet_act_visit_amount'              => '0',
			'dr_wallet_act_visit_currency'            => 'USD',
			'dr_wallet_act_visit_expiry_days'         => 0,
			'dr_wallet_act_referral'                  => 0,
			'dr_wallet_act_referral_referrer_amount'  => '0',
			'dr_wallet_act_referral_referee_amount'   => '0',
			'dr_wallet_act_referral_currency'         => 'USD',
			'dr_wallet_act_referral_expiry_days'      => 0,
			'dr_wallet_act_sell'                      => 0,
		);
	}

	/**
	 * @param string   $name   signup|review|visit|referral|sell.
	 * @param callable $option function(string $name, $default) like get_option().
	 * @return array{enabled:bool,amount:Money,referee_amount:Money,currency:string,expiry_days:int,approved_only:bool}
	 *         Unreadable amounts become zero, unknown currencies USD.
	 */
	public static function read( string $name, callable $option ): array {
		$d    = self::defaults();
		$get  = static function ( string $suffix ) use ( $name, $option, $d ) {
			$full = 'dr_wallet_act_' . $name . $suffix;
			return call_user_func( $option, $full, array_key_exists( $full, $d ) ? $d[ $full ] : null );
		};
		$money = static function ( $raw ): Money {
			$m = is_scalar( $raw ) ? SettingsValidator::decimal( (string) $raw ) : null;
			return null === $m ? Money::zero() : $m;
		};
		$cur = strtoupper( (string) $get( '_currency' ) );
		return array(
			'enabled'        => (bool) (int) $get( '' ),
			'amount'         => $money( 'referral' === $name ? $get( '_referrer_amount' ) : $get( '_amount' ) ),
			'referee_amount' => $money( 'referral' === $name ? $get( '_referee_amount' ) : '0' ),
			'currency'       => Currency::isSupported( $cur ) ? $cur : Currency::base(),
			'expiry_days'    => max( 0, (int) $get( '_expiry_days' ) ),
			'approved_only'  => 'review' === $name ? (bool) (int) $get( '_approved_only' ) : true,
		);
	}
}
