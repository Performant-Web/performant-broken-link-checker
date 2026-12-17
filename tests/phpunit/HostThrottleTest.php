<?php
/**
 * Covers HostThrottle: no host gets two requests less than the delay apart, and a batch never runs
 * past its deadline (SPEC §5.5, Must never 5, Decision 2).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Tests;

use Performant\BrokenLinkChecker\HostThrottle;
use WP_UnitTestCase;

/**
 * The clock is fake: sleeping moves it forward, so nothing really waits.
 */
class HostThrottleTest extends WP_UnitTestCase {

	/**
	 * The fake time, in seconds.
	 *
	 * @var float
	 */
	private $now = 1000.0;

	/**
	 * Clock for HostThrottle: returns the fake time.
	 *
	 * @return float
	 */
	public function clock(): float {
		return $this->now;
	}

	/**
	 * Sleep for HostThrottle: advances the fake time.
	 *
	 * @param float $seconds How long to sleep.
	 */
	public function sleep( float $seconds ): void {
		$this->now += $seconds;
	}

	/**
	 * A throttle that uses the fake clock.
	 *
	 * @param array<string, float> $state Last-request times to start from.
	 * @return HostThrottle
	 */
	private function throttle( array $state = array() ): HostThrottle {
		return HostThrottle::from_state( $state, array( $this, 'clock' ), array( $this, 'sleep' ) );
	}

	public function tear_down() {
		remove_all_filters( 'perflinks_host_delay' );
		parent::tear_down();
	}

	public function test_order_interleaves_hosts_and_keeps_each_hosts_own_order() {
		$links = array(
			array(
				'host' => 'a',
				'url'  => 'a1',
			),
			array(
				'host' => 'a',
				'url'  => 'a2',
			),
			array(
				'host' => 'a',
				'url'  => 'a3',
			),
			array(
				'host' => 'b',
				'url'  => 'b1',
			),
			array(
				'host' => 'c',
				'url'  => 'c1',
			),
		);

		$urls = array_column( $this->throttle()->order( $links ), 'url' );

		$this->assertSame( array( 'a1', 'b1', 'c1', 'a2', 'a3' ), $urls );
	}

	public function test_two_waits_for_one_host_are_a_second_apart() {
		$throttle = $this->throttle();

		$this->assertTrue( $throttle->wait( 'a.example', PHP_FLOAT_MAX ) );
		$throttle->done( 'a.example' );
		$this->assertTrue( $throttle->wait( 'a.example', PHP_FLOAT_MAX ) );

		$this->assertSame( 1.0, $this->now - 1000.0 );
	}

	public function test_other_hosts_are_not_delayed_by_one_host() {
		$throttle = $this->throttle();
		$throttle->wait( 'a.example', PHP_FLOAT_MAX );
		$throttle->done( 'a.example' );

		$this->assertTrue( $throttle->wait( 'b.example', PHP_FLOAT_MAX ) );

		$this->assertSame( 1000.0, $this->now );
	}

	public function test_wait_past_the_deadline_returns_false_without_sleeping() {
		$throttle = $this->throttle();
		$throttle->wait( 'a.example', PHP_FLOAT_MAX );
		$throttle->done( 'a.example' );

		$this->assertFalse( $throttle->wait( 'a.example', 1000.5 ) );

		$this->assertSame( 1000.0, $this->now );
	}

	public function test_delay_filter_below_one_second_is_raised_to_one_second() {
		add_filter( 'perflinks_host_delay', static fn() => 0.2 );
		$throttle = $this->throttle();
		$throttle->wait( 'a.example', PHP_FLOAT_MAX );
		$throttle->done( 'a.example' );

		$throttle->wait( 'a.example', PHP_FLOAT_MAX );

		$this->assertSame( 1.0, $this->now - 1000.0 );
	}

	public function test_state_round_trips_between_batches() {
		$first = $this->throttle();
		$first->wait( 'a.example', PHP_FLOAT_MAX );
		$first->done( 'a.example' );

		$second = HostThrottle::from_state( $first->state(), array( $this, 'clock' ), array( $this, 'sleep' ) );
		$second->wait( 'a.example', PHP_FLOAT_MAX );

		$this->assertSame( 1.0, $this->now - 1000.0 );
	}
}
