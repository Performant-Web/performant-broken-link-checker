<?php
/**
 * The event log (CORE C6): each request and each job's end, newest 200, in one option (SPEC §7).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker;

/**
 * Entries are buffered in memory and merged into the option once, at shutdown, so a batch of checks writes it once
 * and a request that logs nothing adds no hook and no query (SPEC §8). Hosts only: never a path or a query string.
 */
final class EventLog {

	public const OPTION      = 'perflinks_log';
	public const MAX_ENTRIES = 200;
	public const MAX_NOTE    = 200;

	/**
	 * Entries added in this request, oldest first.
	 *
	 * @var list<array{t: string, type: string, host: string, code: int, ms: int, note: string}>
	 */
	private static array $buffer = array();

	/**
	 * Add an entry; it is saved at shutdown.
	 *
	 * @param string $type `request` or `job`.
	 * @param string $host The host, or '' when there is none.
	 * @param int    $code The HTTP code, 0 when there is none.
	 * @param int    $ms   How long it took, in milliseconds.
	 * @param string $note A short note; cut to 200 characters.
	 */
	public static function add( string $type, string $host, int $code, int $ms, string $note ): void {
		if ( array() === self::$buffer && ! has_action( 'shutdown', array( self::class, 'flush' ) ) ) {
			add_action( 'shutdown', array( self::class, 'flush' ) );
		}
		self::$buffer[] = array(
			't'    => gmdate( 'Y-m-d H:i:s' ),
			'type' => $type,
			'host' => $host,
			'code' => $code,
			'ms'   => $ms,
			'note' => mb_substr( $note, 0, self::MAX_NOTE ),
		);
	}

	/**
	 * Merge the buffer into the option with one write, keeping the newest 200. The shutdown callback.
	 */
	public static function flush(): void {
		if ( array() === self::$buffer ) {
			return;
		}
		$entries      = array_merge( self::stored(), self::$buffer );
		self::$buffer = array();
		update_option( self::OPTION, array_slice( $entries, -self::MAX_ENTRIES ), false );
	}

	/**
	 * The newest entries saved, newest first.
	 *
	 * @param int $n How many.
	 * @return list<array<string, mixed>>
	 */
	public static function recent( int $n ): array {
		if ( $n < 1 ) {
			return array();
		}
		return array_reverse( array_slice( self::stored(), -$n ) );
	}

	/**
	 * The newest entries as lines for Copy diagnostics and Site Health, newest first:
	 * `<time> UTC  <type>  <code>  <ms> ms  <note>`. A request names only `internal` (this site's host) or
	 * `external`, never the other site's host, so the lines carry no address (CORE C8).
	 *
	 * @param int $n How many.
	 * @return list<string> The lines, or `No events yet.` when the log is empty.
	 */
	public static function lines( int $n ): array {
		$home  = (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_HOST );
		$lines = array();
		foreach ( self::recent( $n ) as $entry ) {
			$type = (string) ( $entry['type'] ?? '' );
			$code = (int) ( $entry['code'] ?? 0 );
			$note = (string) ( $entry['note'] ?? '' );
			if ( 'request' === $type ) {
				$note = ( (string) ( $entry['host'] ?? '' ) === $home ? 'internal' : 'external' ) . ', ' . $note;
			}
			$lines[] = sprintf(
				'%s UTC  %s  %s  %d ms  %s',
				(string) ( $entry['t'] ?? '' ),
				$type,
				0 === $code ? '-' : (string) $code,
				(int) ( $entry['ms'] ?? 0 ),
				$note
			);
		}
		return $lines ? $lines : array( 'No events yet.' );
	}

	/**
	 * A message with the query string removed from every URL in it.
	 *
	 * @param string $message The message.
	 */
	public static function clean( string $message ): string {
		return (string) preg_replace( '#(\bhttps?://[^\s?\#]*)[?\#]\S*#i', '$1', $message );
	}

	/**
	 * Drop the unsaved entries and the shutdown hook. For tests.
	 */
	public static function reset(): void {
		self::$buffer = array();
		remove_action( 'shutdown', array( self::class, 'flush' ) );
	}

	/**
	 * The saved entries, oldest first; a missing or malformed option is an empty log.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function stored(): array {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			return array();
		}
		return array_values( array_filter( $stored, 'is_array' ) );
	}
}
