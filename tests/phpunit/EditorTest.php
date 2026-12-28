<?php
/**
 * Edit a link's URL, unlink it or update it to its final URL, with a revision (SPEC §6 F5, Must never 3).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Tests;

use Performant\BrokenLinkChecker\Editor;
use Performant\BrokenLinkChecker\Links;
use WP_UnitTestCase;

/**
 * Covers Editor.
 */
class EditorTest extends WP_UnitTestCase {

	private const OLD = 'https://example.com/old';
	private const NEW = 'https://example.com/new';

	private const BLOCKS = "<!-- wp:paragraph -->\n<p>Read <a href=\"https://example.com/old\" class=\"x\">the <strong>old</strong> page</a> and <a href=\"https://example.com/other\">other</a>.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:image {\"sizeSlug\":\"large\"} -->\n<figure class=\"wp-block-image size-large\"><img src=\"https://example.com/old\" alt=\"Old\"/></figure>\n<!-- /wp:image -->";

	private const CLASSIC = '<p>Classic <a href="https://example.com/old">old link</a> here.</p>';

	/**
	 * The one post the current user may not edit, set by a test.
	 *
	 * @var int
	 */
	private int $locked_post = 0;

	public function set_up() {
		parent::set_up();
		perflinks_install_real_tables( $this );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );
	}

	public function tear_down() {
		remove_filter( 'map_meta_cap', array( $this, 'forbid_edit_of_locked_post' ), 10 );
		parent::tear_down();
		perflinks_drop_tables();
	}

	public function test_replace_url_changes_every_post_with_the_link_and_no_other() {
		$blocks  = self::factory()->post->create( array( 'post_content' => self::BLOCKS ) );
		$classic = self::factory()->post->create( array( 'post_content' => self::CLASSIC ) );
		$other   = self::factory()->post->create( array( 'post_content' => '<a href="https://example.com/other">other</a>' ) );
		$before  = get_post_field( 'post_content', $other );

		$result = Editor::replace_url( $this->link_id( self::OLD ), ' ' . self::NEW . ' ' );

		$this->assertEqualsCanonicalizing( array( $blocks, $classic ), $result['changed'] );
		$this->assertSame( array(), $result['skipped'] );
		$content = get_post_field( 'post_content', $blocks );
		$this->assertStringNotContainsString( self::OLD, $content );
		$this->assertStringContainsString( '<a href="' . self::NEW . '" class="x">', $content );
		$this->assertStringContainsString( '<img src="' . self::NEW . '"', $content );
		$this->assertStringContainsString( 'href="https://example.com/other"', $content );
		$this->assertStringContainsString( '<a href="' . self::NEW . '">old link</a>', get_post_field( 'post_content', $classic ) );
		$this->assertSame( $before, get_post_field( 'post_content', $other ) );
		$this->assertSame( array( $blocks, $classic ), $this->place_post_ids( self::NEW ), 'Places follow the new URL.' );
		$this->assertSame( 0, $this->stored_id( self::OLD ), 'The old link, with no place left, is deleted.' );
	}

	public function test_blocks_stay_the_same_and_a_revision_keeps_the_content_before_the_edit() {
		$post_id = self::factory()->post->create( array( 'post_content' => self::BLOCKS ) );
		$before  = get_post_field( 'post_content', $post_id );

		Editor::replace_url( $this->link_id( self::OLD ), self::NEW );

		$this->assertSame( $this->block_names( $before ), $this->block_names( get_post_field( 'post_content', $post_id ) ) );
		$this->assertContains( $before, wp_list_pluck( wp_get_post_revisions( $post_id ), 'post_content' ) );
	}

	public function test_unlink_keeps_the_text_and_its_markup_and_removes_only_the_matching_anchor() {
		$post_id = self::factory()->post->create( array( 'post_content' => self::BLOCKS ) );
		$before  = get_post_field( 'post_content', $post_id );

		$result = Editor::unlink( $this->link_id( self::OLD ) );

		$this->assertSame( array( $post_id ), $result['changed'] );
		$content = get_post_field( 'post_content', $post_id );
		$this->assertStringContainsString( '<p>Read the <strong>old</strong> page and <a href="https://example.com/other">other</a>.</p>', $content );
		$this->assertStringContainsString( '<img src="' . self::OLD . '"', $content, 'Images are not unlinked.' );
		$this->assertSame( $this->block_names( $before ), $this->block_names( $content ) );
		$this->assertContains( $before, wp_list_pluck( wp_get_post_revisions( $post_id ), 'post_content' ) );
	}

	public function test_unlink_skips_a_post_where_only_an_image_has_the_url() {
		$post_id = self::factory()->post->create( array( 'post_content' => '<img src="https://example.com/old" alt="">' ) );

		$result = Editor::unlink( $this->link_id( self::OLD ) );

		$this->assertSame( array(), $result['changed'] );
		$this->assertSame( array( $post_id => "Images can't be unlinked; edit the URL instead." ), $result['skipped'] );
	}

	public function test_a_relative_href_matches_its_absolute_stored_url() {
		$post_id = self::factory()->post->create( array( 'post_content' => '<a href="/target/">Target</a>' ) );

		$result = Editor::replace_url( $this->link_id( home_url( '/target/' ) ), '/moved/' );

		$this->assertSame( array( $post_id ), $result['changed'] );
		$this->assertSame( '<a href="/moved/">Target</a>', get_post_field( 'post_content', $post_id ) );
	}

	public function test_update_to_final_writes_the_final_url() {
		$post_id = self::factory()->post->create( array( 'post_content' => self::CLASSIC ) );
		$link_id = $this->link_id( self::OLD );
		( new Links() )->update_check(
			$link_id,
			array(
				'status'    => 'redirected',
				'final_url' => self::NEW,
			)
		);

		$result = Editor::update_to_final( $link_id );

		$this->assertSame( array( $post_id ), $result['changed'] );
		$this->assertStringContainsString( 'href="' . self::NEW . '"', get_post_field( 'post_content', $post_id ) );
	}

	public function test_update_to_final_throws_on_a_link_that_is_not_redirected() {
		self::factory()->post->create( array( 'post_content' => self::CLASSIC ) );

		$this->expectException( \InvalidArgumentException::class );
		$this->expectExceptionMessage( 'This link has no permanent redirect to follow.' );
		Editor::update_to_final( $this->link_id( self::OLD ) );
	}

	public function test_posts_are_skipped_with_their_reasons() {
		$kept    = self::factory()->post->create( array( 'post_content' => self::CLASSIC ) );
		$link_id = $this->link_id( self::OLD );
		$theirs  = self::factory()->post->create(
			array(
				'post_content' => self::CLASSIC,
				'post_author'  => self::factory()->user->create( array( 'role' => 'editor' ) ),
			)
		);
		$gone    = self::factory()->post->create( array( 'post_content' => self::CLASSIC ) );
		// The content changes without a save hook: the stored place is now out of date.
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_content' => '<p>No link.</p>' ), array( 'ID' => $gone ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Simulates content changed behind the save hook.
		clean_post_cache( $gone );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$no_permission = Editor::replace_url( $link_id, self::NEW );
		$this->assertSame( array(), $no_permission['changed'] );
		$this->assertArrayHasKey( $theirs, $no_permission['skipped'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}
		add_filter( 'wp_revisions_to_keep', '__return_zero' );
		$no_revisions = Editor::replace_url( $link_id, self::NEW );
		$this->assertSame( 'This post keeps no revisions, so it was not changed.', $no_revisions['skipped'][ $kept ] );
		$this->assertSame( self::CLASSIC, get_post_field( 'post_content', $kept ) );
		remove_filter( 'wp_revisions_to_keep', '__return_zero' );

		$result = Editor::replace_url( $link_id, self::NEW );
		$this->assertEqualsCanonicalizing( array( $kept, $theirs ), $result['changed'] );
		$this->assertSame( array( $gone => 'The link is no longer in this post.' ), $result['skipped'] );
	}

	public function test_a_user_who_cannot_edit_one_post_is_refused_by_edit_url_and_unlink() {
		$locked            = self::factory()->post->create( array( 'post_content' => self::CLASSIC ) );
		$link_id           = $this->link_id( self::OLD );
		$before            = get_post_field( 'post_content', $locked );
		$revisions         = count( wp_get_post_revisions( $locked ) );
		$this->locked_post = $locked;
		add_filter( 'map_meta_cap', array( $this, 'forbid_edit_of_locked_post' ), 10, 4 );

		foreach ( array( Editor::replace_url( $link_id, self::NEW ), Editor::unlink( $link_id ) ) as $result ) {
			$this->assertSame( array(), $result['changed'] );
			$this->assertSame( array( $locked => "You can't edit this post." ), $result['skipped'] );
		}
		$this->assertSame( $before, get_post_field( 'post_content', $locked ) );
		$this->assertCount( $revisions, wp_get_post_revisions( $locked ), 'A refused post gets no revision.' );
	}

	/**
	 * Deny edit_post for the locked post only, as if the user lacked the edit right on that one post.
	 *
	 * @param string[] $caps    The primitive capabilities required.
	 * @param string   $cap     The meta capability being checked.
	 * @param int      $user_id The user.
	 * @param array    $args    The arguments of the check; the post id comes first.
	 * @return string[]
	 */
	public function forbid_edit_of_locked_post( array $caps, string $cap, int $user_id, array $args ): array {
		if ( 'edit_post' === $cap && isset( $args[0] ) && (int) $args[0] === $this->locked_post ) {
			return array( 'do_not_allow' );
		}
		return $caps;
	}

	public function test_an_unsafe_new_url_throws() {
		self::factory()->post->create( array( 'post_content' => self::CLASSIC ) );

		$this->expectException( \InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Enter a web address starting with http:// or https://.' );
		Editor::replace_url( $this->link_id( self::OLD ), 'javascript:alert(1)' );
	}

	public function test_an_unknown_link_throws() {
		$this->expectException( \InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Link not found.' );
		Editor::unlink( 999999 );
	}

	public function test_edit_url_changes_iframe_video_and_audio_source_with_a_revision() {
		$content = "<!-- wp:html -->\n<iframe src=\"https://example.com/old\" title=\"T\"></iframe>\n<!-- /wp:html -->\n\n<!-- wp:video -->\n<figure class=\"wp-block-video\"><video controls src=\"https://example.com/old\"></video></figure>\n<!-- /wp:video -->\n\n<audio controls><source src=\"https://example.com/old\" type=\"audio/mpeg\"></audio>";
		$post_id = self::factory()->post->create( array( 'post_content' => $content ) );

		$result = Editor::replace_url( $this->link_id( self::OLD ), self::NEW );

		$this->assertSame( array( $post_id ), $result['changed'] );
		$after = get_post_field( 'post_content', $post_id );
		$this->assertSame( str_replace( self::OLD, self::NEW, $content ), $after );
		$this->assertSame( serialize_blocks( parse_blocks( $after ) ), $after );
		$this->assertContains( $content, wp_list_pluck( wp_get_post_revisions( $post_id ), 'post_content' ) );
	}

	public function test_unlink_removes_whole_media_elements_and_keeps_the_text_around() {
		$content = 'Before <iframe src="https://example.com/old"></iframe> mid <video controls src="https://example.com/old"><source src="https://example.com/a.mp4" type="video/mp4"><source src="https://example.com/old.webm">Fallback</video> after <img src="https://example.com/keep">.';
		$post_id = self::factory()->post->create( array( 'post_content' => $content ) );

		$result = Editor::unlink( $this->link_id( self::OLD ) );

		$this->assertSame( array(), $result['skipped'] );
		$this->assertSame( array( $post_id ), $result['changed'] );
		$this->assertSame( 'Before  mid  after <img src="https://example.com/keep">.', get_post_field( 'post_content', $post_id ) );
		$this->assertContains( $content, wp_list_pluck( wp_get_post_revisions( $post_id ), 'post_content' ) );
	}

	public function test_unlink_removes_a_matching_source_alone() {
		$content = '<video controls src="https://example.com/keep"><source src="https://example.com/old">Text</video>';
		$post_id = self::factory()->post->create( array( 'post_content' => $content ) );

		Editor::unlink( $this->link_id( self::OLD ) );

		$this->assertSame( '<video controls src="https://example.com/keep">Text</video>', get_post_field( 'post_content', $post_id ) );
	}

	public function test_unlink_still_refuses_an_image() {
		$post_id = self::factory()->post->create( array( 'post_content' => '<img src="https://example.com/old">' ) );

		$result = Editor::unlink( $this->link_id( self::OLD ) );

		$this->assertSame( array(), $result['changed'] );
		$this->assertSame( "Images can't be unlinked; edit the URL instead.", $result['skipped'][ $post_id ] );
	}

	public function test_a_link_only_in_an_embed_block_is_not_changed_and_is_named() {
		$content = "<!-- wp:embed {\"url\":\"https://example.com/old\"} -->\n<figure class=\"wp-block-embed\"><div class=\"wp-block-embed__wrapper\">\nhttps://example.com/old\n</div></figure>\n<!-- /wp:embed -->";
		$post_id = self::factory()->post->create(
			array(
				'post_title'   => 'Embedder',
				'post_content' => $content,
			)
		);
		$id      = $this->link_id( self::OLD );

		foreach ( array( 'replace_url', 'unlink' ) as $method ) {
			$result = 'unlink' === $method ? Editor::unlink( $id ) : Editor::replace_url( $id, self::NEW );
			$this->assertSame( array(), $result['changed'] );
			$this->assertSame( array(), $result['skipped'] );
			$this->assertSame( array( 'Embedder, embed block (edit it in the editor)' ), $result['read_only'] );
		}
		$this->assertSame( $content, get_post_field( 'post_content', $post_id ) );
		$this->assertCount( 0, wp_get_post_revisions( $post_id ) );
	}

	public function test_a_menu_item_place_is_never_changed() {
		$menu_id = wp_create_nav_menu( 'Main' );
		$item    = wp_update_nav_menu_item(
			$menu_id,
			0,
			array(
				'menu-item-type'   => 'custom',
				'menu-item-title'  => 'Old',
				'menu-item-url'    => self::OLD,
				'menu-item-status' => 'publish',
			)
		);
		$post_id = self::factory()->post->create( array( 'post_content' => self::CLASSIC ) );

		$result = Editor::replace_url( $this->link_id( self::OLD ), self::NEW );

		$this->assertSame( array( $post_id ), $result['changed'] );
		$this->assertArrayNotHasKey( $item, $result['skipped'] );
		$this->assertSame( self::OLD, get_post_meta( $item, '_menu_item_url', true ) );
	}

	public function test_unlink_finds_an_iframe_closer_in_any_case_and_with_space_before_the_bracket() {
		$content = "<!-- wp:html -->\n<p>One <iframe src=\"https://example.com/old\">x</IFRAME> two <iframe src=\"https://example.com/old\"></iframe > three</p>\n<!-- /wp:html -->\n\n<!-- wp:paragraph -->\n<p>After</p>\n<!-- /wp:paragraph -->";
		$post_id = self::factory()->post->create( array( 'post_content' => $content ) );

		$result = Editor::unlink( $this->link_id( self::OLD ) );

		$this->assertSame( array( $post_id ), $result['changed'] );
		$after = get_post_field( 'post_content', $post_id );
		$this->assertSame( "<!-- wp:html -->\n<p>One  two  three</p>\n<!-- /wp:html -->\n\n<!-- wp:paragraph -->\n<p>After</p>\n<!-- /wp:paragraph -->", $after );
		$this->assert_one_revision_and_blocks_kept( $post_id, $content, $after );
	}

	/**
	 * A media element with no closer leaves the whole post as it was, even when an anchor before it matches.
	 *
	 * @dataProvider unclosed_media
	 *
	 * @param string $media The unclosed element and what follows it.
	 */
	public function test_unlink_leaves_a_post_with_an_unclosed_media_element_unchanged( string $media ) {
		$content = '<p>Read <a href="https://example.com/old">this</a>.</p>' . $media;
		$post_id = self::factory()->post->create( array( 'post_content' => $content ) );

		$result = Editor::unlink( $this->link_id( self::OLD ) );

		$this->assertSame( array(), $result['changed'] );
		$this->assertSame( array( $post_id ), array_keys( $result['skipped'] ) );
		$this->assertSame( 'A tag in this post has no closing tag, so it was not changed.', $result['skipped'][ $post_id ] );
		$this->assertSame( $content, get_post_field( 'post_content', $post_id ) );
		$this->assertCount( 0, wp_get_post_revisions( $post_id ) );
	}

	/**
	 * Unclosed media elements, each followed by content that must stay.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function unclosed_media(): array {
		return array(
			'iframe' => array( '<iframe src="https://example.com/old"><p>The rest of the post.</p>' ),
			'video'  => array( '<video src="https://example.com/old"><p>The rest of the post.</p>' ),
			'audio'  => array( '<audio src="https://example.com/old"></video><p>The rest of the post.</p>' ),
		);
	}

	public function test_unlink_matches_a_nested_video_to_its_own_closer() {
		$outer    = "<!-- wp:html -->\n<video src=\"https://example.com/old\"><video src=\"https://example.com/keep\">Inner</video>Outer</video> kept\n<!-- /wp:html -->";
		$inner    = "<!-- wp:html -->\n<video src=\"https://example.com/keep\"><video src=\"https://example.com/old\">Inner</video>Outer</video> kept\n<!-- /wp:html -->";
		$outer_id = self::factory()->post->create( array( 'post_content' => $outer ) );
		$inner_id = self::factory()->post->create( array( 'post_content' => $inner ) );

		$result = Editor::unlink( $this->link_id( self::OLD ) );

		$this->assertEqualsCanonicalizing( array( $outer_id, $inner_id ), $result['changed'] );
		$this->assertSame( "<!-- wp:html -->\n kept\n<!-- /wp:html -->", get_post_field( 'post_content', $outer_id ) );
		$this->assertSame( "<!-- wp:html -->\n<video src=\"https://example.com/keep\">Outer</video> kept\n<!-- /wp:html -->", get_post_field( 'post_content', $inner_id ) );
		$this->assert_one_revision_and_blocks_kept( $outer_id, $outer, get_post_field( 'post_content', $outer_id ) );
		$this->assert_one_revision_and_blocks_kept( $inner_id, $inner, get_post_field( 'post_content', $inner_id ) );
	}

	/**
	 * One revision keeps the content before the edit, and the new content round-trips through the block parser.
	 *
	 * @param int    $post_id The post.
	 * @param string $before  Its content before the edit.
	 * @param string $after   Its content now.
	 */
	private function assert_one_revision_and_blocks_kept( int $post_id, string $before, string $after ): void {
		$this->assertSame( serialize_blocks( parse_blocks( $after ) ), $after );
		$kept = array_filter( wp_list_pluck( wp_get_post_revisions( $post_id ), 'post_content' ), fn( $content ) => $content === $before );
		$this->assertCount( 1, $kept );
	}

	/**
	 * The stored id of a URL that a post already holds.
	 *
	 * @param string $url A normalised URL.
	 */
	private function link_id( string $url ): int {
		$id = $this->stored_id( $url );
		$this->assertGreaterThan( 0, $id, "No link stored for {$url}." );
		return $id;
	}

	/**
	 * The id stored for a URL, or 0.
	 *
	 * @param string $url A normalised URL.
	 */
	private function stored_id( string $url ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE url_hash = %s', $wpdb->prefix . 'perflinks_links', sha1( $url ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test inspection of our own table.
	}

	/**
	 * The posts that have a place for a URL, by id.
	 *
	 * @param string $url A normalised URL.
	 * @return int[]
	 */
	private function place_post_ids( string $url ): array {
		$id     = $this->stored_id( $url );
		$places = ( new Links() )->places_for( array( $id ) )[ $id ] ?? array();
		$ids    = array_map( 'intval', array_unique( array_column( $places, 'object_id' ) ) );
		sort( $ids );
		return array_values( $ids );
	}

	/**
	 * The names of a content's blocks, non-empty ones only.
	 *
	 * @param string $content Post content.
	 * @return string[]
	 */
	private function block_names( string $content ): array {
		return array_values( array_filter( wp_list_pluck( parse_blocks( $content ), 'blockName' ) ) );
	}
}
