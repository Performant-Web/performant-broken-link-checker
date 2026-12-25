<?php
/**
 * Data access and caps for the links and places tables.
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Tests;

use Performant\BrokenLinkChecker\Lifecycle;
use Performant\BrokenLinkChecker\Links;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Test inspection of our own tables.

/**
 * Covers Links.
 */
class LinksTest extends WP_UnitTestCase {

	/**
	 * The instance under test.
	 *
	 * @var Links
	 */
	private Links $links;

	public function set_up() {
		parent::set_up();
		Lifecycle::install();
		$this->links = new Links();
	}

	public function tear_down() {
		perflinks_drop_tables();
		parent::tear_down();
	}

	public function test_replace_object_with_a_field_leaves_the_objects_other_fields() {
		$block = array(
			array(
				'url'   => 'https://example.com/b',
				'field' => 'block',
			),
		);
		$text  = array(
			array(
				'url'   => 'https://example.com/t',
				'field' => 'text',
			),
		);
		$this->links->replace_object( 'widget', 3, $block );
		$this->links->replace_object( 'widget', 3, $text, 'text' );
		$this->links->replace_object( 'widget', 3, array(), 'text' );

		$this->assertSame( array( 'widget' => 1 ), $this->links->count_places_by_type() );
	}

	public function test_found_in_returns_the_links_placed_in_each_kind_of_place() {
		$urls = array( 'posts' => 'post', 'comments' => 'comment', 'fields' => 'postmeta', 'widgets' => 'widget', 'template-parts' => 'template_part' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$ids  = array();
		$n    = 1;
		foreach ( $urls as $key => $type ) {
			$url         = "https://example.com/{$key}";
			$ids[ $key ] = $this->links->upsert_many( array( $url ) )[ $url ];
			$this->links->replace_places( $type, $n++, array( array( 'link_id' => $ids[ $key ], 'field' => 'f', 'link_text' => '' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		}
		foreach ( $ids as $key => $id ) {
			$this->assertSame( array( $id ), array_map( 'intval', array_column( $this->links->page( array( 'found_in' => $key ), 10, 0 )['rows'], 'id' ) ), $key );
			$this->assertSame( array( $id ), array_map( 'intval', array_column( $this->links->export_page( array(), false, 10, 0, $key ), 'id' ) ), "export {$key}" );
		}
		$this->assertSame( 5, $this->links->page( array( 'found_in' => 'nope' ), 10, 0 )['total'] );
		$this->assertSame( 0, $this->links->page( array( 'found_in' => 'comments', 'type' => 'page' ), 10, 0 )['total'] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
	}

	public function test_upsert_many_stores_each_url_once_in_two_queries() {
		global $wpdb;
		$stored = $this->links->upsert_many( array( 'https://example.com/a' ) );

		$before = $wpdb->num_queries;
		$ids    = $this->links->upsert_many( array( 'https://example.com/a', 'https://example.com/b', home_url( '/c' ), 'https://example.com/b' ) );

		$this->assertSame( 2, $wpdb->num_queries - $before );
		$this->assertCount( 3, $ids );
		$this->assertSame( $stored['https://example.com/a'], $ids['https://example.com/a'] );
		$this->assertSame( '3', $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Lifecycle::links_table() ) );
		$this->assertSame( 'internal', $this->links->get( $ids[ home_url( '/c' ) ] )['kind'] );
		$this->assertSame( 'external', $this->links->get( $ids['https://example.com/b'] )['kind'] );
		$this->assertSame( 'example.com', $this->links->get( $ids['https://example.com/b'] )['host'] );
		$this->assertSame( 'unchecked', $this->links->get( $ids['https://example.com/b'] )['status'] );
	}

	public function test_set_ignored_and_the_finders_mark_and_find_links_by_url_and_host() {
		$ids = $this->links->upsert_many( array( 'https://example.com/a', 'https://www.example.com/b', 'https://notexample.com/c' ) );

		$this->assertSame( array( $ids['https://example.com/a'], $ids['https://www.example.com/b'] ), array_map( 'intval', array_column( $this->links->find_by_host( 'example.com' ), 'id' ) ) );
		$this->assertSame( array( $ids['https://notexample.com/c'] ), array_map( 'intval', array_column( $this->links->find_by_urls( array( 'https://notexample.com/c' ) ), 'id' ) ) );

		$this->assertSame( 2, $this->links->set_ignored( array( $ids['https://example.com/a'], $ids['https://notexample.com/c'] ), true ) );
		$this->assertSame( 1, (int) $this->links->get( $ids['https://example.com/a'] )['ignored'] );
		$this->assertSame( 0, (int) $this->links->get( $ids['https://www.example.com/b'] )['ignored'] );
		$this->assertSame( 1, $this->links->set_ignored( array( $ids['https://example.com/a'] ), false ) );
		$this->assertSame( 0, $this->links->set_ignored( array(), true ) );
	}

	public function test_links_cap_refuses_new_urls_and_keeps_existing_ones() {
		add_filter( 'perflinks_max_links', fn() => 2 );
		$this->links->upsert_many( array( 'https://example.com/1', 'https://example.com/2' ) );

		$ids = $this->links->upsert_many( array( 'https://example.com/1', 'https://example.com/3' ) );

		$this->assertSame( array( 'https://example.com/1' ), array_keys( $ids ) );
		$this->assertSame( array( 'links' ), $this->links->at_cap() );
		$this->assertSame( array( 'links' ), ( new Links() )->at_cap() );
	}

	public function test_links_cap_fills_the_room_that_is_left() {
		add_filter( 'perflinks_max_links', fn() => 2 );
		$this->links->upsert_many( array( 'https://example.com/1' ) );

		$ids = $this->links->upsert_many( array( 'https://example.com/1', 'https://example.com/2', 'https://example.com/3' ) );

		$this->assertSame( array( 'https://example.com/1', 'https://example.com/2' ), array_keys( $ids ) );
	}

	public function test_places_cap_refuses_new_places() {
		add_filter( 'perflinks_max_places', fn() => 2 );
		$id     = $this->links->upsert_many( array( 'https://example.com/' ) )['https://example.com/'];
		$places = array_fill( 0, 3, $this->place( $id, 'Example' ) );

		$this->links->replace_places( 'post', 7, $places );

		$this->assertSame( 2, $this->place_count() );
		$this->assertSame( array( 'places' ), $this->links->at_cap() );
	}

	public function test_replace_places_replaces_one_objects_places_only() {
		$ids = $this->links->upsert_many( array( 'https://example.com/a', 'https://example.com/b' ) );
		$this->links->replace_places( 'post', 1, array( $this->place( $ids['https://example.com/a'] ) ) );
		$this->links->replace_places( 'post', 2, array( $this->place( $ids['https://example.com/b'] ) ) );

		$this->links->replace_places( 'post', 1, array( $this->place( $ids['https://example.com/b'] ) ) );

		$this->assertSame( 2, $this->place_count() );
		$this->assertSame( 1, $this->links->delete_orphans() );
		$this->assertSame( 0, $this->links->delete_orphans() );
	}

	public function test_link_text_is_cut_to_200_characters() {
		global $wpdb;
		$id = $this->links->upsert_many( array( 'https://example.com/' ) )['https://example.com/'];
		$this->links->replace_places( 'post', 1, array( $this->place( $id, str_repeat( 'é', 250 ) ) ) );
		$this->assertSame( 200, mb_strlen( (string) $wpdb->get_var( 'SELECT link_text FROM ' . Lifecycle::places_table() ) ) );
	}

	public function test_due_returns_due_links_by_next_check_then_id() {
		$ids = array_values( $this->links->upsert_many( array( 'https://example.com/1', 'https://example.com/2', 'https://example.com/3', 'https://example.com/4', 'https://example.com/5' ) ) );
		$this->links->update_check( $ids[0], array( 'next_check' => '2026-01-02 00:00:00' ) );
		$this->links->update_check( $ids[1], array( 'next_check' => '2026-01-01 00:00:00' ) );
		$this->links->update_check( $ids[2], array( 'next_check' => '2026-01-01 00:00:00' ) );
		$this->links->update_check( $ids[3], array( 'next_check' => '2026-02-01 00:00:00' ) );
		$this->links->update_check(
			$ids[4],
			array(
				'next_check' => '2026-01-01 00:00:00',
				'ignored'    => 1,
			)
		);

		$due = $this->links->due( 10, '2026-01-15 00:00:00' );

		$this->assertSame( array( $ids[1], $ids[2], $ids[0] ), array_map( 'intval', array_column( $due, 'id' ) ) );
		$this->assertCount( 1, $this->links->due( 1, '2026-01-15 00:00:00' ) );
	}

	public function test_next_due_is_the_earliest_next_check_of_links_not_ignored() {
		$this->assertNull( $this->links->next_due(), 'An empty table has nothing due.' );

		$ids = array_values( $this->links->upsert_many( array( 'https://a.example/', 'https://b.example/', 'https://c.example/' ) ) );
		$this->assertNull( $this->links->next_due(), 'Links with no next_check have nothing due.' );

		$this->links->update_check(
			$ids[0],
			array(
				'next_check' => '2026-01-01 00:00:00',
				'ignored'    => 1,
			)
		);
		$this->links->update_check( $ids[1], array( 'next_check' => '2026-03-01 00:00:00' ) );
		$this->links->update_check( $ids[2], array( 'next_check' => '2026-02-01 00:00:00' ) );

		$this->assertSame( '2026-02-01 00:00:00', $this->links->next_due() );
	}

	public function test_after_id_skips_ignored_rows_and_orders_by_id() {
		$ids = array_values( $this->links->upsert_many( array( 'https://example.com/1', 'https://example.com/2', 'https://example.com/3', 'https://example.com/4' ) ) );
		$this->links->update_check( $ids[2], array( 'ignored' => 1 ) );

		$this->assertSame( array( $ids[1], $ids[3] ), array_map( 'intval', array_column( $this->links->after_id( $ids[0], 10 ), 'id' ) ) );
		$this->assertSame( array( $ids[0] ), array_map( 'intval', array_column( $this->links->after_id( 0, 1 ), 'id' ) ) );
		$this->assertSame( 3, $this->links->count_checkable() );
	}

	public function test_update_check_writes_known_fields_only_and_counts_per_status() {
		$ids = array_values( $this->links->upsert_many( array( 'https://example.com/1', 'https://example.com/2', 'https://example.com/3' ) ) );

		$updated = $this->links->update_check(
			$ids[0],
			array(
				'status'    => 'broken',
				'http_code' => 404,
				'final_url' => null,
				'url'       => 'https://evil.test/',
			)
		);

		$this->assertSame( 1, $updated );
		$this->links->update_check(
			$ids[1],
			array(
				'status'    => 'ok',
				'http_code' => 200,
			)
		);

		$row = $this->links->get( $ids[0] );
		$this->assertSame( '404', (string) $row['http_code'] );
		$this->assertSame( 'https://example.com/1', $row['url'] );
		$this->assertSame( 0, $this->links->update_check( $ids[0], array( 'url' => 'x' ) ) );
		$this->assertEqualsCanonicalizing(
			array(
				'broken'    => 1,
				'ok'        => 1,
				'unchecked' => 1,
			),
			$this->links->counts()
		);
	}

	public function test_counts_leave_out_ignored_rows() {
		$ids = array_values( $this->links->upsert_many( array( 'https://example.com/1', 'https://example.com/2' ) ) );
		$this->links->update_check( $ids[0], array( 'status' => 'broken' ) );
		$this->links->update_check(
			$ids[1],
			array(
				'status'  => 'broken',
				'ignored' => 1,
			)
		);

		$this->assertSame( array( 'broken' => 1 ), $this->links->counts() );
	}

	public function test_with_the_tables_dropped_every_method_returns_its_empty_value() {
		perflinks_drop_tables();
		$links = new Links();
		$this->expectOutputString( '' );

		$this->assertFalse( Lifecycle::tables_exist() );
		$this->assertSame( array(), $links->upsert_many( array( 'https://example.com/' ) ) );
		$links->replace_places( 'post', 1, array( $this->place( 1 ) ) );
		$this->assertSame( array(), $links->get( 1 ) );
		$this->assertSame( 0, $links->update_check( 1, array( 'status' => 'ok' ) ) );
		$this->assertSame( array(), $links->due( 10, '2026-01-01 00:00:00' ) );
		$this->assertNull( $links->next_due() );
		$this->assertSame( array(), $links->counts() );
		$this->assertSame(
			array(
				'rows'  => array(),
				'total' => 0,
			),
			$links->page( array(), 50, 0 )
		);
		$this->assertSame( array(), $links->places_for( array( 1 ) ) );
		$this->assertSame( 0, $links->delete_orphans() );
		$this->assertSame( array(), $links->at_cap() );
	}

	/**
	 * One place in a post's content.
	 *
	 * @param int    $link_id   Link id.
	 * @param string $link_text Link text.
	 * @return array{link_id: int, field: string, link_text: string}
	 */
	private function place( int $link_id, string $link_text = '' ): array {
		return array(
			'link_id'   => $link_id,
			'field'     => 'post_content',
			'link_text' => $link_text,
		);
	}

	/**
	 * Rows in the places table.
	 */
	private function place_count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Lifecycle::places_table() );
	}

	public function test_places_for_returns_the_parent_post_of_a_comment_and_a_custom_field_in_one_query() {
		global $wpdb;
		$post_id    = self::factory()->post->create( array( 'post_title' => 'Parent post' ) );
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => $post_id ) );
		$meta_id    = (int) add_post_meta( $post_id, 'website', 'https://example.com/m' );
		$id         = $this->links->upsert_many( array( 'https://example.com/x' ) )['https://example.com/x'];
		$this->links->replace_places( 'comment', $comment_id, array( array( 'link_id' => $id, 'field' => 'comment_content', 'link_text' => '' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->links->replace_places( 'postmeta', $meta_id, array( array( 'link_id' => $id, 'field' => 'website', 'link_text' => 'website' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->links->replace_places( 'widget', 5, array( array( 'link_id' => $id, 'field' => 'text-2', 'link_text' => 'Hi' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound

		$before = $wpdb->num_queries;
		$places = $this->links->places_for( array( $id ) )[ $id ];
		$this->assertSame( 1, $wpdb->num_queries - $before );

		$by_type = array_column( $places, null, 'object_type' );
		$this->assertSame( $post_id, (int) $by_type['comment']['parent_id'] );
		$this->assertSame( 'Parent post', $by_type['comment']['parent_title'] );
		$this->assertSame( $post_id, (int) $by_type['postmeta']['parent_id'] );
		$this->assertSame( 'Parent post', $by_type['postmeta']['parent_title'] );
		$this->assertSame( 'website', $by_type['postmeta']['field'] );
		$this->assertNull( $by_type['widget']['parent_id'] );
		$this->assertNull( $by_type['widget']['parent_title'] );
	}
}
