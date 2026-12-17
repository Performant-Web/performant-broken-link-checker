<?php
/**
 * Covers Rechecks: one outcome becomes a link's status and its failure count (SPEC §6 F2, F3, Must never 1).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Tests;

use Performant\BrokenLinkChecker\Jobs;
use Performant\BrokenLinkChecker\Lifecycle;
use Performant\BrokenLinkChecker\Links;
use Performant\BrokenLinkChecker\Notifier;
use Performant\BrokenLinkChecker\Rechecks;
use Performant\BrokenLinkChecker\Scanner;
use Performant\BrokenLinkChecker\Settings;
use WP_UnitTestCase;

/**
 * Pure logic for apply(): times are injected, so nothing sleeps. record() is checked against the table.
 * The runner is driven through its cron event and the job's hook, with pre_http_request and an injected now.
 */
class RechecksTest extends WP_UnitTestCase {

	private const T0 = '2026-12-17 00:00:00';

	/** A public host as an IP literal, so the tests don't depend on DNS. */
	private const URL = 'https://93.184.215.30/gone';

	/**
	 * The time Rechecks sees, Unix seconds.
	 *
	 * @var int
	 */
	private int $now = 0;

	/**
	 * Status codes still to answer, per URL, in order; 200 once they run out.
	 *
	 * @var array<string, int[]>
	 */
	private array $codes = array();

	/**
	 * URLs requested, in order.
	 *
	 * @var string[]
	 */
	private array $requests = array();

	/**
	 * Seconds the fake sleep has added to the scanner's clock.
	 *
	 * @var float
	 */
	private float $offset = 0.0;

	public function set_up() {
		parent::set_up();
		Lifecycle::install();
		Jobs::reset_registry();
		Scanner::register();
		Rechecks::register();
		$this->now = strtotime( self::T0 . ' UTC' );
		Rechecks::use_clock( fn(): int => $this->now );
		Scanner::use_clock( fn(): float => microtime( true ) + $this->offset, fn( float $seconds ) => $this->offset += $seconds );
		add_filter( 'pre_http_request', array( $this, 'respond' ), 10, 3 );
	}

	/**
	 * Answers with the next code queued for the URL.
	 *
	 * @param false|array $pre  Unused.
	 * @param array       $args Unused.
	 * @param string      $url  Request URL.
	 * @return array
	 */
	public function respond( $pre, $args, $url ) {
		$this->requests[] = $url;
		$code             = isset( $this->codes[ $url ] ) && $this->codes[ $url ] ? array_shift( $this->codes[ $url ] ) : 200;
		return array(
			'headers'  => array(),
			'body'     => '',
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'cookies'  => array(),
		);
	}

	/**
	 * A Classifier outcome with the given fields changed.
	 *
	 * @param string               $outcome   The outcome: ok, redirect, not_found, server_error or unverified.
	 * @param int                  $code      The status code.
	 * @param array<string, mixed> $overrides Fields to set.
	 * @return array<string, mixed>
	 */
	private static function outcome( string $outcome, int $code, array $overrides = array() ): array {
		return $overrides + array(
			'outcome'   => $outcome,
			'code'      => $code,
			'reason'    => 'A reason in plain words.',
			'final_url' => null,
			'permanent' => false,
		);
	}

	/**
	 * A link row as Links::get() returns it, with its failure state.
	 *
	 * @param array<string, mixed> $overrides Fields to set.
	 * @return array<string, mixed>
	 */
	private static function link( array $overrides = array() ): array {
		return $overrides + array(
			'kind'         => 'external',
			'status'       => 'unchecked',
			'fail_count'   => 0,
			'first_failed' => null,
		);
	}

	/**
	 * Applies one outcome to a link at an offset from T0, in seconds.
	 *
	 * @param array<string, mixed> $link   The link as it is now.
	 * @param array<string, mixed> $result The outcome.
	 * @param int                  $after  Seconds after T0.
	 * @return array<string, mixed> The fields to write.
	 */
	private static function apply_at( array $link, array $result, int $after ): array {
		return Rechecks::apply( $link, $result, strtotime( self::T0 . ' UTC' ) + $after );
	}

