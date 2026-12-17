<?php
/**
 * Covers Rechecks: one outcome becomes a link's status and its failure count (SPEC §6 F2, F3, Must never 1).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Tests;

use Performant\BrokenLinkChecker\Lifecycle;
use Performant\BrokenLinkChecker\Links;
use Performant\BrokenLinkChecker\Rechecks;
use WP_UnitTestCase;

/**
 * Pure logic for apply(): times are injected, so nothing sleeps. record() is checked against the table.
 */
class RechecksTest extends WP_UnitTestCase {

	private const T0 = '2026-12-17 00:00:00';

	/**
	 * A Classifier outcome with the given fields changed.
	 *
	 * @param string               $outcome   The outcome: ok, redirect, not_found, server_error or unverified.
	 * @param int                  $code      The status code.
	 * @param array<string, mixed> $overrides Fields to set.
	 * @return array<string, mixed>
	 */
	private static function outcome( string $outcome, int $code, array $overrides = array() ): array {
		return $overrides + array(
			'outcome'   => $outcome,
			'code'      => $code,
			'reason'    => 'A reason in plain words.',
			'final_url' => null,
			'permanent' => false,
		);
	}

	/**
	 * A link row as Links::get() returns it, with its failure state.
	 *
	 * @param array<string, mixed> $overrides Fields to set.
	 * @return array<string, mixed>
	 */
	private static function link( array $overrides = array() ): array {
		return $overrides + array(
			'kind'         => 'external',
			'status'       => 'unchecked',
			'fail_count'   => 0,
			'first_failed' => null,
		);
	}

	/**
	 * Applies one outcome to a link at an offset from T0, in seconds.
	 *
	 * @param array<string, mixed> $link   The link as it is now.
	 * @param array<string, mixed> $result The outcome.
	 * @param int                  $after  Seconds after T0.
	 * @return array<string, mixed> The fields to write.
	 */
	private static function apply_at( array $link, array $result, int $after ): array {
		return Rechecks::apply( $link, $result, strtotime( self::T0 . ' UTC' ) + $after );
	}

	/**
	 * Runs the same failure at T0, T0+1h and T0+24h, feeding each result into the next check.
	 *
	 * @param string $outcome not_found or server_error.
	 * @param int    $code    The status code.
	 * @return array<int, array<string, mixed>> The fields written at each check.
	 */
	private static function three_checks( string $outcome, int $code ): array {
		$link   = self::link();
		$fields = array();
		foreach ( array( 0, HOUR_IN_SECONDS, DAY_IN_SECONDS ) as $after ) {
			$fields[] = self::apply_at( $link, self::outcome( $outcome, $code ), $after );
			$link     = $fields[ count( $fields ) - 1 ] + $link;
		}
		return $fields;
	}

	public function test_404_over_three_checks_is_failed_once_then_failed_twice_then_broken() {
		$checks = self::three_checks( 'not_found', 404 );

		$this->assertSame( 'failed_once', $checks[0]['status'] );
		$this->assertSame( 1, $checks[0]['fail_count'] );
		$this->assertSame( '2026-12-17 01:00:00', $checks[0]['next_check'] );

		$this->assertSame( 'failed_twice', $checks[1]['status'] );
		$this->assertSame( 2, $checks[1]['fail_count'] );
		$this->assertSame( '2026-12-18 00:00:00', $checks[1]['next_check'] );

		$this->assertSame( 'broken', $checks[2]['status'] );
		$this->assertSame( 3, $checks[2]['fail_count'] );
		$this->assertNull( $checks[2]['next_check'] );
		$this->assertSame( '2026-12-17 00:00:00', $checks[2]['first_failed'] );
	}

	public function test_three_404s_within_two_hours_never_give_broken() {
		$link = self::link();
		$last = array();
		foreach ( array( 0, 1800, 2 * HOUR_IN_SECONDS ) as $after ) {
			$last = self::apply_at( $link, self::outcome( 'not_found', 404 ), $after );
			$link = $last + $link;
		}

		$this->assertSame( 'failed_twice', $last['status'] );
		$this->assertSame( 3, $last['fail_count'] );
		$this->assertSame( '2026-12-18 00:00:00', $last['next_check'] );
	}

