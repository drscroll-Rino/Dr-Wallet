<?php
namespace DrWallet\Tests;

use DrWallet\Rules\Windows;
use PHPUnit\Framework\TestCase;

class WindowsTest extends TestCase {

	private function t( string $local, string $tz = 'Africa/Cairo' ): \DateTimeImmutable {
		return new \DateTimeImmutable( $local, new \DateTimeZone( $tz ) );
	}

	public function testNoWindowIsAlwaysActive(): void {
		$this->assertTrue( Windows::isActive( array(), $this->t( '2026-03-10 12:00:00' ) ) );
	}

	public function testStartInclusiveEndExclusive(): void {
		$r = array( 'starts_at' => '2026-03-10 09:00:00', 'ends_at' => '2026-03-10 17:00:00' );
		$this->assertSame( Windows::SCHEDULED, Windows::status( $r, $this->t( '2026-03-10 08:59:59' ) ) );
		$this->assertTrue( Windows::isActive( $r, $this->t( '2026-03-10 09:00:00' ) ), 'start is inclusive' );
		$this->assertTrue( Windows::isActive( $r, $this->t( '2026-03-10 16:59:59' ) ) );
		$this->assertSame( Windows::EXPIRED, Windows::status( $r, $this->t( '2026-03-10 17:00:00' ) ), 'end is exclusive' );
		$this->assertTrue( Windows::isActive( array( 'starts_at' => '2026-03-10 09:00' ), $this->t( '2026-03-10 09:00:00' ) ), 'minute precision accepted' );
	}

	public function testDaysOfWeek(): void {
		$r = array( 'days_of_week' => '1,3' ); // Monday, Wednesday.
		$this->assertTrue( Windows::isActive( $r, $this->t( '2026-03-09 10:00:00' ) ), '2026-03-09 is a Monday' );
		$this->assertFalse( Windows::isActive( $r, $this->t( '2026-03-10 10:00:00' ) ) );
		$this->assertTrue( Windows::isActive( array( 'days_of_week' => array( 0 ) ), $this->t( '2026-03-08 10:00:00' ) ), 'Sunday is 0' );
		$this->assertFalse( Windows::isActive( array( 'days_of_week' => 'x' ), $this->t( '2026-03-08 10:00:00' ) ), 'unreadable days fail closed' );
	}

	public function testTimeOfDayBoundaries(): void {
		$r = array( 'time_from' => '09:00', 'time_to' => '17:00' );
		$this->assertFalse( Windows::isActive( $r, $this->t( '2026-03-10 08:59:59' ) ) );
		$this->assertTrue( Windows::isActive( $r, $this->t( '2026-03-10 09:00:00' ) ) );
		$this->assertTrue( Windows::isActive( $r, $this->t( '2026-03-10 16:59:59' ) ) );
		$this->assertFalse( Windows::isActive( $r, $this->t( '2026-03-10 17:00:00' ) ) );
		$this->assertTrue( Windows::isActive( array( 'time_from' => '09:00' ), $this->t( '2026-03-10 03:00:00' ) ), 'one bound alone does not restrict' );
		$this->assertTrue( Windows::isActive( array( 'time_from' => '09:00', 'time_to' => '09:00' ), $this->t( '2026-03-10 03:00:00' ) ), 'equal = all day' );
	}

	public function testCrossMidnightWindow(): void {
		$r = array( 'time_from' => '22:00', 'time_to' => '02:00' );
		$this->assertTrue( Windows::isActive( $r, $this->t( '2026-03-10 22:00:00' ) ) );
		$this->assertTrue( Windows::isActive( $r, $this->t( '2026-03-10 23:59:59' ) ) );
		$this->assertTrue( Windows::isActive( $r, $this->t( '2026-03-11 00:00:00' ) ) );
		$this->assertTrue( Windows::isActive( $r, $this->t( '2026-03-11 01:59:59' ) ) );
		$this->assertFalse( Windows::isActive( $r, $this->t( '2026-03-11 02:00:00' ) ) );
		$this->assertFalse( Windows::isActive( $r, $this->t( '2026-03-10 21:59:59' ) ) );
	}

	public function testCrossMidnightDayBelongsToTheStartDay(): void {
		// Friday 22:00 -> Saturday 02:00 for rule days = Friday (5). 2026-03-13 is a Friday.
		$r = array( 'time_from' => '22:00', 'time_to' => '02:00', 'days_of_week' => '5' );
		$this->assertTrue( Windows::isActive( $r, $this->t( '2026-03-13 23:00:00' ) ) );
		$this->assertTrue( Windows::isActive( $r, $this->t( '2026-03-14 01:00:00' ) ), 'Saturday 01:00 belongs to the Friday window' );
		$this->assertFalse( Windows::isActive( $r, $this->t( '2026-03-14 23:00:00' ) ), 'Saturday evening is a Saturday window' );
		$this->assertFalse( Windows::isActive( $r, $this->t( '2026-03-13 01:00:00' ) ), 'Friday 01:00 belongs to the Thursday window' );
	}

	public function testTimeZoneOfNowIsUsedAndDefaultZoneDoesNotLeak(): void {
		$default = date_default_timezone_get();
		try {
			date_default_timezone_set( 'Pacific/Auckland' );
			$r = array( 'starts_at' => '2026-03-10 09:00:00', 'ends_at' => '2026-03-10 17:00:00', 'time_from' => '09:00', 'time_to' => '17:00' );
			// The same instant, 12:00 in Cairo (UTC+2 in March) = 10:00 UTC.
			$cairo = $this->t( '2026-03-10 12:00:00', 'Africa/Cairo' );
			$utc   = $cairo->setTimezone( new \DateTimeZone( 'UTC' ) );
			$this->assertTrue( Windows::isActive( $r, $cairo ) );
			$this->assertTrue( Windows::isActive( $r, $utc ), '10:00 UTC is inside 09-17 too' );
			$late = $this->t( '2026-03-10 18:30:00', 'Africa/Cairo' ); // 16:30 UTC.
			$this->assertFalse( Windows::isActive( $r, $late ), 'wall clock of the site zone: 18:30 is outside' );
			$this->assertTrue( Windows::isActive( $r, $late->setTimezone( new \DateTimeZone( 'UTC' ) ) ), 'the same instant read in UTC is 16:30, inside: the zone of $now decides' );
			$this->assertSame( Windows::EXPIRED, Windows::status( array( 'ends_at' => '2026-03-10 12:00:00' ), $cairo ) );
		} finally {
			date_default_timezone_set( $default );
		}
	}

	public function testUnreadableDataFailsClosed(): void {
		$this->assertSame( Windows::INACTIVE, Windows::status( array( 'starts_at' => '2026-02-30 10:00:00' ), $this->t( '2026-03-10 12:00:00' ) ) );
		$this->assertSame( Windows::INACTIVE, Windows::status( array( 'time_from' => '25:00', 'time_to' => '02:00' ), $this->t( '2026-03-10 12:00:00' ) ) );
	}

	public function testParsers(): void {
		$this->assertSame( array( 0, 3, 6 ), Windows::parseDays( array( '6', '0', '3', '3' ) ) );
		$this->assertNull( Windows::parseDays( '7' ) );
		$this->assertNull( Windows::parseDays( 'a' ) );
		$this->assertTrue( Windows::validTime( '23:59' ) );
		$this->assertFalse( Windows::validTime( '24:00' ) );
		$this->assertFalse( Windows::validTime( '9:00' ) );
		$this->assertTrue( Windows::validDateTime( '2024-02-29 00:00:00' ) );
		$this->assertFalse( Windows::validDateTime( '2026-02-29 00:00:00' ) );
	}
}
