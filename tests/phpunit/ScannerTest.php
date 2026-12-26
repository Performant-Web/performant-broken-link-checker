<?php
/**
 * Covers Scanner: the scan as a job, finding then checking (SPEC §6 F1, F2, Must never 4, 5).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Tests;

use Performant\BrokenLinkChecker\Jobs;
use Performant\BrokenLinkChecker\Lifecycle;
use Performant\BrokenLinkChecker\Links;
use Performant\BrokenLinkChecker\Scanner;
use WP_UnitTestCase;

/**
 * Responses come from pre_http_request; the clock and sleep are fake, so nothing sleeps. Public hosts
 * are IP literals so the tests don't depend on DNS.
 */
class ScannerTest extends WP_UnitTestCase {

	/**
	 * Seconds the fake sleep has added to the real time.
	 *
	 * @var float
	 */
	private float $offset = 0.0;

	/**
	 * Each request: url and the fake time it was made.
	 *
	 * @var array<int, array{url: string, at: float}>
	 */
	private array $requests = array();

	/**
	 * Status code per URL path; anything else answers 200.
	 *
	 * @var array<string, int>
	 */
	private array $codes = array();

	/**
	 * URLs whose next request throws once.
	 *
	 * @var array<string, bool>
	 */
	private array $throw_once = array();

	public function set_up() {
		parent::set_up();
		Lifecycle::install();
		Jobs::reset_registry();
		Scanner::register();
		Scanner::use_clock( fn(): float => microtime( true ) + $this->offset, fn( float $seconds ) => $this->offset += $seconds );
		add_filter( 'pre_http_request', array( $this, 'respond' ), 10, 3 );
	}

	public function tear_down() {
		Jobs::deactivate();
		Jobs::reset_registry();
		Scanner::use_clock( null, null );
		perflinks_drop_tables();
		parent::tear_down();
	}

	/**
	 * Records the request and answers with the code set for its path.
	 *
	 * @param false|array $pre  Unused.
	 * @param array       $args Unused.
	 * @param string      $url  Request URL.
	 * @return array
	 * @throws \RuntimeException For a URL set to throw once.
	 */
	public function respond( $pre, $args, $url ) {
		if ( ! empty( $this->throw_once[ $url ] ) ) {
			unset( $this->throw_once[ $url ] );
			throw new \RuntimeException( 'Batch failed.' );
		}
		$this->requests[] = array(
			'url' => $url,
			'at'  => microtime( true ) + $this->offset,
		);
		return array(
			'headers'  => array(),
			'body'     => '',
			'response' => array(
				'code'    => $this->codes[ $url ] ?? 200,
				'message' => '',
			),
			'cookies'  => array(),
		);
	}

