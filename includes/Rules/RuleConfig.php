<?php
/**
 * Parsing and validation of a rule (columns + `config` JSON). Pure: raw arrays in, normalised arrays and English error
 * literals out (the admin screen translates them). Nothing is saved when `errors` is not empty.
 *
 * Config layout (normalised):
 *   common:        stackable (0|1), combine_with_codes (0|1), conditions{...}
 *   discount:      selector{target,ids,groups}, kind (percent|fixed), value, max_discount
 *   qty_tiers:     selector, kind (percent|fixed_unit), tiers[{min_qty,value}]
 *   cart_tiers:    basis (subtotal|items|qty), kind (percent|fixed), tiers[{min_subtotal|min_items|min_qty,value}], max_discount
 *   bogo:          buy{selector}, buy_qty, get_same, get{selector}, get_qty, reward (free|percent), percent, max_applications
 *   bundle:        mode (set|products), set{selector}, count, products[{product_id,qty}], price
 *   free_shipping: min_subtotal, methods[]
 * Amounts are decimal strings in the STORE (order) currency. Percentages are 0-100.
 *
 * @package DrWallet
 */

namespace DrWallet\Rules;

use DrWallet\Money;

final class RuleConfig {

	const TYPES = array( 'discount', 'qty_tiers', 'cart_tiers', 'bogo', 'bundle', 'free_shipping' );

	const CURRENCIES = array( 'USD', 'EGP' );

	/**
	 * @param array $in  name, type, enabled, priority, starts_at, ends_at, days_of_week, time_from, time_to, config (raw arrays/strings).
	 * @param array $env Optional allow-lists: countries, gateways, roles, methods (string[]). Missing = not checked.
	 * @return array{spec:array,errors:string[]}
	 */
	public static function validate( array $in, array $env = array() ): array {
		$e    = array();
		$name = trim( (string) ( isset( $in['name'] ) ? $in['name'] : '' ) );
		if ( '' === $name || ( function_exists( 'mb_strlen' ) ? mb_strlen( $name ) : strlen( $name ) ) > 120 ) {
			$e[] = 'Enter a rule name (up to 120 characters).';
		}
		$type = isset( $in['type'] ) ? (string) $in['type'] : '';
		if ( ! in_array( $type, self::TYPES, true ) ) {
			$e[]  = 'Choose a rule type.';
			$type = 'discount';
		}
		$prio = trim( (string) ( isset( $in['priority'] ) ? $in['priority'] : '' ) );
		if ( '' === $prio ) {
			$prio = '10';
		}
		if ( ! preg_match( '/^\d{1,4}$/', $prio ) ) {
			$e[]  = 'Priority must be a whole number from 0 to 9999.';
			$prio = '10';
		}
		$starts = self::dateOrNull( isset( $in['starts_at'] ) ? $in['starts_at'] : '', $e );
		$ends   = self::dateOrNull( isset( $in['ends_at'] ) ? $in['ends_at'] : '', $e );
		if ( null !== $starts && null !== $ends && strcmp( $ends, $starts ) < 0 ) {
			$e[] = 'The end must not be before the start.';
		}
		$days = null;
		$raw  = isset( $in['days_of_week'] ) ? $in['days_of_week'] : array();
		if ( ! ( '' === $raw || array() === $raw || null === $raw ) ) {
			$d = Windows::parseDays( $raw );
			if ( null === $d ) {
				$e[] = 'Choose valid days of the week.';
			} elseif ( ! empty( $d ) && count( $d ) < 7 ) {
				$days = implode( ',', $d );
			}
		}
		$from = trim( (string) ( isset( $in['time_from'] ) ? $in['time_from'] : '' ) );
		$to   = trim( (string) ( isset( $in['time_to'] ) ? $in['time_to'] : '' ) );
		if ( '' !== $from || '' !== $to ) {
			if ( '' === $from || '' === $to ) {
				$e[] = 'Enter both times, or none.';
			} elseif ( ! Windows::validTime( $from ) || ! Windows::validTime( $to ) ) {
				$e[] = 'Times must be valid HH:MM values.';
			} elseif ( $from === $to ) {
				$e[] = 'The start and end time must differ.';
			}
		}
		$cfg = self::parse( $type, isset( $in['config'] ) && is_array( $in['config'] ) ? $in['config'] : array(), $env, $e );

		return array(
			'errors' => array_values( array_unique( $e ) ),
			'spec'   => array(
				'name'         => $name,
				'type'         => $type,
				'enabled'      => ! empty( $in['enabled'] ) && Util::bool( $in['enabled'] ) ? 1 : 0,
				'priority'     => (int) $prio,
				'starts_at'    => $starts,
				'ends_at'      => $ends,
				'days_of_week' => $days,
				'time_from'    => '' === $from || '' === $to ? null : $from,
				'time_to'      => '' === $from || '' === $to ? null : $to,
				'config'       => $cfg,
			),
		);
	}

