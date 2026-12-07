<?php
/**
 * Pure feature-gate decisions. Each takes the resolved feature map (see Features::all()) and answers allowed / disabled,
 * so the rule "which switches must be on for this path" lives in one tested place. WordPress glue calls these and
 * never re-implements the combination.
 *
 * @package DrWallet
 */

namespace DrWallet;

final class FeatureGate {

	/** Code type => the feature switch of that type. */
	const CODE_TYPE_FEATURE = array(
		'wallet_credit'  => 'codes_wallet_credit',
		'cart_discount'  => 'codes_cart_discount',
		'gift_card_game' => 'codes_gift_cards',
	);

	/** @param array<string,mixed> $features Feature map. */
	private static function on( array $features, string $key ): bool {
		return ! empty( $features[ $key ] );
	}

	/**
	 * Codes system. With a type: master switch AND that type's switch (unknown type = disabled). Without: master only.
	 *
	 * @param array<string,mixed> $features Feature map.
	 */
	public static function codesAllowed( array $features, ?string $type = null ): bool {
		if ( ! self::on( $features, 'codes' ) ) {
			return false;
		}
		if ( null === $type ) {
			return true;
		}
		return isset( self::CODE_TYPE_FEATURE[ $type ] ) && self::on( $features, self::CODE_TYPE_FEATURE[ $type ] );
	}

	/** Partial payment (wallet fee at checkout): needs wallet payment as well. @param array<string,mixed> $features Feature map. */
	public static function partialPaymentAllowed( array $features ): bool {
		return self::on( $features, 'wallet_payment' ) && self::on( $features, 'partial_payment' );
	}

	/** Gateway charge on top-up orders. @param array<string,mixed> $features Feature map. */
	public static function topupGatewayChargeAllowed( array $features ): bool {
		return self::on( $features, 'topup_gateway_charge' );
	}

	/** Coupons on top-up carts (policy switch). @param array<string,mixed> $features Feature map. */
	public static function topupCouponsAllowed( array $features ): bool {
		return self::on( $features, 'topup_coupons' );
	}

	/**
	 * Sell content shortcode and unlock: feature switch, actions master and the sell action's own switch.
	 *
	 * @param array<string,mixed> $features      Feature map.
	 * @param bool                $sellActionOn  Option `dr_wallet_act_sell`.
	 */
	public static function sellContentAllowed( array $features, bool $sellActionOn ): bool {
		return self::on( $features, 'sell_content' ) && self::on( $features, 'actions' ) && $sellActionOn;
	}

	/**
	 * Referral cookie capture and rewards: actions master AND the referral action switch.
	 *
	 * @param array<string,mixed> $features         Feature map.
	 * @param bool                $referralActionOn Option `dr_wallet_act_referral`.
	 */
	public static function referralsAllowed( array $features, bool $referralActionOn ): bool {
		return self::on( $features, 'actions' ) && $referralActionOn;
	}
}
