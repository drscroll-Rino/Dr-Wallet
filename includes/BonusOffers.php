<?php
/**
 * Bonus games (feature `bonus_games`): buy a game, get a free game in the same order. Pure.
 *
 * An offer: name, enabled, the games that earn it (products: product or variation ids; categories: a product in a
 * sub-category matches its parent, the caller passes every ancestor), a mode and the free games:
 *   fixed   one chosen game (gift_products[0]);
 *   choose  the customer picks one of the free games on the game's page;
 *   random  a random free game, picked after payment;
 *   similar a random free game whose price is within `percent`% BELOW the bought game's price (never above), picked
 *           after payment.
 * The free games are gift_products plus every game of gift_categories (not for `fixed`). `max` is the most free games
 * one order gets from the offer (one per unit bought, up to max). `until` is the last day (site date, '' = none).
 * When a line matches several offers, the oldest offer (lowest id) wins.
 *
 * @package DrWallet
 */

namespace DrWallet;

final class BonusOffers {

	const OPTION     = 'dr_wallet_bonus_offers';
	const MAX_OFFERS = 200;
	const MAX_GIFTS  = 50;   // Most free games one offer gives on one order.
	const MODES      = array( 'fixed', 'choose', 'random', 'similar' );

	/** At least one enabled offer: bonus games are in use. */
	public static function active(): bool {
		foreach ( self::all() as $o ) {
			if ( $o['enabled'] ) {
				return true;
			}
		}
		return false;
	}

	/** @return array[] The saved offers, normalised. */
	public static function all(): array {
		$v   = function_exists( 'get_option' ) ? get_option( self::OPTION, array() ) : array();
		$out = array();
		foreach ( is_array( $v ) ? $v : array() as $r ) {
			$n = self::normalize( $r );
			if ( $n['id'] > 0 ) {
				$out[] = $n;
			}
		}
		return $out;
	}

	/** @return array Offer with every key and safe values. */
	public static function normalize( $raw ): array {
		$raw  = is_array( $raw ) ? $raw : array();
		$get  = static function ( string $k, $d ) use ( $raw ) {
			return array_key_exists( $k, $raw ) ? $raw[ $k ] : $d;
		};
		$mode = (string) $get( 'mode', 'fixed' );
		return array(
			'id'              => max( 0, (int) $get( 'id', 0 ) ),
			'name'            => self::text( $get( 'name', '' ), 100 ),
			'enabled'         => self::flag( $get( 'enabled', true ) ),
			'products'        => self::ints( $get( 'products', array() ) ),
			'categories'      => self::ints( $get( 'categories', array() ) ),
			'mode'            => in_array( $mode, self::MODES, true ) ? $mode : 'fixed',
			'gift_products'   => self::ints( $get( 'gift_products', array() ) ),
			'gift_categories' => self::ints( $get( 'gift_categories', array() ) ),
			'percent'         => max( 1, min( 100, (int) $get( 'percent', 20 ) ) ),
			'max'             => max( 1, min( self::MAX_GIFTS, (int) $get( 'max', 1 ) ) ),
			'until'           => self::date( $get( 'until', '' ) ),
		);
	}

	/**
	 * Check an offer from the form or the connector. Messages are English literals (translated by the screen).
	 *
	 * @param string $today Site date Y-m-d.
	 * @return array{offer:array,errors:string[]}
	 */
	public static function validate( array $in, string $today ): array {
		$r = self::normalize( $in );
		$e = array();
		if ( '' === $r['name'] ) {
			$e[] = 'Give the offer a name.';
		}
		if ( empty( $r['products'] ) && empty( $r['categories'] ) ) {
			$e[] = 'Choose at least one game or category that earns the free game.';
		}
		if ( isset( $in['mode'] ) && ! in_array( (string) $in['mode'], self::MODES, true ) ) {
			$e[] = 'Choose how the free game is given.';
		}
		if ( 'fixed' === $r['mode'] ) {
			if ( 1 !== count( $r['gift_products'] ) ) {
				$e[] = 'Choose exactly one free game.';
			}
			$r['gift_categories'] = array();
		} elseif ( empty( $r['gift_products'] ) && empty( $r['gift_categories'] ) ) {
			$e[] = 'Choose the free games (games or categories).';
		} elseif ( 'choose' === $r['mode'] && empty( $r['gift_categories'] ) && count( $r['gift_products'] ) < 2 ) {
			$e[] = 'Give the customer at least two free games to choose from.';
		}
		if ( isset( $in['percent'] ) && 'similar' === $r['mode'] ) {
			$p = trim( (string) $in['percent'] );
			if ( ! ctype_digit( $p ) || (int) $p < 1 || (int) $p > 100 ) {
				$e[] = 'The price range must be a whole number from 1 to 100.';
			}
		}
		if ( isset( $in['max'] ) ) {
			$m = trim( (string) $in['max'] );
			if ( ! ctype_digit( $m ) || (int) $m < 1 || (int) $m > self::MAX_GIFTS ) {
				$e[] = 'Free games per order must be a whole number from 1 to 50.';
			}
		}
		$until = isset( $in['until'] ) ? trim( (string) $in['until'] ) : '';
		if ( '' !== $until && '' === $r['until'] ) {
			$e[] = 'Enter a valid last day (YYYY-MM-DD).';
		} elseif ( '' !== $r['until'] && strcmp( $r['until'], $today ) < 0 ) {
			$e[] = 'The last day cannot be in the past.';
		}
		return array( 'offer' => $r, 'errors' => array_values( array_unique( $e ) ) );
	}

