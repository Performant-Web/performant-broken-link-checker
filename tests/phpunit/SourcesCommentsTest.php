<?php
/**
 * The comments source and its deletion cleanup (SPEC §12 F10).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Tests;

use Performant\BrokenLinkChecker\Lifecycle;
use Performant\BrokenLinkChecker\Links;
use Performant\BrokenLinkChecker\Scanner;
use Performant\BrokenLinkChecker\Sources;
use Performant\BrokenLinkChecker\Sources\Comments;
use Performant\BrokenLinkChecker\ExcludedCategories;
use Performant\BrokenLinkChecker\Settings;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Test inspection of our own tables.

/**
 * Covers Sources\Comments.
 */
class SourcesCommentsTest extends WP_UnitTestCase {

	/**
	 * The post the comments are on.
	 *
	 * @var int
	 */
	private int $post_id = 0;

	public function set_up() {
		parent::set_up();
		perflinks_install_real_tables( $this );
		Comments::register();
		// The real tables commit the test's transaction, so comments (the default one too) outlive it.
		$this->clear_comments();
		$this->post_id = self::factory()->post->create();
	}

	public function tear_down() {
		remove_action( 'deleted_comment', array( Comments::class, 'on_deleted_comment' ) );
		$this->clear_comments();
		perflinks_drop_tables();
		parent::tear_down();
	}

