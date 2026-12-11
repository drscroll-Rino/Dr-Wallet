<?php
/**
 * Pure settings export / import (feature `settings_transfer`, off by default).
 *
 * The exported file is the Settings form as it would be posted, so an import goes through exactly the same
 * SettingsValidator as a normal save: nothing can be imported that the form would refuse. Customer lists (top-up and
 * withdrawal gates) are never exported: user ids differ between sites and the file must not carry customer data.
 * Balances, codes, rules, API keys and secrets are not settings and are never part of it.
 *
 * @package DrWallet
 */

namespace DrWallet;

final class SettingsTransfer {

	const FORMAT    = 'dr-wallet-settings';
	const VERSION   = 1;
	const MAX_BYTES = 200000;

	/** Form fields that are never exported nor imported (site-specific customer lists). */
	const EXCLUDED = array( 'topup_users', 'withdraw_users', 'order_gift_products', 'order_gift_categories' ); // Product / category ids belong to this site.

	/** Fields that are maps / lists (one level, scalar values). Every other field is a scalar. */
	const LIST_FIELDS = array( 'features', 'rule_types', 'topup_gateways', 'gateway_kinds', 'rates' );

	/**
	 * The export document.
	 *
	 * @param array<string,mixed> $form Current Settings form state.
	 */
	public static function pack( array $form, string $pluginVersion, string $time ): array {
		return array(
			'format'         => self::FORMAT,
			'version'        => self::VERSION,
			'plugin_version' => $pluginVersion,
			'exported_at'    => $time,
			'settings'       => self::clean( $form ),
		);
	}

	/**
	 * Read an uploaded / pasted document.
	 *
	 * @return array{settings:array<string,mixed>,error:string} error: ''|too_large|not_json|wrong_format|newer_version|empty
	 */
	public static function unpack( string $raw ): array {
		$fail = function ( string $why ): array {
			return array( 'settings' => array(), 'error' => $why );
		};
		if ( strlen( $raw ) > self::MAX_BYTES ) {
			return $fail( 'too_large' );
		}
		$raw = preg_replace( '/^\xEF\xBB\xBF/', '', trim( $raw ) ); // A BOM from a text editor.
		$doc = json_decode( (string) $raw, true );
		if ( ! is_array( $doc ) ) {
			return $fail( 'not_json' );
		}
		if ( ! isset( $doc['format'] ) || self::FORMAT !== $doc['format'] || ! isset( $doc['settings'] ) || ! is_array( $doc['settings'] ) ) {
			return $fail( 'wrong_format' );
		}
		if ( ! isset( $doc['version'] ) || ! is_int( $doc['version'] ) || $doc['version'] < 1 ) {
			return $fail( 'wrong_format' );
		}
		if ( $doc['version'] > self::VERSION ) {
			return $fail( 'newer_version' );
		}
		$settings = self::clean( $doc['settings'] );
		return empty( $settings ) ? $fail( 'empty' ) : array( 'settings' => $settings, 'error' => '' );
	}

	/** Maps merged key by key: a switch the file does not know (older plugin version) keeps this site's value. */
	const KEYED_FIELDS = array( 'features', 'rule_types', 'gateway_kinds', 'rates' );

	/**
	 * The form to validate: this site's current form, with every imported field replacing its own.
	 * Fields the file does not carry (and the excluded customer lists) keep this site's value; switch maps are merged
	 * key by key.
	 *
	 * @param array<string,mixed> $current  This site's form state.
	 * @param array<string,mixed> $imported Cleaned imported fields.
	 */
	public static function merge( array $current, array $imported ): array {
		foreach ( self::clean( $imported ) as $k => $v ) {
			if ( in_array( $k, self::KEYED_FIELDS, true ) && is_array( $v ) && isset( $current[ $k ] ) && is_array( $current[ $k ] ) ) {
				$current[ $k ] = $v + $current[ $k ];
				continue;
			}
			$current[ $k ] = $v;
		}
		return $current;
	}

	/**
	 * Payment gateways that do not exist on this site are dropped (they would block the whole import).
	 *
	 * @param string[] $known Gateway ids installed here.
	 * @return array{form:array,dropped:string[]}
	 */
	public static function dropUnknownGateways( array $form, array $known ): array {
		$dropped = array();
		if ( isset( $form['topup_gateways'] ) && is_array( $form['topup_gateways'] ) ) {
			$keep = array();
			foreach ( $form['topup_gateways'] as $id ) {
				if ( in_array( (string) $id, $known, true ) ) {
					$keep[] = (string) $id;
				} else {
					$dropped[] = (string) $id;
				}
			}
			$form['topup_gateways'] = $keep;
		}
		return array( 'form' => $form, 'dropped' => $dropped );
	}

	/**
	 * Keep only well-formed fields: names of lower-case letters, digits and _, never an excluded one; scalars as strings;
	 * the list fields as one-level arrays of strings with safe keys. Anything else is dropped silently (the validator
	 * then uses this site's value or the default).
	 *
	 * @param array<mixed,mixed> $in Raw fields.
	 * @return array<string,mixed>
	 */
	public static function clean( array $in ): array {
		$out = array();
		foreach ( $in as $k => $v ) {
			$k = (string) $k;
			if ( ! preg_match( '/^[a-z0-9_]{1,64}$/D', $k ) || in_array( $k, self::EXCLUDED, true ) ) {
				continue;
			}
			if ( in_array( $k, self::LIST_FIELDS, true ) ) {
				if ( ! is_array( $v ) ) {
					continue;
				}
				$list = array();
				foreach ( $v as $lk => $lv ) {
					if ( ! is_scalar( $lv ) || ! preg_match( '/^[A-Za-z0-9_\-\.:]{1,100}$/D', (string) $lk ) ) {
						continue;
					}
					$list[ $lk ] = is_bool( $lv ) ? ( $lv ? '1' : '0' ) : (string) $lv;
				}
				$out[ $k ] = array_keys( $list ) === range( 0, count( $list ) - 1 ) ? array_values( $list ) : $list;
				continue;
			}
			if ( is_scalar( $v ) ) {
				$out[ $k ] = is_bool( $v ) ? ( $v ? '1' : '0' ) : (string) $v;
			}
		}
		return $out;
	}
}
