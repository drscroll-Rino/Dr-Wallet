<?php
/**
 * Uses per period of a code (feature `code_period_limit`): at most N uses a day, a week or a month, counted on the
 * whole code (all customers together). When a period is full the code stops, and works again when the next period
 * starts, until its own expiry. Periods follow the site's time zone; a week starts on the site's "Week starts on" day.
 * Pure.
 *
 * @package DrWallet
 */

namespace DrWallet\Codes;

final class CodePeriod {

	const PERIODS = array( 'day', 'week', 'month' );

	/** The code's limit, or null when it has none. @return array{period:string,uses:int}|null */
	public static function of( array $rules ): ?array {
		$p = isset( $rules['period'] ) ? (string) $rules['period'] : '';
		$n = isset( $rules['period_uses'] ) ? (int) $rules['period_uses'] : 0;
		return in_array( $p, self::PERIODS, true ) && $n > 0 ? array( 'period' => $p, 'uses' => $n ) : null;
	}

	/**
	 * The period that holds $nowUtc.
	 *
	 * @param string $tz        Site time zone: a name ("Africa/Cairo") or an offset ("+02:00").
	 * @param int    $weekStart 0 = Sunday ... 6 = Saturday.
	 * @return array{start:string,end:string} UTC 'Y-m-d H:i:s'; end = the start of the next period.
	 */
	public static function window( string $period, string $nowUtc, string $tz, int $weekStart = 1 ): array {
		try {
			$zone = new \DateTimeZone( '' === $tz ? 'UTC' : $tz );
		} catch ( \Exception $e ) {
			$zone = new \DateTimeZone( 'UTC' );
		}
		$utc   = new \DateTimeZone( 'UTC' );
		$local = ( new \DateTimeImmutable( $nowUtc, $utc ) )->setTimezone( $zone );
		$day   = $local->setTime( 0, 0, 0 );
		switch ( $period ) {
			case 'week':
				$back  = ( (int) $day->format( 'w' ) - max( 0, min( 6, $weekStart ) ) + 7 ) % 7;
				$start = $day->modify( '-' . $back . ' days' );
				$end   = $start->modify( '+7 days' );
				break;
			case 'month':
				$start = $day->modify( 'first day of this month' )->setTime( 0, 0, 0 );
				$end   = $start->modify( 'first day of next month' )->setTime( 0, 0, 0 );
				break;
			default:
				$start = $day;
				$end   = $day->modify( '+1 day' );
		}
		return array(
			'start' => $start->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
			'end'   => $end->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
		);
	}
}
