<?php
/**
 * The one email about newly broken links, once a scan's rechecks settle (SPEC §6 F9).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker;

/**
 * Rechecks adds a link here when its status turns `broken`; the list is one option, not autoloaded, with
 * at most 500 ids and a counter past that (Must never 4). When a scan or the rechecks job ends and no link
 * is still failing, the list is sent as one email, if the owner switched it on, and emptied. A link that
 * is no longer broken by then is left out. When wp_mail fails, the list is kept with the error and sent at
 * the next settle point.
 */
final class Notifier {

	public const OPTION = 'perflinks_new_broken';

	public const MAX_IDS = 500;

	/** Links named in the email; the screen holds the rest. */
	public const MAX_LISTED = 20;

	/**
	 * Note a link that has just turned broken. Each id once; past 500 only the counter grows.
	 *
	 * @param int $link_id The link's id.
	 */
	public static function add( int $link_id ): void {
		$list = self::list();
		if ( in_array( $link_id, $list['ids'], true ) ) {
			return;
		}
		if ( count( $list['ids'] ) < self::MAX_IDS ) {
			$list['ids'][] = $link_id;
		} else {
			++$list['more'];
		}
		update_option( self::OPTION, $list, false );
	}

	/**
	 * The stored list: ids, more, and the last send's error and time (UTC), if it failed.
	 *
	 * @return array{ids: int[], more: int, error: string, failed_at: string}
	 */
	public static function list(): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		return array(
			'ids'       => array_values( array_map( 'intval', (array) ( $stored['ids'] ?? array() ) ) ),
			'more'      => (int) ( $stored['more'] ?? 0 ),
			'error'     => (string) ( $stored['error'] ?? '' ),
			'failed_at' => (string) ( $stored['failed_at'] ?? '' ),
		);
	}

	/**
	 * A settle point (a scan or the rechecks job ended): send the email when nothing is still failing.
	 *
	 * @return bool Whether an email was sent.
	 */
	public static function maybe_send(): bool {
		$list = self::list();
		if ( ! $list['ids'] && ! $list['more'] ) {
			return false;
		}
		$counts = ( new Links() )->counts();
		if ( ! empty( $counts['failed_once'] ) || ! empty( $counts['failed_twice'] ) ) {
			return false;
		}
		if ( ! Settings::get( 'email' ) ) {
			delete_option( self::OPTION );
			return false;
		}
		$broken = ( new Links() )->broken_among( $list['ids'] );
		$total  = count( $broken ) + $list['more'];
		if ( 0 === $total ) {
			delete_option( self::OPTION );
			return false;
		}
		if ( ! wp_mail( Settings::email_to(), self::subject( $total ), self::body( $broken, $total ) ) ) {
			$list['error']     = __( 'The email about new broken links could not be sent.', 'performant-broken-link-checker' );
			$list['failed_at'] = gmdate( 'Y-m-d H:i:s' );
			update_option( self::OPTION, $list, false );
			return false;
		}
		delete_option( self::OPTION );
		return true;
	}

	/**
	 * The subject: "[Site] N new broken links".
	 *
	 * @param int $total Links in the email.
	 */
	private static function subject( int $total ): string {
		return sprintf(
			/* translators: 1: site name, 2: number of links. */
			_n( '[%1$s] %2$d new broken link', '[%1$s] %2$d new broken links', $total, 'performant-broken-link-checker' ),
			self::site_name(),
			$total
		);
	}

	/**
	 * The plain-text body: at most 20 links with their first place, the rest counted, the screen's link.
	 *
	 * @param array<int, array<string, mixed>> $broken The links still broken, by id.
	 * @param int                              $total  Links in the email, the counted ones included.
	 */
	private static function body( array $broken, int $total ): string {
		$shown  = array_slice( $broken, 0, self::MAX_LISTED );
		$places = ( new Links() )->places_for( array_map( fn( $row ) => (int) $row['id'], $shown ) );
		$lines  = array(
			sprintf(
				/* translators: 1: site name, 2: number of links. */
				_n( 'The link checker on %1$s found %2$d link that is now broken:', 'The link checker on %1$s found %2$d links that are now broken:', $total, 'performant-broken-link-checker' ),
				self::site_name(),
				$total
			),
			'',
		);
		foreach ( $shown as $row ) {
			$lines[] = self::line( $row, $places[ (int) $row['id'] ][0] ?? array() );
		}
		if ( $total > count( $shown ) ) {
			/* translators: %d: number of links not listed. */
			$lines[] = sprintf( __( 'and %d more', 'performant-broken-link-checker' ), $total - count( $shown ) );
		}
		$lines[] = '';
		/* translators: %s: the Broken Links screen's address. */
		$lines[] = sprintf( __( 'See them all: %s', 'performant-broken-link-checker' ), Admin\LinksScreen::url() );
		$lines[] = '';
		$lines[] = __( 'You get this email because "Email me about new broken links" is ticked on that screen. Untick it to stop.', 'performant-broken-link-checker' );
		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * One link's line: its URL, then where it is (the post title, or the menu's name).
	 *
	 * @param array<string, mixed> $row   The link.
	 * @param array<string, mixed> $place Its first place, or none.
	 */
	private static function line( array $row, array $place ): string {
		$where = (string) ( $place['post_title'] ?? '' );
		if ( '' === $where ) {
			$where = (string) ( $place['menu_name'] ?? '' );
		}
		$url = (string) $row['url'];
		return '' === $where ? $url : $url . ' (' . wp_specialchars_decode( $where, ENT_QUOTES ) . ')';
	}

	/**
	 * The site's name as plain text.
	 */
	private static function site_name(): string {
		return wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
	}
}
