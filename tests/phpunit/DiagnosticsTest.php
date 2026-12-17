<?php
/**
 * Copy diagnostics: the sections, the facts, and nothing personal.
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Tests;

use Performant\BrokenLinkChecker\Diagnostics;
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
		delete_option( IgnoreList::OPTION );
		perflinks_drop_tables();
		parent::tear_down();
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
		remove_filter( 'perflinks_max_links', $filter );

		$this->assertStringContainsString( 'The links limit is reached (1 of 1)', $problems[0] );
		$this->assertStringContainsString( 'perflinks_max_links', $problems[0] );
		$this->assertSame( 'The last scan stopped after three failed batches (Out of memory.). Check the PHP error log, then run Scan now again.', $problems[1] );
	}
}
