<?php
/**
 * Admin form <-> rule input. Pure: posted strings in, the array RuleConfig::validate() wants out, plus the problems that can
 * only be seen while reading the text boxes (a tier line that is not "min:value"). Also parses the "Test a cart" sample lines.
 *
 * @package DrWallet
 */

namespace DrWallet\Rules;

use DrWallet\Admin\PickerInput;
use DrWallet\Money;
use DrWallet\ProductScope;

final class RuleForm {

	/**
	 * @param array $raw Unslashed, text-sanitised POST (textareas keep their line breaks).
	 * @return array{input:array,errors:string[]}
	 */
	public static function fromPost( array $raw ): array {
		$e   = array();
		$s   = static function ( string $k, string $d = '' ) use ( $raw ) {
			return isset( $raw[ $k ] ) && is_scalar( $raw[ $k ] ) ? trim( (string) $raw[ $k ] ) : $d;
		};
		$arr = static function ( string $k ) use ( $raw ) {
			return isset( $raw[ $k ] ) && is_array( $raw[ $k ] ) ? array_values( $raw[ $k ] ) : array();
		};
		$type = $s( 'type' );
		$cfg  = array(
			'stackable'          => $s( 'stackable' ),
			'combine_with_codes' => $s( 'combine_with_codes' ),
			'conditions'         => array(
				'audience'            => $s( 'c_audience', 'any' ),
				'roles'               => $arr( 'c_roles' ),
				'customer_ids'        => self::idList( $s( 'c_customer_ids' ), $e ),
				'first_order'         => $s( 'c_first_order' ),
				'min_lifetime_spend'  => $s( 'c_min_spend' ),
				'payment_methods'     => $arr( 'c_payment_methods' ),
				'wallet_payment_only' => $s( 'c_wallet_payment_only' ),
				'shipping_countries'  => $arr( 'c_countries' ),
				'shipping_cities'     => $s( 'c_cities' ),
				'wallet_balance'      => array( 'currency' => $s( 'c_wallet_currency' ), 'min' => $s( 'c_wallet_min' ) ),
			),
		);
		$sel = static function ( string $p ) use ( $raw, $s, &$e ) {
			return self::selector( $raw, $p, $s( $p . '_target' ), $e );
		};
		switch ( $type ) {
			case 'discount':
				$cfg += array( 'selector' => $sel( 'sel' ), 'kind' => $s( 'kind' ), 'value' => $s( 'value' ), 'max_discount' => $s( 'max_discount' ) );
				break;
			case 'qty_tiers':
				$cfg += array( 'selector' => $sel( 'sel' ), 'kind' => $s( 'kind' ), 'tiers' => self::tiers( $s( 'tiers' ), 'min_qty' ) );
				break;
			case 'cart_tiers':
				$basis = $s( 'basis' );
				$cfg  += array( 'basis' => $basis, 'kind' => $s( 'kind' ), 'tiers' => self::tiers( $s( 'tiers' ), RuleConfig::tierKey( $basis ) ), 'max_discount' => $s( 'max_discount' ) );
				break;
			case 'bogo':
				$cfg += array(
					'buy'              => $sel( 'buy' ),
					'buy_qty'          => $s( 'buy_qty' ),
					'get_same'         => $s( 'get_same' ),
					'get'              => $sel( 'get' ),
					'get_qty'          => $s( 'get_qty' ),
					'reward'           => $s( 'reward' ),
					'percent'          => $s( 'percent' ),
					'max_applications' => $s( 'max_applications', '0' ),
				);
				break;
			case 'bundle':
				$cfg += array( 'mode' => $s( 'mode' ), 'set' => $sel( 'set' ), 'count' => $s( 'count' ), 'products' => isset( $raw['bundle_pid'] ) && is_array( $raw['bundle_pid'] ) ? self::bundleRows( $raw ) : self::products( $s( 'products' ) ), 'price' => $s( 'price' ) );
				break;
			case 'free_shipping':
				$cfg += array( 'min_subtotal' => $s( 'min_subtotal' ), 'methods' => $arr( 'methods' ) );
				break;
		}
		return array(
			'errors' => array_values( array_unique( $e ) ),
			'input'  => array(
				'name'         => $s( 'name' ),
				'type'         => $type,
				'enabled'      => $s( 'enabled' ),
				'priority'     => $s( 'priority', '10' ),
				'starts_at'    => self::dateTime( $s( 'starts_at' ) ),
				'ends_at'      => self::dateTime( $s( 'ends_at' ) ),
				'days_of_week' => $arr( 'days_of_week' ),
				'time_from'    => $s( 'time_from' ),
				'time_to'      => $s( 'time_to' ),
				'config'       => $cfg,
			),
		);
	}