	private function clear_comments(): void {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->comments}" );
	}

	private function comment( string $html, array $extra = array() ): int {
		$args = array_merge(
			array(
				'comment_post_ID'  => $this->post_id,
				'comment_content'  => $html,
				'comment_approved' => '1',
			),
			$extra
		);
		return self::factory()->comment->create( $args );
	}

	/**
	 * Reads every batch, as a scan's finding does.
	 */
	private function scan(): void {
		$state = array(
			'stage' => 'comments',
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
		return $wpdb->get_results( 'SELECT p.object_id, p.link_text, l.url FROM ' . Lifecycle::places_table() . ' p JOIN ' . Lifecycle::links_table() . " l ON l.id = p.link_id WHERE p.object_type = 'comment' ORDER BY p.id", ARRAY_A );
	}

	public function test_an_approved_comment_link_is_a_place_and_the_website_is_not_read() {
		$id = $this->comment( 'See <a href="https://93.184.215.14/gone">this page</a>', array( 'comment_author_url' => 'https://93.184.215.15/me' ) );
		$this->scan();

		$places = $this->places();
		$this->assertCount( 1, $places );
		$this->assertSame( (string) $id, (string) $places[0]['object_id'] );
		$this->assertSame( 'this page', $places[0]['link_text'] );
		$this->assertSame( 'https://93.184.215.14/gone', $places[0]['url'] );
	}

	public function test_unapproved_spam_trash_pingbacks_and_comments_on_drafts_are_not_read() {
		$link = '<a href="https://93.184.215.14/x">x</a>';
		$this->comment( $link, array( 'comment_approved' => '0' ) );
		$this->comment( $link, array( 'comment_approved' => 'spam' ) );
		$this->comment( $link, array( 'comment_approved' => 'trash' ) );
		$this->comment( $link, array( 'comment_type' => 'pingback' ) );
		$draft = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$this->comment( $link, array( 'comment_post_ID' => $draft ) );
		$this->scan();

		$this->assertSame( array(), $this->places() );
	}

	public function test_sixty_comments_are_read_in_batches_of_25_by_id_without_offset() {
		for ( $i = 1; $i <= 60; $i++ ) {
			$this->comment( '<a href="https://93.184.215.14/c' . $i . '">c</a>' );
		}
		add_filter( 'query', array( $this, 'log_query' ) );
		$sizes = array();
		$after = 0;
		do {
			$batch   = Comments::batch( $after, 25 );
			$sizes[] = count( $batch['objects'] );
			$after   = $batch['after'];
		} while ( ! $batch['done'] );

		$this->assertSame( array( 25, 25, 10 ), $sizes );
		remove_filter( 'query', array( $this, 'log_query' ) );
		$this->assertNotEmpty( $this->statements );
		foreach ( $this->statements as $sql ) {
			$this->assertStringNotContainsStringIgnoringCase( 'OFFSET', $sql );
		}
	}

	/**
	 * Every statement run since the last call, through the `query` filter.
	 *
	 * @var string[]
	 */
	private array $statements = array();

	public function log_query( $sql ) {
		$this->statements[] = $sql;
		return $sql;
	}

	public function test_a_comment_marked_spam_loses_its_places_at_the_next_scan() {
		$id = $this->comment( '<a href="https://93.184.215.14/x">x</a>' );
		$this->scan();
		$this->assertCount( 1, $this->places() );

		wp_spam_comment( $id );
		$this->scan();

		$this->assertSame( array(), $this->places() );
	}

	public function test_deleting_a_comment_removes_its_places_and_orphan_links_in_one_query() {
		global $wpdb;
		$shared = 'https://93.184.215.14/shared';
		$id     = $this->comment( '<a href="' . $shared . '">s</a> <a href="https://93.184.215.14/only">o</a>' );
		self::factory()->post->create( array( 'post_content' => '<a href="' . $shared . '">s</a>' ) );
		$this->scan();

		add_filter( 'query', array( $this, 'log_query' ) );
		wp_delete_comment( $id, true );
		remove_filter( 'query', array( $this, 'log_query' ) );
		$ours = array_filter( $this->statements, fn( $sql ) => false !== strpos( $sql, Lifecycle::places_table() ) );

		$this->assertCount( 1, $ours );
		$this->assertSame( array(), $this->places() );
		$urls = $wpdb->get_col( 'SELECT url FROM ' . Lifecycle::links_table() );
		$this->assertContains( $shared, $urls );
		$this->assertNotContains( 'https://93.184.215.14/only', $urls );
	}

	public function test_a_failing_comment_link_is_failed_once_after_one_check() {
		$this->comment( '<a href="https://93.184.215.14/x">x</a>' );
		$this->scan();
		add_filter(
			'pre_http_request',
			fn() => array(
				'headers'  => array(),
				'body'     => '',
				'response' => array(
					'code'    => 500,
					'message' => '',
				),
				'cookies'  => array(),
			)
		);
		$found = ( new Links() )->find_by_urls( array( 'https://93.184.215.14/x' ) );
		$link  = ( new Links() )->get( (int) $found[0]['id'] );
		Scanner::check_links( array( $link ), microtime( true ) + 30 );

		$row = ( new Links() )->get( (int) $link['id'] );
		$this->assertSame( 'failed_once', $row['status'], (string) $row['reason'] );
	}

	public function test_a_comment_on_a_post_in_a_ticked_or_child_category_is_not_read_and_its_place_is_pruned() {
		$parent = self::factory()->category->create();
		$child  = self::factory()->category->create( array( 'parent' => $parent ) );
		wp_set_object_terms( $this->post_id, array( $child ), 'category' );
		$other = self::factory()->post->create();
		$this->comment( '<a href="https://93.184.215.14/a">a</a>' );
		$this->comment( '<a href="https://93.184.215.14/b">b</a>', array( 'comment_post_ID' => $other ) );
		$this->scan();
		$this->assertCount( 2, $this->places() );

		Settings::update( array( 'excluded_categories' => array( $parent ) ) );
		$this->scan();
		$places = $this->places();
		delete_option( Settings::OPTION );
		ExcludedCategories::reset();

		$this->assertCount( 1, $places );
		$this->assertSame( 'https://93.184.215.14/b', $places[0]['url'] );
	}

	private function all_places(): array {
		global $wpdb;
		return $wpdb->get_results( 'SELECT p.object_type, p.object_id, l.url FROM ' . Lifecycle::places_table() . ' p JOIN ' . Lifecycle::links_table() . ' l ON l.id = p.link_id ORDER BY p.id', ARRAY_A );
	}

	private function link_urls(): array {
		global $wpdb;
		return $wpdb->get_col( 'SELECT url FROM ' . Lifecycle::links_table() );
	}

	/**
	 * The statements a callback runs, through the `query` filter.
	 *
	 * @param callable $callback The code to run.
	 * @return string[]
	 */
	private function statements_during( callable $callback ): array {
		$this->statements = array();
		add_filter( 'query', array( $this, 'log_query' ) );
		$callback();
		remove_filter( 'query', array( $this, 'log_query' ) );
		return $this->statements;
	}

	public function test_deleting_a_comment_that_links_one_url_twice_removes_both_places_and_the_link() {
		$url = 'https://93.184.215.14/twice';
		$id  = $this->comment( '<a href="' . $url . '">one</a> <a href="' . $url . '">two</a>' );
		$this->scan();
		$this->assertCount( 2, $this->places() );

		wp_delete_comment( $id, true );

		$this->assertSame( array(), $this->places() );
		$this->assertNotContains( $url, $this->link_urls() );
	}

	public function test_deleting_a_comment_keeps_a_link_and_the_place_of_a_post_that_still_has_it() {
		$url  = 'https://93.184.215.14/shared-with-post';
		$id   = $this->comment( '<a href="' . $url . '">c</a>' );
		$post = self::factory()->post->create( array( 'post_content' => '<a href="' . $url . '">p</a>' ) );
		$this->scan();
		$this->assertCount( 2, $this->all_places() );

		wp_delete_comment( $id, true );

		$this->assertSame( array(), $this->places() );
		$this->assertContains( $url, $this->link_urls() );
		$remaining = $this->all_places();
		$this->assertCount( 1, $remaining );
		$this->assertSame( 'post', $remaining[0]['object_type'] );
		$this->assertSame( (string) $post, (string) $remaining[0]['object_id'] );
	}

	public function test_deleting_a_comment_adds_at_most_one_query_to_the_deletion_core_runs() {
		$url = 'https://93.184.215.14/count';
		$id  = $this->comment( '<a href="' . $url . '">x</a>' );
		$this->scan();

		$ours = array_filter( $this->statements_during( fn() => wp_delete_comment( $id, true ) ), fn( $sql ) => false !== strpos( $sql, Lifecycle::places_table() ) );

		$this->assertLessThanOrEqual( 1, count( $ours ) );
		$this->assertSame( array(), $this->places() );
	}
}
