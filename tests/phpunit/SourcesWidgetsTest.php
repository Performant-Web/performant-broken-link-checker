<?php
/**
 * The widgets source (SPEC §12 F11).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Tests;

use Performant\BrokenLinkChecker\EventLog;
use Performant\BrokenLinkChecker\Lifecycle;
use Performant\BrokenLinkChecker\Links;
use Performant\BrokenLinkChecker\Rechecks;
use Performant\BrokenLinkChecker\Scanner;
use Performant\BrokenLinkChecker\Sources;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Test inspection of our own tables.

/**
 * Covers Sources\Widgets.
 */
class SourcesWidgetsTest extends WP_UnitTestCase {

	private const URL = 'https://93.184.215.14/w';

	public function set_up() {
		parent::set_up();
		perflinks_install_real_tables( $this );
		EventLog::reset();
		$this->place_widgets( 'sidebar-1' );
	}

	public function tear_down() {
		delete_option( 'widget_text' );
		delete_option( 'widget_custom_html' );
		delete_option( 'widget_block' );
		delete_option( 'sidebars_widgets' );
		unset( $GLOBALS['_wp_sidebars_widgets'] );
		perflinks_drop_tables();
		parent::tear_down();
	}

	private static function settings( string $title, string $key, string $html ): array {
		return array(
			2              => array(
				'title' => $title,
				$key    => $html,
			),
			'_multiwidget' => 1,
		);
	}

	private function place_widgets( string $sidebar ): void {
		update_option( 'widget_text', self::settings( 'Hello', 'text', '<a href="' . self::URL . '">t</a>' ) );
		update_option( 'widget_custom_html', self::settings( 'Html', 'content', '<a href="' . self::URL . '/h">h</a>' ) );
		update_option( 'widget_block', self::settings( '', 'content', '<!-- wp:paragraph --><p><a href="' . self::URL . '/b">b</a></p><!-- /wp:paragraph -->' ) );
		update_option(
			'sidebars_widgets',
			array(
				$sidebar        => array( 'text-2', 'custom_html-2', 'block-2' ),
				'array_version' => 3,
			)
		);
	}

	private function scan(): void {
		unset( $GLOBALS['_wp_sidebars_widgets'] ); // Core caches the placement for the request.
		$state = array(
			'stage' => 'widgets',
			'after' => 0,
			'seen'  => array(),
		);
		for ( $i = 0; $i < 20; $i++ ) {
			$step  = Sources::step( $state );
			$state = $step['state'];
			if ( $step['done'] ) {
				break;
			}
		}
		( new Links() )->delete_orphans();
	}

	private function places(): array {
		global $wpdb;
		return $wpdb->get_results( 'SELECT p.object_id, p.field, p.link_text, l.url FROM ' . Lifecycle::places_table() . ' p JOIN ' . Lifecycle::links_table() . " l ON l.id = p.link_id WHERE p.object_type = 'widget' ORDER BY p.field", ARRAY_A );
	}

	public function test_text_custom_html_and_block_widgets_in_a_sidebar_are_places() {
		$this->scan();
		$places = $this->places();

		$this->assertSame( array( 'block', 'custom_html', 'text' ), array_column( $places, 'field' ) );
		$this->assertSame( array( '', 'Html', 'Hello' ), array_column( $places, 'link_text' ) );
	}

	public function test_inactive_widgets_are_not_read_and_instances_of_two_types_keep_separate_places() {
		$this->scan();
		$this->assertCount( 3, $this->places(), 'text-2 and block-2 are both instance 2 and both kept.' );

		$this->place_widgets( 'wp_inactive_widgets' );
		$this->scan();
		$this->assertSame( array(), $this->places() );
	}

	public function test_a_setting_that_is_not_an_array_is_skipped_with_one_log_entry() {
		update_option( 'widget_text', 'oops' );
		$this->scan();
		EventLog::flush();

		$this->assertCount( 2, $this->places() );
		$jobs = array_filter( EventLog::recent( 50 ), fn( $e ) => 'job' === $e['type'] );
		$this->assertCount( 1, $jobs );
	}

	public function test_a_widget_removed_from_its_sidebar_loses_its_places_at_the_next_scan() {
		$this->scan();
		update_option(
			'sidebars_widgets',
			array(
				'sidebar-1'     => array( 'block-2', 'custom_html-2' ),
				'array_version' => 3,
			)
		);
		$this->scan();

		$this->assertSame( array( 'block', 'custom_html' ), array_column( $this->places(), 'field' ) );
	}

	public function test_a_text_widget_link_answered_404_three_times_over_a_day_is_broken() {
		$this->scan();
		add_filter(
			'pre_http_request',
			fn() => array(
				'headers'  => array(),
				'body'     => '',
				'response' => array(
					'code'    => 404,
					'message' => '',
				),
				'cookies'  => array(),
			)
		);
		$links = new Links();
		$found = $links->find_by_urls( array( self::URL ) );
		$id    = (int) $found[0]['id'];
		$t0    = strtotime( '2026-12-17 00:00:00 UTC' );
		foreach ( array( 0, HOUR_IN_SECONDS, DAY_IN_SECONDS ) as $after ) {
			Rechecks::use_clock( fn(): int => $t0 + $after );
			Scanner::check_links( array( $links->get( $id ) ), microtime( true ) + 30 );
		}
		Rechecks::use_clock( null );

		$this->assertSame( 'broken', $links->get( $id )['status'] );
	}
}
