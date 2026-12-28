<?php
/**
 * Copy diagnostics: the sections, the facts, and nothing personal.
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Tests;

use Performant\BrokenLinkChecker\Diagnostics;
use Performant\BrokenLinkChecker\EventLog;
use Performant\BrokenLinkChecker\IgnoreList;
use Performant\BrokenLinkChecker\Jobs;
use Performant\BrokenLinkChecker\Lifecycle;
use Performant\BrokenLinkChecker\Links;
use Performant\BrokenLinkChecker\Scanner;
use WP_UnitTestCase;

/**
 * Covers Diagnostics.
 */
class DiagnosticsTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Lifecycle::install();
	}

	public function tear_down() {
		remove_all_filters( 'perflinks_max_links' );
		remove_all_filters( 'perflinks_cron_disabled' );
		wp_clear_scheduled_hook( 'perflinks_test_late_event' );
		delete_option( IgnoreList::OPTION );
		delete_option( EventLog::OPTION );
		EventLog::reset();
		perflinks_drop_tables();
		parent::tear_down();
	}

	public function test_places_by_source_is_counted_after_a_scan_and_not_yet_before() {
		$this->assertStringContainsString( "Places by source: not yet counted\n", ( new Diagnostics() )->text() );

		update_option(
			Scanner::LAST_SCAN,
			array(
				'places_by_source' => array(
					'menu_item' => 8,
					'post'      => 1200,
				),
			)
		);

		$this->assertStringContainsString( "Places by source: menu_item 8, post 1200\n", ( new Diagnostics() )->text() );
	}

	public function test_the_block_has_the_four_sections_and_the_version_table_and_job_facts() {
		update_option(
			Scanner::LAST_SCAN,
			array(
				'started'   => '2026-05-04 10:00:00',
				'finished'  => '2026-05-04 10:05:00',
				'checked'   => 12,
				'cancelled' => false,
				'trigger'   => 'manual',
			)
		);

		$text = ( new Diagnostics() )->text();

		foreach ( array( '### WordPress', '### Performant Broken Link Checker', '### Plugins', '### Problems' ) as $heading ) {
			$this->assertStringContainsString( $heading . "\n", $text );
		}
		$this->assertStringContainsString( 'WordPress: ' . get_bloginfo( 'version' ) . "\n", $text );
		$this->assertStringContainsString( 'PHP: ' . PHP_VERSION . "\n", $text );
		$this->assertStringContainsString( 'Version: ' . PERFLINKS_VERSION . "\n", $text );
		$this->assertStringContainsString( 'Database version: ' . Lifecycle::DB_VERSION . "\n", $text );
		$this->assertStringContainsString( "Tables present: yes\n", $text );
		$this->assertStringContainsString( 'Links table: 0 of ' . Links::MAX_LINKS . "\n", $text );
		$this->assertStringContainsString( "Last scan finished (UTC): 2026-05-04 10:05:00\n", $text );
		$this->assertStringContainsString( "Last scan checked: 12\n", $text );
		$this->assertStringContainsString( "Job scan: running no; progress 0 of 0; failures 0; last error none\n", $text );
		$this->assertStringContainsString( "Next rechecks due: not scheduled\n", $text );
		$this->assertStringContainsString( "perflinks_timeout: 10\n", $text );
		$this->assertStringContainsString( "### Problems\nNone found.\n", $text );
	}

	public function test_no_link_link_text_ignored_host_or_email_appears() {
		$links   = new Links();
		$post_id = self::factory()->post->create( array( 'post_title' => 'Secret post title' ) );
		$id      = $links->upsert_many( array( 'https://example.org/secret?token=abc' ) )['https://example.org/secret?token=abc'];
		$links->update_check( $id, array( 'status' => 'broken' ) );
		$links->replace_places(
			'post',
			$post_id,
			array(
				array(
					'link_id'   => $id,
					'field'     => 'post_content',
					'link_text' => 'Private note',
				),
			)
		);
		IgnoreList::add_host( 'hidden.example' );
		update_option( 'perflinks_email', 'owner@private.example' );

		$text = ( new Diagnostics() )->text();
		delete_option( 'perflinks_email' );

		$this->assertStringContainsString( "Links by status: broken 1\n", $text );
		$this->assertStringContainsString( "Ignore list: 0 URLs, 1 hosts\n", $text );
		foreach ( array( 'example.org/secret', 'secret?', 'token=abc', 'Private note', 'Secret post title', 'hidden.example', 'owner@private.example', '@' ) as $private ) {
			$this->assertStringNotContainsString( $private, $text );
		}
		$home = wp_parse_url( home_url() );
		$this->assertStringContainsString( 'Home URL: ' . $home['scheme'] . '://' . $home['host'] . "\n", $text );
	}

	public function test_with_the_tables_dropped_problems_names_them() {
		perflinks_drop_tables();

		$text = ( new Diagnostics() )->text();

		$this->assertStringContainsString( "Tables present: no\n", $text );
		$this->assertStringContainsString( "### Problems\nThe plugin's tables are missing: deactivate and activate the plugin to create them.", $text );
	}

	public function test_the_log_section_has_the_newest_20_entries_newest_first() {
		for ( $i = 1; $i <= 25; $i++ ) {
			EventLog::add( 'job', '', 0, 0, 'scan finished: ' . $i . ' of 25 done' );
		}
		EventLog::flush();

		$log = ( new Diagnostics() )->sections()[ Diagnostics::LOG ];

		$this->assertCount( 20, $log );
		$this->assertStringContainsString( 'scan finished: 25 of 25 done', $log[0] );
		$this->assertStringContainsString( 'scan finished: 6 of 25 done', $log[19] );
		$this->assertMatchesRegularExpression( '/### Log\n\d{4}-\d\d-\d\d \d\d:\d\d:\d\d UTC  job  -  0 ms  scan finished: 25 of 25 done\n/', ( new Diagnostics() )->text() );
	}

	public function test_an_empty_log_says_so() {
		$this->assertSame( array( 'No events yet.' ), ( new Diagnostics() )->sections()[ Diagnostics::LOG ] );
		$this->assertStringContainsString( "### Log\nNo events yet.\n", ( new Diagnostics() )->text() );
	}

	public function test_a_request_shows_internal_or_external_and_never_the_other_sites_host() {
		// A filter, not update_option(): a stack that defines WP_HOME ignores the option.
		$home = static fn() => 'https://mysite.test';
		add_filter( 'pre_option_home', $home );
		EventLog::add( 'request', 'other.example', 404, 12, 'HEAD, 0 redirects' );
		EventLog::add( 'request', 'mysite.test', 200, 5, 'HEAD, 0 redirects' );
		EventLog::flush();

		$log = implode( "\n", ( new Diagnostics() )->sections()[ Diagnostics::LOG ] );

		$this->assertStringContainsString( '  request  200  5 ms  internal, HEAD, 0 redirects', $log );
		$this->assertStringContainsString( '  request  404  12 ms  external, HEAD, 0 redirects', $log );
		$this->assertStringNotContainsString( 'other.example', $log );
		$this->assertStringNotContainsString( 'mysite.test', $log );
		$this->assertStringNotContainsString( 'other.example', ( new Diagnostics() )->text() );
		remove_filter( 'pre_option_home', $home );
	}

	public function test_a_cap_and_a_stopped_scan_are_problems() {
		$filter = static fn() => 1;
		add_filter( 'perflinks_max_links', $filter );
		( new Links() )->upsert_many( array( 'https://example.com/a' ) );
		update_option(
			Jobs::PREFIX . Scanner::JOB,
			array(
				'failures'   => Jobs::MAX_FAILURES,
				'last_error' => 'Out of memory.',
				'running'    => false,
			),
			false
		);

		$problems = ( new Diagnostics() )->sections()[ Diagnostics::PROBLEMS ];

		$this->assertStringContainsString( 'The links limit is reached (1 of 1)', $problems[0] );
		$this->assertStringContainsString( 'perflinks_max_links', $problems[0] );
		$this->assertSame( 'The last scan stopped after three failed batches (Out of memory.). Check the PHP error log, then run Scan now again.', $problems[1] );
	}

	public function test_wp_cron_off_with_a_late_event_is_a_problem_and_either_alone_is_not() {
		$line = 'WP-Cron is off; make sure a server cron calls wp-cron.php.';
		$hook = 'perflinks_test_late_event';

		wp_schedule_single_event( time() - 2 * HOUR_IN_SECONDS, $hook );
		add_filter( 'perflinks_cron_disabled', '__return_true' );
		$this->assertContains( $line, ( new Diagnostics() )->sections()[ Diagnostics::PROBLEMS ] );

		remove_all_filters( 'perflinks_cron_disabled' );
		add_filter( 'perflinks_cron_disabled', '__return_false' );
		$this->assertNotContains( $line, ( new Diagnostics() )->sections()[ Diagnostics::PROBLEMS ] );

		wp_clear_scheduled_hook( $hook );
		_set_cron_array( array() );
		remove_all_filters( 'perflinks_cron_disabled' );
		add_filter( 'perflinks_cron_disabled', '__return_true' );
		$this->assertNotContains( $line, ( new Diagnostics() )->sections()[ Diagnostics::PROBLEMS ] );
	}
}