	public function test_existing_posts_and_a_menu_link_are_found_and_each_link_checked_once() {
		$gone     = self::factory()->post->create();
		$gone_url = get_permalink( $gone );
		wp_trash_post( $gone );
		$this->codes['https://93.184.215.15/missing'] = 404;
		self::factory()->post->create(
			array(
				'post_content' => '<a href="https://93.184.215.14/ok">ok</a> <a href="https://93.184.215.15/missing">missing</a>'
					. ' <a href="' . esc_url( $gone_url ) . '">gone</a> <a href="https://93.184.215.16/ignored">ignored</a>',
			)
		);
		$menu = wp_create_nav_menu( 'Main' );
		wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-type'   => 'custom',
				'menu-item-url'    => 'https://93.184.215.17/menu',
				'menu-item-title'  => 'Menu',
				'menu-item-status' => 'publish',
			)
		);
		$this->forget_everything_found();
		$links   = new Links();
		$ignored = $links->upsert_many( array( 'https://93.184.215.16/ignored' ) )['https://93.184.215.16/ignored'];
		$links->update_check( $ignored, array( 'ignored' => 1 ) );

		$this->assertTrue( Scanner::start() );
		$this->run_scan();

		$this->assertSame( 'ok', $this->link( 'https://93.184.215.14/ok' )['status'] );
		$this->assertSame( 'ok', $this->link( 'https://93.184.215.17/menu' )['status'] );
		$missing = $this->link( 'https://93.184.215.15/missing' );
		$this->assertSame( 'failed_once', $missing['status'] );
		$this->assertSame( strtotime( $missing['last_checked'] . ' UTC' ) + HOUR_IN_SECONDS, strtotime( $missing['next_check'] . ' UTC' ) );
		$this->assertSame( 'broken', $this->link( $gone_url )['status'] );
		$this->assertSame( 'unchecked', $links->get( $ignored )['status'] );
		$urls = array_column( $this->requests, 'url' );
		$this->assertNotContains( 'https://93.184.215.16/ignored', $urls );
		$this->assertSame( $urls, array_unique( $urls ), 'Each link is requested once.' );

		$last = get_option( Scanner::LAST_SCAN );
		$this->assertFalse( $last['cancelled'] );
		$this->assertSame( 4, $last['checked'] );
		$this->assertSame( 'manual', $last['trigger'] );
		$status = Scanner::status();
		$this->assertFalse( $status['running'] );
		$this->assertSame( 4, $status['done'] );
		$this->assertSame( 4, $status['total'] );
	}

	public function test_thirty_links_are_checked_at_most_25_a_batch_with_progress_after_each() {
		$this->post_with_hosts( 30 );

		Scanner::start();
		$progress = $this->run_scan();

		$this->assertCount( 30, $this->requests );
		$this->assertNotEmpty( $progress );
		foreach ( $progress as $batch ) {
			$this->assertLessThanOrEqual( 25, $batch['requests'] );
			$this->assertSame( $batch['done'], $batch['seen'], 'done is the links checked so far.' );
		}
		$checking = array_values( array_filter( $progress, fn( $batch ) => 'checking' === $batch['phase'] && $batch['requests'] > 0 ) );
		$this->assertSame( array( 25, 30 ), array_column( $checking, 'done' ) );
		$this->assertSame( array( 30, 30 ), array_column( $checking, 'total' ) );
	}

	public function test_two_links_on_one_host_wait_the_host_delay() {
		self::factory()->post->create( array( 'post_content' => '<a href="https://93.184.215.20/a">a</a> <a href="https://93.184.215.20/b">b</a>' ) );

		Scanner::start();
		$this->run_scan();

		$this->assertSame( array( 'https://93.184.215.20/a', 'https://93.184.215.20/b' ), array_column( $this->requests, 'url' ) );
		$this->assertGreaterThanOrEqual( 1.0, $this->requests[1]['at'] - $this->requests[0]['at'] );
	}

	public function test_a_second_start_is_refused_and_cancel_stops_before_the_next_batch() {
		$this->post_with_hosts( 3 );

		$this->assertTrue( Scanner::start() );
		$this->assertFalse( Scanner::start() );
		do_action( 'perflinks_job_scan' );
		Scanner::cancel();
		do_action( 'perflinks_job_scan' );
		do_action( 'perflinks_job_scan' );
		do_action( 'perflinks_job_scan' );

		$this->assertSame( array(), $this->requests );
		$this->assertFalse( Scanner::status()['running'] );
		$last = get_option( Scanner::LAST_SCAN );
		$this->assertTrue( $last['cancelled'] );
		$this->assertSame( 0, $last['checked'] );
	}

	public function test_a_batch_that_throws_resumes_from_the_last_saved_id() {
		$urls                          = $this->post_with_hosts( 30 );
		$this->codes[ $urls[25] ]      = 404;
		$this->throw_once[ $urls[26] ] = true;

		Scanner::start();
		$this->run_scan();

		$requested = array_column( $this->requests, 'url' );
		$this->assertSame( array_slice( $urls, 0, 25 ), array_slice( $requested, 0, 25 ), 'The first batch is not checked again.' );
		$this->assertSame( 30, count( array_unique( $requested ) ) );
		$this->assertSame( 30, Scanner::status()['done'] );
		$this->assertSame( 'Batch failed.', Scanner::status()['last_error'] );
		// The 404 was checked before the batch threw; the replay must not count it again.
		$missing = $this->link( $urls[25] );
		$this->assertSame( 1, array_count_values( $requested )[ $urls[25] ] );
		$this->assertSame( 1, (int) $missing['fail_count'] );
		$this->assertSame( 'failed_once', $missing['status'] );
		$this->assertSame( strtotime( $missing['first_failed'] . ' UTC' ) + HOUR_IN_SECONDS, strtotime( $missing['next_check'] . ' UTC' ) );
	}

	public function test_a_link_checked_before_this_scan_started_is_checked_again() {
		$urls = $this->post_with_hosts( 1 );
		Scanner::start();
		$this->find_links();
		$this->link_checked_at( $urls[0], '2020-01-01 00:00:00' );

		$this->run_scan();

		$this->assertSame( array( $urls[0] ), array_column( $this->requests, 'url' ) );
		$this->assertSame( 1, Scanner::status()['done'] );
	}

	public function test_a_state_without_since_checks_every_link_as_before() {
		$urls = $this->post_with_hosts( 2 );
		Scanner::start();
		$this->find_links();
		// Checked after the scan started, so the scan would skip it; a state from before 'since' existed must not.
		$this->link_checked_at( $urls[0], gmdate( 'Y-m-d H:i:s' ) );
		$state = Jobs::state( Scanner::JOB );
		unset( $state['since'] );
		Jobs::cancel( Scanner::JOB );
		$this->assertTrue( Jobs::start( Scanner::JOB, $state ) );

		$this->run_scan();

		$this->assertSame( $urls, array_column( $this->requests, 'url' ) );
	}

	public function test_missing_tables_refuse_to_start_with_a_reason() {
		perflinks_drop_tables();

		$this->assertFalse( Scanner::start() );
		$this->assertSame( "The plugin's tables are missing.", Scanner::status()['last_error'] );
	}

	public function test_a_state_saved_by_v0_1_at_the_menu_stage_resumes_at_menus_and_counts_places() {
		self::factory()->post->create( array( 'post_content' => '<a href="https://93.184.215.14/p">p</a>' ) );
		$this->forget_everything_found();
		$state = array(
			'phase' => 'finding',
			'stage' => 'menu',
			'after' => 0,
			'done'  => 0,
			'total' => 0,
		);

		// One batch a source: menus, comments, fields, widgets, template parts, then checking.
		for ( $i = 0; $i < 8 && 'checking' !== $state['phase']; $i++ ) {
			$result = Scanner::run_batch( $state, microtime( true ) + 20 );
			$state  = $result['state'];
		}

		$this->assertSame( 'checking', $result['state']['phase'] );
		$this->assertSame( array(), $result['state']['places_by_source'], 'Posts were not read.' );
	}

	public function test_the_places_cap_is_filled_by_posts_before_menu_links() {
		self::factory()->post->create( array( 'post_content' => '<a href="https://93.184.215.14/p">p</a>' ) );
		wp_update_nav_menu_item(
			wp_create_nav_menu( 'Cap' ),
			0,
			array(
				'menu-item-type'   => 'custom',
				'menu-item-url'    => 'https://93.184.215.17/menu',
				'menu-item-title'  => 'Menu',
				'menu-item-status' => 'publish',
			)
		);
		$this->forget_everything_found();
		add_filter( 'perflinks_max_places', fn() => 1 );

		Scanner::start();
		$this->run_scan();
		remove_all_filters( 'perflinks_max_places' );

		$this->assertSame( array( 'post' => 1 ), get_option( Scanner::LAST_SCAN )['places_by_source'] );
	}

	public function test_a_full_scan_records_the_places_per_object_type() {
		self::factory()->post->create( array( 'post_content' => '<a href="https://93.184.215.14/p">p</a>' ) );
		$this->forget_everything_found();

		Scanner::start();
		$this->run_scan();

		$this->assertSame( array( 'post' => 1 ), get_option( Scanner::LAST_SCAN )['places_by_source'] );
	}

	/**
	 * Runs the scan's cron hook until it stops, returning each batch's progress.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function run_scan(): array {
		$progress = array();
		for ( $i = 0; $i < 50; $i++ ) {
			if ( ! Scanner::status()['running'] ) {
				break;
			}
			$before = count( $this->requests );
			do_action( 'perflinks_job_scan' );
			$status     = Scanner::status();
			$progress[] = array(
				'phase'    => $status['phase'],
				'done'     => $status['progress']['done'],
				'total'    => $status['progress']['total'],
				'requests' => count( $this->requests ) - $before,
				'seen'     => 'checking' === $status['phase'] ? count( array_unique( array_column( $this->requests, 'url' ) ) ) : 0,
			);
		}
		$this->assertFalse( Scanner::status()['running'], 'The scan finished.' );
		return $progress;
	}

	/**
	 * A post linking once to each of $count hosts, found by the scan only.
	 *
	 * @param int $count Hosts.
	 * @return string[] The URLs, in link id order.
	 */
	private function post_with_hosts( int $count ): array {
		$urls = array();
		for ( $i = 1; $i <= $count; $i++ ) {
			$urls[] = 'https://93.184.215.' . $i . '/';
		}
		$html = implode( ' ', array_map( fn( $url ) => '<a href="' . $url . '">x</a>', $urls ) );
		self::factory()->post->create( array( 'post_content' => $html ) );
		$this->forget_everything_found();
		return $urls;
	}

	/**
	 * Runs the scan's finding batches only, so the links exist and nothing is checked yet.
	 */
	private function find_links(): void {
		do_action( 'perflinks_job_scan' );
		do_action( 'perflinks_job_scan' );
	}

	/**
	 * Set a stored link's last_checked, as if an earlier scan had checked it then.
	 *
	 * @param string $url   The URL.
	 * @param string $stamp UTC Y-m-d H:i:s.
	 */
	private function link_checked_at( string $url, string $stamp ): void {
		( new Links() )->update_check( (int) $this->link( $url )['id'], array( 'last_checked' => $stamp ) );
	}

	/**
	 * Empty both tables, as before activation.
	 */
	private function forget_everything_found(): void {
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::places_table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Test setup on our own table.
		$wpdb->query( 'DELETE FROM ' . Lifecycle::links_table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Test setup on our own table.
	}

	/**
	 * A stored link by URL.
	 *
	 * @param string $url The URL.
	 * @return array<string, mixed>
	 */
	private function link( string $url ): array {
		global $wpdb;
		return (array) $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE url = %s', Lifecycle::links_table(), $url ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test read of our own table.
	}
}
