<?php
/**
 * Covers InternalResolver: an internal URL's target is looked up in PHP, never over HTTP (SPEC §6 F3,
 * Must never 1 and 5, §9).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Tests;

use Performant\BrokenLinkChecker\InternalResolver;
use WP_UnitTestCase;

/**
 * Each case runs with plain and with pretty permalinks.
 */
class InternalResolverTest extends WP_UnitTestCase {

	/**
	 * URLs that reached pre_http_request: there must be none.
	 *
	 * @var list<string>
	 */
	private $requests = array();

	/**
	 * Files the test put in the uploads folder.
	 *
	 * @var list<string>
	 */
	private $files = array();

	public function set_up() {
		parent::set_up();
		$this->requests = array();
		add_filter( 'pre_http_request', array( $this, 'record_request' ), 10, 3 );
		register_post_type(
			'perflinks_book',
			array(
				'public'  => true,
				'rewrite' => array( 'slug' => 'book' ),
			)
		);
	}

	public function tear_down() {
		$this->assertSame( array(), $this->requests, 'InternalResolver must not make an HTTP request.' );
		foreach ( $this->files as $file ) {
			if ( file_exists( $file ) ) {
				unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test clean-up.
			}
		}
		unregister_post_type( 'perflinks_book' );
		parent::tear_down();
	}

	/**
	 * Records a request and stops it.
	 *
	 * @param false|array<string, mixed> $response Short-circuit value.
	 * @param array<string, mixed>       $args     Request arguments.
	 * @param string                     $url      The URL.
	 * @return \WP_Error
	 */
	public function record_request( $response, $args, $url ) {
		$this->requests[] = $url;
		return new \WP_Error( 'blocked', 'No requests in tests.' );
	}

	/**
	 * Plain and pretty permalinks.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function permalinks(): array {
		return array(
			'plain'  => array( '' ),
			'pretty' => array( '/%postname%/' ),
		);
	}

	/**
	 * Resolves a URL and checks the outcome and code, and that a reason is given.
	 *
	 * @param string $outcome Expected outcome.
	 * @param int    $code    Expected code.
	 * @param string $url     The URL.
	 * @return array<string, mixed>
	 */
	private function assertResolves( string $outcome, int $code, string $url ): array {
		$resolved = InternalResolver::resolve( $url );
		$this->assertSame( $outcome, $resolved['outcome'], $url . ': ' . $resolved['reason'] );
		$this->assertSame( $code, $resolved['code'], $url );
		$this->assertNotSame( '', $resolved['reason'] );
		return $resolved;
	}

	/**
	 * A post with the given fields.
	 *
	 * @param array<string, mixed> $args Post fields.
	 */
	private function post( array $args = array() ): int {
		return self::factory()->post->create( $args + array( 'post_status' => 'publish' ) );
	}

	/**
	 * Runs with plain and pretty permalinks.
	 *
	 * @param string $structure The permalink structure.
	 *
	 * @dataProvider permalinks
	 */
	public function test_home_url_is_ok( string $structure ) {
		$this->set_permalink_structure( $structure );
		$this->assertResolves( 'ok', 200, home_url( '/' ) );
		$this->assertResolves( 'ok', 200, home_url() );
	}

	/**
	 * Runs with plain and pretty permalinks.
	 *
	 * @param string $structure The permalink structure.
	 *
	 * @dataProvider permalinks
	 */
	public function test_published_post_page_and_custom_type_are_ok( string $structure ) {
		$this->set_permalink_structure( $structure );
		$post = $this->post( array( 'post_name' => 'hello-there' ) );
		$page = $this->post(
			array(
				'post_type' => 'page',
				'post_name' => 'about-us',
			)
		);
		$book = $this->post(
			array(
				'post_type' => 'perflinks_book',
				'post_name' => 'a-novel',
			)
		);
		foreach ( array( $post, $page, $book ) as $id ) {
			$resolved = $this->assertResolves( 'ok', 200, (string) get_permalink( $id ) );
			$this->assertFalse( $resolved['permanent'] );
		}
	}

	/**
	 * Runs with plain and pretty permalinks.
	 *
	 * @param string $structure The permalink structure.
	 *
	 * @dataProvider permalinks
	 */
	public function test_trashed_post_and_page_are_not_found( string $structure ) {
		$this->set_permalink_structure( $structure );
		foreach ( array( 'post', 'page' ) as $type ) {
			$id  = $this->post(
				array(
					'post_type' => $type,
					'post_name' => 'gone-' . $type,
				)
			);
			$url = (string) get_permalink( $id );
			wp_trash_post( $id );
			$resolved = $this->assertResolves( 'not_found', 404, $url );
			$this->assertSame( 'The page is in the trash.', $resolved['reason'] );
		}
	}

