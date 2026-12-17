<?php
/**
 * Covers Jobs: the batched, resumable, time-limited job runner (SPEC Must never 4, §7 CORE C5, §8).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Tests;

use Performant\BrokenLinkChecker\EventLog;
use Performant\BrokenLinkChecker\Jobs;
use WP_UnitTestCase;

/**
 * Each batch is run by firing the job's cron hook, as WP-Cron would.
 */
class JobsTest extends WP_UnitTestCase {

	private const CRASHED = 'A batch stopped without finishing (a fatal error, a memory limit or a killed request).';

	/**
	 * How many times the test callback ran.
	 *
	 * @var int
	 */
	private int $calls = 0;

	/**
	 * Batches (by call number, from 1) that throw.
	 *
	 * @var int[]
	 */
	private array $throw_on = array();

	public function set_up() {
		parent::set_up();
		Jobs::reset_registry();
		EventLog::reset();
		delete_option( EventLog::OPTION );
		$this->calls    = 0;
		$this->throw_on = array();
		Jobs::register( 'three', array( 'callback' => array( $this, 'three_batches' ) ) );
	}

	public function tear_down() {
		Jobs::deactivate();
		Jobs::reset_registry();
		parent::tear_down();
	}

	/**
	 * A job of three batches: each moves `step` on by one.
	 *
	 * @param array<string, mixed> $state The job's state.
	 * @return array<string, mixed>
	 * @throws \RuntimeException On the batches listed in $throw_on.
	 */
	public function three_batches( array $state ): array {
		++$this->calls;
		if ( in_array( $this->calls, $this->throw_on, true ) ) {
			throw new \RuntimeException( 'Batch ' . (int) $this->calls . ' failed.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output.
		}
		$step = (int) ( $state['step'] ?? 0 ) + 1;
		return array(
			'state'    => array( 'step' => $step ),
			'done'     => $step >= 3,
			'progress' => array(
				'done'  => $step,
				'total' => 3,
			),
		);
	}

	/**
	 * Progress of a three-step job.
	 *
	 * @param int $done Steps done.
	 * @return array{done: int, total: int}
	 */
	private static function progress( int $done ): array {
		return array(
			'done'  => $done,
			'total' => 3,
		);
	}

	private function batch(): void {
		do_action( 'perflinks_job_three' );
	}

	public function test_a_three_batch_job_runs_to_done_with_progress_after_each() {
		$this->assertTrue( Jobs::start( 'three' ) );
		$this->assertNotFalse( wp_next_scheduled( 'perflinks_job_three' ) );
		$this->assertTrue( Jobs::status( 'three' )['running'] );

		foreach ( array( 1, 2 ) as $done ) {
			$this->batch();
			$status = Jobs::status( 'three' );
			$this->assertTrue( $status['running'] );
			$this->assertSame( self::progress( $done ), $status['progress'] );
			$this->assertNotFalse( wp_next_scheduled( 'perflinks_job_three' ) );
		}

		$this->batch();
		$status = Jobs::status( 'three' );
		$this->assertFalse( $status['running'] );
		$this->assertSame( self::progress( 3 ), $status['progress'] );
		$this->assertNotNull( $status['finished'] );
		$this->assertSame( 3, $this->calls );

		$this->batch();
		$this->assertSame( 3, $this->calls, 'A finished job runs no more batches.' );
	}

	public function test_start_returns_false_while_the_job_is_running() {
		$this->assertTrue( Jobs::start( 'three' ) );
		$this->assertFalse( Jobs::start( 'three' ) );
		$this->batch();
		$this->assertFalse( Jobs::start( 'three' ) );
	}

	public function test_start_of_an_unregistered_job_returns_false() {
		$this->assertFalse( Jobs::start( 'nope' ) );
	}

	public function test_start_passes_the_initial_state() {
		Jobs::start( 'three', array( 'step' => 2 ) );
		$this->batch();
		$this->assertFalse( Jobs::status( 'three' )['running'] );
		$this->assertSame( 1, $this->calls );
	}

	public function test_cancel_stops_the_job_before_the_next_batch() {
		Jobs::start( 'three' );
		$this->batch();
		Jobs::cancel( 'three' );

		$this->assertFalse( wp_next_scheduled( 'perflinks_job_three' ) );
		$this->batch();
		$status = Jobs::status( 'three' );
		$this->assertSame( 1, $this->calls );
		$this->assertTrue( $status['cancelled'] );
		$this->assertFalse( $status['running'] );
		$this->assertSame( 1, $status['progress']['done'] );

		$this->assertTrue( Jobs::start( 'three' ), 'A cancelled job can be started again.' );
		$this->assertFalse( Jobs::status( 'three' )['cancelled'] );
	}

	public function test_a_batch_that_throws_keeps_the_previous_state_and_the_next_resumes() {
		$this->throw_on = array( 2 );
		Jobs::start( 'three' );
		$this->batch();
		$this->batch();

		$status = Jobs::status( 'three' );
		$this->assertTrue( $status['running'] );
		$this->assertSame( 'Batch 2 failed.', $status['last_error'] );
		$this->assertSame( 1, $status['progress']['done'] );
		$this->assertNotFalse( wp_next_scheduled( 'perflinks_job_three' ) );

		$this->batch();
		$this->assertSame( 2, Jobs::status( 'three' )['progress']['done'], 'Resumed from step 1, not from the start.' );
		$this->batch();
		$this->assertFalse( Jobs::status( 'three' )['running'] );
		$this->assertSame( 3, Jobs::status( 'three' )['progress']['done'] );
	}

	public function test_three_throws_in_a_row_stop_the_job_with_last_error() {
		$this->throw_on = array( 1, 2, 3 );
		Jobs::start( 'three' );
		$this->batch();
		$this->batch();
		$this->assertTrue( Jobs::status( 'three' )['running'] );
		$this->batch();

		$status = Jobs::status( 'three' );
		$this->assertFalse( $status['running'] );
		$this->assertSame( 'Batch 3 failed.', $status['last_error'] );
		$this->assertFalse( wp_next_scheduled( 'perflinks_job_three' ) );
		$this->batch();
		$this->assertSame( 3, $this->calls );
	}

	public function test_two_throws_then_a_success_resets_the_count() {
		$this->throw_on = array( 1, 2, 4, 5 );
		Jobs::start( 'three' );
		for ( $i = 0; $i < 6; $i++ ) {
			$this->batch();
		}
		$this->assertSame( 2, Jobs::status( 'three' )['progress']['done'] );
		$this->assertTrue( Jobs::status( 'three' )['running'] );
	}

	public function test_a_fresh_lock_is_respected() {
		Jobs::start( 'three' );
		$this->set_lock( time() - 20 );
		$this->batch();
		$this->assertSame( 0, $this->calls );
	}

	public function test_a_stale_lock_is_taken_over() {
		Jobs::start( 'three' );
		$this->set_lock( time() - ( Jobs::DEFAULT_TIME_LIMIT + 61 ) );
		$this->batch();
		$this->assertSame( 1, $this->calls );
		$this->assertSame( 1, Jobs::status( 'three' )['progress']['done'] );
		$this->assertSame( self::CRASHED, Jobs::status( 'three' )['last_error'] );
	}

	public function test_while_a_batch_runs_a_watchdog_is_due_after_its_lock_goes_stale() {
		$next = null;
		Jobs::register(
			'watch',
			array(
				'callback' => function ( array $state ) use ( &$next ) {
					$next = wp_next_scheduled( 'perflinks_job_watch' );
					return array(
						'state'    => $state,
						'done'     => true,
						'progress' => array(
							'done'  => 1,
							'total' => 1,
						),
					);
				},
			)
		);
		Jobs::start( 'watch' );
		do_action( 'perflinks_job_watch' );
		$this->assertEqualsWithDelta( time() + Jobs::DEFAULT_TIME_LIMIT + Jobs::LOCK_GRACE + 1, $next, 2 );
	}

	public function test_a_normal_batch_leaves_only_the_next_batch_due_now() {
		Jobs::start( 'three' );
		$this->batch();
		$this->assertEqualsWithDelta( time(), wp_next_scheduled( 'perflinks_job_three' ), 2, 'No watchdog is left behind.' );
	}

	public function test_a_crashed_batch_resumes_from_its_saved_state_and_counts_as_a_failure() {
		$seen_failures = null;
		Jobs::register(
			'crash',
			array(
				'callback' => function ( array $state ) use ( &$seen_failures ) {
					$seen_failures = get_option( 'perflinks_job_crash' )['failures'];
					$step          = (int) ( $state['step'] ?? 0 ) + 1;
					return array(
						'state'    => array( 'step' => $step ),
						'done'     => $step >= 3,
						'progress' => array(
							'done'  => $step,
							'total' => 3,
						),
					);
				},
			)
		);
		Jobs::start( 'crash' );
		do_action( 'perflinks_job_crash' );
		$this->crash( 'crash' );

		do_action( 'perflinks_job_crash' );

		$status = Jobs::status( 'crash' );
		$this->assertSame( 1, $seen_failures, 'The crash was counted before the next batch ran.' );
		$this->assertSame( 2, $status['progress']['done'], 'Resumed from step 1, not from the start.' );
		$this->assertSame( self::CRASHED, $status['last_error'] );
		$this->assertTrue( $status['running'] );
	}

	public function test_three_failures_in_a_row_stop_the_job_and_a_crash_counts() {
		$this->throw_on = array( 1 );
		Jobs::start( 'three' );
		$this->crash( 'three' );
		$this->batch(); // Crash (1), then this batch throws (2).
		$this->assertTrue( Jobs::status( 'three' )['running'] );

		$this->crash( 'three' ); // Crash (3).
		$this->batch();

		$status = Jobs::status( 'three' );
		$this->assertFalse( $status['running'] );
		$this->assertSame( self::CRASHED, $status['last_error'] );
		$this->assertSame( 1, $this->calls, 'A stopped job runs no more batches.' );

		EventLog::flush();
		$this->assertSame(
			array( 'three failed: ' . self::CRASHED, 'three failed: Batch 1 failed.', 'three failed: ' . self::CRASHED ),
			array_column( EventLog::recent( 3 ), 'note' )
		);
	}

	public function test_network_deactivation_unschedules_the_events_on_every_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs a multisite run: bin/check --gate runs the multisite suite.' );
		}
		$site = self::factory()->blog->create();
		Jobs::start( 'three' );
		switch_to_blog( $site );
		Jobs::start( 'three' );
		restore_current_blog();