	public function test_500_series_over_three_checks_is_server_error() {
		$checks = self::three_checks( 'server_error', 500 );

		$this->assertSame( 'failed_once', $checks[0]['status'] );
		$this->assertSame( 'failed_twice', $checks[1]['status'] );
		$this->assertSame( 'server_error', $checks[2]['status'] );
		$this->assertSame( 500, $checks[2]['http_code'] );
		$this->assertNull( $checks[2]['next_check'] );
	}

	public function test_200_after_failed_twice_resets_to_ok() {
		$failed_twice = self::link(
			array(
				'status'       => 'failed_twice',
				'fail_count'   => 2,
				'first_failed' => self::T0,
			)
		);

		$fields = self::apply_at( $failed_twice, self::outcome( 'ok', 200 ), HOUR_IN_SECONDS );

		$this->assertSame( 'ok', $fields['status'] );
		$this->assertSame( 0, $fields['fail_count'] );
		$this->assertNull( $fields['first_failed'] );
		$this->assertNull( $fields['next_check'] );
	}

	public function test_500_then_200_ends_ok() {
		$failed_once = self::apply_at( self::link(), self::outcome( 'server_error', 500 ), 0 );
		$fields      = self::apply_at( $failed_once + self::link(), self::outcome( 'ok', 200 ), HOUR_IN_SECONDS );

		$this->assertSame( 'ok', $fields['status'] );
		$this->assertSame( 0, $fields['fail_count'] );
	}

	public function test_403_unverified_never_increases_fail_count() {
		$fields = self::apply_at( self::link(), self::outcome( 'unverified', 403 ), 0 );

		$this->assertSame( 'unverified', $fields['status'] );
		$this->assertSame( 0, $fields['fail_count'] );
		$this->assertNull( $fields['next_check'] );
	}

	public function test_internal_not_found_is_broken_on_the_first_check() {
		$fields = self::apply_at( self::link( array( 'kind' => 'internal' ) ), self::outcome( 'not_found', 404 ), 0 );

		$this->assertSame( 'broken', $fields['status'] );
		$this->assertNull( $fields['next_check'] );
	}

	public function test_redirect_sets_redirected_with_final_url_and_clears_failures() {
		$failed_once = self::link(
			array(
				'status'       => 'failed_once',
				'fail_count'   => 1,
				'first_failed' => self::T0,
			)
		);

		$redirect = self::outcome(
			'redirect',
			301,
			array(
				'final_url' => 'https://example.com/new',
				'permanent' => true,
			)
		);

		$fields = self::apply_at( $failed_once, $redirect, HOUR_IN_SECONDS );

		$this->assertSame( 'redirected', $fields['status'] );
		$this->assertSame( 'https://example.com/new', $fields['final_url'] );
		$this->assertSame( 0, $fields['fail_count'] );
		$this->assertNull( $fields['next_check'] );
	}

	public function test_record_writes_through_links_and_a_success_takes_the_link_off_the_due_list() {
		Lifecycle::install();
		$links = new Links();
		$id    = array_values( $links->upsert_many( array( 'https://example.com/gone' ) ) )[0];

		Rechecks::record( $id, self::outcome( 'not_found', 404 ) );
		$row = $links->get( $id );
		$this->assertSame( 'failed_once', $row['status'] );
		$this->assertSame( '1', (string) $row['fail_count'] );
		$this->assertNotNull( $row['first_failed'] );
		$this->assertNotNull( $row['next_check'] );

		Rechecks::record( $id, self::outcome( 'ok', 200 ) );
		$row = $links->get( $id );
		$this->assertSame( 'ok', $row['status'] );
		$this->assertNull( $row['next_check'], 'A cleared next_check must stay NULL in the table, not an empty string.' );
		$this->assertSame( array(), $links->due( 10, '9999-12-31 23:59:59' ) );
	}

	public function tear_down() {
		perflinks_drop_tables();
		parent::tear_down();
	}
}
