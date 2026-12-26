<?php
/**
 * A post's and a menu item's places, rewritten on save (SPEC §6 F1, §8).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Tests;

use Performant\BrokenLinkChecker\Lifecycle;
use Performant\BrokenLinkChecker\Places;
use Performant\BrokenLinkChecker\Settings;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Test inspection of our own tables.

/**
 * Covers Places and Links::replace_object().
 */
class PlacesTest extends WP_UnitTestCase {

	private const CONTENT = '<p><a href="https://example.com/a">A</a> <a href="https://example.com/b">B</a> <img src="https://example.com/c.png" alt="C"></p>';

	public function set_up() {
		parent::set_up();
		perflinks_install_real_tables( $this );
	}

	public function tear_down() {
		parent::tear_down();
		perflinks_drop_tables();
	}

	public function test_a_published_post_stores_its_places_and_links() {
		$post_id = self::factory()->post->create( array( 'post_content' => self::CONTENT ) );

		$this->assertSame( array( 'https://example.com/a', 'https://example.com/b', 'https://example.com/c.png' ), $this->urls( 'post', $post_id ) );
		$this->assertSame( 3, $this->rows( Lifecycle::links_table() ) );
		$this->assertSame( array( 'A', 'B', 'C' ), $this->column( 'link_text', 'post', $post_id ) );
		$this->assertSame( array( 'post_content' ), array_unique( $this->column( 'field', 'post', $post_id ) ) );
	}

	public function test_media_and_embed_blocks_are_stored_with_their_fields() {
		// Without unfiltered_html, kses strips the iframe before we see it.
		kses_remove_filters();
		$content = '<iframe src="https://example.com/f"></iframe><video src="https://example.com/v.mp4"></video>'
			. '<!-- wp:embed {"url":"https://youtu.be/abc"} --><figure></figure><!-- /wp:embed -->';
		$post_id = self::factory()->post->create( array( 'post_content' => $content ) );
		kses_init_filters();

		$this->assertSame( array( 'media:iframe', 'media:video', 'embed_block' ), $this->column( 'field', 'post', $post_id ) );
		$this->assertSame( array( 'https://example.com/f', 'https://example.com/v.mp4', 'https://youtu.be/abc' ), $this->urls( 'post', $post_id ) );
	}