		Jobs::deactivate( true );

		$this->assertFalse( wp_next_scheduled( 'perflinks_job_three' ) );
		switch_to_blog( $site );
		$this->assertFalse( wp_next_scheduled( 'perflinks_job_three' ) );
		restore_current_blog();
	}

	public function test_the_lock_window_follows_the_time_limit() {
		Jobs::register(
			'slow',
			array(
				'callback'   => array( $this, 'three_batches' ),
				'time_limit' => 100,
			)
		);
		Jobs::start( 'slow' );
		$option         = get_option( 'perflinks_job_slow' );
		$option['lock'] = time() - 120;
		update_option( 'perflinks_job_slow', $option, false );
		do_action( 'perflinks_job_slow' );
		$this->assertSame( 0, $this->calls, '120 seconds is under 100 + 60.' );
	}

	public function test_the_callback_gets_a_deadline_within_the_time_limit() {
		$deadline = null;
		Jobs::register(
			'deadline',
			array(
				'callback'   => function ( array $state, float $until ) use ( &$deadline ) {
					$deadline = $until;
					return array(
						'state'    => $state,
						'done'     => true,
						'progress' => array(
							'done'  => 1,
							'total' => 1,
						),
					);
				},
				'time_limit' => 5,
			)
		);
		Jobs::start( 'deadline' );
		$before = microtime( true );
		do_action( 'perflinks_job_deadline' );
		$this->assertEqualsWithDelta( $before + 5, $deadline, 1 );
	}

	public function test_state_is_one_option_per_job_not_autoloaded() {
		Jobs::start( 'three' );
		global $wpdb;
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", 'perflinks_job_three' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test inspection.
		$this->assertContains( $autoload, array( 'no', 'off' ) );
	}

	public function test_deactivation_unschedules_every_job_event_and_keeps_state() {
		Jobs::register( 'other', array( 'callback' => array( $this, 'three_batches' ) ) );
		Jobs::start( 'three' );
		Jobs::start( 'other' );
		$this->batch();

		Jobs::deactivate();

		$this->assertFalse( wp_next_scheduled( 'perflinks_job_three' ) );
		$this->assertFalse( wp_next_scheduled( 'perflinks_job_other' ) );
		$this->assertSame( 1, Jobs::status( 'three' )['progress']['done'], 'State stays.' );
		$this->assertFalse( Jobs::status( 'three' )['running'], 'Nothing is running any more.' );
		$this->assertTrue( Jobs::start( 'three' ), 'It can be started again after reactivation.' );
	}

	public function test_status_of_a_job_never_started() {
		$this->assertSame(
			array(
				'running'    => false,
				'progress'   => array(
					'done'  => 0,
					'total' => 0,
				),
				'started'    => null,
				'finished'   => null,
				'last_error' => '',
				'cancelled'  => false,
				'failures'   => 0,
			),
			Jobs::status( 'three' )
		);
	}

	/**
	 * Store a batch lock taken at the given time.
	 *
	 * @param int $time The lock's timestamp.
	 */
	private function set_lock( int $time ): void {
		$option         = get_option( 'perflinks_job_three' );
		$option['lock'] = $time;
		update_option( 'perflinks_job_three', $option, false );
	}

	/**
	 * What a batch that died leaves behind: its lock, stale, and only the watchdog due.
	 *
	 * @param string $name The job.
	 */
	private function crash( string $name ): void {
		$option         = get_option( Jobs::PREFIX . $name );
		$option['lock'] = time() - ( Jobs::DEFAULT_TIME_LIMIT + Jobs::LOCK_GRACE + 1 );
		update_option( Jobs::PREFIX . $name, $option, false );
		wp_clear_scheduled_hook( Jobs::PREFIX . $name );
		wp_schedule_single_event( time(), Jobs::PREFIX . $name );
	}
}
