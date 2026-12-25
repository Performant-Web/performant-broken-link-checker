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
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Test inspection of our own tables.

/**
 * Covers Sources\Comments.
 */
class SourcesCommentsTest extends WP_UnitTestCase {

	private int $post_id = 0;

	public function set_up() {
		parent::set_up();
		perflinks_install_real_tables( $this );
		Comments::register();
		$this->post_id = self::factory()->post->create();
	}

	public function tear_down() {
		remove_action( 'deleted_comment', array( Comments::class, 'on_deleted_comment' ) );
		perflinks_drop_tables();
		parent::tear_down();
	}

	private function comment( string $html, array $extra = array() ): int {
		return self::factory()->comment->create( array_merge( array( 'comment_post_ID' => $this->post_id, 'comment_content' => $html, 'comment_approved' => '1' ), $extra ) );
	}

	/**
	 * Reads every batch, as a scan's finding does.
	 */
	private function scan(): void {
		$state = array( 'stage' => 'comments', 'after' => 0, 'seen' => array() );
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
		return $wpdb->get_results( 'SELECT p.object_id, p.link_text, l.url FROM ' . Lifecycle::places_table() . " p JOIN " . Lifecycle::links_table() . " l ON l.id = p.link_id WHERE p.object_type = 'comment' ORDER BY p.id", ARRAY_A );
	}

	public function test_an_approved_comment_link_is_a_place_and_the_website_is_not_read() {
		$id = $this->comment( 'See <a href="https://93.184.215.1/gone">this page</a>', array( 'comment_author_url' => 'https://93.184.215.2/me' ) );
		$this->scan();

		$places = $this->places();
		$this->assertCount( 1, $places );
		$this->assertSame( (string) $id, (string) $places[0]['object_id'] );
		$this->assertSame( 'this page', $places[0]['link_text'] );
		$this->assertSame( 'https://93.184.215.1/gone', $places[0]['url'] );
	}

	public function test_unapproved_spam_trash_pingbacks_and_comments_on_drafts_are_not_read() {
		$link = '<a href="https://93.184.215.1/x">x</a>';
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
		global $wpdb;
		for ( $i = 1; $i <= 60; $i++ ) {
			$this->comment( '<a href="https://93.184.215.1/c' . $i . '">c</a>' );
		}
		$this->wpdb_log_start();
		$sizes = array();
		$after = 0;
		do {
			$batch   = Comments::batch( $after, 25 );
			$sizes[] = count( $batch['objects'] );
			$after   = $batch['after'];
		} while ( ! $batch['done'] );

		$this->assertSame( array( 25, 25, 10 ), $sizes );
		foreach ( $wpdb->queries as $query ) {
			$this->assertStringNotContainsStringIgnoringCase( 'OFFSET', $query[0] );
		}
	}

	private function wpdb_log_start(): void {
		global $wpdb;
		$wpdb->queries = array();
		if ( ! defined( 'SAVEQUERIES' ) ) {
			define( 'SAVEQUERIES', true );
		}
		$wpdb->save_queries = true;
	}

	public function test_a_comment_marked_spam_loses_its_places_at_the_next_scan() {
		$id = $this->comment( '<a href="https://93.184.215.1/x">x</a>' );
		$this->scan();
		$this->assertCount( 1, $this->places() );

		wp_spam_comment( $id );
		$this->scan();

		$this->assertSame( array(), $this->places() );
	}

	public function test_deleting_a_comment_removes_its_places_and_orphan_links_in_one_query() {
		global $wpdb;
		$shared = 'https://93.184.215.1/shared';
		$id     = $this->comment( '<a href="' . $shared . '">s</a> <a href="https://93.184.215.1/only">o</a>' );
		self::factory()->post->create( array( 'post_content' => '<a href="' . $shared . '">s</a>' ) );
		$this->scan();

		$this->wpdb_log_start();
		wp_delete_comment( $id, true );
		$ours = array_filter( $wpdb->queries, fn( $q ) => false !== strpos( $q[0], Lifecycle::places_table() ) );
		$wpdb->save_queries = false;

		$this->assertCount( 1, $ours );
		$this->assertSame( array(), $this->places() );
		$urls = $wpdb->get_col( 'SELECT url FROM ' . Lifecycle::links_table() );
		$this->assertContains( $shared, $urls );
		$this->assertNotContains( 'https://93.184.215.1/only', $urls );
	}

	public function test_a_failing_comment_link_is_failed_once_after_one_check() {
		$this->comment( '<a href="https://93.184.215.1/x">x</a>' );
		$this->scan();
		add_filter( 'pre_http_request', fn() => array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 500, 'message' => '' ), 'cookies' => array() ) );
		$link = ( new Links() )->find_by_urls( array( 'https://93.184.215.1/x' ) );
		$link = reset( $link );
		Scanner::check_links( array( $link ), microtime( true ) + 30 );

		$row = ( new Links() )->get( (int) $link['id'] );
		$this->assertSame( 'failed_once', $row['status'] );
	}
}
