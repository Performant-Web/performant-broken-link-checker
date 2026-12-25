<?php
/**
 * Covers Cli: the data behind `wp performant-links scan` and `list` (SPEC §6 F7, Must never 4).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Tests;

use Performant\BrokenLinkChecker\Cli;
use Performant\BrokenLinkChecker\Jobs;
use Performant\BrokenLinkChecker\Lifecycle;
use Performant\BrokenLinkChecker\Links;
use Performant\BrokenLinkChecker\Scanner;
use WP_UnitTestCase;

/**
 * WP-CLI's output helpers are not loaded here, so the tests call the public methods that build the data.
 * Responses come from pre_http_request and the clock is fake; hosts are IP literals so no DNS is needed.
 */
class CliTest extends WP_UnitTestCase {

	/**
	 * Seconds the fake sleep has added to the real time.
	 *
	 * @var float
	 */
	private float $offset = 0.0;

	/**
	 * Requests made, in order.
	 *
	 * @var string[]
	 */
	private array $requests = array();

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
	 * Records the request and answers 200.
	 *
	 * @param false|array $pre  Unused.
	 * @param array       $args Unused.
	 * @param string      $url  Request URL.
	 * @return array
	 */
	public function respond( $pre, $args, $url ) {
		$this->requests[] = $url;
		return array(
			'headers'  => array(),
			'body'     => '',
			'response' => array(
				'code'    => 200,
				'message' => '',
			),
			'cookies'  => array(),
		);
	}

	public function test_each_status_lists_its_stored_rows_in_the_screens_order() {
		$rows = $this->store_links();

		$this->assertSame( array( $rows['broken_new'], $rows['broken_old'] ), $this->ids( 'broken' ) );
		$this->assertSame( array( $rows['server_error'] ), $this->ids( 'server_error' ) );
		$this->assertSame( array( $rows['twice'], $rows['once'] ), $this->ids( 'failing' ), 'failing is both failed statuses.' );
		$this->assertSame( array( $rows['unverified'] ), $this->ids( 'unverified' ) );
		$this->assertSame( array( $rows['redirected'] ), $this->ids( 'redirected' ) );
		$this->assertSame( array( $rows['ok_new'], $rows['ok_tie'], $rows['ok_old'] ), $this->ids( 'ok' ) );
		$this->assertSame( array( $rows['unchecked'] ), $this->ids( 'unchecked' ), 'The ignored unchecked link is left out.' );

		$all = $this->ids( 'all' );
		$this->assertCount( 12, $all, 'all includes the ignored link.' );
		$this->assertSame( array( $rows['broken_new'], $rows['twice'], $rows['once'] ), array_slice( $all, 0, 3 ), 'Newest first failure first.' );
		$this->assertContains( $rows['ignored'], $all );
	}

	public function test_a_row_has_the_list_fields_and_its_places_counted() {
		$id = $this->store( 'https://93.184.215.40/x', 'broken', '2026-01-02 00:00:00', '2026-01-03 00:00:00' );
		$this->add_place( $id, 1 );
		$this->add_place( $id, 2 );

		$row = iterator_to_array( Cli::rows( 'broken' ), false )[0];

		$this->assertSame( $id, $row['id'] );
		$this->assertSame( 'https://93.184.215.40/x', $row['url'] );
		$this->assertSame( 404, $row['code'] );
		$this->assertSame( 'Not found', $row['reason'] );
		$this->assertSame( '2026-01-02 00:00:00', $row['first_failed'] );
		$this->assertSame( 2, $row['places'] );
		$this->assertSame( Cli::FIELDS, Cli::fields( 'broken' ) );
		$this->assertSame( array_merge( Cli::FIELDS, array( 'ignored' ) ), Cli::fields( 'all' ) );
	}

	public function test_rows_are_read_in_pages() {
		for ( $i = 1; $i <= 7; $i++ ) {
			$this->store( 'https://93.184.215.' . $i . '/', 'ok', null, '2026-01-0' . $i . ' 00:00:00' );
		}
		$queries = 0;
		$count   = function ( $sql ) use ( &$queries ) {
			if ( str_contains( $sql, Lifecycle::links_table() ) ) {
				++$queries;
			}
			return $sql;
		};
		add_filter( 'query', $count );

		$this->assertCount( 7, iterator_to_array( Cli::rows( 'ok', 3 ), false ) );
		remove_filter( 'query', $count );
		$this->assertSame( 3, $queries );
	}

