<?php
/**
 * WooCommerce glue for payment-gateway kinds: scans the gateways installed on THIS site, applies the admin's choices and
 * hands the lists to top-up and Buy as a gift. Every list still passes through its filter.
 *
 * With feature `gateway_autodetect` off (default), the lists are the fixed WooCommerce core ones (bacs, cheque, cod).
 *
 * @package DrWallet
 */

namespace DrWallet;

use DrWallet\Codes\GiftPolicy;

final class Gateways {

	/** Admin choices (id => online|manual|cash). */
	const OPTION = 'dr_wallet_gateway_kinds';

	/** @var array<string,array{title:string,enabled:bool,kind:string,sure:bool}>|null Per-request scan cache. */
	private static $scan = null;

	/**
	 * Every gateway installed on the site (enabled or not), except the wallet itself, with its detected kind.
	 *
	 * @return array<string,array{title:string,enabled:bool,kind:string,sure:bool}>
	 */
	public static function scan(): array {
		if ( null !== self::$scan ) {
			return self::$scan;
		}
		$out = array();
		if ( function_exists( 'WC' ) && WC() && WC()->payment_gateways() ) {
			foreach ( (array) WC()->payment_gateways()->payment_gateways() as $id => $gw ) {
				$id = (string) $id;
				if ( TopupPolicy::NEVER_GATEWAY === $id || ! is_object( $gw ) ) {
					continue;
				}
				$chain  = array_merge( array( get_class( $gw ) ), array_values( (array) class_parents( $gw ) ) );
				$method = method_exists( $gw, 'get_method_title' ) ? (string) $gw->get_method_title() : '';
				$title  = method_exists( $gw, 'get_title' ) ? (string) $gw->get_title() : '';
				$d      = GatewayKinds::detect( $id, $chain, array( $method, $title ) );
				$out[ $id ] = array(
					'title'   => '' !== $method ? $method : ( '' !== $title ? $title : $id ),
					'enabled' => isset( $gw->enabled ) && 'yes' === $gw->enabled,
					'kind'    => $d['kind'],
					'sure'    => $d['sure'],
				);
			}
		}
		// Only cache a real scan: an early call (before WooCommerce loaded its gateways) must not freeze an empty list.
		if ( ! empty( $out ) ) {
			self::$scan = $out;
		}
		return $out;
	}

	/** @return array<string,string> Stored admin choices. */
	public static function overrides(): array {
		$clean = GatewayKinds::cleanOverrides( get_option( self::OPTION, array() ) );
		return $clean['values'];
	}

	public static function autodetect(): bool {
		return Features::enabled( 'gateway_autodetect' );
	}

	/**
	 * The four lists, or null when automatic detection is off or nothing could be scanned (callers use the fixed defaults).
	 *
	 * @return array{online:string[],offline:string[],processing:string[],unpaid:string[]}|null
	 */
	public static function lists(): ?array {
		if ( ! self::autodetect() ) {
			return null;
		}
		$scan = self::scan();
		if ( empty( $scan ) ) {
			return null;
		}
		return GatewayKinds::lists( GatewayKinds::resolve( $scan, self::overrides() ) );
	}

	/** Offline gateways (manual + cash). Filter `dr_wallet_offline_gateways`. */
	public static function offline(): array {
		$l = self::lists();
		$d = null === $l ? TopupPolicy::OFFLINE : $l['offline'];
		return TopupPolicy::idList( apply_filters( 'dr_wallet_offline_gateways', $d ), $d );
	}

	/** Gateways whose Processing status means an admin confirmed the money. Filter `dr_wallet_topup_processing_gateways`. */
	public static function processing(): array {
		$l = self::lists();
		$d = null === $l ? TopupPolicy::PROCESSING_CONFIRMS : $l['processing'];
		return TopupPolicy::idList( apply_filters( 'dr_wallet_topup_processing_gateways', $d ), $d );
	}

	/**
	 * Gateways that collect no money before Processing (never offered for a gift, never issued for).
	 * `cod` always stays in unless the admin explicitly chose another kind for it. Filter `dr_wallet_gift_unpaid_gateways`.
	 */
	public static function unpaid(): array {
		$l = self::lists();
		if ( null === $l ) {
			$d = GiftPolicy::UNPAID_GATEWAYS;
		} else {
			$over = self::overrides();
			$d    = $l['unpaid'];
			foreach ( GiftPolicy::UNPAID_GATEWAYS as $id ) {
				if ( ! isset( $over[ $id ] ) && ! in_array( $id, $d, true ) ) {
					$d[] = $id;
				}
			}
		}
		// A deny-list: a site may deliberately list the wallet gateway here, so it is not dropped.
		return TopupPolicy::idList( apply_filters( 'dr_wallet_gift_unpaid_gateways', $d ), $d, false );
	}

	/**
	 * Gateways a top-up may be paid with: ticked ones, plus every ENABLED online gateway when `topup_gateways_auto` is on
	 * (needs `gateway_autodetect`).
	 */
	public static function topupAllowed(): array {
		$l    = self::lists();
		$auto = null !== $l && Features::enabled( 'topup_gateways_auto' );
		$on   = array();
		if ( $auto ) {
			$scan = self::scan();
			foreach ( $l['online'] as $id ) {
				if ( ! empty( $scan[ $id ]['enabled'] ) ) {
					$on[] = $id;
				}
			}
		}
		return GatewayKinds::topupAllowed( Settings::topup_gateways(), $on, $auto );
	}
}