	/**
	 * Is the offer running today and does it cover this game?
	 *
	 * @param int[] $categoryIds The product's categories and all their ancestors.
	 */
	public static function matches( array $offer, int $productId, int $variationId, array $categoryIds, string $today ): bool {
		if ( empty( $offer['enabled'] ) || ( '' !== $offer['until'] && strcmp( $offer['until'], $today ) < 0 ) ) {
			return false;
		}
		if ( in_array( $productId, $offer['products'], true ) || ( $variationId > 0 && in_array( $variationId, $offer['products'], true ) ) ) {
			return true;
		}
		return ! empty( array_intersect( array_map( 'intval', $categoryIds ), $offer['categories'] ) );
	}

	/** The offer of a game: the oldest running offer that covers it, or null. */
	public static function forProduct( array $offers, int $productId, int $variationId, array $categoryIds, string $today ): ?array {
		$best = null;
		foreach ( $offers as $o ) {
			if ( self::matches( $o, $productId, $variationId, $categoryIds, $today ) && ( null === $best || $o['id'] < $best['id'] ) ) {
				$best = $o;
			}
		}
		return $best;
	}

	/**
	 * How many free games each line gets: one per unit, up to the offer's max on the whole order (lines in order).
	 *
	 * @param array[] $lines key, offer_id, qty.
	 * @param array   $max   offer id => max.
	 * @return array<string,int> line key => free games.
	 */
	public static function counts( array $lines, array $max ): array {
		$left = $max;
		$out  = array();
		foreach ( $lines as $l ) {
			$id = (int) $l['offer_id'];
			$n  = min( max( 0, (int) $l['qty'] ), isset( $left[ $id ] ) ? (int) $left[ $id ] : 0 );
			if ( $n > 0 ) {
				$out[ (string) $l['key'] ] = $n;
				$left[ $id ]              -= $n;
			}
		}
		return $out;
	}

	/**
	 * The free games a random offer may give for a bought game.
	 *
	 * @param array[] $candidates id, price (decimal string), stock (int|null: null = not tracked). Out-of-stock games are
	 *                            left out by the caller.
	 * @param int[]   $exclude    The bought game (product and variation).
	 * @return array[] Candidates in range.
	 */
	public static function eligible( array $offer, array $candidates, array $exclude, string $boughtPrice ): array {
		$out = array();
		$top = Money::fromNumeric( $boughtPrice );
		$low = $top->sub( $top->multiplyRounded( Money::fromDecimalString( (string) $offer['percent'] ), 100 ) );
		foreach ( $candidates as $c ) {
			if ( in_array( (int) $c['id'], array_map( 'intval', $exclude ), true ) ) {
				continue;
			}
			if ( 'similar' === $offer['mode'] ) {
				if ( ! $top->isPositive() || '' === (string) $c['price'] ) {
					continue;
				}
				$p = Money::fromNumeric( (string) $c['price'] );
				if ( $p->compare( $top ) > 0 || $p->compare( $low ) < 0 ) {
					continue;
				}
			}
			$out[] = $c;
		}
		return $out;
	}

	/**
	 * Pick n free games at random: different games while there are enough (and stock allows), then repeats.
	 *
	 * @param array[]  $candidates From eligible().
	 * @param callable $rand       fn(int $max): int in 0..max.
	 * @return int[] Product ids (fewer than n when stock runs out).
	 */
	public static function pick( array $candidates, int $n, callable $rand ): array {
		$stock = array();
		foreach ( $candidates as $c ) {
			$stock[ (int) $c['id'] ] = null === $c['stock'] ? PHP_INT_MAX : max( 0, (int) $c['stock'] );
		}
		$stock = array_filter( $stock );
		$out   = array();
		while ( count( $out ) < $n && ! empty( $stock ) ) {
			$fresh = array_values( array_diff( array_keys( $stock ), $out ) );
			$pool  = empty( $fresh ) ? array_keys( $stock ) : $fresh;
			$id    = $pool[ (int) $rand( count( $pool ) - 1 ) ];
			$out[] = $id;
			if ( --$stock[ $id ] <= 0 ) {
				unset( $stock[ $id ] );
			}
		}
		return $out;
	}

	private static function flag( $v ): bool {
		if ( is_bool( $v ) ) {
			return $v;
		}
		return is_scalar( $v ) && in_array( strtolower( (string) $v ), array( '1', 'true', 'yes', 'on' ), true );
	}

	/** @return int[] */
	private static function ints( $v ): array {
		$out = array();
		foreach ( is_array( $v ) ? $v : array() as $x ) {
			if ( is_numeric( $x ) && (int) $x > 0 ) {
				$out[ (int) $x ] = (int) $x;
			}
		}
		return array_values( $out );
	}

	private static function date( $v ): string {
		$v = is_string( $v ) ? trim( $v ) : '';
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $v, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return '';
		}
		return $v;
	}

	private static function text( $v, int $max ): string {
		$v = is_string( $v ) ? trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $v ) ) : '';
		return function_exists( 'mb_substr' ) ? mb_substr( $v, 0, $max, 'UTF-8' ) : substr( $v, 0, $max );
	}
}
