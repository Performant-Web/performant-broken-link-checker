<?php
/**
 * The row and bulk actions of the results screen (SPEC §6 F5).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Tests;

use Performant\BrokenLinkChecker\Admin\LinkActionPages;
use Performant\BrokenLinkChecker\Admin\LinkActions;
use Performant\BrokenLinkChecker\Admin\LinksScreen;
use Performant\BrokenLinkChecker\Admin\LinksTable;
use Performant\BrokenLinkChecker\IgnoreList;
use Performant\BrokenLinkChecker\Links;
use Performant\BrokenLinkChecker\Rechecks;
use RuntimeException;
use WP_UnitTestCase;
use WPDieException;

/**
 * Covers Admin\LinkActions and Admin\LinkActionPages.
 */
class LinkActionsTest extends WP_UnitTestCase {

	private const OLD = 'https://example.com/old';

	/**
	 * HTTP requests made during a test.
	 *
	 * @var string[]
	 */
	private array $requests = array();

	public function set_up() {
		parent::set_up();
		perflinks_install_real_tables( $this );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );
		set_current_screen( 'tools_page_performant-broken-link-checker' );
		add_filter( 'wp_redirect', array( $this, 'stop_redirect' ) );
		add_filter( 'pre_http_request', array( $this, 'record_request' ), 10, 3 );
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
	}

	public function tear_down() {
		$_GET               = array();
		$_POST              = array();
		$_REQUEST           = array();
		LinkActions::$error = '';
		remove_filter( 'wp_redirect', array( $this, 'stop_redirect' ) );
		remove_filter( 'pre_http_request', array( $this, 'record_request' ) );
		wp_clear_scheduled_hook( Rechecks::EVENT );
		delete_option( IgnoreList::OPTION );
		parent::tear_down();
		perflinks_drop_tables();
	}

	public function test_edit_url_changes_the_post_and_redirects_back_with_the_count() {
		$post_id = $this->post_with( self::OLD );
		$id      = $this->id( self::OLD );

		$location = $this->call(
			array(
				'action'            => 'edit',
				'link'              => (string) $id,
				'status'            => 'failing',
				's'                 => 'old',
				'paged'             => '2',
				'perflinks_confirm' => '1',
				'new_url'           => 'https://example.com/new',
				'_wpnonce'          => wp_create_nonce( 'perflinks_link_' . $id ),
			)
		);

		$this->assertStringContainsString( 'status=failing', $location );
		$this->assertStringContainsString( 's=old', $location );
		$this->assertStringContainsString( 'paged=2', $location );
		$this->assertStringContainsString( 'href="https://example.com/new"', get_post_field( 'post_content', $post_id ) );
		$this->assertNotEmpty( wp_get_post_revisions( $post_id ) );
		$this->assertStringContainsString( 'Updated 1 post. Each has a revision you can restore.', $this->notice() );
	}

	public function test_a_bad_new_url_returns_to_the_edit_page_with_the_message_and_what_was_typed() {
		$post_id = $this->post_with( self::OLD );
		$id      = $this->id( self::OLD );
		$before  = get_post_field( 'post_content', $post_id );

		$result = $this->call(
			array(
				'action'            => 'edit',
				'link'              => (string) $id,
				'perflinks_confirm' => '1',
				'new_url'           => 'javascript:alert(1)',
				'_wpnonce'          => wp_create_nonce( 'perflinks_link_' . $id ),
			)
		);

		$this->assertSame( '', $result, 'No redirect: the edit page is drawn again.' );
		ob_start();
		LinkActionPages::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Enter a web address starting with http:// or https://.', $html );
		$this->assertStringContainsString( 'value="javascript:alert(1)"', $html );
		$this->assertSame( $before, get_post_field( 'post_content', $post_id ) );
	}

	public function test_the_edit_and_unlink_pages_name_the_posts_and_change_nothing() {
		$post_id = $this->post_with( self::OLD, 'Has the old link' );
		$id      = $this->id( self::OLD );
		$before  = get_post_field( 'post_content', $post_id );

		foreach ( array( 'edit', 'unlink' ) as $action ) {
			$this->assertSame( '', $this->call( array( 'action' => $action, 'link' => (string) $id ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			ob_start();
			LinkActionPages::render();
			$html = (string) ob_get_clean();
			$this->assertStringContainsString( 'Has the old link', $html );
			$this->assertStringContainsString( 'name="perflinks_confirm"', $html );
		}
		$this->assertSame( $before, get_post_field( 'post_content', $post_id ) );
	}

	public function test_bulk_unlink_removes_the_anchors_in_every_post_once_confirmed() {
		$one = $this->post_with( self::OLD );
		$two = $this->post_with( 'https://example.com/other' );
		$ids = array( (string) $this->id( self::OLD ), (string) $this->id( 'https://example.com/other' ) );

		$this->call(
			array(
				'action'                => 'unlink',
				'link'                  => $ids,
				'perflinks_confirm'     => '1',
				LinkActions::BULK_FIELD => wp_create_nonce( LinkActions::BULK_NONCE ),
			)
		);

		$this->assertStringNotContainsString( '<a ', get_post_field( 'post_content', $one ) );
		$this->assertStringNotContainsString( '<a ', get_post_field( 'post_content', $two ) );
		$this->assertStringContainsString( 'Updated 2 posts.', $this->notice() );
	}

	public function test_recheck_sets_next_check_and_schedules_the_event_with_no_request() {
		$links = new Links();
		$a     = $this->stored( 'https://example.com/a', 'broken' );
		$b     = $this->stored( 'https://example.com/b', 'broken' );

		$this->call(
			array(
				'action2'               => 'recheck',
				'action'                => '-1',
				'link'                  => array( (string) $a, (string) $b ),
				LinkActions::BULK_FIELD => wp_create_nonce( LinkActions::BULK_NONCE ),
			)
		);

		$this->assertNotEmpty( $links->get( $a )['next_check'] );
		$this->assertNotEmpty( $links->get( $b )['next_check'] );
		$this->assertNotFalse( wp_next_scheduled( Rechecks::EVENT ) );
		$this->assertLessThanOrEqual( time(), wp_next_scheduled( Rechecks::EVENT ) );
		$this->assertSame( array(), $this->requests );
		$this->assertStringContainsString( 'Recheck queued for 2 links. Results appear in a minute or two.', $this->notice() );
	}

	public function test_not_broken_adds_the_url_to_the_ignore_list() {
		$id = $this->stored( self::OLD, 'broken' );

		$this->call( array( 'action' => 'not_broken', 'link' => (string) $id, '_wpnonce' => wp_create_nonce( 'perflinks_link_' . $id ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound

		$this->assertSame( array( self::OLD ), IgnoreList::all()['urls'] );
		$this->assertSame( 1, (int) ( new Links() )->get( $id )['ignored'] );
	}

	public function test_bulk_not_broken_adds_every_url_to_the_ignore_list() {
		$a = $this->stored( 'https://example.com/a', 'broken' );
		$b = $this->stored( 'https://example.com/b', 'broken' );

		$this->call(
			array(
				'action'                => 'not_broken',
				'link'                  => array( (string) $a, (string) $b ),
				LinkActions::BULK_FIELD => wp_create_nonce( LinkActions::BULK_NONCE ),
			)
		);

		$urls = IgnoreList::all()['urls'];
		sort( $urls );
		$this->assertSame( array( 'https://example.com/a', 'https://example.com/b' ), $urls );
	}

	public function test_a_menu_row_has_the_menus_action_and_other_rows_do_not() {
		$row = array( 'id' => 1, 'status' => 'broken', 'final_url' => '' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertArrayNotHasKey( 'menus', LinkActions::row_actions( $row, array( array( 'object_type' => 'post' ) ) ) );
		$actions = LinkActions::row_actions( $row, array( array( 'object_type' => 'menu_item' ) ) );
		$this->assertStringContainsString( 'href="' . esc_url( admin_url( 'nav-menus.php' ) ) . '"', $actions['menus'] );
	}

	public function test_update_to_final_replaces_the_url_and_shows_only_on_redirected_rows() {
		$post_id = $this->post_with( self::OLD );
		$id      = $this->id( self::OLD );
		$row     = array( 'id' => $id, 'status' => 'broken', 'final_url' => '' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertArrayNotHasKey( 'update_final', LinkActions::row_actions( $row, array() ) );
		$row = array( 'id' => $id, 'status' => 'redirected', 'final_url' => 'https://example.com/final' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertStringContainsString( 'Update links to https://example.com/final', LinkActions::row_actions( $row, array() )['update_final'] );

		( new Links() )->update_check( $id, array( 'status' => 'redirected', 'final_url' => 'https://example.com/final' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->call( array( 'action' => 'update_final', 'link' => (string) $id, '_wpnonce' => wp_create_nonce( 'perflinks_link_' . $id ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound

		$this->assertStringContainsString( 'href="https://example.com/final"', get_post_field( 'post_content', $post_id ) );
	}

	public function test_the_table_has_the_row_and_bulk_actions() {
		$this->stored( self::OLD, 'broken' );
		$_GET  = array( 'status' => 'broken' );
		$table = new LinksTable( new Links() );
		$table->prepare_items();
		ob_start();
		$table->display();
		$html = (string) ob_get_clean();

		foreach ( array( 'Edit URL', 'Unlink', 'Recheck', 'Not broken' ) as $label ) {
			$this->assertStringContainsString( '>' . $label . '</a>', $html );
		}
		$this->assertStringNotContainsString( 'Update links to', $html );
		$this->assertStringContainsString( '<option value="recheck">Recheck</option>', $html );
		$this->assertStringContainsString( 'name="link[]"', $html );
		$this->assertStringContainsString( 'name="' . LinkActions::BULK_FIELD . '"', $html );
	}

	public function test_a_bad_nonce_or_an_editor_gets_403_and_nothing_changes() {
		$post_id = $this->post_with( self::OLD );
		$id      = $this->id( self::OLD );
		$before  = get_post_field( 'post_content', $post_id );
		$unlink  = array(
			'action'            => 'unlink',
			'link'              => (string) $id,
			'perflinks_confirm' => '1',
			'_wpnonce'          => 'bad',
		);

		$this->assertSame( 403, $this->call( $unlink ) );
		$this->assertSame( 403, $this->call( array( 'action' => 'recheck', 'link' => array( (string) $id ), LinkActions::BULK_FIELD => 'bad' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( 403, $this->call( array( 'action' => 'unlink', 'link' => array( (string) $id ) ) ), 'Bulk Unlink shows its page only with the nonce.' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$unlink['_wpnonce'] = wp_create_nonce( 'perflinks_link_' . $id );
		$this->assertSame( 403, $this->call( $unlink ) );
		$this->assertSame( 403, $this->call( array( 'action' => 'not_broken', 'link' => (string) $id, '_wpnonce' => wp_create_nonce( 'perflinks_link_' . $id ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound

		$this->assertSame( $before, get_post_field( 'post_content', $post_id ) );
		$this->assertSame( 0, IgnoreList::count() );
		$this->assertSame( 0, (int) ( new Links() )->get( $id )['ignored'] );
	}

	/**
	 * A row-only action (Edit URL, Update to final) must not run on a bulk-shaped request, even with a good bulk nonce.
	 */
	public function test_a_row_action_on_a_bulk_shaped_request_gets_403_and_changes_nothing() {
		$one        = $this->post_with( self::OLD );
		$two        = $this->post_with( 'https://example.com/other' );
		$ids        = array( (string) $this->id( self::OLD ), (string) $this->id( 'https://example.com/other' ) );
		$before_one = get_post_field( 'post_content', $one );
		$before_two = get_post_field( 'post_content', $two );
		$bulk       = wp_create_nonce( LinkActions::BULK_NONCE );

		$this->assertSame(
			403,
			$this->call(
				array(
					'action'                => 'edit',
					'link'                  => $ids,
					'new_url'               => 'https://example.com/new',
					'perflinks_confirm'     => '1',
					LinkActions::BULK_FIELD => $bulk,
				)
			)
		);
		$this->assertSame(
			403,
			$this->call(
				array(
					'action'                => 'update_final',
					'link'                  => array( $ids[0] ),
					LinkActions::BULK_FIELD => $bulk,
				)
			)
		);

		$this->assertSame( $before_one, get_post_field( 'post_content', $one ) );
		$this->assertSame( $before_two, get_post_field( 'post_content', $two ) );
	}

	/**
	 * Throw the redirect's address instead of sending it, so the handler stops before exit.
	 *
	 * @param string $location The address.
	 * @throws RuntimeException Always.
	 */
	public function stop_redirect( $location ) {
		throw new RuntimeException( esc_url_raw( (string) $location ) );
	}

	/**
	 * Record an HTTP request and answer it without the network.
	 *
	 * @param false|array<string, mixed> $pre  The short-circuit.
	 * @param array<string, mixed>       $args The request's arguments.
	 * @param string                     $url  The URL.
	 * @return array<string, mixed>
	 */
	public function record_request( $pre, $args, $url ) {
		$this->requests[] = (string) $url;
		return array(
			'headers'  => array(),
			'body'     => '',
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
		);
	}

	/**
	 * Call LinkActions::handle() with this request (POST when it confirms).
	 *
	 * @param array<string, string|string[]> $request The arguments.
	 * @return string|int The redirect's address, the wp_die() code, or empty when it returned.
	 */
	private function call( array $request ) {
		$_REQUEST = $request;
		$_POST    = isset( $request['perflinks_confirm'] ) ? $request : array();
		$_GET     = isset( $request['perflinks_confirm'] ) ? array() : $request;
		try {
			LinkActions::handle();
		} catch ( RuntimeException $e ) {
			return $e->getMessage();
		} catch ( WPDieException $e ) {
			return (int) $e->getCode();
		}
		return '';
	}

	/**
	 * The notice left for the next page.
	 */
	private function notice(): string {
		ob_start();
		LinkActionPages::render_notice();
		return (string) ob_get_clean();
	}

	/**
	 * A published post with one link; its places are stored on save.
	 *
	 * @param string $url   The link.
	 * @param string $title The title.
	 * @return int The post's id.
	 */
	private function post_with( string $url, string $title = 'A post' ): int {
		return self::factory()->post->create(
			array(
				'post_title'   => $title,
				'post_content' => '<!-- wp:paragraph --><p>See <a href="' . $url . '">the page</a>.</p><!-- /wp:paragraph -->',
			)
		);
	}

	/**
	 * A link stored with a status and no place.
	 *
	 * @param string $url    The URL.
	 * @param string $status The status.
	 */
	private function stored( string $url, string $status ): int {
		$links = new Links();
		$id    = $links->upsert_many( array( $url ) )[ $url ];
		$links->update_check( $id, array( 'status' => $status ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		return $id;
	}

	/**
	 * The id stored for a URL.
	 *
	 * @param string $url A normalised URL.
	 */
	private function id( string $url ): int {
		$found = ( new Links() )->find_by_urls( array( $url ) );
		$this->assertNotEmpty( $found, "No link stored for {$url}." );
		return (int) $found[0]['id'];
	}

	public function test_edit_and_unlink_on_a_comment_only_link_are_refused_and_write_nothing() {
		$post_id    = self::factory()->post->create( array( 'post_title' => 'Host' ) );
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => $post_id ) );
		$id         = $this->comment_link( $comment_id );
		$content    = get_post_field( 'post_content', $post_id );

		foreach ( array( 'edit', 'unlink' ) as $action ) {
			$this->call(
				array(
					'action'            => $action,
					'link'              => (string) $id,
					'perflinks_confirm' => '1',
					'new_url'           => 'https://example.com/new',
					'_wpnonce'          => wp_create_nonce( 'perflinks_link_' . $id ),
				)
			);
			$notice = $this->notice();
			$this->assertStringContainsString( "This link is only in places this plugin doesn't edit; edit it there.", html_entity_decode( $notice, ENT_QUOTES ) );
			$this->assertStringContainsString( 'notice-error', $notice );
			$this->assertStringContainsString( 'Not changed: Comment on Host (edit it there)', $notice );
		}
		$this->assertSame( $content, get_post_field( 'post_content', $post_id ) );
		$this->assertCount( 0, wp_get_post_revisions( $post_id ) );
	}

	public function test_bulk_unlink_changes_only_the_editable_row_and_lists_the_refused_one() {
		$post_id    = $this->post_with( self::OLD );
		$host       = self::factory()->post->create( array( 'post_title' => 'Host' ) );
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => $host ) );
		$comment    = $this->comment_link( $comment_id );

		$this->call(
			array(
				'action'                => 'unlink',
				'link'                  => array( (string) $this->id( self::OLD ), (string) $comment ),
				'perflinks_confirm'     => '1',
				LinkActions::BULK_FIELD => wp_create_nonce( LinkActions::BULK_NONCE ),
			)
		);

		$this->assertStringNotContainsString( '<a ', get_post_field( 'post_content', $post_id ) );
		$notice = $this->notice();
		$this->assertStringContainsString( 'Updated 1 post.', $notice );
		$this->assertStringContainsString( 'Not changed: Comment on Host (edit it there)', $notice );
	}

	public function test_unlink_on_a_post_and_comment_link_changes_the_post_and_names_the_comment() {
		$post_id    = $this->post_with( self::OLD, 'Has link' );
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => $post_id ) );
		( new Links() )->replace_object(
			'comment',
			$comment_id,
			array(
				array(
					'url'   => self::OLD,
					'field' => 'comment_content',
				),
			)
		);
		$id = $this->id( self::OLD );

		$this->call(
			array(
				'action'            => 'unlink',
				'link'              => (string) $id,
				'perflinks_confirm' => '1',
				'_wpnonce'          => wp_create_nonce( 'perflinks_link_' . $id ),
			)
		);

		$this->assertStringNotContainsString( '<a ', get_post_field( 'post_content', $post_id ) );
		$this->assertStringContainsString( 'Not changed: Comment on Has link (edit it there)', $this->notice() );
	}

	public function test_the_unlink_page_warns_about_media_and_lists_read_only_places() {
		$post_id    = self::factory()->post->create(
			array(
				'post_title'   => 'Player',
				'post_content' => '<video src="https://example.com/old"></video>',
			)
		);
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => $post_id ) );
		( new Links() )->replace_object(
			'comment',
			$comment_id,
			array(
				array(
					'url'   => self::OLD,
					'field' => 'comment_content',
				),
			)
		);
		$this->call(
			array(
				'action' => 'unlink',
				'link'   => (string) $this->id( self::OLD ),
			)
		);
		ob_start();
		LinkActionPages::render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'because it has no text to keep', $html );
		$this->assertStringContainsString( 'Comment on Player (edit it there)', $html );
	}

	/**
	 * A link whose only place is a comment (the row is inserted directly).
	 *
	 * @param int $comment_id The comment.
	 */
	private function comment_link( int $comment_id ): int {
		( new Links() )->replace_object(
			'comment',
			$comment_id,
			array(
				array(
					'url'   => self::OLD,
					'field' => 'comment_content',
				),
			)
		);
		return $this->id( self::OLD );
	}

	public function test_a_row_with_only_read_only_places_offers_only_recheck_and_not_broken() {
		$row     = array( 'id' => 1, 'status' => 'redirected', 'final_url' => 'https://example.com/final' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$comment = array( 'object_type' => 'comment', 'field' => 'comment_content' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$post    = array( 'object_type' => 'post', 'field' => 'post_content' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound

		$this->assertSame( array( 'recheck', 'not_broken' ), array_keys( LinkActions::row_actions( $row, array( $comment ) ) ) );
		$this->assertSame( array( 'edit', 'unlink', 'update_final', 'recheck', 'not_broken' ), array_keys( LinkActions::row_actions( $row, array( $comment, $post ) ) ) );
	}
}
