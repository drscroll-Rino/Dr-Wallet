<?php
/**
 * Per-type on/off switches for discount rules (option `dr_wallet_rule_types`: type => bool, default every type ON).
 * The global kill switch is the feature `discount_rules` (Features).
 *
 * @package DrWallet
 */

namespace DrWallet\Rules;

final class RuleTypes {

	const OPTION = 'dr_wallet_rule_types';

	/** Pure resolver (unit-tested). @param mixed $stored Raw option value. @return array<string,bool> */
	public static function resolve( $stored ): array {
		$out = array();
		foreach ( RuleConfig::TYPES as $t ) {
			$out[ $t ] = ! ( is_array( $stored ) && array_key_exists( $t, $stored ) ) || filter_var( $stored[ $t ], FILTER_VALIDATE_BOOLEAN );
		}
		return $out;
	}

	/** @return array<string,bool> */
	public static function enabledMap(): array {
		return self::resolve( get_option( self::OPTION, array() ) );
	}
}
