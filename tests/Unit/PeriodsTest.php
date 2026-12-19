<?php
/**
 * Tests for the day and month periods in the site time zone.
 *
 * @package AryanX\Axle\AiGuard
 */

namespace AryanX\Axle\AiGuard\Tests\Unit;

use AryanX\Axle\AiGuard\Allowance;
use AryanX\Axle\AiGuard\Usage;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

/**
 * Covers Usage::periods(), Usage::start_utc() and Allowance::period().
 */
final class PeriodsTest extends GuardTestCase {

	/** 2026-12-31 15:00 UTC, which is already 2027-01-01 01:00 in UTC+10. */
	private const TIME = 1798729200;

	public function test_the_day_and_month_follow_the_site_time_zone(): void {
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'Australia/Brisbane' ) );

		$this->assertSame(
			array(
				'day'   => 'd:2027-01-01',
				'month' => 'm:2027-01',
			),
			Usage::periods( self::TIME )
		);
		$this->assertSame( 'g:2027-01-01', Allowance::period( self::TIME ) );
	}

	public function test_a_utc_site_is_unchanged(): void {
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'UTC' ) );

		$this->assertSame( 'd:2026-12-31', Usage::periods( self::TIME )['day'] );
		$this->assertSame( 'g:2026-12-31', Allowance::period( self::TIME ) );
	}

	public function test_the_filter_can_pick_another_zone(): void {
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'Australia/Brisbane' ) );
		Filters\expectApplied( 'axle_ai_guard_period_timezone' )->twice()->andReturn( 'UTC' );

		$this->assertSame( 'd:2026-12-31', Usage::periods( self::TIME )['day'] );
	}

	public function test_a_bad_zone_from_the_filter_falls_back_to_the_site_zone(): void {
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'Australia/Brisbane' ) );
		Filters\expectApplied( 'axle_ai_guard_period_timezone' )->twice()->andReturn( 'Mars/Base' );

		$this->assertSame( 'd:2027-01-01', Usage::periods( self::TIME )['day'] );
	}

	public function test_the_start_of_the_site_day_is_given_in_utc(): void {
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'Australia/Brisbane' ) );

		$this->assertSame( '2026-12-31 14:00:00', Usage::start_utc( self::TIME ) );
		$this->assertSame( '2026-12-31 14:00:00', Usage::start_utc( self::TIME, true ) );
	}
}
