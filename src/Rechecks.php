<?php
/**
 * Applies one check's outcome to a link, and runs the rechecks when they come due (SPEC §6 F2, F3, Must never 1, 4, 7).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker;

/**
 * An external link is only called broken after three failed checks spread over at least 24 hours, so
 * one bad result never decides it (Decision 1). A success at any point clears the failures.
 *
 * The rechecks run as the `rechecks` job, started by one single WP-Cron event at the earliest next_check,
 * so a site with nothing due runs nothing (design-guidance 8). They check links through the scan's path.
 */
final class Rechecks {

	public const EVENT         = 'perflinks_rechecks_due';
	public const JOB           = 'rechecks';
	public const TIME_LIMIT    = 20;
	public const LINKS_PER_RUN = 25;

	/**
	 * The clock, Unix seconds; null for time(). Tests inject a fake.
	 *
	 * @var callable|null
	 */
	private static $clock = null;

	/** Seconds from the first failure to the first recheck. */
	private const FIRST_RECHECK = HOUR_IN_SECONDS;

	/** Seconds from the first failure to the second recheck, and the minimum span before broken. */
	private const SECOND_RECHECK = DAY_IN_SECONDS;

	/** The fail_count column is a tinyint unsigned. */
	private const MAX_FAILS = 255;

	/**
	 * Register the job and hook the event. Adds hooks only: no query.
	 */
	public static function register(): void {
		Jobs::register(
			self::JOB,
			array(
				'callback'   => array( self::class, 'run_batch' ),
				'time_limit' => self::TIME_LIMIT,
			)
		);
		add_action( self::EVENT, array( self::class, 'on_due' ) );
	}

	/**
	 * Use this clock instead of time(). For tests; null restores the real one.
	 *
	 * @param callable|null $clock Returns the time in Unix seconds.
	 */
	public static function use_clock( ?callable $clock ): void {
		self::$clock = $clock;
	}

	/**
	 * The event: start the rechecks job, unless a scan is running (its end schedules the event again).
	 */
	public static function on_due(): void {
		if ( Scanner::status()['running'] ) {
			return;
		}
		Jobs::start( self::JOB );
	}

	/**
	 * One batch of the job: the links due now, at most 25, checked as a scan checks them.
	 *
	 * @param array<string, mixed> $state    The state the last batch returned.
	 * @param float                $deadline When the batch must end, as a microtime.
	 * @return array{state: array<string, mixed>, done: bool, progress: array{done: int, total: int}}
	 */
	public static function run_batch( array $state, float $deadline ): array {
		$done = (int) ( $state['done'] ?? 0 );
		$due  = ( new Links() )->due( self::LINKS_PER_RUN, self::stamp( self::now() ) );
		if ( $due ) {
			$done += count( $due ) - count( Scanner::check_links( $due, $deadline ) );
		} else {
			self::schedule();
			// The job ends: a settle point for the email about new broken links (F9).
			Notifier::maybe_send();
		}
		return array(
			'state'    => array( 'done' => $done ),
			'done'     => ! $due,
			'progress' => array(
				'done'  => $done,
				'total' => $done,
			),
		);
	}

	/**
	 * Schedule the event at the earliest next_check, replacing any other; none when nothing is due.
	 */
	public static function schedule(): void {
		wp_clear_scheduled_hook( self::EVENT );
		$next = ( new Links() )->next_due();
		$time = null === $next ? null : self::parse( $next );
		if ( null !== $time ) {
			wp_schedule_single_event( $time, self::EVENT );
		}
	}

	/**
	 * Deactivation: remove the event on the current site. The links keep their next_check (SPEC §10).
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::EVENT );
	}

	/**
	 * Decides the fields to write for a link after one outcome. Pure: the time is passed in.
	 *
	 * @param array<string, mixed> $link    The link as Links::get() returns it.
	 * @param array<string, mixed> $outcome What Classifier or InternalResolver returned.
	 * @param int                  $now     The current time, Unix seconds.
	 * @return array<string, mixed> status, http_code, reason, fail_count, first_failed, last_checked, next_check, final_url.
	 */
	public static function apply( array $link, array $outcome, int $now ): array {
		$kind   = (string) $outcome['outcome'];
		$fields = array(
			'status'       => 'unverified',
			'http_code'    => (int) $outcome['code'],
			'reason'       => (string) $outcome['reason'],
			'fail_count'   => 0,
			'first_failed' => null,
			'last_checked' => self::stamp( $now ),
			'next_check'   => null,
			'final_url'    => null,
		);

		if ( 'ok' === $kind || 'redirect' === $kind ) {
			$fields['status']    = 'ok' === $kind ? 'ok' : 'redirected';
			$fields['final_url'] = isset( $outcome['final_url'] ) ? (string) $outcome['final_url'] : null;
			return $fields;
		}

		// A refusal or an unclear answer is not a failure: it neither counts nor schedules a recheck.
		if ( ! in_array( $kind, array( 'not_found', 'server_error' ), true ) ) {
			return $fields;
		}

		$fails = min( self::MAX_FAILS, (int) ( $link['fail_count'] ?? 0 ) + 1 );
		$first = self::first_failure( $link, $now );

		$fields['fail_count']   = $fails;
		$fields['first_failed'] = self::stamp( $first );

		if ( 'internal' === ( $link['kind'] ?? '' ) ) {
			// The target is known to be gone, so there is nothing to recheck.
			$fields['status'] = 'broken';
			return $fields;
		}

		return self::external_failure( $fields, $kind, $fails, $first, $now );
	}

