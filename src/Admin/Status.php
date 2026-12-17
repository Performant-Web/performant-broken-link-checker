<?php
/**
 * The status line, the cap notices and the Copy diagnostics box on Tools → Broken Links.
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Admin;

use Performant\BrokenLinkChecker\Diagnostics;
use Performant\BrokenLinkChecker\Links;
use Performant\BrokenLinkChecker\Scanner;

/**
 * SPEC §6 F8 on our screen: one plain line under the title (the last scan and the counts), a warning
 * when a cap is reached, and Copy diagnostics (CORE C8) at the bottom. Read-only.
 */
final class Status {

	/**
	 * The status line, and a warning for each cap reached. Reuses the tabs' counts; adds at most the
	 * two row counts of the cap check.
	 *
	 * @param Links              $links  The data access.
	 * @param array<string, int> $counts Links::counts().
	 */
	public static function render( Links $links, array $counts ): void {
		echo '<p class="perflinks-status">' . esc_html( self::line( $counts ) ) . '</p>';
		foreach ( $links->at_cap() as $table ) {
			printf( '<div class="notice notice-warning"><p>%s</p></div>', esc_html( self::cap_message( $links, $table ) ) );
		}
	}

	/**
	 * The Copy diagnostics box: a read-only textarea and, with JavaScript, a Copy button.
	 *
	 * @param Diagnostics $diagnostics The facts.
	 */
	public static function render_diagnostics( Diagnostics $diagnostics ): void {
		echo '<details class="perflinks-diagnostics" style="clear:both;margin-top:24px;"><summary>' . esc_html__( 'Copy diagnostics', 'performant-broken-link-checker' ) . '</summary>';
		echo '<p><label for="perflinks-diagnostics">' . esc_html__( 'Paste this into a support request. It holds no links, post titles or ignore-list entries.', 'performant-broken-link-checker' ) . '</label></p>';
		printf( '<textarea id="perflinks-diagnostics" class="large-text code" rows="16" readonly>%s</textarea>', esc_textarea( $diagnostics->text() ) );
		printf(
			'<p><button type="button" class="button" id="perflinks-copy-diagnostics" data-copied="%1$s" hidden>%2$s</button> <span id="perflinks-diagnostics-copied" aria-live="polite"></span></p>',
			esc_attr__( 'Copied.', 'performant-broken-link-checker' ),
			esc_html__( 'Copy', 'performant-broken-link-checker' )
		);
		echo '</details>';
	}

	/**
	 * "Last scan: <date> · <N> links · <B> broken · <U> could not verify".
	 *
	 * @param array<string, int> $counts Rows per status, ignored rows left out.
	 */
	private static function line( array $counts ): string {
		return sprintf(
			/* translators: 1: the last scan, 2: links, 3: broken links, 4: links that could not be verified. */
			__( '%1$s · %2$s links · %3$s broken · %4$s could not verify', 'performant-broken-link-checker' ),
			self::when(),
			number_format_i18n( array_sum( $counts ) ),
			number_format_i18n( $counts['broken'] ?? 0 ),
			number_format_i18n( $counts['unverified'] ?? 0 )
		);
	}

	/**
	 * "Scan running", "Last scan: <date>" (with "(cancelled)"), or "No scan has run yet".
	 */
	private static function when(): string {
		if ( Scanner::status()['running'] ) {
			return __( 'Scan running', 'performant-broken-link-checker' );
		}
		$last = get_option( Scanner::LAST_SCAN );
		$time = is_array( $last ) ? strtotime( (string) ( $last['finished'] ?? '' ) . ' UTC' ) : false;
		if ( false === $time ) {
			return __( 'No scan has run yet', 'performant-broken-link-checker' );
		}
		/* translators: %s: the date and time the last scan ended. */
		$when = sprintf( __( 'Last scan: %s', 'performant-broken-link-checker' ), (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time ) );
		return empty( $last['cancelled'] ) ? $when : $when . ' ' . __( '(cancelled)', 'performant-broken-link-checker' );
	}

	/**
	 * The warning for a reached cap, with the fix (SPEC §7 Caps).
	 *
	 * @param Links  $links The data access.
	 * @param string $table `links` or `places`.
	 */
	private static function cap_message( Links $links, string $table ): string {
		$rows = number_format_i18n( $links->count_rows( $table ) );
		$cap  = number_format_i18n( $links->max( $table ) );
		if ( 'links' === $table ) {
			/* translators: 1: links stored, 2: the most links stored, 3: the filter's name. */
			return sprintf( __( 'The link limit is reached (%1$s of %2$s links): new links are not being found. Ignore sites you don\'t need checked, or raise the limit with the %3$s filter.', 'performant-broken-link-checker' ), $rows, $cap, 'perflinks_max_links' );
		}
		/* translators: 1: places stored, 2: the most places stored, 3: the filter's name. */
		return sprintf( __( 'The place limit is reached (%1$s of %2$s places): new links are not being found. Ignore sites you don\'t need checked, or raise the limit with the %3$s filter.', 'performant-broken-link-checker' ), $rows, $cap, 'perflinks_max_places' );
	}
}