	/**
	 * Best-effort normalisation of STORED config (never throws). Use parseStrict() semantics via errors to find out whether it is sound.
	 *
	 * @param mixed $raw JSON string or array.
	 * @return array{config:array,errors:string[]}
	 */
	public static function normalize( string $type, $raw ): array {
		if ( is_string( $raw ) ) {
			$raw = json_decode( $raw, true );
		}
		$e   = array();
		$cfg = self::parse( $type, is_array( $raw ) ? $raw : array(), array(), $e );
		return array( 'config' => $cfg, 'errors' => array_values( array_unique( $e ) ) );
	}

	/** @param string[] $e */
	private static function parse( string $type, array $raw, array $env, array &$e ): array {
		$cfg = array(
			'stackable'          => ! empty( $raw['stackable'] ) && Util::bool( $raw['stackable'] ) ? 1 : 0,
			'combine_with_codes' => ! empty( $raw['combine_with_codes'] ) && Util::bool( $raw['combine_with_codes'] ) ? 1 : 0,
			'conditions'         => self::conditions( isset( $raw['conditions'] ) && is_array( $raw['conditions'] ) ? $raw['conditions'] : array(), $env, $e ),
		);
		switch ( $type ) {
			case 'discount':
				$cfg['selector']     = Selector::parse( isset( $raw['selector'] ) ? $raw['selector'] : array(), true, $e );
				$cfg['kind']         = self::kind( $raw, array( 'percent', 'fixed' ), $e );
				$cfg['value']        = 'percent' === $cfg['kind'] ? self::percent( isset( $raw['value'] ) ? $raw['value'] : '', $e, false ) : self::amount( isset( $raw['value'] ) ? $raw['value'] : '', $e, false );
				$cfg['max_discount'] = self::optAmount( isset( $raw['max_discount'] ) ? $raw['max_discount'] : '', $e );
				break;
			case 'qty_tiers':
				$cfg['selector'] = Selector::parse( isset( $raw['selector'] ) ? $raw['selector'] : array(), false, $e );
				$cfg['kind']     = self::kind( $raw, array( 'percent', 'fixed_unit' ), $e );
				$cfg['tiers']    = self::tiers( isset( $raw['tiers'] ) ? $raw['tiers'] : array(), 'min_qty', true, 'percent' === $cfg['kind'], $e );
				break;
			case 'cart_tiers':
				$basis = isset( $raw['basis'] ) ? (string) $raw['basis'] : '';
				if ( ! in_array( $basis, array( 'subtotal', 'items', 'qty' ), true ) ) {
					$e[]   = 'Choose what the tiers are based on.';
					$basis = 'subtotal';
				}
				$cfg['basis']        = $basis;
				$cfg['kind']         = self::kind( $raw, array( 'percent', 'fixed' ), $e );
				$cfg['tiers']        = self::tiers( isset( $raw['tiers'] ) ? $raw['tiers'] : array(), self::tierKey( $basis ), 'subtotal' !== $basis, 'percent' === $cfg['kind'], $e );
				$cfg['max_discount'] = self::optAmount( isset( $raw['max_discount'] ) ? $raw['max_discount'] : '', $e );
				break;
			case 'bogo':
				$buy                    = isset( $raw['buy'] ) && is_array( $raw['buy'] ) ? $raw['buy'] : array();
				$get                    = isset( $raw['get'] ) && is_array( $raw['get'] ) ? $raw['get'] : array();
				$cfg['buy']             = Selector::parse( $buy, true, $e );
				$cfg['buy_qty']         = self::qty( isset( $raw['buy_qty'] ) ? $raw['buy_qty'] : '', $e, 1 );
				$cfg['get_same']        = ! empty( $raw['get_same'] ) && Util::bool( $raw['get_same'] ) ? 1 : 0;
				$cfg['get']             = $cfg['get_same'] ? $cfg['buy'] : Selector::parse( $get, true, $e );
				$cfg['get_qty']         = self::qty( isset( $raw['get_qty'] ) ? $raw['get_qty'] : '', $e, 1 );
				$reward                 = isset( $raw['reward'] ) ? (string) $raw['reward'] : '';
				if ( ! in_array( $reward, array( 'free', 'percent' ), true ) ) {
					$e[]    = 'Choose free or percent for the reward.';
					$reward = 'free';
				}
				$cfg['reward']          = $reward;
				$cfg['percent']         = 'percent' === $reward ? self::percent( isset( $raw['percent'] ) ? $raw['percent'] : '', $e, false ) : '100';
				$cfg['max_applications'] = self::qty( isset( $raw['max_applications'] ) ? $raw['max_applications'] : '0', $e, 0 );
				break;
			case 'bundle':
				$mode = isset( $raw['mode'] ) ? (string) $raw['mode'] : '';
				if ( ! in_array( $mode, array( 'set', 'products' ), true ) ) {
					$e[]  = 'Choose how the bundle is made.';
					$mode = 'set';
				}
				$cfg['mode']     = $mode;
				$cfg['set']      = array( 'target' => 'all', 'ids' => array(), 'groups' => array() );
				$cfg['count']    = 1;
				$cfg['products'] = array();
				if ( 'set' === $mode ) {
					$cfg['set']   = Selector::parse( isset( $raw['set'] ) ? $raw['set'] : array(), true, $e );
					$cfg['count'] = self::qty( isset( $raw['count'] ) ? $raw['count'] : '', $e, 1 );
				} else {
					$cfg['products'] = self::products( isset( $raw['products'] ) ? $raw['products'] : array(), $e );
				}
				$cfg['price'] = self::amount( isset( $raw['price'] ) ? $raw['price'] : '', $e, true );
				break;
			case 'free_shipping':
				$cfg['min_subtotal'] = self::optAmount( isset( $raw['min_subtotal'] ) ? $raw['min_subtotal'] : '', $e );
				$methods             = Util::strings( isset( $raw['methods'] ) ? $raw['methods'] : array() );
				if ( isset( $env['methods'] ) && is_array( $env['methods'] ) && array_diff( $methods, $env['methods'] ) ) {
					$e[] = 'Unknown shipping method.';
				}
				$cfg['methods'] = $methods;
				break;
		}
		return $cfg;
	}

