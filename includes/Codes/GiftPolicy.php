<?php
/**
 * Pure "Buy as a gift" rules: quantity cap, which gateways may pay for a gift, when codes may be issued, who receives
 * what. No WordPress calls, so every rule is unit-tested.
 *
 * @package DrWallet
 */

namespace DrWallet\Codes;

final class GiftPolicy {

	/** Most units one gift line may hold. */
	const MAX_UNITS = 5;

	/**
	 * Gateways whose orders reach `processing` WITHOUT money received (WooCommerce reports those orders as paid).
	 * A gift is never payable with them and never issued for them. Sites add their own through the filter
	 * `dr_wallet_gift_unpaid_gateways`.
	 */
	const UNPAID_GATEWAYS = array( 'cod' );

	const ACTION_ORDER = 'order'; // Registered recipient: a paid order on their account, no code.
	const ACTION_EMAIL = 'email'; // Unregistered recipient: code emailed, and shown to the buyer until used.
	const ACTION_SHOW  = 'show';  // Buyer keeps the code: shown on the order page until used, never emailed.

	/** Quantity clamped to 1..MAX_UNITS. */
	public static function clampQty( $raw ): int {
		return max( 1, min( self::MAX_UNITS, (int) $raw ) );
	}

	/** True when a gift line may hold this quantity. */
	public static function qtyAllowed( int $qty ): bool {
		return $qty >= 1 && $qty <= self::MAX_UNITS;
	}

	/**
	 * Cart lines over the cap.
	 *
	 * @param array[] $items Cart items keyed by cart key: 'gift' (bool), 'quantity' (int).
	 * @return string[] Keys of gift lines whose quantity must come down to MAX_UNITS.
	 */
	public static function overLimit( array $items ): array {
		$keys = array();
		foreach ( $items as $key => $item ) {
			if ( ! empty( $item['gift'] ) && (int) ( isset( $item['quantity'] ) ? $item['quantity'] : 0 ) > self::MAX_UNITS ) {
				$keys[] = (string) $key;
			}
		}
		return $keys;
	}

	/** A gift choice as stored on a cart / order line: an array with a known mode. */
	public static function isGift( $gift ): bool {
		return is_array( $gift ) && isset( $gift['mode'] ) && in_array( $gift['mode'], array( BuyAsGift::MODE_SHOW, BuyAsGift::MODE_SEND ), true );
	}

	/**
	 * Gateway ids that may pay for the cart / order.
	 *
	 * @param string[] $gatewayIds Available gateway ids.
	 * @param string[] $unpaid     Ids of gateways that do not collect money.
	 * @return string[] The ids to keep (unchanged when there is no gift line).
	 */
	public static function payableGateways( array $gatewayIds, bool $hasGift, array $unpaid ): array {
		if ( ! $hasGift ) {
			return array_values( $gatewayIds );
		}
		return array_values( array_diff( $gatewayIds, $unpaid ) );
	}

	/**
	 * Why nothing may be issued for an order, or null when issuing may start.
	 *
	 * @param array $order buyer (int), paid (bool, WC_Order::is_paid()), method (string), unpaid (string[]), lines (array[]),
	 *                     confirmed (bool, optional: an admin confirmed the payment).
	 * @return string|null 'no_gift' | 'guest' | 'unpaid' | 'unpaid_gateway' | null.
	 */
	public static function refusal( array $order ): ?string {
		if ( empty( $order['lines'] ) ) {
			return 'no_gift';
		}
		if ( (int) $order['buyer'] <= 0 ) {
			return 'guest';
		}
		if ( empty( $order['paid'] ) ) {
			return 'unpaid';
		}
		// An admin who confirmed the money (feature `gift_pay_later`) answers for any gateway; otherwise a gateway that
		// collects nothing never issues, even when WooCommerce calls the order paid.
		if ( empty( $order['confirmed'] ) && in_array( (string) $order['method'], (array) $order['unpaid'], true ) ) {
			return 'unpaid_gateway';
		}
		return null;
	}

	/**
	 * What one gift line becomes. Re-checked at issue time: a recipient who is the buyer (or is gone) falls back to
	 * showing the code to the buyer, who paid for it.
	 *
	 * @param array $gift mode, to_user (int), to_email (string).
	 */
	public static function action( array $gift, int $buyer ): string {
		if ( ! isset( $gift['mode'] ) || BuyAsGift::MODE_SEND !== $gift['mode'] ) {
			return self::ACTION_SHOW;
		}
		$toUser = isset( $gift['to_user'] ) ? (int) $gift['to_user'] : 0;
		if ( $toUser > 0 ) {
			return $toUser === $buyer ? self::ACTION_SHOW : self::ACTION_ORDER;
		}
		$email = isset( $gift['to_email'] ) ? (string) $gift['to_email'] : '';
		return self::validEmail( $email ) ? self::ACTION_EMAIL : self::ACTION_SHOW;
	}