	/**
	 * Stored rule row -> the flat form values (inverse of fromPost()).
	 *
	 * @param array $row RuleStore row.
	 * @return array<string,mixed>
	 */
	public static function toFlat( array $row ): array {
		$type = (string) ( isset( $row['type'] ) ? $row['type'] : '' );
		$cfg  = RuleConfig::normalize( $type, isset( $row['config'] ) ? $row['config'] : array() )['config'];
		$c    = $cfg['conditions'];
		$plain = static function ( $v ) {
			try {
				return Money::fromDecimalString( (string) $v )->toPlainString();
			} catch ( \InvalidArgumentException $e ) {
				return (string) $v;
			}
		};
		$dt   = static function ( $v ) {
			return empty( $v ) ? '' : str_replace( ' ', 'T', substr( (string) $v, 0, 16 ) );
		};
		$sel  = static function ( string $p, array $s ) {
			$scope  = Selector::scope( $s );
			$groups = array();
			foreach ( 'group' === $s['target'] ? $s['ids'] : array() as $name ) {
				if ( isset( $s['groups'][ $name ] ) ) {
					$groups[ $name ] = $s['groups'][ $name ]; // Only the groups in use: an unused stored group is not revived.
				}
			}
			return array( $p . '_target' => $s['target'] ) + PickerInput::flat( $p, null === $scope ? ProductScope::none() : $scope, $groups );
		};
		$tiers = static function ( array $rows, string $minKey, bool $percent ) use ( $plain ) {
			$out = array();
			foreach ( $rows as $t ) {
				$out[] = $plain( $t[ $minKey ] ) . ':' . $plain( $t['value'] );
			}
			return implode( "\n", $out );
		};
		$flat = array(
			'name'                  => (string) ( isset( $row['name'] ) ? $row['name'] : '' ),
			'type'                  => $type,
			'enabled'               => ! empty( $row['enabled'] ) ? '1' : '',
			'priority'              => (string) ( isset( $row['priority'] ) ? (int) $row['priority'] : 10 ),
			'starts_at'             => $dt( isset( $row['starts_at'] ) ? $row['starts_at'] : '' ),
			'ends_at'               => $dt( isset( $row['ends_at'] ) ? $row['ends_at'] : '' ),
			'days_of_week'          => empty( $row['days_of_week'] ) ? array() : array_map( 'strval', (array) ( is_array( $row['days_of_week'] ) ? $row['days_of_week'] : (array) Windows::parseDays( $row['days_of_week'] ) ) ),
			'time_from'             => (string) ( isset( $row['time_from'] ) ? $row['time_from'] : '' ),
			'time_to'               => (string) ( isset( $row['time_to'] ) ? $row['time_to'] : '' ),
			'stackable'             => $cfg['stackable'] ? '1' : '',
			'combine_with_codes'    => $cfg['combine_with_codes'] ? '1' : '',
			'c_audience'            => $c['audience'],
			'c_roles'               => $c['roles'],
			'c_customer_ids'        => implode( ', ', $c['customer_ids'] ),
			'c_first_order'         => $c['first_order'] ? '1' : '',
			'c_min_spend'           => '0' === $c['min_lifetime_spend'] ? '' : $plain( $c['min_lifetime_spend'] ),
			'c_payment_methods'     => $c['payment_methods'],
			'c_wallet_payment_only' => $c['wallet_payment_only'] ? '1' : '',
			'c_countries'           => $c['shipping_countries'],
			'c_cities'              => implode( "\n", $c['shipping_cities'] ),
			'c_wallet_currency'     => $c['wallet_balance']['currency'],
			'c_wallet_min'          => '0' === $c['wallet_balance']['min'] ? '' : $plain( $c['wallet_balance']['min'] ),
		);
		$opt = static function ( $v ) use ( $plain ) {
			return '0' === (string) $v ? '' : $plain( $v );
		};
		switch ( $type ) {
			case 'discount':
				$flat += $sel( 'sel', $cfg['selector'] ) + array( 'kind' => $cfg['kind'], 'value' => $plain( $cfg['value'] ), 'max_discount' => $opt( $cfg['max_discount'] ) );
				break;
			case 'qty_tiers':
				$flat += $sel( 'sel', $cfg['selector'] ) + array( 'kind' => $cfg['kind'], 'tiers' => $tiers( $cfg['tiers'], 'min_qty', 'percent' === $cfg['kind'] ) );
				break;
			case 'cart_tiers':
				$flat += array( 'basis' => $cfg['basis'], 'kind' => $cfg['kind'], 'tiers' => $tiers( $cfg['tiers'], RuleConfig::tierKey( $cfg['basis'] ), 'percent' === $cfg['kind'] ), 'max_discount' => $opt( $cfg['max_discount'] ) );
				break;
			case 'bogo':
				$flat += $sel( 'buy', $cfg['buy'] ) + $sel( 'get', $cfg['get'] ) + array(
					'buy_qty'          => (string) $cfg['buy_qty'],
					'get_same'         => $cfg['get_same'] ? '1' : '',
					'get_qty'          => (string) $cfg['get_qty'],
					'reward'           => $cfg['reward'],
					'percent'          => 'percent' === $cfg['reward'] ? $plain( $cfg['percent'] ) : '',
					'max_applications' => (string) $cfg['max_applications'],
				);
				break;
			case 'bundle':
				$pids = array();
				$qtys = array();
				foreach ( $cfg['products'] as $p ) {
					$pids[] = (string) $p['product_id'];
					$qtys[] = (string) $p['qty'];
				}
				$flat += $sel( 'set', $cfg['set'] ) + array( 'mode' => $cfg['mode'], 'count' => (string) $cfg['count'], 'bundle_pid' => $pids, 'bundle_qty' => $qtys, 'price' => $plain( $cfg['price'] ) );
				break;
			case 'free_shipping':
				$flat += array( 'min_subtotal' => $opt( $cfg['min_subtotal'] ), 'methods' => $cfg['methods'] );
				break;
		}
		return $flat;
	}

