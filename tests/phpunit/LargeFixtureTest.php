<?php
/**
 * The large fixture: 50,000 links and 200,000 places against SPEC §8.
 *
 * Slow, so it runs only in the nightly large-fixture job, with PERFLINKS_LARGE_FIXTURE=1; otherwise it skips.
 * Server times are printed for the nightly's log, to read as a trend; the hard checks are the query count
 * and the checking batch's 20 seconds.
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Tests;

use Performant\BrokenLinkChecker\Admin\LinksTable;
use Performant\BrokenLinkChecker\Lifecycle;
use Performant\BrokenLinkChecker\Links;
use Performant\BrokenLinkChecker\Scanner;
use WP_UnitTestCase;

/**
 * Covers the results screen and a checking batch on the capped tables.
 */
class LargeFixtureTest extends WP_UnitTestCase {

	/**
	 * Tab, page ("first" or "last"), search and post-type filter for each screen load checked.
	 *
	 * @return array<string, array{string, string, string, string}>
	 */
	public static function screens(): array {
		return array(
			'broken, first page'           => array( 'broken', 'first', '', '' ),
			'broken, last page'            => array( 'broken', 'last', '', '' ),
			'all, first page'              => array( 'all', 'first', '', '' ),
			'all, last page'               => array( 'all', 'last', '', '' ),
			'broken, search'               => array( 'broken', 'first', 'host77', '' ),
			'all, search'                  => array( 'all', 'first', 'page/1234', '' ),
			'broken, post type filter'     => array( 'broken', 'first', '', 'post' ),
			'all, post type filter, last'  => array( 'all', 'last', '', 'post' ),
			'all, search and type, page 1' => array( 'all', 'first', 'example', 'post' ),
		);
	}

	public function set_up() {
		parent::set_up();
		if ( ! getenv( 'PERFLINKS_LARGE_FIXTURE' ) ) {
			$this->markTestSkipped( 'The large fixture runs in the nightly job (PERFLINKS_LARGE_FIXTURE=1).' );
		}
		Lifecycle::install();
		set_current_screen( 'tools_page_performant-broken-link-checker' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET = array();
	}

	public function tear_down() {
		$_GET = array();
		remove_all_filters( 'pre_http_request' );
		perflinks_drop_tables();
		parent::tear_down();
	}

	/**
	 * Fill both tables once per test (the suite rolls back between tests).
	 */
	private function seed(): void {
		if ( ! defined( 'PERFLINKS_LARGE_FIXTURE_TEST' ) ) {
			define( 'PERFLINKS_LARGE_FIXTURE_TEST', true );
		}
		require_once dirname( __DIR__ ) . '/fixtures/large-links.php';
		perflinks_seed_large_fixture( self::factory()->post->create_many( 50 ) );
	}

	/**
	 * The screen's three reads and its render use six queries or fewer.
	 *
	 * @dataProvider screens
	 *
	 * @param string $tab    Tab.
	 * @param string $page   first or last.
	 * @param string $search Search text.
	 * @param string $type   Post-type filter.
	 */
	public function test_the_screen_stays_within_six_queries( string $tab, string $page, string $search, string $type ) {
		global $wpdb;
		$this->seed();
		$_GET = array(
			'status' => $tab,
			's'      => $search,
		);
		if ( '' !== $type ) {
			$_GET['link_type'] = $type;
		}
		if ( 'last' === $page ) {
			$probe = new LinksTable( new Links() );
			$probe->prepare_items();
			$_GET['paged'] = max( 1, (int) ceil( $probe->get_pagination_arg( 'total_items' ) / LinksTable::PER_PAGE ) );
		}

		$this->render_table(); // Warm the caches a second load finds, as the budget test does.
		$before = $wpdb->num_queries;
		$start  = microtime( true );
		$this->render_table();
		$ms = ( microtime( true ) - $start ) * 1000;

		fwrite( STDERR, sprintf( "\nlarge fixture screen [%s / %s / %s / %s]: %d queries, %.0f ms\n", $tab, $page, $search, $type, $wpdb->num_queries - $before, $ms ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		$this->assertLessThanOrEqual( 6, $wpdb->num_queries - $before );
	}

	public function test_a_checking_batch_of_25_links_ends_within_20_seconds() {
		$this->seed();
		add_filter(
			'pre_http_request',
			static function () {
				return array(
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'headers'  => array(),
					'body'     => '',
				);
			}
		);
		$state = array(
			'phase' => 'checking',
			'after' => 25000,
			'done'  => 0,
			'total' => 50000,
		);

		$start  = microtime( true );
		$result = Scanner::run_batch( $state, microtime( true ) + Scanner::TIME_LIMIT );
		$secs   = microtime( true ) - $start;

		fwrite( STDERR, sprintf( "\nlarge fixture checking batch: %.2f s\n", $secs ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		$this->assertLessThanOrEqual( 20, $secs );
		$this->assertGreaterThan( 25000, (int) $result['state']['after'] );
	}

	/**
	 * Load the screen's list as the page does.
	 */
	private function render_table(): void {
		$table = new LinksTable( new Links() );
		ob_start();
		$table->prepare_items();
		$table->views();
		$table->display();
		ob_end_clean();
	}
}
