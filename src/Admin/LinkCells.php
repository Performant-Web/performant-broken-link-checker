<?php
/**
 * The cells of the results screen: status, places, dates.
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Admin;

use Performant\BrokenLinkChecker\Places;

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
	 * One place: where the link is (linked to its edit screen when there is one), then what is shown after it.
	 *
	 * @param array<string, mixed> $place A row of Links::places_for().
	 */
	private static function place( array $place ): string {
		$type = (string) $place['object_type'];
		$text = '' !== (string) $place['link_text'] ? ' ' . esc_html( sprintf( /* translators: %s: the link's text. */ __( '“%s”', 'performant-broken-link-checker' ), (string) $place['link_text'] ) ) : '';
		if ( 'menu_item' === $type ) {
			/* translators: %s: a navigation menu's name. */
			$where = sprintf( __( 'Menu: %s', 'performant-broken-link-checker' ), (string) $place['menu_name'] );
			return self::anchor( admin_url( 'nav-menus.php?action=edit&menu=' . (int) $place['menu_id'] ), $where ) . $text;
		}
		if ( in_array( $type, Places::READ_ONLY_TYPES, true ) ) {
			return self::read_only( $type, $place ) . $text;
		}
		$title = self::title( (string) $place['post_title'] );
		// The edit URL is built here rather than with get_edit_post_link(), which would load each post: one query per row.
		$html = self::anchor( admin_url( 'post.php?action=edit&post=' . (int) $place['object_id'] ), $title );
		$kind = self::media_label( (string) ( $place['field'] ?? '' ) );
		if ( '' !== $kind && '' === (string) $place['link_text'] ) {
			return $html . ' ' . esc_html( $kind );
		}
		return $html . ( 'embed_block' === ( $place['field'] ?? '' ) ? ' ' . esc_html( $kind ) : $text );
	}

	/**
	 * A place we only read: its label, linked to where the user edits it, then "(edit it there)".
	 *
	 * @param string               $type  One of Places::READ_ONLY_TYPES.
	 * @param array<string, mixed> $place The place.
	 */
	private static function read_only( string $type, array $place ): string {
		$title = self::title( (string) ( $place['parent_title'] ?? '' ) );
		if ( 'comment' === $type ) {
			/* translators: %s: the title of the post a comment is on. */
			$html = self::anchor( admin_url( 'comment.php?action=editcomment&c=' . (int) $place['object_id'] ), sprintf( __( 'Comment on %s', 'performant-broken-link-checker' ), $title ) );
		} elseif ( 'postmeta' === $type ) {
			/* translators: %s: the title of the post a custom field belongs to. */
			$html = self::anchor( admin_url( 'post.php?action=edit&post=' . (int) ( $place['parent_id'] ?? 0 ) ), sprintf( __( 'Custom field on %s', 'performant-broken-link-checker' ), $title ) );
		} elseif ( 'widget' === $type ) {
			$html = self::anchor( admin_url( 'widgets.php' ), __( 'Widget', 'performant-broken-link-checker' ) );
		} else {
			$html = self::anchor( admin_url( 'site-editor.php?postType=wp_template_part&postId=' . rawurlencode( get_stylesheet() . '//' . (string) ( $place['field'] ?? '' ) ) . '&canvas=edit' ), __( 'Template part', 'performant-broken-link-checker' ) );
		}
		return $html . ' ' . esc_html__( '(edit it there)', 'performant-broken-link-checker' );
	}

	/**
	 * What a media tag or embed block is called, or empty for ordinary content.
	 *
	 * @param string $field The place's field.
	 */
	private static function media_label( string $field ): string {
		$labels = array(
			'media:iframe' => __( 'Embedded frame', 'performant-broken-link-checker' ),
			'media:video'  => __( 'Video', 'performant-broken-link-checker' ),
			'media:audio'  => __( 'Audio', 'performant-broken-link-checker' ),
			'media:source' => __( 'Embedded media', 'performant-broken-link-checker' ),
			'embed_block'  => __( 'Embed block (edit it in the editor)', 'performant-broken-link-checker' ),
		);
		return $labels[ $field ] ?? '';
	}

	/**
	 * A title, or "(no title)".
	 *
	 * @param string $title The title.
	 */
	private static function title( string $title ): string {
		return '' !== $title ? $title : __( '(no title)', 'performant-broken-link-checker' );
	}

	/**
	 * An underlined link.
	 *
	 * @param string $url  The address.
	 * @param string $text The text, unescaped.
	 */
	private static function anchor( string $url, string $text ): string {
		return sprintf( '<a href="%s"%s>%s</a>', esc_url( $url ), self::LINK_STYLE, esc_html( $text ) );
	}
}
