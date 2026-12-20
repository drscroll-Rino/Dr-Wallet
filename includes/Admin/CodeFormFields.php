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
	const COMMON = array( 'count', 'max_uses', 'valid_from', 'valid_until', 'locked_user', 'customers_mode', 'customers', 'customers_email', 'period', 'period_uses', 'app_only', 'name', 'notes' );

	const WALLET = array( 'value', 'currency', 'batch_expiry_days', 'customers_limit', 'wallet_uses' );

	const DISCOUNT = array(
		'discount_kind', 'value', 'currency', 'usage_limit_per_user', 'target', 'apply_to', 'mode',
		'ids', 'ids_products', 'ids_categories', 'ids_var', 'ids_gname', 'ids_gcategories', 'ids_gproducts', 'ids_gvar',
		'groups', 'group_name', 'group_products',
		'min_amount', 'max_amount', 'min_items', 'max_items', 'order_rule', 'nth', 'ordinals',
		'cashback_kind', 'cashback_value', 'cashback_max', 'cashback_days', 'cashback_until',
	);

	const GIFT = array( 'product_id', 'customers_limit' );

	/**
	 * Fields of one type.
	 *
	 * @param string $kind Discount kind ('percent'|'fixed'|''). Both kinds keep the currency: a fixed discount is in
	 *                     it, and a percent discount uses it (optional) for the min/max amount rules.
	 * @return string[] Empty for an unknown type.
	 */
	public static function for( string $type, string $kind = '' ): array {
		unset( $kind ); // Kept for callers; no discount field depends on the kind.
		switch ( $type ) {
			case 'wallet_credit':
				return array_merge( self::COMMON, self::WALLET );
			case 'cart_discount':
				return array_merge( self::COMMON, self::DISCOUNT );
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