	/**
	 * Runs with plain and pretty permalinks.
	 *
	 * @param string $structure The permalink structure.
	 *
	 * @dataProvider permalinks
	 */
	public function test_draft_is_not_found( string $structure ) {
		$this->set_permalink_structure( $structure );
		$id  = $this->post( array( 'post_name' => 'not-yet' ) );
		$url = (string) get_permalink( $id );
		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'draft',
			)
		);
		$resolved = $this->assertResolves( 'not_found', 404, $url );
		$this->assertSame( 'The page is not published.', $resolved['reason'] );
	}

	/**
	 * Runs with plain and pretty permalinks.
	 *
	 * @param string $structure The permalink structure.
	 *
	 * @dataProvider permalinks
	 */
	public function test_deleted_post_is_not_found( string $structure ) {
		$this->set_permalink_structure( $structure );
		$id  = $this->post( array( 'post_name' => 'deleted-for-good' ) );
		$url = (string) get_permalink( $id );
		wp_delete_post( $id, true );
		$this->assertResolves( 'not_found', 404, $url );
	}

	public function test_renamed_slug_redirects_to_the_new_permalink() {
		$this->set_permalink_structure( '/%postname%/' );
		$id  = $this->post( array( 'post_name' => 'old-name' ) );
		$old = (string) get_permalink( $id );
		wp_update_post(
			array(
				'ID'        => $id,
				'post_name' => 'new-name',
			)
		);
		$resolved = $this->assertResolves( 'redirect', 301, $old );
		$this->assertTrue( $resolved['permanent'] );
		$this->assertSame( get_permalink( $id ), $resolved['final_url'] );
		$this->assertResolves( 'ok', 200, (string) get_permalink( $id ) );
	}

	/**
	 * Runs with plain and pretty permalinks.
	 *
	 * @param string $structure The permalink structure.
	 *
	 * @dataProvider permalinks
	 */
	public function test_uploads_file_is_ok_when_on_disk_and_not_found_when_missing( string $structure ) {
		$this->set_permalink_structure( $structure );
		$uploads = wp_upload_dir();
		$name    = 'perflinks-test-' . wp_generate_password( 8, false ) . '.pdf';
		$path    = $uploads['path'] . '/' . $name;
		file_put_contents( $path, 'pdf' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		$this->files[] = $path;

		$this->assertResolves( 'ok', 200, $uploads['url'] . '/' . $name );
		$resolved = $this->assertResolves( 'not_found', 404, $uploads['url'] . '/missing-' . $name );
		$this->assertSame( 'The file is not in your uploads folder.', $resolved['reason'] );
	}

	/**
	 * Runs with plain and pretty permalinks.
	 *
	 * @param string $structure The permalink structure.
	 *
	 * @dataProvider permalinks
	 */
	public function test_category_and_tag_archives_are_ok( string $structure ) {
		$this->set_permalink_structure( $structure );
		$category = self::factory()->category->create( array( 'slug' => 'news' ) );
		$tag      = self::factory()->tag->create( array( 'slug' => 'kittens' ) );
		$this->assertResolves( 'ok', 200, (string) get_term_link( $category, 'category' ) );
		$this->assertResolves( 'ok', 200, (string) get_term_link( $tag, 'post_tag' ) );
	}

	/**
	 * Runs with plain and pretty permalinks.
	 *
	 * @param string $structure The permalink structure.
	 *
	 * @dataProvider permalinks
	 */
	public function test_missing_term_is_not_found( string $structure ) {
		$this->set_permalink_structure( $structure );
		$category = self::factory()->category->create( array( 'slug' => 'old-news' ) );
		$tag      = self::factory()->tag->create( array( 'slug' => 'old-tag' ) );
		$urls     = array( (string) get_term_link( $category, 'category' ), (string) get_term_link( $tag, 'post_tag' ) );
		wp_delete_term( $category, 'category' );
		wp_delete_term( $tag, 'post_tag' );
		foreach ( $urls as $url ) {
			$this->assertResolves( 'not_found', 404, $url );
		}
	}

	/**
	 * Runs with plain and pretty permalinks.
	 *
	 * @param string $structure The permalink structure.
	 *
	 * @dataProvider permalinks
	 */
	public function test_admin_and_other_routes_are_unverified( string $structure ) {
		$this->set_permalink_structure( $structure );
		$this->assertResolves( 'unverified', 0, admin_url() );
		$this->assertResolves( 'unverified', 0, admin_url( 'edit.php' ) );
		$this->assertResolves( 'unverified', 0, site_url( 'wp-login.php' ) );
		$resolved = $this->assertResolves( 'unverified', 0, (string) get_feed_link() );
		$this->assertNull( $resolved['final_url'] );
	}

	public function test_a_path_outside_uploads_is_never_read() {
		$uploads = wp_upload_dir();
		$this->assertResolves( 'unverified', 0, $uploads['baseurl'] . '/../../wp-config.php' );
	}
}