	/**
	 * Runs the same failure at T0, T0+1h and T0+24h, feeding each result into the next check.
	 *
	 * @param string $outcome not_found or server_error.
	 * @param int    $code    The status code.
	 * @return array<int, array<string, mixed>> The fields written at each check.
	 */
	private static function three_checks( string $outcome, int $code ): array {
		$link   = self::link();
		$fields = array();
		foreach ( array( 0, HOUR_IN_SECONDS, DAY_IN_SECONDS ) as $after ) {
			$fields[] = self::apply_at( $link, self::outcome( $outcome, $code ), $after );
			$link     = $fields[ count( $fields ) - 1 ] + $link;
		}
		return $fields;
	}

	public function test_404_over_three_checks_is_failed_once_then_failed_twice_then_broken() {
		$checks = self::three_checks( 'not_found', 404 );

		$this->assertSame( 'failed_once', $checks[0]['status'] );
		$this->assertSame( 1, $checks[0]['fail_count'] );
		$this->assertSame( '2026-12-17 01:00:00', $checks[0]['next_check'] );

		$this->assertSame( 'failed_twice', $checks[1]['status'] );
		$this->assertSame( 2, $checks[1]['fail_count'] );
		$this->assertSame( '2026-12-18 00:00:00', $checks[1]['next_check'] );

		$this->assertSame( 'broken', $checks[2]['status'] );
		$this->assertSame( 3, $checks[2]['fail_count'] );
		$this->assertNull( $checks[2]['next_check'] );
		$this->assertSame( '2026-12-17 00:00:00', $checks[2]['first_failed'] );
	}

	public function test_three_404s_within_two_hours_never_give_broken() {
		$link = self::link();
		$last = array();
		foreach ( array( 0, 1800, 2 * HOUR_IN_SECONDS ) as $after ) {
			$last = self::apply_at( $link, self::outcome( 'not_found', 404 ), $after );
			$link = $last + $link;
		}

		$this->assertSame( 'failed_twice', $last['status'] );
		$this->assertSame( 3, $last['fail_count'] );
		$this->assertSame( '2026-12-18 00:00:00', $last['next_check'] );
	}

	public function test_500_series_over_three_checks_is_server_error() {
		$checks = self::three_checks( 'server_error', 500 );

		$this->assertSame( 'failed_once', $checks[0]['status'] );
		$this->assertSame( 'failed_twice', $checks[1]['status'] );
		$this->assertSame( 'server_error', $checks[2]['status'] );
		$this->assertSame( 500, $checks[2]['http_code'] );
		$this->assertNull( $checks[2]['next_check'] );
	}

	public function test_200_after_failed_twice_resets_to_ok() {
		$failed_twice = self::link(
			array(
				'status'       => 'failed_twice',
				'fail_count'   => 2,
				'first_failed' => self::T0,
			)
		);

		$fields = self::apply_at( $failed_twice, self::outcome( 'ok', 200 ), HOUR_IN_SECONDS );

		$this->assertSame( 'ok', $fields['status'] );
		$this->assertSame( 0, $fields['fail_count'] );
		$this->assertNull( $fields['first_failed'] );
		$this->assertNull( $fields['next_check'] );
	}

	public function test_500_then_200_ends_ok() {
		$failed_once = self::apply_at( self::link(), self::outcome( 'server_error', 500 ), 0 );
		$fields      = self::apply_at( $failed_once + self::link(), self::outcome( 'ok', 200 ), HOUR_IN_SECONDS );

		$this->assertSame( 'ok', $fields['status'] );
		$this->assertSame( 0, $fields['fail_count'] );
	}

	public function test_403_unverified_never_increases_fail_count() {
		$fields = self::apply_at( self::link(), self::outcome( 'unverified', 403 ), 0 );

		$this->assertSame( 'unverified', $fields['status'] );
		$this->assertSame( 0, $fields['fail_count'] );
		$this->assertNull( $fields['next_check'] );
	}

	public function test_internal_not_found_is_broken_on_the_first_check() {
		$fields = self::apply_at( self::link( array( 'kind' => 'internal' ) ), self::outcome( 'not_found', 404 ), 0 );

		$this->assertSame( 'broken', $fields['status'] );
		$this->assertNull( $fields['next_check'] );
	}

	public function test_redirect_sets_redirected_with_final_url_and_clears_failures() {
		$failed_once = self::link(
			array(
				'status'       => 'failed_once',
				'fail_count'   => 1,
				'first_failed' => self::T0,
			)
		);

		$redirect = self::outcome(
			'redirect',
			301,
			array(
				'final_url' => 'https://example.com/new',
				'permanent' => true,
			)
		);

		$fields = self::apply_at( $failed_once, $redirect, HOUR_IN_SECONDS );

		$this->assertSame( 'redirected', $fields['status'] );
		$this->assertSame( 'https://example.com/new', $fields['final_url'] );
		$this->assertSame( 0, $fields['fail_count'] );
		$this->assertNull( $fields['next_check'] );
	}

