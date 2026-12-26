<?php
/**
 * Covers Sources: the list of places a scan reads (SPEC §12.1).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Tests;

use Performant\BrokenLinkChecker\Lifecycle;
use Performant\BrokenLinkChecker\Links;
use Performant\BrokenLinkChecker\Settings;
use Performant\BrokenLinkChecker\Sources;
use WP_UnitTestCase;

require_once __DIR__ . '/FakeCommentsSource.php';

/**
 * A fake source stands in for `comments`.
 */
class SourcesTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Lifecycle::install();
		FakeCommentsSource::$calls  = array();
		FakeCommentsSource::$pruned = array();
	}

	public function tear_down() {
		Sources::use_classes( null );
		remove_all_filters( 'perflinks_scan_sources' );
		perflinks_drop_tables();
		parent::tear_down();
	}

	public function test_a_source_is_read_in_batches_resuming_after_the_last_id_without_offset_and_pruned_once() {
		global $wpdb;
		Sources::use_classes( array( 'comments' => FakeCommentsSource::class ) );
		add_filter( 'perflinks_scan_sources', fn() => array( 'comments' ) );
		$state         = array(
			'stage' => 'comments',
			'after' => 0,
			'seen'  => array(),
		);
		$wpdb->queries = array();
		$done          = false;
		$tries         = 0;
		while ( ! $done && ++$tries < 6 ) {
			$step  = Sources::step( $state );
			$state = $step['state'];
			$done  = $step['done'];
		}

		$this->assertTrue( $done );
		$this->assertSame( array( 0, 25, 50 ), array_column( FakeCommentsSource::$calls, 0 ) );
		$this->assertSame( array( 25, 25, 25 ), array_column( FakeCommentsSource::$calls, 1 ) );
		$this->assertCount( 1, FakeCommentsSource::$pruned );
		$this->assertCount( 60, FakeCommentsSource::$pruned[0] );
		$this->assertSame( array( 'comment' => 60 ), ( new Links() )->count_places_by_type() );
		foreach ( $wpdb->queries as $query ) {
			$this->assertStringNotContainsString( 'OFFSET', $query[0] );
		}
	}

	public function test_a_key_whose_class_does_not_exist_is_skipped() {
		Sources::use_classes( array( 'comments' => 'Nope\\Missing' ) );
		$step = Sources::step(
			array(
				'stage' => 'comments',
				'after' => 0,
			)
		);
		$this->assertTrue( $step['done'] );
	}

	public function test_the_filter_switches_places_off_but_never_reorders_them() {
		add_filter( 'perflinks_scan_sources', fn() => array( 'menus' ) );
		$this->assertSame( array( 'menus' ), Sources::keys() );
		remove_all_filters( 'perflinks_scan_sources' );
		add_filter( 'perflinks_scan_sources', fn( $keys ) => array_reverse( $keys ) );
		$this->assertSame( array( 'posts', 'menus', 'comments', 'fields', 'widgets', 'template_parts' ), Sources::keys() );
		remove_all_filters( 'perflinks_scan_sources' );
		add_filter( 'perflinks_scan_sources', fn() => array( 'menus', 'bogus' ) );
		$this->assertSame( array( 'menus' ), Sources::keys() );
	}

	public function test_menus_only_reads_no_post() {
		self::factory()->post->create( array( 'post_content' => '<a href="https://93.184.215.14/x">x</a>' ) );
		add_filter( 'perflinks_scan_sources', fn() => array( 'menus' ) );
		$wipe = fn() => $GLOBALS['wpdb']->query( 'DELETE FROM ' . Lifecycle::places_table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Test setup on our own table.
		$wipe();

		$step = Sources::step(
			array(
				'stage' => 'posts',
				'after' => 0,
			)
		);

		$this->assertTrue( $step['done'] );
		$this->assertSame( array(), ( new Links() )->count_places_by_type() );
	}

	public function test_the_posts_pass_leaves_out_posts_in_a_ticked_category_in_id_order() {
		$cat = self::factory()->category->create();
		$one = self::factory()->post->create( array( 'post_content' => '<a href="https://93.184.215.14/1">1</a>' ) );
		$two = self::factory()->post->create( array( 'post_content' => '<a href="https://93.184.215.14/2">2</a>' ) );
		self::factory()->post->create(
			array(
				'post_content'  => '<a href="https://93.184.215.14/3">3</a>',
				'post_category' => array( $cat ),
			)
		);
		$ids = new \ReflectionMethod( Sources::class, 'post_ids' );
		$ids->setAccessible( true );

		$this->assertSame( array( $one, $two, $two + 1 ), $ids->invoke( null, 0 ), 'None ticked: all three, in ID order.' );

		Settings::update( array( 'excluded_categories' => array( $cat ) ) );
		$this->assertSame( array( $one, $two ), $ids->invoke( null, 0 ) );
		$this->assertSame( array( $two ), $ids->invoke( null, $one ) );
		delete_option( Settings::OPTION );
	}
}
