<?php
/**
 * The places a scan reads, in order, one batch at a time (SPEC §12.1).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Reads ids in id order, past the last one read; WP_Query has no "ID greater than".

/**
 * Posts and menu links are read here, through the same code as a save. Every other source is a class
 * under Sources\ with static `batch( $after, $limit )` and `prune( $seen )`; a missing class is skipped,
 * so each source is one new file. Runs only in the job runner, inside Scanner's batch limits.
 */
final class Sources {

	public const POSTS_PER_BATCH = 100;
	public const EXTRA_PER_BATCH = 25;

	private const ORDER = array( 'posts', 'menus', 'comments', 'fields', 'widgets', 'template_parts' );

	private const CLASSES = array(
		'comments'       => 'Comments',
		'fields'         => 'Fields',
		'widgets'        => 'Widgets',
		'template_parts' => 'TemplateParts',
	);

	/**
	 * Key to class name, replaced in tests; null for the real map.
	 *
	 * @var array<string, string>|null
	 */
	private static ?array $classes = null;

	/**
	 * Use this key-to-class map instead of the real one. For tests; null restores it.
	 *
	 * @param array<string, string>|null $map Source key to fully qualified class name.
	 */
	public static function use_classes( ?array $map ): void {
		self::$classes = $map;
	}

	/**
	 * The enabled source keys, always in the list's order.
	 *
	 * @return string[]
	 */
	public static function keys(): array {
		/**
		 * The places a scan reads. Switch one off by leaving it out; the order cannot change.
		 *
		 * @param string[] $keys posts, menus, comments, fields, widgets, template_parts.
		 */
		$enabled = (array) apply_filters( 'perflinks_scan_sources', self::ORDER );
		return array_values( array_intersect( self::ORDER, array_map( 'strval', $enabled ) ) );
	}

	/**
	 * Read one batch from the scan's current source, moving on to the next when it has none left.
	 *
	 * @param array<string, mixed> $state The scan's state: stage, after, seen.
	 * @return array{state: array<string, mixed>, done: bool} done is true when no source has work left.
	 */
	public static function step( array $state ): array {
		$stage   = (string) ( $state['stage'] ?? 'posts' );
		$stage   = array( 'menu' => 'menus' )[ $stage ] ?? $stage;
		$index   = (int) array_search( $stage, self::ORDER, true );
		$keys    = array_values( array_filter( self::keys(), fn( $key ) => (int) array_search( $key, self::ORDER, true ) >= $index && self::available( $key ) ) );
		$resumes = ( $keys[0] ?? '' ) === $stage;
		$after   = $resumes ? ( $state['after'] ?? 0 ) : 0;
		$seen    = $resumes ? (array) ( $state['seen'] ?? array() ) : array();
		while ( $keys ) {
			$key    = $keys[0];
			$result = self::read( $key, $after, $seen );
			if ( ! $result['done'] ) {
				return array(
					'state' => array_merge(
						$state,
						array(
							'stage' => $key,
							'after' => $result['after'],
							'seen'  => $result['seen'],
						)
					),
					'done'  => false,
				);
			}
			array_shift( $keys );
			$after = 0;
			$seen  = array();
			if ( $keys ) {
				// One batch per call: the next source starts on the next one.
				return array(
					'state' => array_merge(
						$state,
						array(
							'stage' => $keys[0],
							'after' => 0,
							'seen'  => array(),
						)
					),
					'done'  => false,
				);
			}
		}
		return array(
			'state' => $state,
			'done'  => true,
		);
	}