	public function test_found_in_lists_only_links_in_that_kind_of_place() {
		$ids = $this->store_links();
		$id  = reset( $ids );
		( new Links() )->replace_places( 'comment', 9, array( array( 'link_id' => (int) $id, 'field' => 'comment_content', 'link_text' => '' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound

		$this->assertSame( array( (int) $id ), array_column( iterator_to_array( Cli::rows( 'all', 100, 'comments' ), false ), 'id' ) );
		$this->assertSame( array(), iterator_to_array( Cli::rows( 'all', 100, 'widgets' ), false ) );
	}

	public function test_an_unknown_status_is_rejected() {
		$this->expectException( \InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Unknown status nope. Use one of: broken, server_error, failing, unverified, redirected, ok, unchecked, all.' );
		Cli::rows( 'nope' );
	}

	public function test_an_empty_result_has_no_rows() {
		$this->assertSame( array(), iterator_to_array( Cli::rows( 'broken' ), false ) );
	}

	public function test_the_scan_driver_runs_thirty_links_to_done_in_batches_of_at_most_25() {
		$html = '';
		for ( $i = 1; $i <= 30; $i++ ) {
			$html .= '<a href="https://93.184.215.' . $i . '/">x</a> ';
		}
		self::factory()->post->create( array( 'post_content' => $html ) );
		$this->empty_tables();
		$batches = array();
		$seen    = 0;

		$summary = Cli::run_scan(
			function () use ( &$batches, &$seen ) {
				$batches[] = count( $this->requests ) - $seen;
				$seen      = count( $this->requests );
			},
			fn() => $this->fail( 'Nothing else holds the lock.' )
		);

		$this->assertSame(
			array(
				'checked'    => 30,
				'broken'     => 0,
				'unverified' => 0,
			),
			$summary
		);
		$this->assertCount( 30, array_unique( $this->requests ) );
		$this->assertLessThanOrEqual( 25, max( $batches ) );
		$this->assertContains( 25, $batches );
		$this->assertFalse( Scanner::status()['running'] );
		$this->assertSame( 30, Scanner::status()['done'] );
	}

	public function test_a_second_scan_while_one_runs_is_refused() {
		$this->assertTrue( Scanner::start() );

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'A scan is already running.' );
		Cli::run_scan();
	}

	public function test_missing_tables_are_refused() {
		perflinks_drop_tables();

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( "The plugin's tables are missing." );
		Cli::run_scan();
	}

	/**
	 * Twelve links across the statuses, one of them ignored.
	 *
	 * @return array<string, int> Name => id.
	 */
	private function store_links(): array {
		return array(
			'broken_old'   => $this->store( 'https://93.184.215.1/', 'broken', '2026-01-01 00:00:00', '2026-02-01 00:00:00' ),
			'broken_new'   => $this->store( 'https://93.184.215.2/', 'broken', '2026-01-05 00:00:00', '2026-02-01 00:00:00' ),
			'once'         => $this->store( 'https://93.184.215.3/', 'failed_once', '2026-01-03 00:00:00', '2026-02-01 00:00:00' ),
			'twice'        => $this->store( 'https://93.184.215.4/', 'failed_twice', '2026-01-04 00:00:00', '2026-02-01 00:00:00' ),
			'server_error' => $this->store( 'https://93.184.215.5/', 'server_error', '2026-01-02 00:00:00', '2026-02-01 00:00:00' ),
			'unverified'   => $this->store( 'https://93.184.215.6/', 'unverified', null, '2026-02-01 00:00:00' ),
			'redirected'   => $this->store( 'https://93.184.215.7/', 'redirected', null, '2026-02-01 00:00:00' ),
			'ok_old'       => $this->store( 'https://93.184.215.8/', 'ok', null, '2026-01-01 00:00:00' ),
			'ok_new'       => $this->store( 'https://93.184.215.9/', 'ok', null, '2026-02-02 00:00:00' ),
			'unchecked'    => $this->store( 'https://93.184.215.10/', 'unchecked', null, null ),
			'ignored'      => $this->store( 'https://93.184.215.11/', 'unchecked', null, null, 1 ),
			'ok_tie'       => $this->store( 'https://93.184.215.12/', 'ok', null, '2026-01-15 00:00:00' ),
		);
	}

	/**
	 * Store a link with a status.
	 *
	 * @param string      $url          URL.
	 * @param string      $status       Status.
	 * @param string|null $first_failed First failure.
	 * @param string|null $last_checked Last check.
	 * @param int         $ignored      Whether ignored.
	 * @return int The id.
	 */
	private function store( string $url, string $status, ?string $first_failed, ?string $last_checked, int $ignored = 0 ): int {
		$links  = new Links();
		$id     = $links->upsert_many( array( $url ) )[ $url ];
		$fields = array(
			'status'    => $status,
			'http_code' => 'broken' === $status ? 404 : 0,
			'reason'    => 'broken' === $status ? 'Not found' : '',
			'ignored'   => $ignored,
		);
		if ( null !== $first_failed ) {
			$fields['first_failed'] = $first_failed;
		}
		if ( null !== $last_checked ) {
			$fields['last_checked'] = $last_checked;
		}
		$links->update_check( $id, $fields );
		return $id;
	}

	/**
	 * Add a place for a link.
	 *
	 * @param int $link_id   The link.
	 * @param int $object_id The post.
	 */
	private function add_place( int $link_id, int $object_id ): void {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test setup on our own table.
			Lifecycle::places_table(),
			array(
				'link_id'     => $link_id,
				'object_type' => 'post',
				'object_id'   => $object_id,
				'field'       => 'post_content',
			)
		);
	}

	/**
	 * The ids `list` prints for a status.
	 *
	 * @param string $status The `--status` value.
	 * @return int[]
	 */
	private function ids( string $status ): array {
		return array_column( iterator_to_array( Cli::rows( $status ), false ), 'id' );
	}

	/**
	 * Empty both tables, as before activation.
	 */
	private function empty_tables(): void {
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::places_table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Test setup on our own table.
		$wpdb->query( 'DELETE FROM ' . Lifecycle::links_table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Test setup on our own table.
	}
}
