<?php
/**
 * Date / day / time-of-day window of a rule. Pure: everything is judged in the time zone of the `$now` that is passed in
 * (the caller passes "now" in the WordPress time zone), never in PHP's default zone.
 *
 * Semantics (documented in the README):
 * - starts_at is INCLUSIVE, ends_at is EXCLUSIVE: the rule is live on [starts_at, ends_at). Both are wall-clock
 *   `Y-m-d H:i:s` values of the site time zone.
 * - days_of_week: 0 = Sunday .. 6 = Saturday; empty/null = every day.
 * - time_from is INCLUSIVE, time_to is EXCLUSIVE (HH:MM). time_from > time_to means the window crosses midnight
 *   (22:00-02:00). For such a window the day of week is the day the window STARTED: Friday 22:00-02:00 is live until
 *   Saturday 02:00 when Friday is selected.
 * - time_from and time_to must both be set to restrict the time of day; equal values mean "all day".
 *
 * @package DrWallet
 */

namespace DrWallet\Rules;

final class Windows {

	const ACTIVE    = 'active';
	const SCHEDULED = 'scheduled';
	const EXPIRED   = 'expired';
	const INACTIVE  = 'inactive'; // Inside the date range but outside the allowed days / hours (or unreadable window data).

	/** @param Rule|array $rule Rule, or an array with starts_at, ends_at, days_of_week, time_from, time_to. */
	public static function isActive( $rule, \DateTimeImmutable $now ): bool {
		return self::ACTIVE === self::status( $rule, $now );
	}

	/** @param Rule|array $rule See isActive(). @return string One of the constants above. */
	public static function status( $rule, \DateTimeImmutable $now ): string {
		$tz    = $now->getTimezone();
		$ts    = $now->getTimestamp();
		$start = self::dateTime( self::field( $rule, 'starts_at' ), $tz );
		$end   = self::dateTime( self::field( $rule, 'ends_at' ), $tz );
		if ( false === $start || false === $end ) {
			return self::INACTIVE; // Fail closed on unreadable data.
		}
		if ( null !== $start && $ts < $start ) {
			return self::SCHEDULED;
		}
		if ( null !== $end && $ts >= $end ) {
			return self::EXPIRED;
		}
		$days = self::days( self::field( $rule, 'days_of_week' ) );
		$from = self::minutes( self::field( $rule, 'time_from' ) );
		$to   = self::minutes( self::field( $rule, 'time_to' ) );
		if ( false === $from || false === $to ) {
			return self::INACTIVE;
		}
		$dow  = (int) $now->format( 'w' );
		$secs = (int) $now->format( 'G' ) * 3600 + (int) $now->format( 'i' ) * 60 + (int) $now->format( 's' );
		$day  = $dow;
		if ( null !== $from && null !== $to && $from !== $to ) {
			$f = $from * 60;
			$t = $to * 60;
			if ( $f < $t ) {
				if ( $secs < $f || $secs >= $t ) {
					return self::INACTIVE;
				}
			} elseif ( $secs >= $f ) {
				$day = $dow; // Evening part: belongs to today.
			} elseif ( $secs < $t ) {
				$day = ( $dow + 6 ) % 7; // After midnight: belongs to the day the window started.
			} else {
				return self::INACTIVE;
			}
		}
		if ( ! empty( $days ) && ! in_array( $day, $days, true ) ) {
			return self::INACTIVE;
		}
		return self::ACTIVE;
	}

	/** @param mixed $v @return int[]|null Valid unique days, sorted; null when none given. */
	public static function parseDays( $v ): ?array {
		$list = is_array( $v ) ? $v : preg_split( '/[\s,;]+/', (string) $v, -1, PREG_SPLIT_NO_EMPTY );
		$out  = array();
		foreach ( (array) $list as $d ) {
			if ( ! is_numeric( $d ) || (int) $d < 0 || (int) $d > 6 || (string) (int) $d !== trim( (string) $d ) ) {
				return null;
			}
			$out[ (int) $d ] = (int) $d;
		}
		sort( $out );
		return array_values( $out );
	}

	/** True for a real "HH:MM" (00:00-23:59). */
	public static function validTime( string $v ): bool {
		return 1 === preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $v );
	}

	/** True for a real "Y-m-d H:i:s" calendar date-time. */
	public static function validDateTime( string $v ): bool {
		$d = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $v, new \DateTimeZone( 'UTC' ) );
		return false !== $d && $d->format( 'Y-m-d H:i:s' ) === $v;
	}

	/** @param Rule|array $rule */
	private static function field( $rule, string $k ) {
		if ( is_object( $rule ) ) {
			return isset( $rule->$k ) ? $rule->$k : null;
		}
		return isset( $rule[ $k ] ) ? $rule[ $k ] : null;
	}

	/** @param mixed $v @return int[] */
	private static function days( $v ): array {
		if ( null === $v || '' === $v || array() === $v ) {
			return array();
		}
		$d = self::parseDays( $v );
		return null === $d ? array( -1 ) : $d; // Unreadable: matches no day.
	}

	/** @return int|null|false Timestamp, null when unset, false when unreadable. */
	private static function dateTime( $v, \DateTimeZone $tz ) {
		if ( null === $v || '' === $v ) {
			return null;
		}
		$v = (string) $v;
		if ( preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $v ) ) {
			$v .= ':00';
		}
		if ( ! self::validDateTime( $v ) ) {
			return false;
		}
		$d = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $v, $tz );
		return false === $d ? false : $d->getTimestamp();
	}

	/** @return int|null|false Minutes since midnight, null when unset, false when unreadable. */
	private static function minutes( $v ) {
		if ( null === $v || '' === $v ) {
			return null;
		}
		if ( ! self::validTime( (string) $v ) ) {
			return false;
		}
		return (int) substr( (string) $v, 0, 2 ) * 60 + (int) substr( (string) $v, 3, 2 );
	}
}