	/**
	 * One batch of one source; prunes after the source's last.
	 *
	 * @param string             $key   The source.
	 * @param int|string         $after The last id returned.
	 * @param array<int, string> $seen  Objects seen so far in this source.
	 * @return array{after: int|string, seen: array<int, string>, done: bool}
	 */
	private static function read( string $key, $after, array $seen ): array {
		if ( 'posts' === $key || 'menus' === $key ) {
			return self::read_core( $key, (int) $after );
		}
		$class = self::class_for( $key );
		$batch = $class::batch( $after, self::EXTRA_PER_BATCH );
		$links = new Links();
		foreach ( $batch['objects'] as $object ) {
			$places = array();
			foreach ( Extractor::from_html( (string) $object['html'], (string) $object['base_url'] ) as $found ) {
				$places[] = array(
					'url'       => $found['url'],
					'field'     => (string) $object['field'],
					'link_text' => $object['link_text'] ?? $found['text'],
				);
			}
			$links->replace_object( (string) $object['object_type'], (int) $object['object_id'], $places, (string) $object['field'] );
			$seen[] = $object['object_type'] . ':' . $object['object_id'] . ':' . $object['field'];
		}
		if ( $batch['done'] ) {
			$class::prune( $seen );
			$seen = array();
		}
		return array(
			'after' => $batch['after'],
			'seen'  => $seen,
			'done'  => (bool) $batch['done'],
		);
	}

	/**
	 * One batch of posts or custom menu links, through the code a save runs.
	 *
	 * @param string $key   posts or menus.
	 * @param int    $after The last id read.
	 * @return array{after: int, seen: array<int, string>, done: bool}
	 */
	private static function read_core( string $key, int $after ): array {
		$menus = 'menus' === $key;
		$ids   = $menus ? self::menu_item_ids( $after ) : self::post_ids( $after );
		foreach ( $ids as $id ) {
			if ( $menus ) {
				Places::on_menu_item_saved( 0, $id );
			} else {
				Places::on_save_post( $id, get_post( $id ) );
			}
			$after = $id;
		}
		return array(
			'after' => $after,
			'seen'  => array(),
			'done'  => count( $ids ) < self::POSTS_PER_BATCH,
		);
	}

	/**
	 * Whether the source can be read: posts and menus always, the others when their class exists.
	 *
	 * @param string $key The source.
	 */
	private static function available( string $key ): bool {
		return 'posts' === $key || 'menus' === $key || class_exists( self::class_for( $key ) );
	}

	/**
	 * The class of a source other than posts and menus, or '' when it has none.
	 *
	 * @param string $key The source.
	 */
	private static function class_for( string $key ): string {
		return ( self::$classes ?? self::default_classes() )[ $key ] ?? '';
	}

	/**
	 * The real key-to-class map.
	 *
	 * @return array<string, string>
	 */
	private static function default_classes(): array {
		$map = array();
		foreach ( self::CLASSES as $key => $name ) {
			$map[ $key ] = __NAMESPACE__ . '\\Sources\\' . $name;
		}
		return $map;
	}

	/**
	 * The next published posts of the scanned types, by id.
	 *
	 * @param int $after The last id read.
	 * @return int[]
	 */
	private static function post_ids( int $after ): array {
		global $wpdb;
		$types = Places::post_types();
		if ( ! $types ) {
			return array();
		}
		$in   = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		$skip = ExcludedCategories::expanded();
		$not  = '';
		$args = array_merge( array( $wpdb->posts ), $types, array( $after ) );
		if ( $skip ) {
			$not  = " AND NOT EXISTS ( SELECT 1 FROM %i tr JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %i.ID AND tt.taxonomy = 'category' AND tt.term_id IN (" . implode( ', ', array_fill( 0, count( $skip ), '%d' ) ) . ') )';
			$args = array_merge( $args, array( $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->posts ), $skip );
		}
		$args[] = self::POSTS_PER_BATCH;
		$sql    = "SELECT ID FROM %i WHERE post_status = 'publish' AND post_type IN ({$in}) AND ID > %d{$not} ORDER BY ID ASC LIMIT %d";
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, ...$args ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is fixed text and placeholders built above.
	}

	/**
	 * The next custom menu links, by id.
	 *
	 * @param int $after The last id read.
	 * @return int[]
	 */
	private static function menu_item_ids( int $after ): array {
		global $wpdb;
		$sql = "SELECT p.ID FROM %i p JOIN %i m ON m.post_id = p.ID AND m.meta_key = '_menu_item_type' AND m.meta_value = 'custom' WHERE p.post_type = 'nav_menu_item' AND p.ID > %d ORDER BY p.ID ASC LIMIT %d";
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, $wpdb->posts, $wpdb->postmeta, $after, self::POSTS_PER_BATCH ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql is fixed text.
	}
}
