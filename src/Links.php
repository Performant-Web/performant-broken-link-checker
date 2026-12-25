<?php
/**
 * Data access for the links and places tables.
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Our own tables; this class is the one place that queries them.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Only our table names and built placeholders are in the SQL; values go through prepare().

/**
 * The one class that reads and writes `perflinks_links` and `perflinks_places`, and knows their caps
 * (SPEC §7, Decision 3). At a cap nothing new is written and nothing errors. When a table is missing,
 * every method returns its empty value and logs nothing.
 */
final class Links {

	public const MAX_LINKS  = 50000;
	public const MAX_PLACES = 200000;

	/**
	 * The "Found in" values (screen and `--found-in`) and the object type each stands for.
	 */
	public const FOUND_IN = array(
		'posts'          => 'post',
		'comments'       => 'comment',
		'fields'         => 'postmeta',
		'widgets'        => 'widget',
		'template-parts' => 'template_part',
	);

	/**
	 * Columns update_check() may write, with their formats.
	 */
	private const CHECK_FIELDS = array(
		'status'       => '%s',
		'http_code'    => '%d',
		'reason'       => '%s',
		'fail_count'   => '%d',
		'first_failed' => '%s',
		'last_checked' => '%s',
		'next_check'   => '%s',
		'final_url'    => '%s',
		'ignored'      => '%d',
	);

	/**
	 * Rows in each table, counted once per instance and kept up to date by our own writes.
	 *
	 * @var array<string, int>
	 */
	private array $row_counts = array();

	/**
	 * Store the URLs not stored yet and return every URL's id. New URLs past the links cap are refused.
	 *
	 * @param string[] $urls Normalised URLs.
	 * @return array<string, int> URL => id, for the URLs that are stored.
	 */
	public function upsert_many( array $urls ): array {
		$by_hash = array();
		foreach ( $urls as $url ) {
			$url = trim( (string) $url );
			if ( '' !== $url ) {
				$by_hash[ sha1( $url ) ] = $url;
			}
		}
		if ( ! $by_hash ) {
			return array();
		}
		if ( $this->count_rows( 'links' ) + count( $by_hash ) <= $this->max( 'links' ) ) {
			$this->insert_links( $by_hash );
			return $this->ids_for( $by_hash );
		}
		// Near the cap: only as many new URLs as still fit.
		$ids     = $this->ids_for( $by_hash );
		$missing = array_diff_key( $by_hash, array_flip( array_map( 'sha1', array_keys( $ids ) ) ) );
		$room    = max( 0, $this->max( 'links' ) - $this->count_rows( 'links' ) );
		$fitting = array_slice( $missing, 0, $room, true );
		if ( $fitting ) {
			$this->insert_links( $fitting );
			$ids += $this->ids_for( $fitting );
		}
		return $ids;
	}

