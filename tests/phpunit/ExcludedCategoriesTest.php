<?php
/**
 * Covers ExcludedCategories (SPEC §6 F13).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Tests;

use Performant\BrokenLinkChecker\ExcludedCategories;
use Performant\BrokenLinkChecker\Settings;
use Performant\BrokenLinkChecker\Jobs;
use Performant\BrokenLinkChecker\Lifecycle;
use Performant\BrokenLinkChecker\Links;
use Performant\BrokenLinkChecker\Places;
use Performant\BrokenLinkChecker\Sources;
use WP_UnitTestCase;

/**
 * Ticked categories, their children, and which posts they exclude.
 */
class ExcludedCategoriesTest extends WP_UnitTestCase {

	public function tear_down() {
		delete_option( Settings::OPTION );
		ExcludedCategories::reset();
		parent::tear_down();
	}

	private function post_in( array $cats ): int {
		return self::factory()->post->create( array( 'post_category' => $cats ) );
	}

	public function test_posts_in_a_ticked_category_or_its_descendants_are_excluded() {
		$parent = self::factory()->category->create();
		$child  = self::factory()->category->create( array( 'parent' => $parent ) );
		$grand  = self::factory()->category->create( array( 'parent' => $child ) );
		Settings::update( array( 'excluded_categories' => array( $parent ) ) );

		$this->assertSame( array( $parent ), ExcludedCategories::ids() );
		$this->assertEqualsCanonicalizing( array( $parent, $child, $grand ), ExcludedCategories::expanded() );
		$this->assertTrue( ExcludedCategories::is_excluded( $this->post_in( array( $parent ) ) ) );
		$this->assertTrue( ExcludedCategories::is_excluded( $this->post_in( array( $child ) ) ) );
		$this->assertTrue( ExcludedCategories::is_excluded( $this->post_in( array( $grand ) ) ) );
	}

	public function test_a_post_also_in_an_unticked_category_is_excluded_and_one_only_in_unticked_is_not() {
		$ticked   = self::factory()->category->create();
		$unticked = self::factory()->category->create();
		Settings::update( array( 'excluded_categories' => array( $ticked ) ) );

		$this->assertTrue( ExcludedCategories::is_excluded( $this->post_in( array( $ticked, $unticked ) ) ) );
		$this->assertFalse( ExcludedCategories::is_excluded( $this->post_in( array( $unticked ) ) ) );
	}

	public function test_a_page_is_never_excluded() {
		$ticked = self::factory()->category->create();
		Settings::update( array( 'excluded_categories' => array( $ticked ) ) );
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		wp_set_object_terms( $page, array( $ticked ), 'category' );

		$this->assertFalse( ExcludedCategories::is_excluded( $page ) );
	}

	private function place_count( string $type, int $id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE object_type = %s AND object_id = %d', Lifecycle::places_table(), $type, $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	private function place( string $url, string $field, string $text ): array {
		return array(
			array(
				'url'       => $url,
				'field'     => $field,
				'link_text' => $text,
			),
		);
	}

