<?php
/**
 * Links in approved comments (SPEC §12 F10, read only).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Sources;

use Performant\BrokenLinkChecker\ExcludedCategories;
use Performant\BrokenLinkChecker\Lifecycle;
use Performant\BrokenLinkChecker\Places;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Reads ids in id order, past the last one read; deletes from our own tables.

/**
 * The `comments` source: approved comments on published scanned posts, 25 a batch by comment id. The
 * commenter's website field is not read. Saving a comment does nothing; deleting one removes its places.
 */
final class Comments {

	/**
	 * Hook the deletion cleanup. Adds an action only; no query on any other request.
	 */
	public static function register(): void {
		add_action( 'deleted_comment', array( self::class, 'on_deleted_comment' ) );
	}

	/**
	 * One batch of comments after the last id read.
	 *
	 * @param int|string $after The last comment id read.
	 * @param int        $limit Comments at most.
	 * @return array{objects: array<int, array<string, mixed>>, after: int, done: bool}
	 */
	public static function batch( $after, int $limit ): array {
		global $wpdb;
		$types = Places::post_types();
		$rows  = array();
		if ( $types ) {
			[ $not, $not_args ] = ExcludedCategories::not_in_sql( 'po' );
			$in                 = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
			$sql                = "SELECT c.comment_ID, c.comment_content, c.comment_post_ID FROM %i c JOIN %i po ON po.ID = c.comment_post_ID
				WHERE c.comment_ID > %d AND c.comment_approved = '1' AND c.comment_type IN ('comment', '') AND po.post_status = 'publish' AND po.post_type IN ({$in}){$not}
				ORDER BY c.comment_ID ASC LIMIT %d";
			$rows               = (array) $wpdb->get_results( $wpdb->prepare( $sql, ...array_merge( array( $wpdb->comments, $wpdb->posts, (int) $after ), $types, $not_args, array( $limit ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is fixed text and placeholders built above.
		}
		$objects = array();
		foreach ( $rows as $row ) {
			$objects[] = array(
				'object_type' => 'comment',
				'object_id'   => (int) $row['comment_ID'],
				'field'       => 'comment_content',
				'html'        => (string) $row['comment_content'],
				'base_url'    => (string) get_permalink( (int) $row['comment_post_ID'] ),
			);
		}
		return array(
			'objects' => $objects,
			'after'   => $rows ? (int) end( $rows )['comment_ID'] : (int) $after,
			'done'    => count( $rows ) < $limit,
		);
	}

	/**
	 * Remove the places of comments that are gone, not approved, or no longer on a published scanned post.
	 *
	 * @param array<int, string> $seen Unused; one statement finds them all.
	 */
	public static function prune( array $seen ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Part of the source contract.
		global $wpdb;
		$types              = Places::post_types();
		$in                 = implode( ', ', array_fill( 0, max( 1, count( $types ) ), '%s' ) );
		[ $not, $not_args ] = ExcludedCategories::not_in_sql( 'po' );
		$sql                = "DELETE p FROM %i p WHERE p.object_type = 'comment' AND NOT EXISTS (
			SELECT 1 FROM %i c JOIN %i po ON po.ID = c.comment_post_ID
			WHERE c.comment_ID = p.object_id AND c.comment_approved = '1' AND c.comment_type IN ('comment', '') AND po.post_status = 'publish' AND po.post_type IN ({$in}){$not} )";
		$args               = array_merge( array( Lifecycle::places_table(), $wpdb->comments, $wpdb->posts ), $types ? $types : array( '' ), $not_args );
		self::quietly( fn() => $wpdb->query( $wpdb->prepare( $sql, ...$args ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is fixed text and placeholders built above.
	}

	/**
	 * A deleted comment loses its places, and every link left with no place goes with them: one statement.
	 *
	 * @param int|string $comment_id The comment's id.
	 */
	public static function on_deleted_comment( $comment_id ): void {
		global $wpdb;
		$sql = "DELETE p, l FROM %i p
			LEFT JOIN %i other ON other.link_id = p.link_id AND NOT ( other.object_type = 'comment' AND other.object_id = %d )
			LEFT JOIN %i l ON l.id = p.link_id AND other.id IS NULL
			WHERE p.object_type = 'comment' AND p.object_id = %d";
		$id  = (int) $comment_id;
		self::quietly( fn() => $wpdb->query( $wpdb->prepare( $sql, Lifecycle::places_table(), Lifecycle::places_table(), $id, Lifecycle::links_table(), $id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is fixed text and placeholders built above.
	}

	/**
	 * Run a query without printing a database error (a table may be missing before activation).
	 *
	 * @param callable $query The query.
	 */
	private static function quietly( callable $query ): void {
		global $wpdb;
		$show = $wpdb->hide_errors();
		$query();
		if ( $show ) {
			$wpdb->show_errors();
		}
	}
}