	/**
	 * Replace every place of one object (a post's content, a menu item) with these. Past the places cap, the rest are dropped.
	 *
	 * @param string                                                             $object_type `post` or `menu_item`.
	 * @param int                                                                $object_id   The object's id.
	 * @param array<int, array{link_id: int, field: string, link_text?: string}> $places      The object's places.
	 */
	public function replace_places( string $object_type, int $object_id, array $places ): void {
		global $wpdb;
		$deleted = $this->quietly(
			fn() => $wpdb->delete(
				Lifecycle::places_table(),
				array(
					'object_type' => $object_type,
					'object_id'   => $object_id,
				),
				array( '%s', '%d' )
			)
		);
		if ( false === $deleted ) {
			return;
		}
		if ( isset( $this->row_counts['places'] ) ) {
			$this->row_counts['places'] -= (int) $deleted;
		}
		$room   = max( 0, $this->max( 'places' ) - $this->count_rows( 'places' ) );
		$places = array_slice( $places, 0, $room );
		if ( ! $places ) {
			return;
		}
		$rows   = array();
		$values = array();
		foreach ( $places as $place ) {
			$rows[] = '(%d, %s, %d, %s, %s)';
			array_push( $values, (int) $place['link_id'], substr( $object_type, 0, 20 ), $object_id, substr( (string) $place['field'], 0, 40 ), mb_substr( (string) ( $place['link_text'] ?? '' ), 0, 200 ) );
		}
		$sql                         = 'INSERT INTO %i (link_id, object_type, object_id, field, link_text) VALUES ' . implode( ', ', $rows );
		$inserted                    = $this->quietly( fn() => $wpdb->query( $wpdb->prepare( $sql, Lifecycle::places_table(), ...$values ) ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is fixed text and placeholders built above.
		$this->row_counts['places'] += (int) $inserted;
	}

	/**
	 * Replace one object's places with the links found in it now, in at most three statements and no
	 * separate COUNT (SPEC §8): delete its places, store the new URLs, store the places. Each insert checks
	 * its cap inside the statement and is left out whole when it would pass the cap.
	 *
	 * @param string                                                            $object_type `post` or `menu_item`.
	 * @param int                                                               $object_id   The object's id.
	 * @param array<int, array{url: string, field: string, link_text?: string}> $places      In document order.
	 * @param string|null                                                       $field       Replace only this field's places (null: all of the object's).
	 */
	public function replace_object( string $object_type, int $object_id, array $places, ?string $field = null ): void {
		global $wpdb;
		$where   = array(
			'object_type' => $object_type,
			'object_id'   => $object_id,
		);
		$formats = array( '%s', '%d' );
		if ( null !== $field ) {
			$where['field'] = substr( $field, 0, 40 );
			$formats[]      = '%s';
		}
		$deleted          = $this->quietly( fn() => $wpdb->delete( Lifecycle::places_table(), $where, $formats ) );
		$this->row_counts = array();
		$by_hash          = array();
		foreach ( $places as $place ) {
			$by_hash[ sha1( (string) $place['url'] ) ] = (string) $place['url'];
		}
		if ( false === $deleted || ! $by_hash ) {
			return;
		}
		[ $rows, $values ] = $this->link_rows( $by_hash );
		$sql               = 'INSERT IGNORE INTO %i (url_hash, url, host, kind) SELECT * FROM (' . $this->union( $rows, array( 'url_hash', 'url', 'host', 'kind' ) ) . ') v WHERE (SELECT COUNT(*) FROM %i) + %d <= %d';
		$this->quietly( fn() => $wpdb->query( $wpdb->prepare( $sql, Lifecycle::links_table(), ...array_merge( $values, array( Lifecycle::links_table(), count( $by_hash ), $this->max( 'links' ) ) ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is fixed text and placeholders built above.

		$rows   = array();
		$values = array();
		foreach ( array_values( $places ) as $order => $place ) {
			$rows[] = '(%s, %s, %s, %d)';
			array_push( $values, sha1( (string) $place['url'] ), substr( (string) $place['field'], 0, 40 ), mb_substr( (string) ( $place['link_text'] ?? '' ), 0, 200 ), $order );
		}
		$sql  = 'INSERT INTO %i (link_id, object_type, object_id, field, link_text) SELECT l.id, %s, %d, v.field, v.link_text FROM ('
			. $this->union( $rows, array( 'url_hash', 'field', 'link_text', 'n' ) )
			. ') v JOIN %i l ON l.url_hash = v.url_hash WHERE (SELECT COUNT(*) FROM %i) + %d <= %d ORDER BY v.n';
		$args = array_merge( array( Lifecycle::places_table(), substr( $object_type, 0, 20 ), $object_id ), $values, array( Lifecycle::links_table(), Lifecycle::places_table(), count( $places ), $this->max( 'places' ) ) );
		$this->quietly( fn() => $wpdb->query( $wpdb->prepare( $sql, ...$args ) ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is fixed text and placeholders built above.
	}

	/**
	 * Placeholder rows as a derived table: `SELECT … AS name UNION ALL SELECT …`.
	 *
	 * @param string[] $rows    Rows such as `(%s, %d)`.
	 * @param string[] $columns The derived table's column names.
	 */
	private function union( array $rows, array $columns ): string {
		$first = explode( ', ', trim( $rows[0], '()' ) );
		foreach ( $columns as $i => $column ) {
			$first[ $i ] .= ' AS ' . $column;
		}
		$selects = array( 'SELECT ' . implode( ', ', $first ) );
		foreach ( array_slice( $rows, 1 ) as $row ) {
			$selects[] = 'SELECT ' . trim( $row, '()' );
		}
		return implode( ' UNION ALL ', $selects );
	}

	/**
	 * One link row.
	 *
	 * @param int $id Link id.
	 * @return array<string, mixed> The row, or an empty array.
	 */
	public function get( int $id ): array {
		global $wpdb;
		$row = $this->quietly( fn() => $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Lifecycle::links_table(), $id ), ARRAY_A ) );
		return is_array( $row ) ? $row : array();
	}

	/**
	 * Write a check's result to a link. Unknown fields are ignored.
	 *
	 * @param int                  $id     Link id.
	 * @param array<string, mixed> $fields Columns from CHECK_FIELDS; times in UTC (`Y-m-d H:i:s`), or null.
	 * @return int Rows updated (0 or 1).
	 */
	public function update_check( int $id, array $fields ): int {
		global $wpdb;
		$fields = array_intersect_key( $fields, self::CHECK_FIELDS );
		if ( ! $fields ) {
			return 0;
		}
		$formats = array();
		foreach ( array_keys( $fields ) as $column ) {
			$formats[] = self::CHECK_FIELDS[ $column ];
		}
		$updated = $this->quietly( fn() => $wpdb->update( Lifecycle::links_table(), $fields, array( 'id' => $id ), $formats, array( '%d' ) ) );
		return (int) $updated;
	}

	/**
	 * Mark these links ignored, or not, in one statement. Their status is left as it is.
	 *
	 * @param int[] $ids     Link ids.
	 * @param bool  $ignored Whether they are ignored.
	 * @return int Rows changed.
	 */
	public function set_ignored( array $ids, bool $ignored ): int {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return 0;
		}
		$in  = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$sql = "UPDATE %i SET ignored = %d WHERE id IN ({$in})";
		return (int) $this->quietly( fn() => $wpdb->query( $wpdb->prepare( $sql, Lifecycle::links_table(), $ignored ? 1 : 0, ...$ids ) ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is fixed text and placeholders built above.
	}

	/**
	 * The links with these URLs: id, url and host.
	 *
	 * @param string[] $urls Normalised URLs.
	 * @return array<int, array<string, mixed>>
	 */
	public function find_by_urls( array $urls ): array {
		global $wpdb;
		$hashes = array_values( array_unique( array_map( 'sha1', array_map( 'strval', $urls ) ) ) );
		if ( ! $hashes ) {
			return array();
		}
		$in   = implode( ', ', array_fill( 0, count( $hashes ), '%s' ) );
		$sql  = "SELECT id, url, host FROM %i WHERE url_hash IN ({$in})";
		$rows = $this->quietly( fn() => $wpdb->get_results( $wpdb->prepare( $sql, Lifecycle::links_table(), ...$hashes ), ARRAY_A ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is fixed text and placeholders built above.
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * The links on a host or any of its subdomains: id, url and host.
	 *
	 * @param string $host A lower-cased host.
	 * @return array<int, array<string, mixed>>
	 */
	public function find_by_host( string $host ): array {
		global $wpdb;
		if ( '' === $host ) {
			return array();
		}
		$rows = $this->quietly(
			fn() => $wpdb->get_results(
				$wpdb->prepare( 'SELECT id, url, host FROM %i WHERE host = %s OR host LIKE %s', Lifecycle::links_table(), $host, '%.' . $wpdb->esc_like( $host ) ),
				ARRAY_A
			)
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Links due for a check: not ignored, next_check at or before $now; by next_check, then id.
	 *
	 * @param int    $limit At most this many rows.
	 * @param string $now   UTC time, `Y-m-d H:i:s`.
	 * @return array<int, array<string, mixed>>
	 */
	public function due( int $limit, string $now ): array {
		global $wpdb;
		$rows = $this->quietly(
			fn() => $wpdb->get_results(
				$wpdb->prepare( 'SELECT * FROM %i WHERE next_check <= %s AND ignored = 0 ORDER BY next_check ASC, id ASC LIMIT %d', Lifecycle::links_table(), $now, max( 0, $limit ) ),
				ARRAY_A
			)
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * The earliest next_check of the links not ignored, for the rechecks event.
	 *
	 * @return string|null UTC time, `Y-m-d H:i:s`; null when nothing is due or the table is missing.
	 */
	public function next_due(): ?string {
		global $wpdb;
		$next = $this->quietly( fn() => $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(next_check) FROM %i WHERE ignored = 0', Lifecycle::links_table() ) ) );
		return is_string( $next ) && '' !== $next ? $next : null;
	}

	/**
	 * Links not ignored with an id above $after_id, by id: the scan's checking order.
	 *
	 * @param int $after_id The last id already read.
	 * @param int $limit    At most this many rows.
	 * @return array<int, array<string, mixed>>
	 */
	public function after_id( int $after_id, int $limit ): array {
		global $wpdb;
		$rows = $this->quietly(
			fn() => $wpdb->get_results(
				$wpdb->prepare( 'SELECT * FROM %i WHERE ignored = 0 AND id > %d ORDER BY id ASC LIMIT %d', Lifecycle::links_table(), $after_id, max( 0, $limit ) ),
				ARRAY_A
			)
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Links not ignored: the scan's total.
	 */
	public function count_checkable(): int {
		global $wpdb;
		return (int) $this->quietly( fn() => $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ignored = 0', Lifecycle::links_table() ) ) );
	}

	/**
	 * Rows per status, for the tabs and the status line. Ignored rows are left out.
	 *
	 * @return array<string, int> Status => rows; statuses with no rows are absent.
	 */
	public function counts(): array {
		global $wpdb;
		$rows   = $this->quietly( fn() => $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS n FROM %i WHERE ignored = 0 GROUP BY status', Lifecycle::links_table() ), ARRAY_A ) );
		$counts = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$counts[ (string) $row['status'] ] = (int) $row['n'];
		}
		return $counts;
	}

	/**
	 * Of these links, the ones still broken and not ignored, by id, in one query (the F9 email).
	 *
	 * @param int[] $ids Link ids.
	 * @return array<int, array<string, mixed>>
	 */
	public function broken_among( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		$in   = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$sql  = "SELECT id, url FROM %i WHERE id IN ({$in}) AND status = 'broken' AND ignored = 0 ORDER BY id ASC";
		$rows = $this->quietly( fn() => $wpdb->get_results( $wpdb->prepare( $sql, Lifecycle::links_table(), ...$ids ), ARRAY_A ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is fixed text and placeholders built above.
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * One page of links not ignored, for the results screen, in two queries (the rows and their total).
	 * The filter: `statuses` (none: every status), `search` (in the URL and the link text), `type` (a
	 * post type, or `menus`), `found_in` (a key of FOUND_IN), and `by_failure` (newest first failure first; otherwise newest check first).
	 *
	 * @param array<string, mixed> $filter The filter.
	 * @param int                  $limit  Rows per page.
	 * @param int                  $offset Rows to skip.
	 * @return array{rows: array<int, array<string, mixed>>, total: int}
	 */
	public function page( array $filter, int $limit, int $offset ): array {
		global $wpdb;
		[ $where, $values ] = $this->page_where( $filter );
		$order              = empty( $filter['by_failure'] ) ? 'l.last_checked DESC, l.id DESC' : 'l.first_failed DESC, l.id DESC';
		$from               = 'FROM %i l WHERE ' . $where;
		$tables             = array( Lifecycle::links_table() );
		$rows               = $this->quietly( fn() => $wpdb->get_results( $wpdb->prepare( "SELECT l.* {$from} ORDER BY {$order} LIMIT %d OFFSET %d", ...array_merge( $tables, $values, array( max( 0, $limit ), max( 0, $offset ) ) ) ), ARRAY_A ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $from and $order are fixed text built here.
		$total              = $this->quietly( fn() => $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) {$from}", ...array_merge( $tables, $values ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $from is fixed text built here.
		return array(
			'rows'  => is_array( $rows ) ? $rows : array(),
			'total' => (int) $total,
		);
	}

	/**
	 * One page of links for the WP-CLI list, each with its places counted, in the screen's failing order:
	 * newest first failure first, then id; links that never failed after them, newest check first.
	 *
	 * @param string[] $statuses        Statuses to include; none for every status.
	 * @param bool     $include_ignored Whether ignored links are included.
	 * @param int      $limit           Rows per page.
	 * @param int      $offset          Rows to skip.
	 * @param string   $found_in        A key of FOUND_IN, or empty for every kind of place.
	 * @return array<int, array<string, mixed>>
	 */
	public function export_page( array $statuses, bool $include_ignored, int $limit, int $offset, string $found_in = '' ): array {
		global $wpdb;
		$where  = array( $include_ignored ? '1 = 1' : 'l.ignored = 0' );
		$values = array( Lifecycle::places_table(), Lifecycle::links_table() );
		if ( isset( self::FOUND_IN[ $found_in ] ) ) {
			$where[] = 'l.id IN (SELECT f.link_id FROM %i f WHERE f.object_type = %s)';
			array_push( $values, Lifecycle::places_table(), self::FOUND_IN[ $found_in ] );
		}
		if ( $statuses ) {
			$where[] = 'l.status IN (' . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ')';
			array_push( $values, ...array_values( array_map( 'strval', $statuses ) ) );
		}
		array_push( $values, max( 0, $limit ), max( 0, $offset ) );
		$sql  = 'SELECT l.*, (SELECT COUNT(*) FROM %i p WHERE p.link_id = l.id) AS places FROM %i l WHERE ' . implode( ' AND ', $where )
			. ' ORDER BY l.first_failed IS NULL, l.first_failed DESC, CASE WHEN l.first_failed IS NULL THEN l.last_checked END DESC, l.id DESC LIMIT %d OFFSET %d';
		$rows = $this->quietly( fn() => $wpdb->get_results( $wpdb->prepare( $sql, ...$values ), ARRAY_A ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is fixed text and placeholders built above.
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * The places of these links, in one query, with each post's title and type and each menu item's menu.
	 *
	 * @param int[]  $link_ids Link ids.
	 * @param string $type     Only places of this post type, or `menus`; empty for every place.
	 * @return array<int, array<int, array<string, mixed>>> Link id => its places, in the order stored.
	 */
	public function places_for( array $link_ids, string $type = '' ): array {
		global $wpdb;
		$link_ids = array_values( array_filter( array_map( 'intval', $link_ids ) ) );
		if ( ! $link_ids ) {
			return array();
		}
		[ $type_sql, $type_values ] = $this->type_where( $type );
		$ids                        = implode( ', ', array_fill( 0, count( $link_ids ), '%d' ) );
		$sql                        = 'SELECT p.link_id, p.object_type, p.object_id, p.field, p.link_text, po.post_title, po.post_type,'
			. " CASE p.object_type WHEN 'comment' THEN c.comment_post_ID WHEN 'postmeta' THEN pm.post_id END AS parent_id, pp.post_title AS parent_title, t.term_id AS menu_id, t.name AS menu_name FROM %i p"
			. " LEFT JOIN {$wpdb->posts} po ON p.object_type = 'post' AND po.ID = p.object_id"
			. " LEFT JOIN {$wpdb->comments} c ON p.object_type = 'comment' AND c.comment_ID = p.object_id"
			. " LEFT JOIN {$wpdb->postmeta} pm ON p.object_type = 'postmeta' AND pm.meta_id = p.object_id"
			. " LEFT JOIN {$wpdb->posts} pp ON pp.ID = CASE p.object_type WHEN 'comment' THEN c.comment_post_ID WHEN 'postmeta' THEN pm.post_id END"
			. " LEFT JOIN {$wpdb->term_relationships} tr ON p.object_type = 'menu_item' AND tr.object_id = p.object_id"
			. " LEFT JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'nav_menu'"
			. " LEFT JOIN {$wpdb->terms} t ON t.term_id = tt.term_id"
			. " WHERE p.link_id IN ({$ids}) AND {$type_sql} ORDER BY p.link_id, p.id";
		$rows                       = $this->quietly( fn() => $wpdb->get_results( $wpdb->prepare( $sql, Lifecycle::places_table(), ...array_merge( $link_ids, $type_values ) ), ARRAY_A ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is fixed text and placeholders built above.
		$places                     = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$places[ (int) $row['link_id'] ][] = $row;
		}
		return $places;
	}

	/**
	 * The WHERE clause of page(), on links aliased `l`.
	 *
	 * @param array<string, mixed> $filter See page().
	 * @return array{0: string, 1: array<int, string|int>} SQL and its values.
	 */
	private function page_where( array $filter ): array {
		global $wpdb;
		$where    = array( 'l.ignored = 0' );
		$values   = array();
		$statuses = array_values( array_map( 'strval', $filter['statuses'] ?? array() ) );
		if ( $statuses ) {
			$where[] = 'l.status IN (' . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ')';
			array_push( $values, ...$statuses );
		}
		$search = trim( (string) ( $filter['search'] ?? '' ) );
		if ( '' !== $search ) {
			$like    = '%' . $wpdb->esc_like( $search ) . '%';
			$where[] = '(l.url LIKE %s OR EXISTS (SELECT 1 FROM %i s WHERE s.link_id = l.id AND s.link_text LIKE %s))';
			array_push( $values, $like, Lifecycle::places_table(), $like );
		}
		$found_in = (string) ( $filter['found_in'] ?? '' );
		if ( isset( self::FOUND_IN[ $found_in ] ) ) {
			// Covered by the (object_type, object_id, link_id) index.
			$where[] = 'l.id IN (SELECT f.link_id FROM %i f WHERE f.object_type = %s)';
			array_push( $values, Lifecycle::places_table(), self::FOUND_IN[ $found_in ] );
		}
		$type = (string) ( $filter['type'] ?? '' );
		if ( '' !== $type ) {
			if ( 'menus' === $type ) {
				$where[]  = "EXISTS (SELECT 1 FROM %i p WHERE p.link_id = l.id AND p.object_type = 'menu_item')";
				$values[] = Lifecycle::places_table();
			} else {
				// Driven from the posts of that type, so the planner doesn't scan every place.
				$where[] = "l.id IN (SELECT p.link_id FROM %i p JOIN {$wpdb->posts} po ON po.ID = p.object_id AND po.post_type = %s WHERE p.object_type = 'post')";
				array_push( $values, Lifecycle::places_table(), $type );
			}
		}
		return array( implode( ' AND ', $where ), $values );
	}

	/**
	 * A condition on places aliased `p` and their posts aliased `po`: one post type, `menus`, or any.
	 *
	 * @param string $type A post type, `menus`, or empty.
	 * @return array{0: string, 1: array<int, string>} SQL and its values.
	 */
	private function type_where( string $type ): array {
		if ( '' === $type ) {
			return array( '1 = 1', array() );
		}
		if ( 'menus' === $type ) {
			return array( "p.object_type = 'menu_item'", array() );
		}
		return array( "p.object_type = 'post' AND po.post_type = %s", array( $type ) );
	}

	/**
	 * Places per object type, for diagnostics: counts only.
	 *
	 * @return array<string, int>
	 */
	public function count_places_by_type(): array {
		global $wpdb;
		$rows = (array) $this->quietly( fn() => $wpdb->get_results( $wpdb->prepare( 'SELECT object_type, COUNT(*) AS n FROM %i GROUP BY object_type ORDER BY object_type', Lifecycle::places_table() ), ARRAY_A ) );
		$out  = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['object_type'] ] = (int) $row['n'];
		}
		return $out;
	}

	/**
	 * Delete links that no place points to.
	 *
	 * @return int Links deleted.
	 */
	public function delete_orphans(): int {
		global $wpdb;
		$deleted = (int) $this->quietly( fn() => $wpdb->query( $wpdb->prepare( 'DELETE l FROM %i l LEFT JOIN %i p ON p.link_id = l.id WHERE p.id IS NULL', Lifecycle::links_table(), Lifecycle::places_table() ) ) );
		if ( isset( $this->row_counts['links'] ) ) {
			$this->row_counts['links'] -= $deleted;
		}
		return $deleted;
	}

	/**
	 * Which caps are reached.
	 *
	 * @return string[] `links`, `places`, both or neither.
	 */
	public function at_cap(): array {
		$this->count_both();
		return array_values(
			array_filter(
				array( 'links', 'places' ),
				fn( string $table ): bool => $this->count_rows( $table ) >= $this->max( $table )
			)
		);
	}

	/**
	 * Insert these links in one statement; existing ones are left as they are.
	 *
	 * @param array<string, string> $by_hash sha1 => URL.
	 */
	private function insert_links( array $by_hash ): void {
		global $wpdb;
		[ $rows, $values ]          = $this->link_rows( $by_hash );
		$sql                        = 'INSERT IGNORE INTO %i (url_hash, url, host, kind) VALUES ' . implode( ', ', $rows );
		$inserted                   = $this->quietly( fn() => $wpdb->query( $wpdb->prepare( $sql, Lifecycle::links_table(), ...$values ) ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is fixed text and placeholders built above.
		$this->row_counts['links'] += (int) $inserted;
	}

	/**
	 * Placeholder rows and values for new links: hash, URL, host and kind.
	 *
	 * @param array<string, string> $by_hash sha1 => URL.
	 * @return array{0: string[], 1: array<int, string>}
	 */
	private function link_rows( array $by_hash ): array {
		$rows   = array();
		$values = array();
		foreach ( $by_hash as $hash => $url ) {
			$rows[] = '(%s, %s, %s, %s)';
			array_push( $values, $hash, $url, substr( strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ), 0, 191 ), Extractor::kind( $url ) );
		}
		return array( $rows, $values );
	}

	/**
	 * The stored ids for these URLs, in one query.
	 *
	 * @param array<string, string> $by_hash sha1 => URL.
	 * @return array<string, int> URL => id.
	 */
	private function ids_for( array $by_hash ): array {
		global $wpdb;
		$placeholders = implode( ', ', array_fill( 0, count( $by_hash ), '%s' ) );
		$sql          = "SELECT id, url_hash FROM %i WHERE url_hash IN ({$placeholders})";
		$rows         = $this->quietly( fn() => $wpdb->get_results( $wpdb->prepare( $sql, Lifecycle::links_table(), ...array_keys( $by_hash ) ), ARRAY_A ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is fixed text and placeholders built above.
		$by_id        = array_column( is_array( $rows ) ? $rows : array(), 'id', 'url_hash' );
		$ids          = array();
		// In the order the URLs were given.
		foreach ( $by_hash as $hash => $url ) {
			if ( isset( $by_id[ $hash ] ) ) {
				$ids[ $url ] = (int) $by_id[ $hash ];
			}
		}
		return $ids;
	}

	/**
	 * Both tables' rows in one query, unless both are counted already: the screen's cap check.
	 */
	private function count_both(): void {
		global $wpdb;
		if ( isset( $this->row_counts['links'], $this->row_counts['places'] ) ) {
			return;
		}
		$row              = $this->quietly( fn() => $wpdb->get_row( $wpdb->prepare( 'SELECT (SELECT COUNT(*) FROM %i) AS links, (SELECT COUNT(*) FROM %i) AS places', Lifecycle::links_table(), Lifecycle::places_table() ), ARRAY_A ) );
		$row              = is_array( $row ) ? $row : array();
		$this->row_counts = array(
			'links'  => (int) ( $row['links'] ?? 0 ),
			'places' => (int) ( $row['places'] ?? 0 ),
		);
	}

	/**
	 * Rows in a table, counted on first use.
	 *
	 * @param string $table `links` or `places`.
	 */
	public function count_rows( string $table ): int {
		global $wpdb;
		if ( ! isset( $this->row_counts[ $table ] ) ) {
			$name                       = 'links' === $table ? Lifecycle::links_table() : Lifecycle::places_table();
			$this->row_counts[ $table ] = (int) $this->quietly( fn() => $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $name ) ) );
		}
		return $this->row_counts[ $table ];
	}

	/**
	 * A table's cap, after its filter.
	 *
	 * @param string $table `links` or `places`.
	 */
	public function max( string $table ): int {
		if ( 'links' === $table ) {
			/**
			 * The most links stored (SPEC §7 Caps).
			 *
			 * @param int $max Default 50,000.
			 */
			return (int) apply_filters( 'perflinks_max_links', self::MAX_LINKS );
		}
		/**
		 * The most places stored (SPEC §7 Caps).
		 *
		 * @param int $max Default 200,000.
		 */
		return (int) apply_filters( 'perflinks_max_places', self::MAX_PLACES );
	}

	/**
	 * Run a query with errors suppressed, so a missing table logs nothing; false when it failed.
	 *
	 * @param callable $query The query.
	 * @return mixed The query's result, or false.
	 */
	private function quietly( callable $query ): mixed {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		$result   = $query();
		$failed   = '' !== $wpdb->last_error;
		$wpdb->suppress_errors( $suppress );
		return $failed ? false : $result;
	}
}
