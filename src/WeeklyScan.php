<?php
/**
 * The scan once a week, which the owner can switch off.
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker;

/**
 * A recurring WP-Cron event, `perflinks_weekly_scan`, on WordPress's `weekly` recurrence (SPEC §6 F9).
 * Its first run is a week after it is scheduled, so activation contacts no site (Must never 7). Its handler
 * starts the same scan as Scan now; a scan already running is left alone and the next week tries again.
 */
final class WeeklyScan {

	public const EVENT   = 'perflinks_weekly_scan';
	public const TRIGGER = 'weekly';

	/**
	 * Hook the event. Adds a hook only: no query.
	 */
	public static function register(): void {
		add_action( self::EVENT, array( self::class, 'run' ) );
	}

	/**
	 * The event: start a scan, unless one is running (Scanner::start() refuses then).
	 */
	public static function run(): void {
		Scanner::start( self::TRIGGER );
	}

	/**
	 * Schedule the event a week ahead when the switch is on and it is not scheduled; clear it when off.
	 */
	public static function schedule(): void {
		if ( ! Settings::get( 'weekly' ) ) {
			self::unschedule();
			return;
		}
		if ( false === wp_next_scheduled( self::EVENT ) ) {
			wp_schedule_event( time() + WEEK_IN_SECONDS, 'weekly', self::EVENT );
		}
	}

	/**
	 * Remove the event: the switch was turned off, or the plugin deactivated.
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::EVENT );
	}

	/**
	 * When the next automatic scan is due, in Unix seconds, or null.
	 */
	public static function next(): ?int {
		$time = wp_next_scheduled( self::EVENT );
		return false === $time ? null : (int) $time;
	}
}