	/**
	 * One "Applies to" picker (prefix $p) -> raw selector for Selector::parse(). The picker lists (P_categories[],
	 * P_products[] + P_var boxes, P_g* group blocks) are read; only the list of the chosen target counts. Older posts with
	 * the P_ids text and the P_groups textarea ("name: 1, 2" per line) are still read and merged.
	 *
	 * @param string[] $e Errors (by reference).
	 */
	public static function selector( array $raw, string $p, string $target, array &$e ): array {
		$legacy = isset( $raw[ $p . '_ids' ] ) && is_scalar( $raw[ $p . '_ids' ] ) ? trim( (string) $raw[ $p . '_ids' ] ) : '';
		$scope  = PickerInput::scope( $raw, $p );
		$out    = array( 'target' => $target, 'ids' => array(), 'variations' => array(), 'groups' => array() );
		switch ( $target ) {
			case 'category':
				$out['ids'] = array_values( array_unique( array_merge( $scope['categories'], array_map( 'intval', self::idList( $legacy, $e ) ) ) ) );
				break;
			case 'product':
				$out['ids']        = array_values( array_unique( array_merge( array_merge( $scope['products'], array_keys( $scope['variations'] ) ), array_map( 'intval', self::idList( $legacy, $e ) ) ) ) );
				$out['variations'] = $scope['variations'];
				break;
			case 'group':
				$g      = PickerInput::groups( $raw, $p );
				$groups = $g['groups'];
				$e      = array_merge( $e, $g['errors'] );
				$text   = isset( $raw[ $p . '_groups' ] ) && is_scalar( $raw[ $p . '_groups' ] ) ? (string) $raw[ $p . '_groups' ] : '';
				foreach ( self::groups( $text ) as $name => $ids ) {
					$name = ProductScope::name( $name );
					if ( isset( $groups[ $name ] ) ) {
						$e[] = 'Each product group needs a different name.';
						continue;
					}
					$groups[ $name ] = array( 'products' => $ids );
				}
				$out['groups'] = $groups;
				$out['ids']    = array_values( array_unique( array_merge( array_map( 'strval', array_keys( $groups ) ), Util::strings( $legacy ) ) ) );
				break;
		}
		return $out;
	}

