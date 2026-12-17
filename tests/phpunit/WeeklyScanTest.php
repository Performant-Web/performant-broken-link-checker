<?php
/**
 * Covers WeeklyScan: the scan once a week, which the owner can switch off (SPEC §6 F9, Must never 7).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Tests;

use Performant\BrokenLinkChecker\Jobs;
use Performant\BrokenLinkChecker\Lifecycle;
use Performant\BrokenLinkChecker\Scanner;
use Performant\BrokenLinkChecker\Settings;
use Performant\BrokenLinkChecker\WeeklyScan;
use WP_UnitTestCase;

/**
 * The event's schedule and its handler.
 */
class WeeklyScanTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Lifecycle::install();
		Scanner::register();
		WeeklyScan::register();
		wp_clear_scheduled_hook( WeeklyScan::EVENT );
	}

	public function tear_down() {
		Jobs::cancel( Scanner::JOB );
		delete_option( Jobs::PREFIX . Scanner::JOB );
		delete_option( Settings::OPTION );
		wp_clear_scheduled_hook( WeeklyScan::EVENT );
		perflinks_drop_tables();
		parent::tear_down();
	}

	public function test_activation_schedules_the_weekly_event_a_week_ahead_and_nothing_at_once() {
		Lifecycle::activate();

		$event = wp_get_scheduled_event( WeeklyScan::EVENT );
		$this->assertNotFalse( $event );
		$this->assertSame( 'weekly', $event->schedule );
		$this->assertGreaterThanOrEqual( time() + 6 * DAY_IN_SECONDS, $event->timestamp );
		$this->assertFalse( Scanner::status()['running'], 'Activation starts no scan.' );
	}

	public function test_activation_schedules_nothing_when_the_switch_is_off() {
		Settings::update( array( 'weekly' => false ) );

		Lifecycle::activate();

		$this->assertFalse( wp_next_scheduled( WeeklyScan::EVENT ) );
	}

	public function test_the_event_starts_a_scan_triggered_weekly() {
		do_action( WeeklyScan::EVENT ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Our own event.

		$this->assertTrue( Scanner::status()['running'] );
		$this->assertSame( 'weekly', Jobs::state( Scanner::JOB )['trigger'] );
	}

	public function test_the_event_starts_nothing_while_a_scan_runs() {
		Scanner::start();
		$started = Scanner::status()['started'];

		do_action( WeeklyScan::EVENT ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Our own event.

		$this->assertSame( 'manual', Jobs::state( Scanner::JOB )['trigger'] );
		$this->assertSame( $started, Scanner::status()['started'] );
	}

	public function test_turning_the_switch_off_clears_the_event_and_on_schedules_it() {
		Lifecycle::activate();

		Settings::update( array( 'weekly' => false ) );
		$this->assertFalse( wp_next_scheduled( WeeklyScan::EVENT ) );

		Settings::update( array( 'weekly' => true ) );
		$this->assertGreaterThanOrEqual( time() + 6 * DAY_IN_SECONDS, wp_next_scheduled( WeeklyScan::EVENT ) );
	}

	public function test_deactivation_clears_the_event() {
		Lifecycle::activate();

		Lifecycle::deactivate();

		$this->assertFalse( wp_next_scheduled( WeeklyScan::EVENT ) );
	}

	/**
	 * Network activation, then a site created afterwards.
	 *
	 * @group ms-required
	 */
	public function test_network_activation_schedules_the_event_on_every_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$existing = self::factory()->blog->create();
		update_site_option( 'active_sitewide_plugins', array( plugin_basename( PERFLINKS_FILE ) => time() ) );

		Lifecycle::activate( true );
		$later = self::factory()->blog->create();

		$this->assertNotFalse( wp_next_scheduled( WeeklyScan::EVENT ) );
		foreach ( array( $existing, $later ) as $site_id ) {
			switch_to_blog( $site_id );
			$scheduled = wp_next_scheduled( WeeklyScan::EVENT );
			perflinks_drop_tables();
			restore_current_blog();
			$this->assertNotFalse( $scheduled, "Site {$site_id} has the weekly event." );
		}
		delete_site_option( 'active_sitewide_plugins' );
	}
}
