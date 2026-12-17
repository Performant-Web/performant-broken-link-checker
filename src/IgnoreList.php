<?php
/**
 * The ignore list: URLs and sites never checked (SPEC §6 F6).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker;

/**
 * Stores up to 1,000 URLs and 1,000 hosts in one option that is not autoloaded, and keeps the links
 * table's `ignored` column in step with it. A host entry covers that host and its subdomains. An ignored
 * link is never contacted (Must never 7): the scan and the rechecks skip what matches().
 */
final class IgnoreList {

	public const OPTION = 'perflinks_ignore';
	public const MAX    = 1000;

	/**
	 * Why the last add was refused: `full`, `invalid`, or ''.
	 *
	 * @var string
	 */
	private static string $error = '';

	/**
	 * Every entry.
	 *
	 * @return array{urls: string[], hosts: string[]}
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		return array(
			'urls'  => array_values( array_map( 'strval', (array) ( $stored['urls'] ?? array() ) ) ),
			'hosts' => array_values( array_map( 'strval', (array) ( $stored['hosts'] ?? array() ) ) ),
		);
	}

	/**
	 * Entries of both kinds.
	 */
	public static function count(): int {
		$all = self::all();
		return count( $all['urls'] ) + count( $all['hosts'] );
	}

	/**
	 * Ignore one URL, normalised as the scan stores it, and mark its link ignored.
	 *
	 * @param string $url A web address.
	 * @return bool False when it is not a web address or the list is full.
	 */
	public static function add_url( string $url ): bool {
		self::$error = 'invalid';
		$url         = Extractor::url_from_attribute( trim( $url ), home_url( '/' ) );
		return null !== $url && self::add( 'urls', $url );
	}

	/**
	 * Ignore a site and its subdomains, and mark their links ignored.
	 *
	 * @param string $host A host such as `example.com`, or a URL whose host is taken.
	 * @return bool False when it is neither or the list is full.
	 */
	public static function add_host( string $host ): bool {
		$host = self::host_from_input( $host );
		return null !== $host && self::add( 'hosts', $host );
	}

	/**
	 * Stop ignoring a URL; its link is checked again unless a host entry still covers it.
	 *
	 * @param string $url A stored entry.
	 * @return bool False when it was not on the list.
	 */
	public static function remove_url( string $url ): bool {
		return self::remove( 'urls', trim( $url ) );
	}

	/**
	 * Stop ignoring a host; its links are checked again unless another entry still covers them.
	 *
	 * @param string $host A stored entry.
	 * @return bool False when it was not on the list.
	 */
	public static function remove_host( string $host ): bool {
		return self::remove( 'hosts', strtolower( trim( $host ) ) );
	}

	/**
	 * Whether an entry covers this link.
	 *
	 * @param string $url  The link's normalised URL.
	 * @param string $host The link's host.
	 */
	public static function matches( string $url, string $host ): bool {
		$all = self::all();
		if ( in_array( $url, $all['urls'], true ) ) {
			return true;
		}
		$host = strtolower( (string) preg_replace( '/:\d+$/', '', trim( $host ) ) );
		foreach ( $all['hosts'] as $entry ) {
			if ( self::host_covers( $entry, $host ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Why the last add was refused: `full`, `invalid`, or '' when it wasn't.
	 */
	public static function last_error(): string {
		return self::$error;
	}

	/**
	 * Add an entry, then mark the links it covers.
	 *
	 * @param string $kind  `urls` or `hosts`.
	 * @param string $entry The normalised entry.
	 */
	private static function add( string $kind, string $entry ): bool {
		self::$error = '';
		$all         = self::all();
		if ( in_array( $entry, $all[ $kind ], true ) ) {
			return true;
		}
		if ( count( $all[ $kind ] ) >= self::MAX ) {
			self::$error = 'full';
			return false;
		}
		$all[ $kind ][] = $entry;
		update_option( self::OPTION, $all, false );
		$links = new Links();
		$rows  = 'urls' === $kind ? $links->find_by_urls( array( $entry ) ) : $links->find_by_host( $entry );
		$links->set_ignored( array_map( 'intval', array_column( $rows, 'id' ) ), true );
		return true;
	}

	/**
	 * Remove an entry, then unmark the links no other entry covers. Their status stays until the next check.
	 *
	 * @param string $kind  `urls` or `hosts`.
	 * @param string $entry The entry.
	 */
	private static function remove( string $kind, string $entry ): bool {
		$all = self::all();
		$at  = array_search( $entry, $all[ $kind ], true );
		if ( false === $at ) {
			return false;
		}
		array_splice( $all[ $kind ], (int) $at, 1 );
		update_option( self::OPTION, $all, false );
		$links = new Links();
		$rows  = 'urls' === $kind ? $links->find_by_urls( array( $entry ) ) : $links->find_by_host( $entry );
		$free  = array();
		foreach ( $rows as $row ) {
			if ( ! self::matches( (string) $row['url'], (string) $row['host'] ) ) {
				$free[] = (int) $row['id'];
			}
		}
		$links->set_ignored( $free, false );
		return true;
	}

	/**
	 * The host of a bare host or a web address, lower-cased and without a port; null for anything else.
	 *
	 * @param string $input What the owner typed.
	 */
	private static function host_from_input( string $input ): ?string {
		self::$error = 'invalid';
		$input       = strtolower( trim( $input ) );
		if ( str_contains( $input, '://' ) ) {
			$url   = Extractor::url_from_attribute( $input, '' );
			$input = null === $url ? '' : (string) wp_parse_url( $url, PHP_URL_HOST );
		}
		$input = rtrim( $input, '.' );
		if ( strlen( $input ) > 191 || ! preg_match( '/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*$/', $input ) ) {
			return null;
		}
		self::$error = '';
		return $input;
	}

	/**
	 * Whether a host entry covers a host: the same host or one of its subdomains.
	 *
	 * @param string $entry A host entry.
	 * @param string $host  A lower-cased host.
	 */
	private static function host_covers( string $entry, string $host ): bool {
		return $host === $entry || str_ends_with( $host, '.' . $entry );
	}
}
