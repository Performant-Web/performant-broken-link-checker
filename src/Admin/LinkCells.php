<?php
/**
 * The cells of the results screen: status, places, dates.
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * How LinksTable draws a row's cells, as escaped HTML. Kept apart so LinksTable stays a list
 * (its queries, tabs, paging and bulk actions) and each cell can be read and tested on its own.
 */
final class LinkCells {

	/**
	 * The most places listed in a row before "and N more".
	 */
	public const PLACES_SHOWN = 3;

	/**
	 * Underlines a place link. WordPress's admin styles remove link underlines, so the link would
	 * differ from the text beside it by colour only (axe link-in-text-block, #84). Inline because
	 * the screen has no stylesheet of its own.
	 */
	private const LINK_STYLE = ' style="text-decoration: underline"';

	/**
	 * The status's label, its reason and the HTTP code.
	 *
	 * @param array<string, mixed> $item The row.
	 */
	public static function status( array $item ): string {
		$html = '<strong>' . esc_html( self::status_label( (string) $item['status'] ) ) . '</strong>';
		$code = (int) $item['http_code'];
		if ( '' !== (string) $item['reason'] ) {
			$html .= '<br>' . esc_html( (string) $item['reason'] );
		}
		if ( 0 !== $code ) {
			/* translators: %d: an HTTP status code. */
			$html .= '<br>' . esc_html( sprintf( __( 'HTTP %d', 'performant-broken-link-checker' ), $code ) );
		}
		return $html;
	}

	/**
	 * Where the link appears: up to three places, then "and N more".
	 *
	 * @param array<int, array<string, mixed>> $places The row's places, from Links::places_for().
	 */
	public static function places( array $places ): string {
		$lines = array_map( array( self::class, 'place' ), array_slice( $places, 0, self::PLACES_SHOWN ) );
		$more  = count( $places ) - self::PLACES_SHOWN;
		if ( $more > 0 ) {
			/* translators: %s: how many more places. */
			$lines[] = esc_html( sprintf( __( 'and %s more', 'performant-broken-link-checker' ), number_format_i18n( $more ) ) );
		}
		return implode( '<br>', $lines );
	}

	/**
	 * When the link first failed, or a dash.
	 *
	 * @param array<string, mixed> $item The row.
	 */
	public static function first_failed( array $item ): string {
		return esc_html( empty( $item['first_failed'] ) ? '—' : self::date( (string) $item['first_failed'] ) );
	}

	/**
	 * When it was last checked and, for a failing link, how many times it failed.
	 *
	 * @param array<string, mixed> $item The row.
	 */
	public static function checked( array $item ): string {
		if ( empty( $item['last_checked'] ) ) {
			return esc_html__( 'Not checked yet', 'performant-broken-link-checker' );
		}
		/* translators: %s: a date and time. */
		$text = sprintf( __( 'Last checked %s', 'performant-broken-link-checker' ), self::date( (string) $item['last_checked'] ) );
		if ( in_array( $item['status'], LinksTable::FAILING, true ) ) {
			$fails = (int) $item['fail_count'];
			/* translators: %s: how many times the link failed. */
			$text .= ', ' . sprintf( _n( 'failed %s time', 'failed %s times', $fails, 'performant-broken-link-checker' ), number_format_i18n( $fails ) );
		}
		return esc_html( $text );
	}

	/**
	 * A status's label.
	 *
	 * @param string $status A status from SPEC §6 F3.
	 */
	public static function status_label( string $status ): string {
		$labels = array(
			'failed_once'  => __( 'Failed once', 'performant-broken-link-checker' ),
			'failed_twice' => __( 'Failed twice', 'performant-broken-link-checker' ),
			'broken'       => __( 'Broken', 'performant-broken-link-checker' ),
			'server_error' => __( 'Server error', 'performant-broken-link-checker' ),
			'unverified'   => __( 'Could not verify', 'performant-broken-link-checker' ),
			'redirected'   => __( 'Redirected', 'performant-broken-link-checker' ),
			'ok'           => __( 'OK', 'performant-broken-link-checker' ),
		);
		return $labels[ $status ] ?? __( 'Not checked yet', 'performant-broken-link-checker' );
	}

	/**
	 * A stored UTC time in the site's time zone and formats. Public because the empty-results text
	 * of LinksTable shows the last scan's finish time too.
	 *
	 * @param string $utc `Y-m-d H:i:s` in UTC.
	 */
	public static function date( string $utc ): string {
		$time = strtotime( $utc . ' UTC' );
		return false === $time ? '—' : (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time );
	}

	/**
	 * One place: a post's title linked to its edit screen, or a menu's name; then the link text.
	 *
	 * @param array<string, mixed> $place A row of Links::places_for().
	 */
	private static function place( array $place ): string {
		if ( 'menu_item' === $place['object_type'] ) {
			/* translators: %s: a navigation menu's name. */
			$where = sprintf( __( 'Menu: %s', 'performant-broken-link-checker' ), (string) $place['menu_name'] );
			$html  = sprintf( '<a href="%s"%s>%s</a>', esc_url( admin_url( 'nav-menus.php?action=edit&menu=' . (int) $place['menu_id'] ) ), self::LINK_STYLE, esc_html( $where ) );
		} else {
			$title = '' !== (string) $place['post_title'] ? (string) $place['post_title'] : __( '(no title)', 'performant-broken-link-checker' );
			// The edit URL is built here rather than with get_edit_post_link(), which would load each post: one query per row.
			$html = sprintf( '<a href="%s"%s>%s</a>', esc_url( admin_url( 'post.php?action=edit&post=' . (int) $place['object_id'] ) ), self::LINK_STYLE, esc_html( $title ) );
		}
		if ( '' !== (string) $place['link_text'] ) {
			/* translators: %s: the link's text. */
			$html .= ' ' . esc_html( sprintf( __( '“%s”', 'performant-broken-link-checker' ), (string) $place['link_text'] ) );
		}
		return $html;
	}
}
