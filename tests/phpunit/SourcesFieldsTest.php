<?php
/**
 * The custom-fields source (SPEC §12 F10).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Tests;

use Performant\BrokenLinkChecker\Lifecycle;
use Performant\BrokenLinkChecker\Links;
use Performant\BrokenLinkChecker\Scanner;
use Performant\BrokenLinkChecker\Sources;
use Performant\BrokenLinkChecker\Sources\Fields;
use Performant\BrokenLinkChecker\ExcludedCategories;
use Performant\BrokenLinkChecker\Settings;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Test inspection of our own tables.

/**
 * Covers Sources\Fields.
 */
class SourcesFieldsTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		perflinks_install_real_tables( $this );
		// The real tables commit the test's transaction, so meta from other tests would outlive it.
		$this->clear_meta();
	}

	public function tear_down() {
		remove_all_filters( 'perflinks_meta_keys' );
		$this->clear_meta();
		perflinks_drop_tables();
		parent::tear_down();
	}

	private function clear_meta(): void {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->postmeta}" );
	}

	/**
	 * A post with one custom field.
	 *
	 * @param string $key    The field's key.
	 * @param mixed  $value  The field's value.
	 * @param string $status The post's status.
	 * @return int The field's meta id, which is the place's object id.
	 */
	private function post_with_field( string $key, $value, string $status = 'publish' ): int {
		$post = self::factory()->post->create( array( 'post_status' => $status ) );
		return (int) add_post_meta( $post, $key, $value, false );
	}

	/**
	 * Reads every batch, as a scan's finding does.
	 */
	private function scan(): void {
		$state = array(
			'stage' => 'fields',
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
		return $wpdb->get_results( 'SELECT p.object_id, p.link_text, l.url FROM ' . Lifecycle::places_table() . ' p JOIN ' . Lifecycle::links_table() . " l ON l.id = p.link_id WHERE p.object_type = 'postmeta' ORDER BY p.object_id", ARRAY_A );
	}

	public function test_a_whole_url_field_is_a_place_named_by_its_key() {
		$this->post_with_field( 'video_url', 'https://93.184.215.14/v.mp4' );
		$this->scan();

		$places = $this->places();
		$this->assertCount( 1, $places );
		$this->assertSame( 'video_url', $places[0]['link_text'] );
		$this->assertSame( 'https://93.184.215.14/v.mp4', $places[0]['url'] );
	}

	public function test_underscore_serialized_json_and_embedded_urls_are_not_read_but_a_tag_is() {
		$this->post_with_field( '_thumbnail_url', 'https://93.184.215.14/hidden' );
		$this->post_with_field( 'gallery', serialize( array( 'https://93.184.215.14/s' ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- A serialized test value, stored and never unserialized here.
		$this->post_with_field( 'data', '{"url":"https://93.184.215.14/j"}' );
		$this->post_with_field( 'note', 'see https://x.test and more' );
		$bio = $this->post_with_field( 'bio', '<a href="https://93.184.215.14/a">A</a>' );
		$this->scan();

		$places = $this->places();
		$this->assertCount( 1, $places );
		$this->assertSame( (string) $bio, (string) $places[0]['object_id'] );
		$this->assertSame( 'bio', $places[0]['link_text'] );
		$this->assertSame( 'https://93.184.215.14/a', $places[0]['url'] );
	}

	public function test_a_field_on_a_draft_is_not_read() {
		$this->post_with_field( 'video_url', 'https://93.184.215.14/v.mp4', 'draft' );
		$this->scan();

		$this->assertSame( array(), $this->places() );
	}

	public function test_the_meta_keys_filter_names_keys_and_an_underscore_key_can_be_read() {
		add_filter( 'perflinks_meta_keys', fn() => array( '_my_url' ) );
		$this->post_with_field( 'video_url', 'https://93.184.215.14/v.mp4' );
		$mine = $this->post_with_field( '_my_url', 'https://93.184.215.14/mine' );
		$this->scan();

		$places = $this->places();
		$this->assertCount( 1, $places );
		$this->assertSame( (string) $mine, (string) $places[0]['object_id'] );
		$this->assertSame( '_my_url', $places[0]['link_text'] );
	}

	public function test_sixty_fields_are_read_in_batches_of_25_by_meta_id_without_offset() {
		for ( $i = 1; $i <= 60; $i++ ) {
			$this->post_with_field( 'link_' . $i, 'https://93.184.215.14/f' . $i );
		}
		$statements = array();
		$log        = function ( $sql ) use ( &$statements ) {
			$statements[] = $sql;
			return $sql;
		};
		add_filter( 'query', $log );
		$sizes = array();
		$after = 0;
		do {
			$batch   = Fields::batch( $after, 25 );
			$sizes[] = count( $batch['objects'] );
			$after   = $batch['after'];
		} while ( ! $batch['done'] );
		remove_filter( 'query', $log );

		$this->assertSame( array( 25, 25, 10 ), $sizes );
		$this->assertNotEmpty( $statements );
		foreach ( $statements as $sql ) {
			$this->assertStringNotContainsStringIgnoringCase( 'OFFSET', $sql );
		}
	}

	public function test_a_deleted_field_loses_its_places_at_the_next_scan() {
		$field = $this->post_with_field( 'video_url', 'https://93.184.215.14/v.mp4' );
		$this->scan();
		$this->assertCount( 1, $this->places() );

		delete_metadata_by_mid( 'post', $field );
		$this->scan();

		$this->assertSame( array(), $this->places() );
	}

	public function test_a_field_that_fails_once_is_failed_once_not_broken() {
		$this->post_with_field( 'video_url', 'https://93.184.215.14/v.mp4' );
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
		$found = ( new Links() )->find_by_urls( array( 'https://93.184.215.14/v.mp4' ) );
		$link  = ( new Links() )->get( (int) $found[0]['id'] );
		Scanner::check_links( array( $link ), microtime( true ) + 30 );

		$row = ( new Links() )->get( (int) $link['id'] );
		$this->assertSame( 'failed_once', $row['status'], (string) $row['reason'] );
	}

	public function test_a_field_on_a_post_in_a_ticked_or_child_category_is_not_read_and_its_place_is_pruned() {
		$parent = self::factory()->category->create();
		$child  = self::factory()->category->create( array( 'parent' => $parent ) );
		$this->post_with_field( 'site', 'https://93.184.215.14/kept' );
		$post = self::factory()->post->create();
		wp_set_object_terms( $post, array( $child ), 'category' );
		add_post_meta( $post, 'site', 'https://93.184.215.14/skipped' );
		$this->scan();
		$this->assertCount( 2, $this->places() );

		Settings::update( array( 'excluded_categories' => array( $parent ) ) );
		$this->scan();
		$places = $this->places();
		delete_option( Settings::OPTION );
		ExcludedCategories::reset();

		$this->assertCount( 1, $places );
		$this->assertSame( 'https://93.184.215.14/kept', $places[0]['url'] );
	}
}
