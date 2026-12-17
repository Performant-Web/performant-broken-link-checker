<?php
/**
 * Covers EventLog: the newest 200 events in one option, written once per request (SPEC §7, CORE C6).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Tests;

use Performant\BrokenLinkChecker\EventLog;
use Performant\BrokenLinkChecker\Jobs;
use WP_UnitTestCase;

/**
 * The shutdown flush is called directly: firing `shutdown` in a test would run core's output-buffer flush too.
 */
class EventLogTest extends WP_UnitTestCase {

	/**
	 * Writes of the option seen.
	 *
	 * @var int
	 */
	private int $writes = 0;

	public function set_up(): void {
		parent::set_up();
		EventLog::reset();
		delete_option( EventLog::OPTION );
		$this->writes = 0;
		add_action( 'update_option_' . EventLog::OPTION, array( $this, 'count_write' ) );
		add_action( 'add_option_' . EventLog::OPTION, array( $this, 'count_write' ) );
	}

	public function tear_down(): void {
		EventLog::reset();
		Jobs::reset_registry();
		parent::tear_down();
	}

	public function count_write(): void {
		++$this->writes;
	}

	private static function request( int $i ): void {
		EventLog::add( 'request', 'host' . $i . '.example', 200, $i, 'HEAD, 0 redirects' );
	}

	public function test_205_adds_keep_the_newest_200() {
		for ( $i = 1; $i <= 205; $i++ ) {
			self::request( $i );
		}
		EventLog::flush();

		$stored = get_option( EventLog::OPTION );
		$this->assertCount( 200, $stored );
		$this->assertSame( 'host6.example', $stored[0]['host'] );
		$this->assertSame( 'host205.example', $stored[199]['host'] );
	}

	public function test_recent_gives_the_newest_first() {
		for ( $i = 1; $i <= 30; $i++ ) {
			self::request( $i );
		}
		EventLog::flush();

		$recent = EventLog::recent( 20 );
		$this->assertCount( 20, $recent );
		$this->assertSame( 'host30.example', $recent[0]['host'] );
		$this->assertSame( 'host11.example', $recent[19]['host'] );
	}

	public function test_a_non_array_option_gives_an_empty_log() {
		update_option( EventLog::OPTION, 'not a list', false );
		$this->assertSame( array(), EventLog::recent( 20 ) );
	}

	public function test_a_flush_merges_with_what_is_stored() {
		self::request( 1 );
		EventLog::flush();
		self::request( 2 );
		EventLog::flush();

		$this->assertSame( array( 'host2.example', 'host1.example' ), array_column( EventLog::recent( 5 ), 'host' ) );
	}

	public function test_25_adds_write_the_option_once_not_autoloaded() {
		for ( $i = 1; $i <= 25; $i++ ) {
			self::request( $i );
		}
		$this->assertSame( 0, $this->writes );
		$this->assertSame( 10, has_action( 'shutdown', array( EventLog::class, 'flush' ) ) );

		EventLog::flush();
		EventLog::flush();

		$this->assertSame( 1, $this->writes );
		$this->assertCount( 25, get_option( EventLog::OPTION ) );
		$autoload = wp_load_alloptions();
		$this->assertArrayNotHasKey( EventLog::OPTION, $autoload );
	}

	public function test_no_shutdown_hook_without_an_event() {
		$this->assertFalse( has_action( 'shutdown', array( EventLog::class, 'flush' ) ) );
	}

	public function test_an_entry_has_every_field_and_a_short_note() {
		EventLog::add( 'request', 'example.com', 404, 12, str_repeat( 'x', 300 ) );
		EventLog::flush();

		$entry = EventLog::recent( 1 )[0];
		$this->assertSame( array( 't', 'type', 'host', 'code', 'ms', 'note' ), array_keys( $entry ) );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $entry['t'] );
		$this->assertSame( 404, $entry['code'] );
		$this->assertSame( 200, strlen( $entry['note'] ) );
	}

	public function test_clean_removes_query_strings_from_urls() {
		$this->assertSame(
			'failed at https://example.com/x and http://a.test/ now',
			EventLog::clean( 'failed at https://example.com/x?key=1 and http://a.test/?a=b&c=d#top now' )
		);
	}

	public function test_a_batch_that_throws_logs_a_job_entry_without_the_query_string() {
		Jobs::register(
			'boom',
			array(
				'callback' => static function () {
					throw new \Exception( 'failed at https://example.com/x?key=1' );
				},
			)
		);
		Jobs::start( 'boom' );
		Jobs::run( 'boom' );
		EventLog::flush();

		$log = EventLog::recent( 10 );
		$this->assertCount( 1, $log );
		$this->assertSame( 'job', $log[0]['type'] );
		$this->assertSame( 'boom failed: failed at https://example.com/x', $log[0]['note'] );
		$this->assertStringNotContainsString( '?key=1', (string) wp_json_encode( get_option( EventLog::OPTION ) ) );
	}

	public function test_a_job_that_finishes_or_is_cancelled_logs_once() {
		Jobs::register(
			'quick',
			array(
				'callback' => static function () {
					return array(
						'state'    => array(),
						'done'     => true,
						'progress' => array(
							'done'  => 3,
							'total' => 3,
						),
					);
				},
			)
		);
		Jobs::start( 'quick' );
		Jobs::run( 'quick' );
		$this->assertTrue( Jobs::start( 'quick' ) );
		Jobs::cancel( 'quick' );
		Jobs::cancel( 'quick' );
		EventLog::flush();

		$this->assertSame(
			array( 'quick cancelled: 0 of 0 done', 'quick finished: 3 of 3 done' ),
			array_column( EventLog::recent( 10 ), 'note' )
		);
	}
}
