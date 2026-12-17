<?php
/**
 * The results screen: menu, tabs, order, search, filter, empty states and its query budget.
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Tests;

use Performant\BrokenLinkChecker\Admin\LinksScreen;
use Performant\BrokenLinkChecker\Admin\LinksTable;
use Performant\BrokenLinkChecker\Lifecycle;
use Performant\BrokenLinkChecker\Links;
use Performant\BrokenLinkChecker\Scanner;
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
		$_GET = array();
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

		$html = $this->render();
		$this->assertStringContainsString( 'A post</a> “Read the guide”', $html );
		$this->assertStringContainsString( 'Menu: Main menu', $html );
		$this->assertStringContainsString( 'target="_blank" rel="noopener noreferrer"', $html );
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
	}

	public function test_a_page_of_fifty_rows_makes_six_queries_or_fewer() {
		global $wpdb;
		$post_id = self::factory()->post->create();
		for ( $i = 0; $i < 60; $i++ ) {
			$this->link( "https://example.com/{$i}", 'broken', array( 'first_failed' => '2026-01-01 00:00:00' ), array( 'post', $post_id, "Link {$i}" ) );
		}

		$before = $wpdb->num_queries;
		$html   = $this->render_table();

		$this->assertLessThanOrEqual( 6, $wpdb->num_queries - $before );
		$this->assertSame( 100, substr_count( $html, 'https://example.com/' ), 'fifty rows, each URL as href and text' );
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
