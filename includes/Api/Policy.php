<?php
/**
 * Scope policy: which API key scope each route needs. Pure.
 *
 * @package DrWallet
 */

namespace DrWallet\Api;

final class Policy {

	const SCOPES = array( 'balance:read', 'transactions:read', 'company:read', 'codes:redeem', 'admin:write' );

	/** Route id => required scope. */
	const ROUTES = array(
		'me.balance'              => 'balance:read',
		'me.transactions'         => 'transactions:read',
		'company'                 => 'company:read',
		'me.codes.redeem'         => 'codes:redeem',
		'admin.adjust'            => 'admin:write',
		'admin.withdrawal_decide' => 'admin:write',
	);

	/**
	 * @param string[] $scopes Scopes granted to the key.
	 * @param string   $route  Route id (see ROUTES). Unknown routes are never allowed.
	 */
	public static function allows( array $scopes, string $route ): bool {
		if ( ! isset( self::ROUTES[ $route ] ) ) {
			return false;
		}
		return in_array( self::ROUTES[ $route ], $scopes, true );
	}

	/** "a,b" -> known scopes only, unique, in canonical order. */
	public static function parse( string $csv ): array {
		$have = array_map( 'trim', explode( ',', $csv ) );
		return array_values( array_intersect( self::SCOPES, $have ) );
	}

	/** @param mixed $list Submitted list. @return string[] Known scopes only. */
	public static function normalize( $list ): array {
		return self::parse( implode( ',', array_filter( (array) $list, 'is_string' ) ) );
	}
}
