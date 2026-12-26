<?php
/**
 * The large fixture: 50,000 links and 200,000 places against SPEC §8.
 *
 * Slow, so it runs in `bin/check --full` (the nightly) with PERFLINKS_LARGE_FIXTURE=1; otherwise it skips.
 * The hard checks are SPEC §8's: no zero dates, 6 queries or fewer cold and warm, the median of 3 warm
 * loads under 600 ms, and a checking batch of at most 25 links in at most 20 seconds.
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
	 * Tab, page ("first" or "last"), search, post-type filter and Found in filter for each screen load checked.
	 *
	 * @return array<string, array{string, string, string, string, string}>
	 */
	public static function screens(): array {
		return array(
			'broken, first page'           => array( 'broken', 'first', '', '', '' ),
			'broken, last page'            => array( 'broken', 'last', '', '', '' ),
			'all, first page'              => array( 'all', 'first', '', '', '' ),
			'all, last page'               => array( 'all', 'last', '', '', '' ),
			'broken, search'               => array( 'broken', 'first', 'host77', '', '' ),
			'all, search'                  => array( 'all', 'first', 'page/1234', '', '' ),
			'broken, post type filter'     => array( 'broken', 'first', '', 'post', '' ),
			'all, post type filter, last'  => array( 'all', 'last', '', 'post', '' ),
			'all, search and type, page 1' => array( 'all', 'first', 'example', 'post', '' ),
			'broken, found in comments'    => array( 'broken', 'first', '', '', 'comments' ),
			'all, found in fields, last'   => array( 'all', 'last', '', '', 'fields' ),
			'all, found in posts, search'  => array( 'all', 'first', 'example', '', 'posts' ),
		);
	}

	public function set_up() {
		parent::set_up();
		if ( ! getenv( 'PERFLINKS_LARGE_FIXTURE' ) ) {
			$this->markTestSkipped( 'The large fixture runs in bin/check --full, the nightly (PERFLINKS_LARGE_FIXTURE=1).' );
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
	 * @param string $found  Found in filter.
	 */
	public function test_the_screen_stays_within_six_queries( string $tab, string $page, string $search, string $type, string $found ) {
		global $wpdb;
		$this->seed();
		$_GET = array(
			'status' => $tab,
			's'      => $search,
		);
		if ( '' !== $type ) {
			$_GET['link_type'] = $type;
		}
		if ( '' !== $found ) {
			$_GET['found_in'] = $found;
		}
		if ( 'last' === $page ) {
			$probe = new LinksTable( new Links() );
			$probe->prepare_items();
			$_GET['paged'] = max( 1, (int) ceil( $probe->get_pagination_arg( 'total_items' ) / LinksTable::PER_PAGE ) );
		}

		// An empty object cache, then the WordPress core reads every request makes (options, salts, the user)
		// so the count is the plugin's own.
		wp_cache_flush();
		wp_load_alloptions();
		wp_salt( 'nonce' );
		wp_get_current_user()->get_role_caps();
		get_user_meta( get_current_user_id() );
		get_userdata( get_current_user_id() );
		$before = $wpdb->num_queries;
		$html   = $this->render_table(); // Cold: the first load after seeding.
		$cold   = $wpdb->num_queries - $before;

		$before = $wpdb->num_queries;
		$times  = array();
		for ( $n = 0; $n < 3; $n++ ) {
			$start = microtime( true );
			$this->render_table();
			$times[] = ( microtime( true ) - $start ) * 1000;
		}
		$warm = (int) ( ( $wpdb->num_queries - $before ) / 3 );
		sort( $times );
		$median = $times[1];

		fwrite( STDERR, sprintf( "\nlarge fixture screen [%s / %s / %s / %s]: %d cold, %d warm queries, median %.0f ms\n", $tab, $page, $search, $type, $cold, $warm, $median ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		$this->assertLessThanOrEqual( 6, $cold, 'cold queries' );
		$this->assertLessThanOrEqual( 6, $warm, 'warm queries' );
		$this->assertLessThan( 600, $median, 'median server ms' );
		$labels = array(
			'comments' => 'Comment on ',
			'fields'   => 'Custom field on ',
		);
		if ( isset( $labels[ $found ] ) ) {
			$this->assertStringContainsString( $labels[ $found ], $html );
		}
	}

	public function test_ten_thousand_links_are_in_comments_and_fields() {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$this->seed();
		$places = Lifecycle::places_table();
		foreach ( array(
			'comment'  => 5000,
			'postmeta' => 5000,
		) as $type => $expected ) {
			$this->assertSame( $expected, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT link_id) FROM %i WHERE object_type = %s', $places, $type ) ), $type );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
	}

	public function test_the_fixture_has_no_zero_dates_and_reseeding_keeps_the_counts() {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$this->seed();
		$this->seed();
		$links  = Lifecycle::links_table();
		$places = Lifecycle::places_table();
		$this->assertSame( 50000, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $links ) ) );
		$this->assertSame( 200000, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $places ) ) );
		$zero = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE first_failed = '0000-00-00 00:00:00' OR last_checked = '0000-00-00 00:00:00' OR next_check = '0000-00-00 00:00:00'", $links ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$this->assertSame( 0, $zero );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
	}

	public function test_a_checking_batch_of_25_links_ends_within_20_seconds() {
		global $wpdb;
		$this->seed();
		// The batch's links get literal public IPs so the check's DNS lookup (not ours to time, and slow
		// where the network is) is skipped; the hosts stay distinct, so the throttle does not wait.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		for ( $id = 25001; $id <= 25025; $id++ ) {
			$ip     = '11.' . ( $id >> 8 ) . '.' . ( $id & 255 ) . '.1';
			$url    = "https://{$ip}/page/{$id}";
			$fields = array(
				'url'      => $url,
				'url_hash' => sha1( $url ),
				'host'     => $ip,
			);
			$wpdb->update( Lifecycle::links_table(), $fields, array( 'id' => $id ) );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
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
		$this->assertLessThanOrEqual( Scanner::TIME_LIMIT, $secs );
		$this->assertGreaterThan( 25000, (int) $result['state']['after'] );
		$this->assertLessThanOrEqual( 25, (int) $result['state']['done'] );
	}

	/**
	 * The post-type filter can use the covering places index: the EXPLAIN of the screen's own post-tab query
	 * lists object_link among the places table's candidate keys (SPEC §8, #100). Asserts possible_keys, not
	 * key, because the engine and the data choose the key; the candidates show the index fits the query.
	 */
	public function test_the_post_type_filter_can_use_the_covering_places_index() {
		global $wpdb;
		$this->seed();
		$_GET = array(
			'status'    => 'all',
			'link_type' => 'post',
		);

		$sql = $this->captured_post_type_sql();
		$this->assertNotSame( '', $sql, 'the post tab builds a query on po.post_type' );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- The captured query is already prepared; EXPLAIN reads it, it does not write.
		$plan = $wpdb->get_results( 'EXPLAIN ' . $sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery

		foreach ( (array) $plan as $row ) {
			fwrite( STDERR, sprintf( "\nlarge fixture explain: table %s, possible_keys %s, key %s, rows %s\n", (string) ( $row['table'] ?? '' ), (string) ( $row['possible_keys'] ?? 'NULL' ), (string) ( $row['key'] ?? 'NULL' ), (string) ( $row['rows'] ?? '' ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		}
		$places = array_values( array_filter( (array) $plan, static fn( $row ) => 'p' === ( $row['table'] ?? '' ) ) );
		$this->assertNotEmpty( $places, 'the plan reads the places table as p' );
		$this->assertStringContainsString( 'object_link', (string) ( $places[0]['possible_keys'] ?? '' ) );
	}

	/**
	 * Render the post tab and return the first SELECT that filters on po.post_type, as the query runs.
	 *
	 * @return string The SQL, or an empty string if none ran.
	 */
	private function captured_post_type_sql(): string {
		$sql     = '';
		$capture = static function ( $query ) use ( &$sql ) {
			if ( '' === $sql && 0 === strpos( ltrim( $query ), 'SELECT' ) && false !== strpos( $query, 'po.post_type' ) ) {
				$sql = $query;
			}
			return $query;
		};
		add_filter( 'query', $capture );
		$this->render_table();
		remove_filter( 'query', $capture );
		return $sql;
	}

	/**
	 * Load the screen's list as the page does.
	 *
	 * @return string The HTML.
	 */
	private function render_table(): string {
		$table = new LinksTable( new Links() );
		ob_start();
		$table->prepare_items();
		$table->views();
		$table->display();
		return (string) ob_get_clean();
	}
}
