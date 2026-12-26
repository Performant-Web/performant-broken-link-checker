<?php
/**
 * Links in block-theme template parts (SPEC §12 F11, read only).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Sources;

use Performant\BrokenLinkChecker\EventLog;
use Performant\BrokenLinkChecker\Lifecycle;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Deletes from our own table.

/**
 * The `template_parts` source: the active block theme's template parts as core resolves them (theme files
 * and saved customisations), 25 a batch by slug. A classic theme has none.
 */
final class TemplateParts {

	/**
	 * One batch of template parts after the last slug.
	 *
	 * @param int|string $after The last slug read; 0 to start.
	 * @param int        $limit Parts at most.
	 * @return array{objects: array<int, array<string, mixed>>, after: int|string, done: bool}
	 */
	public static function batch( $after, int $limit ): array {
		$parts = array();
		if ( wp_is_block_theme() ) {
			foreach ( (array) get_block_templates( array(), 'wp_template_part' ) as $part ) {
				$parts[ (string) $part->slug ] = $part;
			}
			ksort( $parts, SORT_STRING );
		}
		$rest = array_filter( $parts, fn( $slug ) => ! $after || strcmp( (string) $slug, (string) $after ) > 0, ARRAY_FILTER_USE_KEY );
		$take = array_slice( $rest, 0, $limit, true );
		$out  = array();
		foreach ( $take as $slug => $part ) {
			if ( ! is_string( $part->content ) ) { // @phpstan-ignore function.alreadyNarrowedType (a filter may return anything)
				EventLog::add( 'job', '', 0, 0, 'Template parts: skipped ' . $slug . ', its content is not a string.' );
				continue;
			}
			$out[] = array(
				'object_type' => 'template_part',
				'object_id'   => (int) ( $part->wp_id ?? 0 ),
				'field'       => substr( (string) $slug, 0, 40 ),
				'link_text'   => (string) $part->title,
				'html'        => $part->content,
				'base_url'    => home_url( '/' ),
			);
		}
		return array(
			'objects' => $out,
			'after'   => $take ? (string) array_key_last( $take ) : $after,
			'done'    => count( $rest ) <= $limit,
		);
	}

	/**
	 * Remove the places of template parts not read in this pass (all of them on a classic theme).
	 *
	 * @param array<int, string> $seen Keys `template_part:<id>:<slug>` read in this pass.
	 */
	public static function prune( array $seen ): void {
		global $wpdb;
		$sql  = 'DELETE FROM %i WHERE object_type = %s';
		$args = array( Lifecycle::places_table(), 'template_part' );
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
}