	public function test_record_writes_through_links_and_a_success_takes_the_link_off_the_due_list() {
		Lifecycle::install();
		$links = new Links();
		$id    = array_values( $links->upsert_many( array( 'https://example.com/gone' ) ) )[0];

		Rechecks::record( $id, self::outcome( 'not_found', 404 ) );
		$row = $links->get( $id );
		$this->assertSame( 'failed_once', $row['status'] );
		$this->assertSame( '1', (string) $row['fail_count'] );
		$this->assertNotNull( $row['first_failed'] );
		$this->assertNotNull( $row['next_check'] );

		Rechecks::record( $id, self::outcome( 'ok', 200 ) );
		$row = $links->get( $id );
		$this->assertSame( 'ok', $row['status'] );
		$this->assertNull( $row['next_check'], 'A cleared next_check must stay NULL in the table, not an empty string.' );
		$this->assertSame( array(), $links->due( 10, '9999-12-31 23:59:59' ) );
	}

	public function test_a_404_is_rechecked_at_one_hour_and_24_hours_then_broken_with_no_event_left() {
		$this->codes[ self::URL ] = array( 404, 404, 404 );
		$this->scan();

		$this->assertSame( 'failed_once', $this->row()['status'] );
		$this->assertSame( $this->time_at( HOUR_IN_SECONDS ), wp_next_scheduled( Rechecks::EVENT ), 'The event is at the link\'s next_check.' );

		$this->fire( HOUR_IN_SECONDS );
		$this->assertSame( 'failed_twice', $this->row()['status'] );
		$this->assertSame( $this->time_at( DAY_IN_SECONDS ), wp_next_scheduled( Rechecks::EVENT ) );

		$this->fire( DAY_IN_SECONDS );
		$this->assertSame( 'broken', $this->row()['status'] );
		$this->assertFalse( wp_next_scheduled( Rechecks::EVENT ) );
		$this->assertSame( array( self::URL, self::URL, self::URL ), $this->requests );
	}

	public function test_the_turn_to_broken_adds_the_link_to_the_new_broken_list_once() {
		delete_option( Notifier::OPTION );
		// The job's end is a settle point: with the email on and wp_mail failing, the list stays to be read.
		Settings::update( array( 'email' => true ) );
		add_filter( 'pre_wp_mail', '__return_false' );
		$this->codes[ self::URL ] = array( 404, 404, 404 );
		$this->scan();
		$this->fire( HOUR_IN_SECONDS );
		$this->assertSame( array(), Notifier::list()['ids'], 'failed_twice is not broken yet.' );

		$this->fire( DAY_IN_SECONDS );
		$id = (int) $this->row()['id'];
		$this->assertSame( array( $id ), Notifier::list()['ids'] );

		Rechecks::record( $id, self::outcome( 'not_found', 404 ) );
		$this->assertSame( array( $id ), Notifier::list()['ids'], 'Broken again is not new.' );
		remove_filter( 'pre_wp_mail', '__return_false' );
		delete_option( Notifier::OPTION );
		delete_option( Settings::OPTION );
	}

	public function test_the_new_broken_list_stops_at_500_ids_and_counts_the_rest() {
		delete_option( Notifier::OPTION );
		for ( $id = 1; $id <= Notifier::MAX_IDS + 3; $id++ ) {
			Notifier::add( $id );
		}
		Notifier::add( 1 );

		$list = Notifier::list();
		$this->assertCount( Notifier::MAX_IDS, $list['ids'] );
		$this->assertSame( 3, $list['more'] );
		$this->assertFalse( wp_load_alloptions()[ Notifier::OPTION ] ?? false, 'The list is not autoloaded.' );
		delete_option( Notifier::OPTION );
	}

	public function test_a_link_that_fails_once_ends_ok_with_no_event_left() {
		$this->codes[ self::URL ] = array( 500, 200 );
		$this->scan();
		$this->assertSame( 'failed_once', $this->row()['status'] );

		$this->fire( HOUR_IN_SECONDS );

		$this->assertSame( 'ok', $this->row()['status'] );
		$this->assertFalse( wp_next_scheduled( Rechecks::EVENT ) );
	}