	private function link_urls(): array {
		global $wpdb;
		return array_map( 'strval', $wpdb->get_col( 'SELECT url FROM ' . Lifecycle::links_table() . ' ORDER BY url' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	private function run_job_to_end(): void {
		$tries = 0;
		while ( $tries++ < 20 && Jobs::status( ExcludedCategories::JOB )['running'] ) {
			Jobs::run( ExcludedCategories::JOB );
		}
	}

	private function scan_all(): void {
		$state = array(
			'stage' => 'posts',
			'after' => 0,
			'seen'  => array(),
		);
		for ( $i = 0; $i < 50; $i++ ) {
			$step  = Sources::step( $state );
			$state = $step['state'];
			if ( $step['done'] ) {
				break;
			}
		}
		( new Links() )->delete_orphans();
	}

	public function test_ticking_a_category_removes_all_places_of_its_posts_and_orphans_but_keeps_shared_ones() {
		perflinks_install_real_tables( $this );
		Jobs::reset_registry();
		ExcludedCategories::register();
		$cat     = self::factory()->category->create();
		$own     = '<a href="https://93.184.215.14/own">own</a>';
		$shared  = '<a href="https://93.184.215.14/shared">shared</a>';
		$post    = self::factory()->post->create( array( 'post_content' => $own . $shared ) );
		$other   = self::factory()->post->create( array( 'post_content' => $shared ) );
		$comment = self::factory()->comment->create(
			array(
				'comment_post_ID'  => $post,
				'comment_content'  => '<a href="https://93.184.215.14/c">c</a>',
				'comment_approved' => '1',
			)
		);
		$meta    = (int) add_post_meta( $post, 'site', 'https://93.184.215.14/m' );
		wp_set_object_terms( $post, array( $cat ), 'category' );
		Places::on_save_post( $post, get_post( $post ) );
		Places::on_save_post( $other, get_post( $other ) );
		( new Links() )->replace_object( 'comment', $comment, $this->place( 'https://93.184.215.14/c', 'comment_content', 'c' ) );
		( new Links() )->replace_object( 'postmeta', $meta, $this->place( 'https://93.184.215.14/m', 'meta', 'site' ) );
		$urls_before = $this->link_urls();

		Settings::update( array( 'excluded_categories' => array( $cat ) ) );
		$this->assertTrue( Jobs::status( ExcludedCategories::JOB )['running'] );
		$this->run_job_to_end();

		$this->assertSame( 0, $this->place_count( 'post', $post ) );
		$this->assertSame( 0, $this->place_count( 'comment', $comment ) );
		$this->assertSame( 0, $this->place_count( 'postmeta', $meta ) );
		$this->assertSame( 1, $this->place_count( 'post', $other ) );
		$this->assertSame( array( 'https://93.184.215.14/shared' ), $this->link_urls(), wp_json_encode( $urls_before ) );
		perflinks_drop_tables();
	}

	public function test_250_excluded_posts_take_three_batches_each_resuming_after_the_last_id() {
		perflinks_install_real_tables( $this );
		$cat = self::factory()->category->create();
		$ids = self::factory()->post->create_many( 250, array( 'post_category' => array( $cat ) ) );
		Settings::update( array( 'excluded_categories' => array( $cat ) ) );

		$one = ExcludedCategories::run_batch( array( 'after' => 0 ), microtime( true ) + 20 );
		$this->assertFalse( $one['done'] );
		$this->assertSame( $ids[99], $one['state']['after'] );
		$two = ExcludedCategories::run_batch( $one['state'], microtime( true ) + 20 );
		$this->assertFalse( $two['done'] );
		$this->assertSame( $ids[199], $two['state']['after'] );
		$three = ExcludedCategories::run_batch( $two['state'], microtime( true ) + 20 );
		$this->assertTrue( $three['done'] );
		$this->assertSame( 250, $three['progress']['done'] );
		perflinks_drop_tables();
	}

	public function test_unticking_starts_no_job_and_the_next_scan_writes_the_places_again() {
		perflinks_install_real_tables( $this );
		Jobs::reset_registry();
		ExcludedCategories::register();
		$cat  = self::factory()->category->create();
		$post = self::factory()->post->create(
			array(
				'post_content'  => '<a href="https://93.184.215.14/x">x</a>',
				'post_category' => array( $cat ),
			)
		);
		Settings::update( array( 'excluded_categories' => array( $cat ) ) );
		$this->run_job_to_end();
		$this->assertFalse( Jobs::status( ExcludedCategories::JOB )['running'] );

		Settings::update( array( 'excluded_categories' => array() ) );
		$this->assertFalse( Jobs::status( ExcludedCategories::JOB )['running'] );
		$this->scan_all();
		$this->assertSame( 1, $this->place_count( 'post', $post ) );
		perflinks_drop_tables();
	}
}