	/**
	 * Records one outcome against a stored link.
	 *
	 * @param int                  $link_id The link's id.
	 * @param array<string, mixed> $outcome What Classifier or InternalResolver returned.
	 * @return int Rows updated (0 or 1); 0 when the link does not exist.
	 */
	public static function record( int $link_id, array $outcome ): int {
		$links = new Links();
		$link  = $links->get( $link_id );
		if ( ! $link ) {
			return 0;
		}
		$fields  = self::apply( $link, $outcome, self::now() );
		$updated = $links->update_check( $link_id, $fields );
		if ( $updated && null !== $fields['next_check'] ) {
			self::schedule_by( (string) $fields['next_check'] );
		}
		if ( $updated && 'broken' === $fields['status'] && 'broken' !== ( $link['status'] ?? '' ) ) {
			Notifier::add( $link_id );
		}
		return $updated;
	}

	/**
	 * Move the event earlier when a link is now due before it; nothing when it is already as early.
	 *
	 * @param string $next_check UTC time, `Y-m-d H:i:s`.
	 */
	private static function schedule_by( string $next_check ): void {
		$time      = self::parse( $next_check );
		$scheduled = wp_next_scheduled( self::EVENT );
		if ( null === $time || ( false !== $scheduled && $scheduled <= $time ) ) {
			return;
		}
		wp_clear_scheduled_hook( self::EVENT );
		wp_schedule_single_event( $time, self::EVENT );
	}

	/**
	 * The time, from the injected clock or time().
	 */
	private static function now(): int {
		return null === self::$clock ? time() : (int) ( self::$clock )();
	}

	/**
	 * The status and next check of an external link after a failure, given its failure count.
	 *
	 * @param array<string, mixed> $fields The fields so far.
	 * @param string               $kind   not_found or server_error.
	 * @param int                  $fails  Failures so far, this one included.
	 * @param int                  $first  Unix time of the first failure in this run.
	 * @param int                  $now    The current time, Unix seconds.
	 * @return array<string, mixed>
	 */
	private static function external_failure( array $fields, string $kind, int $fails, int $first, int $now ): array {
		if ( 1 === $fails ) {
			$fields['status']     = 'failed_once';
			$fields['next_check'] = self::stamp( $first + self::FIRST_RECHECK );
			return $fields;
		}

		$fields['status']     = 'failed_twice';
		$fields['next_check'] = self::stamp( $first + self::SECOND_RECHECK );
		if ( $fails >= 3 && $now - $first >= self::SECOND_RECHECK ) {
			$fields['status']     = 'not_found' === $kind ? 'broken' : 'server_error';
			$fields['next_check'] = null;
		}
		return $fields;
	}

	/**
	 * When the failures began: the stored first failure while the count runs, otherwise now.
	 *
	 * @param array<string, mixed> $link The link as stored.
	 * @param int                  $now  The current time, Unix seconds.
	 * @return int Unix seconds.
	 */
	private static function first_failure( array $link, int $now ): int {
		$stored = isset( $link['first_failed'] ) ? self::parse( (string) $link['first_failed'] ) : null;
		if ( (int) ( $link['fail_count'] ?? 0 ) > 0 && null !== $stored ) {
			return $stored;
		}
		return $now;
	}

	/**
	 * A Unix time as the table stores it: UTC, `Y-m-d H:i:s`.
	 *
	 * @param int $timestamp Unix seconds.
	 */
	private static function stamp( int $timestamp ): string {
		return gmdate( 'Y-m-d H:i:s', $timestamp );
	}

	/**
	 * A stored UTC time as Unix seconds, or null when it is not one.
	 *
	 * @param string $stamp `Y-m-d H:i:s`, UTC.
	 */
	private static function parse( string $stamp ): ?int {
		$date = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $stamp, new \DateTimeZone( 'UTC' ) );
		return false === $date ? null : $date->getTimestamp();
	}
}