	public static function tierKey( string $basis ): string {
		return 'items' === $basis ? 'min_items' : ( 'qty' === $basis ? 'min_qty' : 'min_subtotal' );
	}

	/** @param string[] $e */
	private static function conditions( array $c, array $env, array &$e ): array {
		$aud = isset( $c['audience'] ) ? (string) $c['audience'] : 'any';
		if ( ! in_array( $aud, array( 'any', 'logged_in', 'guests' ), true ) ) {
			$e[]  = 'Choose who the rule is for.';
			$aud = 'any';
		}
		$roles = array();
		foreach ( Util::strings( isset( $c['roles'] ) ? $c['roles'] : array() ) as $r ) {
			$roles[] = $r;
		}
		if ( ! empty( $roles ) && isset( $env['roles'] ) && is_array( $env['roles'] ) && array_diff( $roles, $env['roles'] ) ) {
			$e[] = 'Unknown role.';
		}
		$pays = Util::strings( isset( $c['payment_methods'] ) ? $c['payment_methods'] : array() );
		if ( ! empty( $pays ) && isset( $env['gateways'] ) && is_array( $env['gateways'] ) && array_diff( $pays, $env['gateways'] ) ) {
			$e[] = 'Unknown payment method.';
		}
		$countries = array();
		foreach ( Util::strings( isset( $c['shipping_countries'] ) ? $c['shipping_countries'] : array() ) as $cc ) {
			$cc = strtoupper( $cc );
			if ( ! preg_match( '/^[A-Z]{2}$/', $cc ) || ( isset( $env['countries'] ) && is_array( $env['countries'] ) && ! in_array( $cc, $env['countries'], true ) ) ) {
				$e[] = 'Unknown country code.';
				continue;
			}
			$countries[ $cc ] = $cc;
		}
		$cities = array();
		foreach ( preg_split( '/[\r\n,;]+/', is_array( $c['shipping_cities'] ?? null ) ? implode( "\n", $c['shipping_cities'] ) : (string) ( isset( $c['shipping_cities'] ) ? $c['shipping_cities'] : '' ), -1, PREG_SPLIT_NO_EMPTY ) as $city ) {
			$city = trim( $city );
			if ( '' !== $city ) {
				$cities[ self::lower( $city ) ] = substr( $city, 0, 60 );
			}
		}
		$wb    = isset( $c['wallet_balance'] ) && is_array( $c['wallet_balance'] ) ? $c['wallet_balance'] : array();
		$wmin  = trim( (string) ( isset( $wb['min'] ) ? $wb['min'] : '' ) );
		$wcur  = strtoupper( trim( (string) ( isset( $wb['currency'] ) ? $wb['currency'] : '' ) ) );
		$wallet = array( 'currency' => '', 'min' => '0' );
		if ( '' !== $wmin && '0' !== $wmin ) {
			$wallet['min'] = self::optAmount( $wmin, $e );
			if ( ! in_array( $wcur, self::CURRENCIES, true ) ) {
				$e[] = 'Choose a valid currency for the wallet condition.';
			} else {
				$wallet['currency'] = $wcur;
			}
		}
		return array(
			'audience'           => $aud,
			'roles'              => $roles,
			'customer_ids'       => Util::ints( isset( $c['customer_ids'] ) ? $c['customer_ids'] : array() ),
			'first_order'        => ! empty( $c['first_order'] ) && Util::bool( $c['first_order'] ) ? 1 : 0,
			'min_lifetime_spend' => self::optAmount( isset( $c['min_lifetime_spend'] ) ? $c['min_lifetime_spend'] : '', $e ),
			'payment_methods'    => $pays,
			'wallet_payment_only' => ! empty( $c['wallet_payment_only'] ) && Util::bool( $c['wallet_payment_only'] ) ? 1 : 0,
			'shipping_countries' => array_values( $countries ),
			'shipping_cities'    => array_values( $cities ),
			'wallet_balance'     => $wallet,
		);
	}

