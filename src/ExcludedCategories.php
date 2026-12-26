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
}
