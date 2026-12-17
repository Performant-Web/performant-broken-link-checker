<?php
/**
 * Applies one check's outcome to a link: its status, failure count and next check (SPEC §6 F2, F3, Must never 1).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker;

/**
 * An external link is only called broken after three failed checks spread over at least 24 hours, so
 * one bad result never decides it (Decision 1). A success at any point clears the failures.
 */
final class Rechecks {

	/** Seconds from the first failure to the first recheck. */
	private const FIRST_RECHECK = HOUR_IN_SECONDS;

	/** Seconds from the first failure to the second recheck, and the minimum span before broken. */
	private const SECOND_RECHECK = DAY_IN_SECONDS;

	/** The fail_count column is a tinyint unsigned. */
	private const MAX_FAILS = 255;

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
		return $links->update_check( $link_id, self::apply( $link, $outcome, time() ) );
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