	/**
	 * What the buyer typed as the recipient, as shown back to the buyer and the admin on the order: trimmed, one line,
	 * at most 100 characters. It is the buyer's own input, so it never tells whether that person has an account.
	 */
	public static function recipientLabel( string $raw ): string {
		$raw = trim( (string) preg_replace( '/\s+/u', ' ', $raw ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $raw, 0, 100, 'UTF-8' ) : substr( $raw, 0, 100 );
	}

	/**
	 * Should WooCommerce's "cancel unpaid orders" job leave this order alone? Yes for an order holding gift lines while
	 * gifts may wait for payment.
	 */
	public static function keepUnpaid( bool $cancel, bool $payLater, bool $hasGift ): bool {
		return ( $payLater && $hasGift ) ? false : $cancel;
	}

	/** Digits only (any country, any formatting: spaces, dashes, brackets, +). */
	public static function phoneDigits( string $raw ): string {
		return (string) preg_replace( '/\D+/', '', strtr( $raw, array( '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9', '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9' ) ) );
	}

	/** True when a stored phone number ends with the key (both compared as digits only). */
	public static function phoneMatches( string $stored, string $key ): bool {
		$d = self::phoneDigits( $stored );
		return '' !== $key && strlen( $d ) >= strlen( $key ) && substr( $d, -strlen( $key ) ) === $key;
	}

	/**
	 * Email-only sending: the recipient must be typed as an email address, and the buyer must have ticked the
	 * confirmation that a wrong address sends the gift to someone else, with no refund or cancellation once it is sent.
	 *
	 * @return string|null 'not_email' | 'not_confirmed' | null when the gift may be added.
	 */
	public static function emailOnlyRefusal( string $raw, bool $confirmed ): ?string {
		if ( false === strpos( trim( $raw ), '@' ) ) {
			return 'not_email';
		}
		return $confirmed ? null : 'not_confirmed';
	}

	/**
	 * Email-only sending, re-checked at checkout: a "send" gift line added before the switch was turned on has no
	 * confirmation (it may even point to a phone-resolved account). Such lines must be added again.
	 *
	 * @param mixed $gift A cart line's gift choice.
	 */
	public static function lacksEmailConfirmation( $gift ): bool {
		return self::isGift( $gift ) && BuyAsGift::MODE_SEND === $gift['mode'] && empty( $gift['confirmed_at'] );
	}

	public static function validEmail( string $email ): bool {
		return '' !== $email && strlen( $email ) <= 254 && false !== filter_var( $email, FILTER_VALIDATE_EMAIL );
	}

	/**
	 * Who a "send" gift goes to. Every refusal is the same null (one message for the buyer): an unknown phone, an
	 * ambiguous phone, a bad email and "that is you" cannot be told apart. An email is always accepted, registered
	 * or not, so the form never says whether an email has an account.
	 *
	 * @param callable $byEmail fn(string $email): int User id or 0.
	 * @param callable $byPhone fn(string $phoneKey): int User id, 0 when none or ambiguous.
	 * @param int      $digits  How many trailing digits identify a phone number (setting, default 10).
	 * @return array{to_user:int,to_email:string}|null
	 */
	public static function recipient( string $raw, int $buyer, string $buyerEmail, callable $byEmail, callable $byPhone, int $digits = 10 ): ?array {
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return null;
		}
		if ( false !== strpos( $raw, '@' ) ) {
			$email = strtolower( $raw );
			if ( ! self::validEmail( $email ) || strtolower( trim( $buyerEmail ) ) === $email ) {
				return null;
			}
			$user = (int) call_user_func( $byEmail, $email );
			if ( $user > 0 && $user === $buyer ) {
				return null;
			}
			return $user > 0 ? array( 'to_user' => $user, 'to_email' => '' ) : array( 'to_user' => 0, 'to_email' => $email );
		}
		$key = BuyAsGift::phoneKey( $raw, $digits );
		if ( '' === $key ) {
			return null;
		}
		$user = (int) call_user_func( $byPhone, $key );
		if ( $user <= 0 || $user === $buyer ) {
			return null;
		}
		return array( 'to_user' => $user, 'to_email' => '' );
	}
}