	/** @param string[] $e */
	private static function tiers( $raw, string $minKey, bool $minIsInt, bool $percent, array &$e ): array {
		$out  = array();
		$prev = null;
		$rows = is_array( $raw ) ? $raw : array();
		if ( empty( $rows ) ) {
			$e[] = 'Add at least one tier.';
			return array();
		}
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				$e[] = 'Each tier needs a minimum and a value.';
				continue;
			}
			$min = trim( (string) ( isset( $row[ $minKey ] ) ? $row[ $minKey ] : '' ) );
			$val = trim( (string) ( isset( $row['value'] ) ? $row['value'] : '' ) );
			if ( '' === $min || '' === $val ) {
				$e[] = 'Each tier needs a minimum and a value.';
				continue;
			}
			if ( $minIsInt ) {
				if ( ! ctype_digit( $min ) || (int) $min < 1 || strlen( $min ) > 9 ) {
					$e[] = 'Tier minimums must be whole numbers of 1 or more.';
					continue;
				}
				$minNorm = (string) (int) $min;
				$cmp     = null === $prev ? 1 : ( (int) $minNorm <=> (int) $prev );
			} else {
				try {
					$m = Money::fromDecimalString( $min );
				} catch ( \InvalidArgumentException $x ) {
					$e[] = 'Tier minimums must be amounts greater than 0.';
					continue;
				}
				if ( ! $m->isPositive() ) {
					$e[] = 'Tier minimums must be amounts greater than 0.';
					continue;
				}
				$minNorm = $m->toDecimalString( 8 );
				$cmp     = null === $prev ? 1 : $m->compare( Money::fromDecimalString( $prev ) );
			}
			if ( $cmp <= 0 ) {
				$e[] = 'Tier minimums must be strictly increasing.';
			}
			$prev = $minNorm;
			$out[] = array(
				$minKey => $minNorm,
				'value' => $percent ? self::percent( $val, $e, true ) : self::amount( $val, $e, true ),
			);
		}
		return $out;
	}

	/** @param string[] $e */
	private static function products( $raw, array &$e ): array {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $row ) {
			$id  = is_array( $row ) ? trim( (string) ( isset( $row['product_id'] ) ? $row['product_id'] : '' ) ) : '';
			$qty = is_array( $row ) ? trim( (string) ( isset( $row['qty'] ) ? $row['qty'] : '' ) ) : '';
			if ( '' === $id && '' === $qty ) {
				continue;
			}
			if ( ! ctype_digit( $id ) || (int) $id < 1 || ! ctype_digit( $qty ) || (int) $qty < 1 || (int) $qty > 1000 ) {
				$e[] = 'Each bundle product needs a product ID and a quantity of 1 or more.';
				continue;
			}
			$out[ (int) $id ] = array( 'product_id' => (int) $id, 'qty' => (int) $qty + ( isset( $out[ (int) $id ] ) ? $out[ (int) $id ]['qty'] : 0 ) );
		}
		if ( empty( $out ) ) {
			$e[] = 'Add at least one bundle product.';
		}
		return array_values( $out );
	}

	/** @param string[] $e */
	private static function kind( array $raw, array $allowed, array &$e ): string {
		$k = isset( $raw['kind'] ) ? (string) $raw['kind'] : '';
		if ( ! in_array( $k, $allowed, true ) ) {
			$e[] = 'Choose the discount kind.';
			return $allowed[0];
		}
		return $k;
	}

	/** @param mixed $v @param string[] $e Percent 0-100 (zero allowed only when $allowZero). */
	private static function percent( $v, array &$e, bool $allowZero ): string {
		$m = self::money( $v );
		if ( null === $m || $m->isNegative() || $m->compare( Money::fromUnits( 100 * Money::UNIT ) ) > 0 || ( ! $allowZero && ! $m->isPositive() ) ) {
			$e[] = 'A percentage must be between 0 and 100.';
			return '0';
		}
		return $m->toDecimalString( 8 );
	}

	/** @param mixed $v @param string[] $e Amount >= 0 (zero allowed only when $allowZero). */
	private static function amount( $v, array &$e, bool $allowZero ): string {
		$m = self::money( $v );
		if ( null === $m || $m->isNegative() || ( ! $allowZero && ! $m->isPositive() ) ) {
			$e[] = $allowZero ? 'Enter a valid amount (0 or more, up to 8 decimals).' : 'Enter an amount greater than 0 (up to 8 decimals).';
			return '0';
		}
		return $m->toDecimalString( 8 );
	}

	/** @param mixed $v @param string[] $e Optional amount: '' = 0 = off. */
	private static function optAmount( $v, array &$e ): string {
		if ( '' === trim( (string) $v ) ) {
			return '0';
		}
		$a = self::amount( $v, $e, true );
		return Money::fromDecimalString( $a )->isPositive() ? $a : '0';
	}

	/** @param mixed $v @param string[] $e Whole number >= $min. */
	private static function qty( $v, array &$e, int $min ): int {
		$v = trim( (string) $v );
		if ( ! ctype_digit( $v ) || (int) $v < $min || strlen( $v ) > 6 ) {
			$e[] = $min > 0 ? 'Enter a whole number of 1 or more.' : 'Enter a whole number, 0 or more.';
			return $min;
		}
		return (int) $v;
	}

	/** @param mixed $v */
	private static function money( $v ): ?Money {
		try {
			return Money::fromDecimalString( trim( (string) $v ) );
		} catch ( \InvalidArgumentException $x ) {
			return null;
		}
	}

	/** @param mixed $v @param string[] $e 'Y-m-d H:i:s' (or 'Y-m-d H:i') site time, '' = null. */
	private static function dateOrNull( $v, array &$e ): ?string {
		$v = trim( (string) $v );
		if ( '' === $v ) {
			return null;
		}
		if ( preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $v ) ) {
			$v .= ':00';
		}
		if ( ! Windows::validDateTime( $v ) ) {
			$e[] = 'Enter valid dates.';
			return null;
		}
		return $v;
	}

	public static function lower( string $s ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
	}
}
