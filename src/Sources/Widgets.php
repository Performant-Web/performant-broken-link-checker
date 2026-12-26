<?php
/**
 * Links in text, custom HTML and block widgets (SPEC §12 F11, read only).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Sources;

use Performant\BrokenLinkChecker\EventLog;
use Performant\BrokenLinkChecker\Lifecycle;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Deletes from our own table.

/**
 * The `widgets` source: instances placed in a sidebar, read from core's registered widget settings, 25 a
 * batch in the order block, custom_html, text, then instance number. The cursor is "<id_base>-<number>".
 */
final class Widgets {

	/**
	 * The widget types read, in order, with the setting that holds the HTML.
	 */
	private const TYPES = array(
		'block'       => 'content',
		'custom_html' => 'content',
		'text'        => 'text',
	);

	/**
	 * One batch of widget instances after the cursor.
	 *
	 * @param int|string $after The last "<id_base>-<number>" read; 0 to start.
	 * @param int        $limit Instances at most.
	 * @return array{objects: array<int, array<string, mixed>>, after: int|string, done: bool}
	 */
	public static function batch( $after, int $limit ): array {
		$start = ! $after;
		$all   = self::instances( $start );
		$rest  = array_values( array_filter( $all, fn( $item ) => self::position( $item['id_base'], $item['number'] ) > self::cursor( (string) $after ) ) );
		$take  = array_slice( $rest, 0, $limit );
		$out   = array();
		foreach ( $take as $item ) {
			if ( null === $item['html'] ) {
				EventLog::add( 'job', '', 0, 0, 'Widgets: skipped ' . $item['id_base'] . '-' . $item['number'] . ', its setting is not an array.' );
				continue;
			}
			$out[] = array(
				'object_type' => 'widget',
				'object_id'   => $item['number'],
				'field'       => $item['id_base'],
				'link_text'   => $item['title'],
				'html'        => $item['html'],
				'base_url'    => home_url( '/' ),
			);
		}
		$last = $take ? end( $take ) : null;
		return array(
			'objects' => $out,
			'after'   => $last ? $last['id_base'] . '-' . $last['number'] : $after,
			'done'    => count( $rest ) <= $limit,
		);
	}

	/**
	 * Remove the places of widgets not read in this pass.
	 *
	 * @param array<int, string> $seen Keys `widget:<number>:<id_base>` read in this pass.
	 */
	public static function prune( array $seen ): void {
		global $wpdb;
		$sql  = 'DELETE FROM %i WHERE object_type = %s';
		$args = array( Lifecycle::places_table(), 'widget' );
		if ( $seen ) {
			$sql .= " AND CONCAT( object_type, ':', object_id, ':', field ) NOT IN (" . implode( ', ', array_fill( 0, count( $seen ), '%s' ) ) . ')';
			$args = array_merge( $args, array_values( $seen ) );
		}
		$show = $wpdb->hide_errors();
		$wpdb->query( $wpdb->prepare( $sql, ...$args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is fixed text and placeholders built above.
		if ( $show ) {
			$wpdb->show_errors();
		}
	}

	/**
	 * Every placed instance of the three types, in reading order. An instance whose setting is not an
	 * array has `html` null; a whole option that is not an array is logged here, on the first batch only.
	 *
	 * @param bool $log Whether to log a bad option (the scan's first batch).
	 * @return array<int, array{id_base: string, number: int, title: string, html: string|null}>
	 */
	private static function instances( bool $log ): array {
		$placed = self::placed();
		$items  = array();
		foreach ( self::TYPES as $id_base => $field ) {
			$widget = self::widget_object( $id_base );
			if ( ! $widget ) {
				continue;
			}
			$option = get_option( $widget->option_name );
			if ( false !== $option && ! is_array( $option ) ) {
				if ( $log ) {
					EventLog::add( 'job', '', 0, 0, 'Widgets: skipped ' . $id_base . ', its setting is not an array.' );
				}
				continue;
			}
			$settings = (array) $widget->get_settings();
			ksort( $settings );
			foreach ( $settings as $number => $instance ) {
				if ( ! is_int( $number ) || ! isset( $placed[ $id_base . '-' . $number ] ) ) {
					continue;
				}
				$ok      = is_array( $instance );
				$items[] = array(
					'id_base' => $id_base,
					'number'  => $number,
					'title'   => $ok && is_string( $instance['title'] ?? null ) ? $instance['title'] : '',
					'html'    => $ok ? (string) ( is_scalar( $instance[ $field ] ?? '' ) ? $instance[ $field ] ?? '' : '' ) : null,
				);
			}
		}
		return $items;
	}

	/**
	 * The registered widget object of a type, or null.
	 *
	 * @param string $id_base The type.
	 */
	private static function widget_object( string $id_base ): ?\WP_Widget {
		global $wp_widget_factory;
		foreach ( $wp_widget_factory->widgets ?? array() as $widget ) {
			if ( $widget instanceof \WP_Widget && $widget->id_base === $id_base ) {
				return $widget;
			}
		}
		return null;
	}

	/**
	 * Widget ids placed in a sidebar that is on the site, as a set.
	 *
	 * @return array<string, true>
	 */
	private static function placed(): array {
		// The option itself: core's wp_get_sidebars_widgets() caches per request and Plugin Check forbids it.
		$set = array();
		foreach ( (array) get_option( 'sidebars_widgets', array() ) as $sidebar => $ids ) {
			if ( 'wp_inactive_widgets' === $sidebar || 'array_version' === $sidebar || 0 === strpos( (string) $sidebar, 'orphaned_widgets_' ) || ! is_array( $ids ) ) {
				continue;
			}
			foreach ( $ids as $id ) {
				$set[ (string) $id ] = true;
			}
		}
		return $set;
	}

	/**
	 * Sort position of an instance: type order, then number.
	 *
	 * @param string $id_base The type.
	 * @param int    $number  The instance number.
	 */
	private static function position( string $id_base, int $number ): int {
		$rank = (int) array_search( $id_base, array_keys( self::TYPES ), true );
		return $rank * 1000000000 + $number;
	}

	/**
	 * The position of a cursor, -1 for none.
	 *
	 * @param string $cursor "<id_base>-<number>".
	 */
	private static function cursor( string $cursor ): int {
		if ( ! preg_match( '/^(.+)-(\d+)$/', $cursor, $m ) || ! isset( self::TYPES[ $m[1] ] ) ) {
			return -1;
		}
		return self::position( $m[1], (int) $m[2] );
	}
}
