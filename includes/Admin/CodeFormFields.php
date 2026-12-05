<?php
/**
 * Which "Create codes" form fields belong to which code type. Pure (no WordPress).
 *
 * The form hides the rest with a script, and the save handler drops them with filter(), so a hidden field can never
 * change what is created. Without JavaScript every field is shown and the server still ignores the foreign ones.
 *
 * @package DrWallet
 */

namespace DrWallet\Admin;

final class CodeFormFields {

	/** Fields every type has. */
	const COMMON = array( 'count', 'max_uses', 'valid_from', 'valid_until', 'locked_user', 'notes' );

	const WALLET = array( 'value', 'currency', 'batch_expiry_days' );

	const DISCOUNT = array(
		'discount_kind', 'value', 'currency', 'usage_limit_per_user', 'target', 'apply_to', 'mode',
		'ids', 'ids_products', 'ids_categories', 'groups', 'group_name', 'group_products',
		'min_amount', 'max_amount', 'min_items', 'max_items', 'order_rule', 'nth', 'ordinals',
	);

	const GIFT = array( 'product_id' );

	/**
	 * Fields of one type.
	 *
	 * @param string $kind Discount kind ('percent'|'fixed'|''). A percent discount has no currency; '' keeps every
	 *                     discount field (used before the kind is known, and without JavaScript).
	 * @return string[] Empty for an unknown type.
	 */
	public static function for( string $type, string $kind = '' ): array {
		switch ( $type ) {
			case 'wallet_credit':
				return array_merge( self::COMMON, self::WALLET );
			case 'cart_discount':
				$f = array_merge( self::COMMON, self::DISCOUNT );
				if ( 'percent' === $kind ) {
					$f = array_values( array_diff( $f, array( 'currency' ) ) );
				}
				return $f;
			case 'gift_card_game':
				return array_merge( self::COMMON, self::GIFT );
		}
		return array();
	}

	/** @return string[] Every type-specific field plus the common ones. */
	public static function all(): array {
		return array_values( array_unique( array_merge( self::COMMON, self::WALLET, self::DISCOUNT, self::GIFT ) ) );
	}

	/** @return string Space separated types that show $field (for a `data-types` attribute). */
	public static function typesFor( string $field ): string {
		$out = array();
		foreach ( array( 'wallet_credit', 'cart_discount', 'gift_card_game' ) as $t ) {
			if ( in_array( $field, self::for( $t ), true ) ) {
				$out[] = $t;
			}
		}
		return implode( ' ', $out );
	}

	/**
	 * Drop the posted form fields that do not belong to the type. Keys that are not form fields (type, token, nonce...)
	 * are kept. An unknown type loses every form field.
	 *
	 * @param array $raw Posted input.
	 */
	public static function filter( string $type, string $kind, array $raw ): array {
		$keep = self::for( $type, $kind );
		foreach ( self::all() as $field ) {
			if ( ! in_array( $field, $keep, true ) ) {
				unset( $raw[ $field ] );
			}
		}
		return $raw;
	}
}