	public function test_the_event_does_nothing_while_a_scan_is_running() {
		$id = $this->due_link();
		$this->assertTrue( Scanner::start() );

		$this->fire( HOUR_IN_SECONDS );

		$this->assertSame( array(), $this->requests );
		$this->assertFalse( Jobs::status( Rechecks::JOB )['running'] );
		$this->assertSame( 'failed_once', ( new Links() )->get( $id )['status'] );
	}

	public function test_a_failure_due_earlier_moves_the_event_earlier() {
		$links = new Links();
		$later = array_values( $links->upsert_many( array( 'https://93.184.215.31/later' ) ) )[0];
		$links->update_check( $later, array( 'next_check' => gmdate( 'Y-m-d H:i:s', $this->time_at( 2 * DAY_IN_SECONDS ) ) ) );
		Rechecks::schedule();
		$this->assertSame( $this->time_at( 2 * DAY_IN_SECONDS ), wp_next_scheduled( Rechecks::EVENT ) );

		$id = array_values( $links->upsert_many( array( self::URL ) ) )[0];
		Rechecks::record( $id, self::outcome( 'not_found', 404 ) );

		$this->assertSame( $this->time_at( HOUR_IN_SECONDS ), wp_next_scheduled( Rechecks::EVENT ) );
	}

	public function test_activation_schedules_the_event_and_deactivation_removes_it() {
		$this->due_link();
		wp_clear_scheduled_hook( Rechecks::EVENT );

		Lifecycle::activate();
		$this->assertSame( $this->time_at( HOUR_IN_SECONDS ), wp_next_scheduled( Rechecks::EVENT ) );

		Lifecycle::deactivate();
		$this->assertFalse( wp_next_scheduled( Rechecks::EVENT ) );
		$this->assertNotNull( ( new Links() )->next_due(), 'Deactivation keeps the data.' );
	}

	public function test_with_the_tables_missing_nothing_is_scheduled() {
		perflinks_drop_tables();

		Rechecks::schedule();

		$this->assertFalse( wp_next_scheduled( Rechecks::EVENT ) );
	}

	/**
	 * A post linking to URL, found and checked by a scan at T0.
	 */
	private function scan(): void {
		self::factory()->post->create( array( 'post_content' => '<a href="' . self::URL . '">gone</a>' ) );
		$this->assertTrue( Scanner::start() );
		$batches = 0;
		while ( $batches++ < 20 && Scanner::status()['running'] ) {
			do_action( 'perflinks_job_' . Scanner::JOB );
		}
		$this->assertFalse( Scanner::status()['running'], 'The scan finished.' );
	}

	/**
	 * Fire the event at T0 plus $after seconds, then run the job it started until it ends.
	 *
	 * @param int $after Seconds after T0.
	 */
	private function fire( int $after ): void {
		$this->now = $this->time_at( $after );
		do_action( 'perflinks_rechecks_due' );
		$batches = 0;
		while ( $batches++ < 20 && Jobs::status( Rechecks::JOB )['running'] ) {
			do_action( 'perflinks_job_' . Rechecks::JOB );
		}
		$this->assertFalse( Jobs::status( Rechecks::JOB )['running'], 'The rechecks job finished.' );
	}

	/**
	 * A stored link that failed once at T0.
	 *
	 * @return int Its id.
	 */
	private function due_link(): int {
		$links = new Links();
		$id    = array_values( $links->upsert_many( array( self::URL ) ) )[0];
		$links->update_check( $id, self::apply_at( self::link(), self::outcome( 'not_found', 404 ), 0 ) );
		return $id;
	}

	/**
	 * T0 plus $after seconds.
	 *
	 * @param int $after Seconds.
	 */
	private function time_at( int $after ): int {
		return strtotime( self::T0 . ' UTC' ) + $after;
	}

	/**
	 * The stored link for URL.
	 *
	 * @return array<string, mixed>
	 */
	private function row(): array {
		global $wpdb;
		return (array) $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE url = %s', Lifecycle::links_table(), self::URL ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test read of our own table.
	}

	public function tear_down() {
		Lifecycle::deactivate();
		Jobs::reset_registry();
		Rechecks::use_clock( null );
		Scanner::use_clock( null, null );
		perflinks_drop_tables();
		parent::tear_down();
	}
}