	/**
	 * Bundle rows: bundle_pid[i] (product or variation, from the search picker) + bundle_qty[i]. Rows without a product
	 * are skipped; a quantity that is not a whole number is passed on so validation reports it.
	 *
	 * @return array<int,array{product_id:string,qty:string}>
	 */
	public static function bundleRows( array $raw ): array {
		$pids = isset( $raw['bundle_pid'] ) && is_array( $raw['bundle_pid'] ) ? $raw['bundle_pid'] : array();
		$qtys = isset( $raw['bundle_qty'] ) && is_array( $raw['bundle_qty'] ) ? $raw['bundle_qty'] : array();
		$out  = array();
		foreach ( $pids as $i => $pid ) {
			$pid = is_scalar( $pid ) ? trim( (string) $pid ) : '';
			if ( '' === $pid ) {
				continue;
			}
			$qty   = isset( $qtys[ $i ] ) && is_scalar( $qtys[ $i ] ) ? trim( (string) $qtys[ $i ] ) : '1';
			$out[] = array( 'product_id' => $pid, 'qty' => '' === $qty ? '1' : $qty );
		}
		return $out;
	}

	/**
	 * Sample cart rows of the test panel: test_pid[i] (search picker), test_qty[i], test_price[i]. Same checks as
	 * testLines(). Rows with neither a product nor a price are skipped.
	 *
	 * @return array{lines:array[],errors:string[]}
	 */
	public static function testRows( array $raw ): array {
		$pids   = isset( $raw['test_pid'] ) && is_array( $raw['test_pid'] ) ? $raw['test_pid'] : array();
		$qtys   = isset( $raw['test_qty'] ) && is_array( $raw['test_qty'] ) ? $raw['test_qty'] : array();
		$prices = isset( $raw['test_price'] ) && is_array( $raw['test_price'] ) ? $raw['test_price'] : array();
		$text   = array();
		foreach ( $pids as $i => $pid ) {
			$pid   = is_scalar( $pid ) ? trim( (string) $pid ) : '';
			$price = isset( $prices[ $i ] ) && is_scalar( $prices[ $i ] ) ? trim( (string) $prices[ $i ] ) : '';
			if ( '' === $pid && '' === $price ) {
				continue;
			}
			$qty    = isset( $qtys[ $i ] ) && is_scalar( $qtys[ $i ] ) && '' !== trim( (string) $qtys[ $i ] ) ? trim( (string) $qtys[ $i ] ) : '1';
			$tok    = static function ( string $v ): string {
				return '' === $v || preg_match( '/[\s,;]/', $v ) ? 'x' : $v; // One token per field, so a value can never shift the others.
			};
			$text[] = $tok( $pid ) . ', ' . $tok( $qty ) . ', ' . $tok( $price );
		}
		return self::testLines( implode( "\n", $text ) );
	}

