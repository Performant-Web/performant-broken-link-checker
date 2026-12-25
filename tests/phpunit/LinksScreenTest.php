<?php
/**
 * The results screen: menu, tabs, order, search, filter, empty states and its query budget.
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Tests;

use Performant\BrokenLinkChecker\Admin\LinksScreen;
use Performant\BrokenLinkChecker\Admin\LinksTable;
use Performant\BrokenLinkChecker\IgnoreList;
use Performant\BrokenLinkChecker\Lifecycle;
use Performant\BrokenLinkChecker\Links;
use Performant\BrokenLinkChecker\Scanner;
use RuntimeException;
use WP_UnitTestCase;
use WPDieException;

/**
 * Covers Admin\LinksScreen and Admin\LinksTable.
 */
class LinksScreenTest extends WP_UnitTestCase {

	/**
	 * The data access.
	 *
	 * @var Links
	 */
	private Links $links;

	public function set_up() {
		parent::set_up();
		Lifecycle::install();
		$this->links = new Links();
		set_current_screen( 'tools_page_performant-broken-link-checker' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET = array();
	}

	public function tear_down() {
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		remove_filter( 'wp_redirect', array( $this, 'stop_redirect' ) );
		delete_option( IgnoreList::OPTION );
		perflinks_drop_tables();
		parent::tear_down();
	}

	public function test_an_administrator_gets_the_tools_entry_and_an_editor_none() {
		global $submenu;
		$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Reset the menu between users.
		LinksScreen::add_menu();
		$this->assertContains( LinksScreen::SLUG, array_column( $submenu['tools.php'] ?? array(), 2 ) );

		$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		LinksScreen::add_menu();
		$this->assertNotContains( LinksScreen::SLUG, array_column( $submenu['tools.php'] ?? array(), 2 ) );

		try {
			ob_start();
			LinksScreen::render();
			$this->fail( 'An editor loaded the screen.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 403, $e->getCode() );
		} finally {
			ob_end_clean();
		}
	}

	public function test_the_ignore_handlers_add_and_remove_for_an_administrator() {
		$id = $this->link( 'https://example.com/x', 'broken' );

		$this->assertStringContainsString( 'perflinks_ignore=added', $this->post_ignore( 'handle_ignore_add', 'host', 'https://www.example.com/page' ) );
		$this->assertSame( array( 'www.example.com' ), IgnoreList::all()['hosts'] );
		$this->assertStringContainsString( 'perflinks_ignore=added', $this->post_ignore( 'handle_ignore_add', 'url', 'https://example.com/x' ) );
		$this->assertSame( 1, (int) $this->links->get( $id )['ignored'] );
		$this->assertStringContainsString( 'perflinks_ignore=invalid', $this->post_ignore( 'handle_ignore_add', 'host', 'javascript:alert(1)' ) );

		$this->assertStringContainsString( 'perflinks_ignore=removed', $this->post_ignore( 'handle_ignore_remove', 'url', 'https://example.com/x' ) );
		$this->assertSame( array(), IgnoreList::all()['urls'] );
		$this->assertSame( 0, (int) $this->links->get( $id )['ignored'] );
	}

	public function test_the_ignore_handlers_give_403_for_an_editor_or_a_bad_nonce() {
		$this->assertSame( 403, $this->post_ignore( 'handle_ignore_add', 'host', 'example.com', 'bad-nonce' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->post_ignore( 'handle_ignore_add', 'host', 'example.com' ) );
		$this->assertSame( 403, $this->post_ignore( 'handle_ignore_remove', 'host', 'example.com' ) );
		$this->assertSame( 0, IgnoreList::count() );
	}

	public function test_the_ignored_tab_lists_the_entries_and_its_empty_state() {
		$html = $this->render( array( 'status' => 'ignored' ) );
		$this->assertStringContainsString( 'Ignored <span class="count">(0)</span>', $html );
		$this->assertStringContainsString( 'Nothing is ignored. Links you mark as Not broken appear here.', $html );

		IgnoreList::add_host( 'example.org' );
		IgnoreList::add_url( 'https://example.com/old' );
		$html = $this->render( array( 'status' => 'ignored' ) );

		$this->assertStringContainsString( 'Ignored <span class="count">(2)</span>', $html );
		$this->assertStringContainsString( '<code>example.org</code>', $html );
		$this->assertStringContainsString( '<code>https://example.com/old</code>', $html );
		$this->assertStringContainsString( 'value="perflinks_ignore_remove"', $html );
		$this->assertStringContainsString( 'value="perflinks_ignore_add"', $html );
		$this->assertStringNotContainsString( 'Search links', $html );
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
	 * Call an ignore-list handler as a POST.
	 *
	 * @param string      $handler handle_ignore_add or handle_ignore_remove.
	 * @param string      $kind    url or host.
	 * @param string      $value   The entry.
	 * @param string|null $nonce   The nonce; a good one by default.
	 * @return string|int The redirect's address, or the wp_die() code.
	 */
	private function post_ignore( string $handler, string $kind, string $value, ?string $nonce = null ) {
		add_filter( 'wp_redirect', array( $this, 'stop_redirect' ) );
		$_POST    = array(
			'_wpnonce' => $nonce ?? wp_create_nonce( LinksScreen::IGNORE_NONCE ),
			'kind'     => $kind,
			'value'    => $value,
		);
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test setup: the handler checks the nonce.
		try {
			LinksScreen::$handler();
		} catch ( RuntimeException $e ) {
			return $e->getMessage();
		} catch ( WPDieException $e ) {
			return (int) $e->getCode();
		}
		$this->fail( 'The handler neither redirected nor died.' );
	}

	public function test_tab_counts_match_the_rows_and_ignored_rows_are_in_no_tab() {
		$this->link( 'https://example.com/b1', 'broken' );
		$this->link( 'https://example.com/b2', 'broken' );
		$this->link( 'https://example.com/f1', 'failed_once' );
		$this->link( 'https://example.com/f2', 'failed_twice' );
		$this->link( 'https://example.com/ok', 'ok' );
		$this->link( 'https://example.com/new', 'unchecked' );
		$this->link( 'https://example.com/ignored', 'broken', array( 'ignored' => 1 ) );

		$html = $this->render();

		$this->assertStringContainsString( 'Broken <span class="count">(2)</span>', $html );
		$this->assertStringContainsString( 'Failing <span class="count">(2)</span>', $html );
		$this->assertStringContainsString( 'OK <span class="count">(1)</span>', $html );
		$this->assertStringContainsString( 'All <span class="count">(6)</span>', $html );
		$this->assertStringNotContainsString( 'example.com/ignored', $this->render( array( 'status' => 'all' ) ) );
		$this->assertSame( 2, $this->page( array( 'status' => 'failing' ) )['total'] );
	}

	public function test_the_broken_tab_is_newest_failure_first() {
		$old    = $this->link( 'https://example.com/old', 'broken', array( 'first_failed' => '2026-01-01 00:00:00' ) );
		$new    = $this->link( 'https://example.com/new', 'broken', array( 'first_failed' => '2026-03-01 00:00:00' ) );
		$middle = $this->link( 'https://example.com/middle', 'broken', array( 'first_failed' => '2026-02-01 00:00:00' ) );

		$this->assertSame( array( $new, $middle, $old ), array_map( 'intval', array_column( $this->page()['rows'], 'id' ) ) );
	}

	public function test_search_by_url_and_link_text_and_filter_by_post_type_and_menus() {
		$post_id = self::factory()->post->create( array( 'post_title' => 'A post' ) );
		$page_id = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$menu_id = wp_create_nav_menu( 'Main menu' );
		$item_id = self::factory()->post->create( array( 'post_type' => 'nav_menu_item' ) );
		wp_set_object_terms( $item_id, $menu_id, 'nav_menu' );
		$in_post = $this->link( 'https://example.com/alpha', 'broken', array(), array( 'post', $post_id, 'Read the guide' ) );
		$in_page = $this->link( 'https://example.com/beta', 'broken', array(), array( 'post', $page_id, 'Other' ) );
		$in_menu = $this->link( 'https://example.com/gamma', 'broken', array(), array( 'menu_item', $item_id, 'Gamma' ) );

		$this->assertSame( array( $in_page ), $this->ids( array( 's' => 'beta' ) ) );
		$this->assertSame( array( $in_post ), $this->ids( array( 's' => 'guide' ) ) );
		$this->assertSame( array( $in_post ), $this->ids( array( 'link_type' => 'post' ) ) );
		$this->assertSame( array( $in_page ), $this->ids( array( 'link_type' => 'page' ) ) );
		$this->assertSame( array( $in_menu ), $this->ids( array( 'link_type' => 'menus' ) ) );

		// The tabs keep counting every link under a filter, and the filtered tab's total is only that filter's links.
		$unfiltered = $this->links->counts();
		$this->assertSame( array( 'broken' => 3 ), $unfiltered );
		foreach ( array( 'post', 'page', 'menus' ) as $type ) {
			$_GET  = array( 'link_type' => $type );
			$table = new LinksTable( $this->links );
			$table->prepare_items();
			$this->assertSame( $unfiltered, $table->counts(), "Tab counts under link_type={$type}" );
			$this->assertSame( 1, (int) $table->get_pagination_arg( 'total_items' ), "Broken total under link_type={$type}" );
		}

		$html = $this->render();
		$this->assertStringContainsString( 'A post</a> “Read the guide”', $html );
		$this->assertStringContainsString( 'Menu: Main menu', $html );
		$this->assertStringContainsString( 'target="_blank" rel="noopener noreferrer"', $html );
	}

	public function test_a_long_url_may_break_anywhere_so_it_cannot_widen_a_phone_screen() {
		$this->link( 'https://example.com/' . str_repeat( 'a', 200 ), 'broken' );

		$this->assertMatchesRegularExpression( '/<a href="https:\/\/example\.com\/a+"[^>]*style="[^"]*overflow-wrap:\s*anywhere/', $this->render() );
	}

	public function test_each_empty_state() {
		$this->assertStringContainsString( 'No scan has run yet.', $this->render() );

		update_option(
			Scanner::LAST_SCAN,
			array(
				'started'  => '2026-05-04 10:00:00',
				'finished' => '2026-05-04 10:05:00',
			)
		);
		$this->assertStringContainsString( 'No broken links found in the last scan (' . wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( '2026-05-04 10:05:00 UTC' ) ) . ').', $this->render() );
		$this->assertStringContainsString( 'Nothing here.', $this->render( array( 'status' => 'ok' ) ) );
		$this->assertStringContainsString( 'No links match your search.', $this->render( array( 's' => 'nowhere' ) ) );
	}

	public function test_missing_tables_show_the_notice_and_no_table() {
		perflinks_drop_tables();

		$html = $this->render();

		$this->assertStringContainsString( 'The plugin&#039;s tables are missing. Deactivate and activate the plugin to create them.', $html );
		$this->assertStringNotContainsString( 'wp-list-table', $html );
		$this->assertStringContainsString( '<p class="perflinks-status">The plugin&#039;s tables are missing.</p>', $html );
	}

	public function test_the_found_in_select_filters_counts_and_has_its_own_empty_state() {
		update_option( Scanner::LAST_SCAN, array( 'finished' => '2026-01-02 00:00:00', 'places_by_source' => array( 'comment' => 4, 'widget' => 2 ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$post_id = self::factory()->post->create();
		$in_post = $this->link( 'https://example.com/p', 'broken', array(), array( 'post', $post_id, 'P' ) );
		$html    = $this->render();

		$this->assertStringContainsString( 'name="found_in"', $html );
		$this->assertStringContainsString( 'Filter by kind of place', $html );
		$this->assertStringContainsString( 'Comments (4)', $html );
		$this->assertStringContainsString( 'Widgets (2)', $html );
		$this->assertStringContainsString( 'Template parts (0)', $html );
		$this->assertSame( array( $in_post ), $this->ids( array( 'found_in' => 'posts' ) ) );
		$this->assertStringContainsString( 'No links found in Comments.', $this->render( array( 'found_in' => 'comments' ) ) );

		delete_option( Scanner::LAST_SCAN );
		$this->assertStringNotContainsString( 'Comments (', $this->render() );
	}

	public function test_a_page_of_fifty_rows_filtered_by_found_in_makes_six_queries_or_fewer() {
		global $wpdb;
		for ( $i = 0; $i < 60; $i++ ) {
			$id = $this->link( "https://example.com/{$i}", 'broken', array( 'first_failed' => '2026-01-01 00:00:00' ) );
			$this->links->replace_places( 'comment', 100 + $i, array( array( 'link_id' => $id, 'field' => 'comment_content', 'link_text' => '' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		}
		$_GET   = array( 'found_in' => 'comments' );
		$before = $wpdb->num_queries;
		$html   = $this->render_table();

		$this->assertLessThanOrEqual( 6, $wpdb->num_queries - $before );
		$this->assertSame( 150, substr_count( $html, 'https://example.com/' ) );
	}

	public function test_actions_keep_the_found_in_filter() {
		$_REQUEST = array( 'found_in' => 'comments', 'status' => 'all' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$kept     = \Performant\BrokenLinkChecker\Admin\LinkActions::kept();
		$_REQUEST = array();

		$this->assertSame( 'comments', $kept['found_in'] );
	}

	public function test_a_page_of_fifty_rows_makes_six_queries_or_fewer() {
		global $wpdb;
		$post_id = self::factory()->post->create();
		for ( $i = 0; $i < 60; $i++ ) {
			$id = $this->link( "https://example.com/{$i}", 'broken', array( 'first_failed' => '2026-01-01 00:00:00' ), array( 'post', $post_id, "Link {$i}" ) );
			if ( 0 === $i % 2 ) {
				$this->links->replace_places( 'comment', 100 + $i, array( array( 'link_id' => $id, 'field' => 'comment_content', 'link_text' => '' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
				$this->links->replace_places( 'widget', 200 + $i, array( array( 'link_id' => $id, 'field' => 'text-2', 'link_text' => '' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			}
		}

		$before = $wpdb->num_queries;
		$html   = $this->render_table();

		$this->assertLessThanOrEqual( 6, $wpdb->num_queries - $before );
		$this->assertSame( 150, substr_count( $html, 'https://example.com/' ), 'fifty rows, each URL as href, text and the checkbox label' );
	}

	public function test_the_status_line_shows_the_last_scan_and_the_counts_without_ignored_rows() {
		$this->link( 'https://example.com/b1', 'broken' );
		$this->link( 'https://example.com/b2', 'broken' );
		$this->link( 'https://example.com/u1', 'unverified' );
		$this->link( 'https://example.com/ok', 'ok' );
		$this->link( 'https://example.com/ignored', 'broken', array( 'ignored' => 1 ) );

		$this->assertStringContainsString( '<p class="perflinks-status">No scan has run yet · 4 links · 2 broken · 1 could not verify</p>', $this->render() );

		update_option(
			Scanner::LAST_SCAN,
			array(
				'started'   => '2026-05-04 10:00:00',
				'finished'  => '2026-05-04 10:05:00',
				'cancelled' => true,
			)
		);
		$date = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( '2026-05-04 10:05:00 UTC' ) );
		$this->assertStringContainsString( '<p class="perflinks-status">Last scan: ' . esc_html( $date ) . ' (cancelled) · 4 links · 2 broken · 1 could not verify</p>', $this->render() );
	}

	public function test_at_the_link_cap_a_warning_names_the_filter() {
		$filter = static fn() => 3;
		add_filter( 'perflinks_max_links', $filter );
		$this->link( 'https://example.com/1', 'ok' );
		$this->link( 'https://example.com/2', 'ok' );
		$html = $this->render();
		$this->assertStringNotContainsString( 'The link limit is reached', $html );

		$this->link( 'https://example.com/3', 'ok' );
		$html = $this->render();
		remove_filter( 'perflinks_max_links', $filter );

		$this->assertStringContainsString( 'The link limit is reached (3 of 3 links): new links are not being found. Ignore sites you don&#039;t need checked, or raise the limit with the perflinks_max_links filter.', $html );
	}

	public function test_the_screen_has_the_copy_diagnostics_box_and_the_script_only_there() {
		$html = $this->render();
		$this->assertStringContainsString( '<textarea id="perflinks-diagnostics" class="large-text code" rows="16" readonly>### WordPress', $html );
		$this->assertStringContainsString( 'aria-live="polite"', $html );

		LinksScreen::enqueue( 'index.php' );
		$this->assertFalse( wp_script_is( LinksScreen::COPY_SCRIPT, 'enqueued' ) );
		LinksScreen::enqueue( 'tools_page_performant-broken-link-checker' );
		$this->assertTrue( wp_script_is( LinksScreen::COPY_SCRIPT, 'enqueued' ) );
		wp_dequeue_script( LinksScreen::COPY_SCRIPT );
	}

	public function test_the_screen_with_the_status_line_and_box_takes_at_most_six_queries() {
		global $wpdb;
		$post_id = self::factory()->post->create();
		for ( $i = 0; $i < 60; $i++ ) {
			$this->link( "https://example.com/{$i}", 'broken', array( 'first_failed' => '2026-01-01 00:00:00' ), array( 'post', $post_id, "Link {$i}" ) );
		}
		$this->render();

		$before = $wpdb->num_queries;
		$this->render();
		$this->assertLessThanOrEqual( 6, $wpdb->num_queries - $before );
	}

	/**
	 * Store one link with a status, other fields and optionally one place.
	 *
	 * @param string                      $url    URL.
	 * @param string                      $status Status.
	 * @param array<string, mixed>        $fields More fields for update_check().
	 * @param array<int, int|string>|null $place  Object type, object id, link text.
	 * @return int The link's id.
	 */
	private function link( string $url, string $status, array $fields = array(), ?array $place = null ): int {
		$id = $this->links->upsert_many( array( $url ) )[ $url ];
		$this->links->update_check( $id, array_merge( array( 'status' => $status, 'last_checked' => '2026-01-02 00:00:00', 'fail_count' => 'ok' === $status ? 0 : 2 ), $fields ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		if ( $place ) {
			$this->links->replace_places(
				(string) $place[0],
				(int) $place[1],
				array(
					array(
						'link_id'   => $id,
						'field'     => 'post_content',
						'link_text' => (string) $place[2],
					),
				)
			);
		}
		return $id;
	}

	/**
	 * The table's page for these GET arguments.
	 *
	 * @param array<string, string> $get GET arguments.
	 * @return array{rows: array<int, array<string, mixed>>, total: int}
	 */
	private function page( array $get = array() ): array {
		$_GET  = $get;
		$table = new LinksTable( $this->links );
		$table->prepare_items();
		return array(
			'rows'  => $table->items,
			'total' => (int) $table->get_pagination_arg( 'total_items' ),
		);
	}

	/**
	 * The ids listed in the All tab for these GET arguments.
	 *
	 * @param array<string, string> $get GET arguments.
	 * @return int[]
	 */
	private function ids( array $get ): array {
		return array_map( 'intval', array_column( $this->page( array_merge( array( 'status' => 'all' ), $get ) )['rows'], 'id' ) );
	}

	/**
	 * The whole screen's HTML.
	 *
	 * @param array<string, string> $get GET arguments.
	 */
	private function render( array $get = array() ): string {
		$_GET = $get;
		ob_start();
		LinksScreen::render();
		return (string) ob_get_clean();
	}

	/**
	 * The table's HTML only: what one page of rows costs.
	 */
	private function render_table(): string {
		$table = new LinksTable( $this->links );
		ob_start();
		$table->prepare_items();
		$table->views();
		$table->display();
		return (string) ob_get_clean();
	}
}