	public function test_editing_a_post_replaces_its_places() {
		$post_id = self::factory()->post->create( array( 'post_content' => self::CONTENT ) );

		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => '<a href="https://example.com/a">A</a> <a href="https://example.com/a">again</a>',
			)
		);

		$this->assertSame( array( 'https://example.com/a', 'https://example.com/a' ), $this->urls( 'post', $post_id ) );
		$this->assertSame( 3, $this->rows( Lifecycle::links_table() ), 'Links left with no place stay until the scan.' );
	}

	public function test_a_draft_stores_nothing() {
		self::factory()->post->create(
			array(
				'post_content' => self::CONTENT,
				'post_status'  => 'draft',
			)
		);

		$this->assertSame( 0, $this->rows( Lifecycle::places_table() ) );
	}

	public function test_a_post_that_leaves_publish_loses_its_places() {
		$post_id = self::factory()->post->create( array( 'post_content' => self::CONTENT ) );
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'private',
			)
		);
		$this->assertSame( array(), $this->urls( 'post', $post_id ) );

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);
		wp_trash_post( $post_id );
		$this->assertSame( array(), $this->urls( 'post', $post_id ) );
	}

	public function test_deleting_a_post_removes_its_places() {
		$post_id = self::factory()->post->create( array( 'post_content' => self::CONTENT ) );

		wp_delete_post( $post_id, true );

		$this->assertSame( 0, $this->rows( Lifecycle::places_table() ) );
	}

	public function test_a_private_post_type_is_skipped_unless_the_filter_adds_it() {
		register_post_type( 'perflinks_private', array( 'public' => false ) );
		$skipped = self::factory()->post->create(
			array(
				'post_type'    => 'perflinks_private',
				'post_content' => self::CONTENT,
			)
		);
		$this->assertSame( array(), $this->urls( 'post', $skipped ) );

		add_filter( 'perflinks_post_types', fn( array $types ) => array_merge( $types, array( 'perflinks_private' ) ) );
		$added = self::factory()->post->create(
			array(
				'post_type'    => 'perflinks_private',
				'post_content' => self::CONTENT,
			)
		);
		$this->assertCount( 3, $this->urls( 'post', $added ) );
	}

	public function test_attachments_are_not_read() {
		$this->assertNotContains( 'attachment', Places::post_types() );
		$this->assertContains( 'page', Places::post_types() );
	}

	public function test_saving_a_post_adds_at_most_three_queries_and_no_http() {
		global $wpdb;
		add_filter(
			'pre_http_request',
			function () {
				$this->fail( 'Saving a post made an HTTP request.' );
			}
		);
		$post_id = self::factory()->post->create( array( 'post_content' => self::CONTENT ) );
		$update  = fn( string $content ) => wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => $content,
			)
		);

		$before = $wpdb->num_queries;
		$update( self::CONTENT . '<a href="https://example.com/d">D</a><iframe src="https://example.com/f"></iframe><!-- wp:embed {"url":"https://youtu.be/x"} --><figure></figure><!-- /wp:embed -->' );
		$with = $wpdb->num_queries - $before;

		remove_action( 'save_post', array( Places::class, 'on_save_post' ) );
		$before = $wpdb->num_queries;
		$update( self::CONTENT . '<a href="https://example.com/e">E</a>' );
		$without = $wpdb->num_queries - $before;

		$this->assertLessThanOrEqual( 3, $with - $without );
		$this->assertContains( 'https://example.com/d', $this->urls( 'post', $post_id ) );
	}

	public function test_a_post_in_a_ticked_category_has_no_places_and_the_save_stays_within_budget() {
		global $wpdb;
		add_filter(
			'pre_http_request',
			function () {
				$this->fail( 'Saving a post made an HTTP request.' );
			}
		);
		$cat     = self::factory()->category->create();
		$post_id = self::factory()->post->create( array( 'post_content' => self::CONTENT ) );
		$this->assertNotEmpty( $this->urls( 'post', $post_id ) );
		$update = fn( int $n ) => wp_update_post(
			array(
				'ID'            => $post_id,
				'post_content'  => self::CONTENT . $n,
				'post_category' => array( $cat ),
			)
		);

		Settings::update( array( 'excluded_categories' => array( $cat ) ) );
		$update( 1 );
		$this->assertSame( array(), $this->urls( 'post', $post_id ) );

		// Budget: compare a save with the hook against one without it.
		$measure = function ( int $n ) use ( $wpdb, $update ) {
			$before = $wpdb->num_queries;
			$update( $n );
			return $wpdb->num_queries - $before;
		};
		$with    = $measure( 2 );
		remove_action( 'save_post', array( Places::class, 'on_save_post' ) );
		$without = $measure( 3 );
		add_action( 'save_post', array( Places::class, 'on_save_post' ), 10, 2 );
		$this->assertLessThanOrEqual( 4, $with - $without );

		Settings::update( array( 'excluded_categories' => array() ) );
		$update( 4 );
		$this->assertNotEmpty( $this->urls( 'post', $post_id ) );
		delete_option( Settings::OPTION );
	}

	public function test_a_custom_menu_link_is_a_menu_item_place_and_a_page_item_is_not() {
		$menu_id = wp_create_nav_menu( 'Main' );
		$custom  = wp_update_nav_menu_item(
			$menu_id,
			0,
			array(
				'menu-item-type'   => 'custom',
				'menu-item-title'  => 'Docs',
				'menu-item-url'    => 'https://example.com/docs',
				'menu-item-status' => 'publish',
			)
		);
		$page    = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$by_page = wp_update_nav_menu_item(
			$menu_id,
			0,
			array(
				'menu-item-type'      => 'post_type',
				'menu-item-object'    => 'page',
				'menu-item-object-id' => $page,
				'menu-item-status'    => 'publish',
			)
		);

		$this->assertSame( array( 'https://example.com/docs' ), $this->urls( 'menu_item', $custom ) );
		$this->assertSame( array( 'Docs' ), $this->column( 'link_text', 'menu_item', $custom ) );
		$this->assertSame( array( 'menu_url' ), $this->column( 'field', 'menu_item', $custom ) );
		$this->assertSame( array(), $this->urls( 'menu_item', $by_page ) );

		wp_delete_post( $custom, true );
		$this->assertSame( array(), $this->urls( 'menu_item', $custom ) );
	}

	public function test_at_the_cap_the_save_succeeds_and_no_new_link_is_stored() {
		$first = self::factory()->post->create( array( 'post_content' => self::CONTENT ) );
		add_filter( 'perflinks_max_links', fn() => 3 );

		$post_id = self::factory()->post->create( array( 'post_content' => '<a href="https://example.com/a">A</a> <a href="https://example.com/new">New</a>' ) );

		$this->assertIsInt( $post_id );
		$this->assertSame( 'publish', get_post_status( $post_id ) );
		$this->assertSame( 3, $this->rows( Lifecycle::links_table() ) );
		$this->assertSame( array( 'https://example.com/a' ), $this->urls( 'post', $post_id ), 'A link already stored still gets its place.' );
		$this->assertCount( 3, $this->urls( 'post', $first ) );
	}

	public function test_at_the_places_cap_no_new_place_is_stored() {
		self::factory()->post->create( array( 'post_content' => self::CONTENT ) );
		add_filter( 'perflinks_max_places', fn() => 4 );

		$post_id = self::factory()->post->create( array( 'post_content' => self::CONTENT ) );

		$this->assertSame( array(), $this->urls( 'post', $post_id ) );
		$this->assertSame( 3, $this->rows( Lifecycle::places_table() ) );
	}

	public function test_without_the_tables_the_save_goes_on() {
		perflinks_drop_tables();

		$post_id = self::factory()->post->create( array( 'post_content' => self::CONTENT ) );

		$this->assertSame( 'publish', get_post_status( $post_id ) );
	}

	/**
	 * The URLs of one object's places, in the order stored.
	 *
	 * @param string $object_type `post` or `menu_item`.
	 * @param int    $object_id   The object's id.
	 * @return string[]
	 */
	private function urls( string $object_type, int $object_id ): array {
		global $wpdb;
		return $wpdb->get_col( $wpdb->prepare( 'SELECT l.url FROM %i p JOIN %i l ON l.id = p.link_id WHERE p.object_type = %s AND p.object_id = %d ORDER BY p.id', Lifecycle::places_table(), Lifecycle::links_table(), $object_type, $object_id ) );
	}

	/**
	 * One column of one object's places, in the order stored.
	 *
	 * @param string $column      Column name.
	 * @param string $object_type `post` or `menu_item`.
	 * @param int    $object_id   The object's id.
	 * @return string[]
	 */
	private function column( string $column, string $object_type, int $object_id ): array {
		global $wpdb;
		return $wpdb->get_col( $wpdb->prepare( 'SELECT %i FROM %i WHERE object_type = %s AND object_id = %d ORDER BY id', $column, Lifecycle::places_table(), $object_type, $object_id ) );
	}

	/**
	 * Rows in a table.
	 *
	 * @param string $table Table name.
	 */
	private function rows( string $table ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
	}

	public function test_is_editable_only_for_a_posts_own_content_and_media() {
		$this->assertTrue( Places::is_editable( array( 'object_type' => 'post', 'field' => 'post_content' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertTrue( Places::is_editable( array( 'object_type' => 'post', 'field' => 'media:iframe' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertFalse( Places::is_editable( array( 'object_type' => 'post', 'field' => 'embed_block' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		foreach ( Places::READ_ONLY_TYPES as $type ) {
			$this->assertFalse( Places::is_editable( array( 'object_type' => $type, 'field' => 'post_content' ) ), $type ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		}
	}
}