	/** "5:10" per line (also "5,10" / "5 10") -> rows; a line that does not fit becomes an EMPTY row so validation rejects it. */
	public static function tiers( string $text, string $minKey ): array {
		$out = array();
		foreach ( preg_split( '/\R/', $text ) as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			$p     = preg_split( '/\s*[:,;]\s*|\s+/', $line );
			$out[] = 2 === count( $p ) ? array( $minKey => $p[0], 'value' => $p[1] ) : array( $minKey => '', 'value' => '' );
		}
		return $out;
	}

	/** "id:qty" per line (a bare id means qty 1). */
	public static function products( string $text ): array {
		$out = array();
		foreach ( preg_split( '/\R/', $text ) as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			$p     = preg_split( '/\s*[:,;x]\s*|\s+/', $line );
			$out[] = count( $p ) <= 2 ? array( 'product_id' => $p[0], 'qty' => isset( $p[1] ) ? $p[1] : '1' ) : array( 'product_id' => '', 'qty' => '' );
		}
		return $out;
	}

	/** "vip: 1, 2, 3" per line -> name => ids. Lines without a name or a valid id are dropped. */
	public static function groups( string $text ): array {
		$out = array();
		foreach ( preg_split( '/\R/', $text ) as $line ) {
			$p = explode( ':', $line, 2 );
			if ( 2 !== count( $p ) ) {
				continue;
			}
			$name = trim( $p[0] );
			$ids  = Util::ints( $p[1] );
			if ( '' !== $name && ! empty( $ids ) ) {
				$out[ substr( $name, 0, 60 ) ] = $ids;
			}
		}
		return $out;
	}

	/**
	 * Sample cart for the debug panel: "product_id, qty, price" per line.
	 *
	 * @return array{lines:array[],errors:string[]} Lines: product_id (int), qty (int), price (decimal string).
	 */
	public static function testLines( string $text ): array {
		$lines = array();
		$e     = array();
		foreach ( preg_split( '/\R/', $text ) as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			$p = preg_split( '/\s*[,;]\s*|\s+/', $line );
			if ( 3 !== count( $p ) || ! ctype_digit( $p[0] ) || (int) $p[0] < 1 || ! ctype_digit( $p[1] ) || (int) $p[1] < 1 || (int) $p[1] > 10000 ) {
				$e[] = 'Each sample line must be "product id, quantity, price".';
				continue;
			}
			try {
				$price = Money::fromDecimalString( $p[2] );
				if ( $price->isNegative() ) {
					throw new \InvalidArgumentException( 'negative' );
				}
			} catch ( \InvalidArgumentException $x ) {
				$e[] = 'Each sample line must be "product id, quantity, price".';
				continue;
			}
			$lines[] = array( 'product_id' => (int) $p[0], 'qty' => (int) $p[1], 'price' => $price->toDecimalString( 2 ) );
		}
		if ( empty( $lines ) && empty( $e ) ) {
			$e[] = 'Enter at least one sample line.';
		}
		if ( count( $lines ) > 50 ) {
			$e[] = 'At most 50 sample lines.';
		}
		return array( 'lines' => $lines, 'errors' => array_values( array_unique( $e ) ) );
	}

	/** @param string[] $e Tokens that are not positive whole numbers are an error (never silently dropped). */
	private static function idList( string $text, array &$e ): array {
		$ids = array();
		foreach ( preg_split( '/[\s,;]+/', $text, -1, PREG_SPLIT_NO_EMPTY ) as $t ) {
			if ( ctype_digit( $t ) && (int) $t > 0 ) {
				$ids[] = $t;
			} else {
				$e[] = 'IDs must be positive whole numbers separated by commas.';
			}
		}
		return $ids;
	}

	/** datetime-local "Y-m-dTH:i" -> "Y-m-d H:i:00"; anything else is passed on so validation flags it. */
	private static function dateTime( string $v ): string {
		return preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $v ) ? str_replace( 'T', ' ', $v ) . ':00' : $v;
	}
}
