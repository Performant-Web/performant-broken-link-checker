<?php
/**
 * F13: posts in ticked categories are not read.
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker;

/**
 * The ticked categories and their children. A post in any of them is skipped by the save-time read and
 * the scan, even when it is also in an unticked category (SPEC §6 F13). Only post types that have the
 * `category` taxonomy can be excluded.
 */
final class ExcludedCategories {

	public const JOB   = 'skip_categories';
	public const BATCH = 100;

	/**
	 * Expanded ids for the ticked ids they were built from, once per request.
	 *
	 * @var array{0: int[], 1: int[]}|null
	 */
	private static ?array $cache = null;

	/**
	 * The ticked category ids, as stored.
	 *
	 * @return int[]
	 */
	public static function ids(): array {
		return Settings::excluded_categories();
	}

	/**
	 * The ticked ids plus every descendant.
	 *
	 * @return int[]
	 */
	public static function expanded(): array {
		$ids = self::ids();
		if ( null !== self::$cache && self::$cache[0] === $ids ) {
			return self::$cache[1];
		}
		$all = $ids;
		foreach ( $ids as $id ) {
			$children = get_term_children( $id, 'category' );
			if ( is_array( $children ) ) {
				$all = array_merge( $all, array_map( 'intval', $children ) );
			}
		}
		$all         = array_values( array_unique( $all ) );
		self::$cache = array( $ids, $all );
		return $all;
	}

	/**
	 * Forget the expanded list (after the setting or the category tree changes).
	 */
	public static function reset(): void {
		self::$cache = null;
	}

	/**
	 * Whether the post is in a ticked category or a child of one.
	 *
	 * @param int $post_id The post's id.
	 */
	public static function is_excluded( int $post_id ): bool {
		$expanded = self::expanded();
		if ( ! $expanded || ! is_object_in_taxonomy( (string) get_post_type( $post_id ), 'category' ) ) {
			return false;
		}
		$terms = wp_get_object_terms( $post_id, 'category', array( 'fields' => 'ids' ) );
		return is_array( $terms ) && array() !== array_intersect( array_map( 'intval', $terms ), $expanded );
	}

	/**
	 * A SQL condition, for a query on posts aliased or named `$post_table`, that is true for posts in no ticked category.
	 *
	 * @param string $post_table The alias or table name of the posts in the query.
	 * @return array{0: string, 1: array<int, mixed>} ' AND NOT EXISTS (...)' and its placeholder values, or '' and none.
	 */
	public static function not_in_sql( string $post_table ): array {
		global $wpdb;
		$skip = self::expanded();
		if ( ! $skip ) {
			return array( '', array() );
		}
		$in  = implode( ', ', array_fill( 0, count( $skip ), '%d' ) );
		$sql = " AND NOT EXISTS ( SELECT 1 FROM %i tr JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = {$post_table}.ID AND tt.taxonomy = 'category' AND tt.term_id IN ({$in}) )";
		return array( $sql, array_merge( array( $wpdb->term_relationships, $wpdb->term_taxonomy ), $skip ) );
	}

	/**
	 * Register the removal job with the job runner. Adds a hook only: no query.
	 */
	public static function register(): void {
		Jobs::register(
			self::JOB,
			array(
				'callback'   => array( self::class, 'run_batch' ),
				'time_limit' => Scanner::TIME_LIMIT,
			)
		);
	}

	/**
	 * The stored list changed: when it gained an id, start the removal job (again, if it is running). Removing
	 * ids starts nothing; those posts come back at the next scan.
	 *
	 * @param int[] $old The ticked ids before.
	 * @param int[] $now The ticked ids now.
	 */
	public static function changed( array $old, array $now ): void {
		if ( ! array_diff( $now, $old ) ) {
			return;
		}
		Jobs::cancel( self::JOB );
		Jobs::start( self::JOB, array( 'after' => 0 ) );
	}

	/**
	 * One batch of the job: the next excluded posts by id lose their places; at the end, links with none go.
	 *
	 * @param array<string, mixed> $state    `after`: the last post id handled.
	 * @param float                $deadline Unused; a batch is small.
	 * @return array{state: array<string, int>, done: bool, progress: array<string, int>}
	 */
	public static function run_batch( array $state, float $deadline ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Part of the job contract.
		$ids   = self::next_post_ids( (int) ( $state['after'] ?? 0 ) );
		$after = $ids ? (int) end( $ids ) : (int) ( $state['after'] ?? 0 );
		$done  = count( $ids ) < self::BATCH;
		if ( $ids ) {
			self::delete_places( $ids );
		}
		if ( $done ) {
			( new Links() )->delete_orphans();
		}
		$total = (int) ( $state['total'] ?? 0 ) + count( $ids );
		return array(
			'state'    => array(
				'after' => $after,
				'total' => $total,
			),
			'done'     => $done,
			'progress' => array(
				'done'  => $total,
				'total' => $total,
			),
		);
	}

	/**
	 * The next posts in a ticked category after an id, in id order.
	 *
	 * @param int $after The last id handled.
	 * @return int[]
	 */
	private static function next_post_ids( int $after ): array {
		global $wpdb;
		$skip = self::expanded();
		if ( ! $skip ) {
			return array();
		}
		$in   = implode( ', ', array_fill( 0, count( $skip ), '%d' ) );
		$sql  = "SELECT DISTINCT tr.object_id FROM %i tr JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
			WHERE tt.taxonomy = 'category' AND tt.term_id IN ({$in}) AND tr.object_id > %d ORDER BY tr.object_id ASC LIMIT %d";
		$args = array_merge( array( $wpdb->term_relationships, $wpdb->term_taxonomy ), $skip, array( $after, self::BATCH ) );
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, ...$args ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is fixed text and placeholders built above.
	}

	/**
	 * Delete the post, comment and custom-field places of these posts. Content is never written.
	 *
	 * @param int[] $ids Post ids.
	 */
	private static function delete_places( array $ids ): void {
		global $wpdb;
		$in   = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$sql  = "DELETE FROM %i WHERE ( object_type = 'post' AND object_id IN ({$in}) )
			OR ( object_type = 'comment' AND object_id IN ( SELECT comment_ID FROM %i WHERE comment_post_ID IN ({$in}) ) )
			OR ( object_type = 'postmeta' AND object_id IN ( SELECT meta_id FROM %i WHERE post_id IN ({$in}) ) )";
		$args = array_merge( array( Lifecycle::places_table() ), $ids, array( $wpdb->comments ), $ids, array( $wpdb->postmeta ), $ids );
		$wpdb->query( $wpdb->prepare( $sql, ...$args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is fixed text and placeholders built above.
	}
}
