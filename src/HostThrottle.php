<?php
/**
 * Spaces a scan batch's requests so no host gets two at once or less than the delay apart
 * (SPEC §5.5, Must never 5, Decision 2).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker;

/**
 * Makes no HTTP request itself: it orders the batch's links, and tells the caller when each host
 * may be asked next. The last-request times are plain data, so the job can carry them between
 * batches with state() and from_state().
 */
final class HostThrottle {

	/** The floor for the delay: a filter cannot push it lower (Must never 5). */
	private const MIN_DELAY = 1.0;

	/**
	 * Returns the current time in seconds. Injected by tests so no real sleep happens.
	 *
	 * @var callable(): float
	 */
	private $clock;

	/**
	 * Sleeps for the given number of seconds. Injected by tests so no real sleep happens.
	 *
	 * @var callable(float): void
	 */
	private $sleep;

	/**
	 * When each host last finished a request, keyed by host.
	 *
	 * @var array<string, float>
	 */
	private $last;

	/**
	 * Takes the clock and sleep as parameters so tests can fake them.
	 *
	 * @param callable|null        $clock Returns the time in seconds; defaults to microtime().
	 * @param callable|null        $sleep Sleeps for a number of seconds; defaults to usleep().
	 * @param array<string, float> $last  Last-request times, from state().
	 */
	public function __construct( ?callable $clock = null, ?callable $sleep = null, array $last = array() ) {
		$this->clock = $clock ?? static fn(): float => microtime( true );
		$this->sleep = $sleep ?? static function ( float $seconds ): void {
			usleep( (int) round( $seconds * 1000000 ) );
		};
		$this->last  = $last;
	}

	/**
	 * A throttle that carries on from the last-request times of an earlier batch.
	 *
	 * @param array<string, float> $state Times from state().
	 * @param callable|null        $clock Returns the time in seconds.
	 * @param callable|null        $sleep Sleeps for a number of seconds.
	 * @return self
	 */
	public static function from_state( array $state, ?callable $clock = null, ?callable $sleep = null ): self {
		return new self( $clock, $sleep, $state );
	}

	/**
	 * The last-request times, to pass to the next batch.
	 *
	 * @return array<string, float>
	 */
	public function state(): array {
		return $this->last;
	}

	/**
	 * Orders links round-robin by host, keeping each host's own order, so one host's links are not
	 * checked back to back.
	 *
	 * @template T of array{host: string}
	 * @param array[] $links The links due in a batch, each with a `host`.
	 * @return array[]
	 * @phpstan-param list<T> $links
	 * @phpstan-return list<T>
	 */
	public function order( array $links ): array {
		$by_host = array();
		foreach ( $links as $link ) {
			$by_host[ (string) $link['host'] ][] = $link;
		}
		$ordered = array();
		$rounds  = $by_host ? max( array_map( 'count', $by_host ) ) : 0;
		for ( $position = 0; $position < $rounds; ++$position ) {
			foreach ( $by_host as $queue ) {
				if ( isset( $queue[ $position ] ) ) {
					$ordered[] = $queue[ $position ];
				}
			}
		}
		return $ordered;
	}

	/**
	 * Waits until the host may be asked again. Returns false, without sleeping, when that moment is
	 * after the deadline, so the batch stops instead of overrunning.
	 *
	 * @param string $host     The host about to be requested.
	 * @param float  $deadline The batch's end, in the clock's seconds.
	 * @return bool True when the host may be requested now.
	 */
	public function wait( string $host, float $deadline ): bool {
		$now   = (float) ( $this->clock )();
		$ready = isset( $this->last[ $host ] ) ? max( $now, $this->last[ $host ] + $this->delay() ) : $now;
		if ( $ready > $deadline ) {
			return false;
		}
		if ( $ready > $now ) {
			( $this->sleep )( $ready - $now );
		}
		return true;
	}

	/**
	 * Records that the host has just had a request, so its next one waits for the delay.
	 *
	 * @param string $host The host.
	 */
	public function done( string $host ): void {
		$this->last[ $host ] = (float) ( $this->clock )();
	}

	/**
	 * The delay between two requests to one host: the perflinks_host_delay filter, never below one
	 * second.
	 *
	 * @return float Seconds.
	 */
	private function delay(): float {
		return max( self::MIN_DELAY, (float) apply_filters( 'perflinks_host_delay', self::MIN_DELAY ) );
	}
}
