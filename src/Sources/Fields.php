<?php
/**
 * Links in custom fields (SPEC §12 F10, read only).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Sources;

use Performant\BrokenLinkChecker\ExcludedCategories;
use Performant\BrokenLinkChecker\Lifecycle;
use Performant\BrokenLinkChecker\Places;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Reads meta ids in order, past the last one read; deletes from our own tables.

/**
 * The `fields` source: custom fields of published scanned posts, 25 rows a batch by meta id. A field is read
 * when its key does not begin with an underscore (unless `perflinks_meta_keys` names it), its value is a
 * string that is not serialized or JSON, and the value has `<a` or `<img`, or is one http(s) URL as a whole.
 * Fields are never written. Each field's key is its link text.
 */
final class Fields {

	/**
	 * One batch of field rows after the last meta id read. A row whose value holds no link comes back with
	 * empty HTML, so a value that stopped holding one loses its places here.
	 *
	 * @param int|string $after The last meta id read.
	 * @param int        $limit Rows at most.
	 * @return array{objects: array<int, array<string, mixed>>, after: int, done: bool}
	 */
	public static function batch( $after, int $limit ): array {
		global $wpdb;
		$types = Places::post_types();
		$rows  = array();
		if ( $types ) {
			[ $rule, $rule_args ] = self::key_rule( self::keys() );
			[ $not, $not_args ]   = ExcludedCategories::not_in_sql( 'po' );
			$in                   = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
			$sql                  = "SELECT m.meta_id, m.post_id, m.meta_key, m.meta_value FROM %i m JOIN %i po ON po.ID = m.post_id
				WHERE m.meta_id > %d AND po.post_status = 'publish' AND po.post_type IN ({$in}){$not} AND {$rule}
				ORDER BY m.meta_id ASC LIMIT %d";
			$args                 = array_merge( array( $wpdb->postmeta, $wpdb->posts, (int) $after ), $types, $not_args, $rule_args, array( $limit ) );
			$rows                 = (array) $wpdb->get_results( $wpdb->prepare( $sql, ...$args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is fixed text and placeholders built above.
		}
		$objects = array();
		foreach ( $rows as $row ) {
			$objects[] = array(
				'object_type' => 'postmeta',
				'object_id'   => (int) $row['meta_id'],
				'field'       => 'meta',
				'link_text'   => mb_substr( (string) $row['meta_key'], 0, 200 ),
				'html'        => self::html_for( (string) $row['meta_value'] ),
				'base_url'    => (string) get_permalink( (int) $row['post_id'] ),
			);
		}
		return array(
			'objects' => $objects,
			'after'   => $rows ? (int) end( $rows )['meta_id'] : (int) $after,
			'done'    => count( $rows ) < $limit,
		);
	}

	/**
	 * Remove the places of fields that are gone, whose post is no longer a published scanned post, or whose
	 * key is no longer read. One statement.
	 *
	 * @param array<int, string> $seen Unused; one statement finds them all.
	 */
	public static function prune( array $seen ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Part of the source contract.
		global $wpdb;
		$types                = Places::post_types();
		[ $rule, $rule_args ] = self::key_rule( self::keys() );
		[ $not, $not_args ]   = ExcludedCategories::not_in_sql( 'po' );
		$in                   = implode( ', ', array_fill( 0, max( 1, count( $types ) ), '%s' ) );
		$sql                  = "DELETE p FROM %i p WHERE p.object_type = 'postmeta' AND NOT EXISTS (
			SELECT 1 FROM %i m JOIN %i po ON po.ID = m.post_id
			WHERE m.meta_id = p.object_id AND po.post_status = 'publish' AND po.post_type IN ({$in}){$not} AND {$rule} )";
		$args                 = array_merge( array( Lifecycle::places_table(), $wpdb->postmeta, $wpdb->posts ), $types ? $types : array( '' ), $not_args, $rule_args );
		self::quietly( fn() => $wpdb->query( $wpdb->prepare( $sql, ...$args ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is fixed text and placeholders built above.
	}

	/**
	 * The HTML to read links from, or '' when the value is not read: serialized, JSON, or holding no link.
	 *
	 * @param string $value The field's value.
	 */
	public static function html_for( string $value ): string {
		$value = trim( $value );
		if ( '' === $value || is_serialized( $value ) || self::is_json_array( $value ) ) {
			return '';
		}
		if ( preg_match( '/<(a|img)\b/i', $value ) ) {
			return $value;
		}
		return self::is_whole_url( $value ) ? '<a href="' . $value . '">' . $value . '</a>' : '';
	}

	/**
	 * A value that starts like JSON and decodes to an array or object.
	 *
	 * @param string $value The trimmed value.
	 */
	private static function is_json_array( string $value ): bool {
		return (bool) preg_match( '/^[\[{]/', $value ) && is_array( json_decode( $value, true ) );
	}

	/**
	 * The whole value is one http or https URL: no whitespace or quotes, a scheme and a host. No DNS lookup.
	 *
	 * @param string $value The trimmed value.
	 */
	private static function is_whole_url( string $value ): bool {
		if ( preg_match( '/[\s"\'<>]/', $value ) ) {
			return false;
		}
		$parts = wp_parse_url( $value );
		return is_array( $parts ) && in_array( $parts['scheme'] ?? '', array( 'http', 'https' ), true ) && ! empty( $parts['host'] );
	}

	/**
	 * The keys the filter names, or null for the default: every key that does not begin with an underscore.
	 *
	 * @return string[]|null
	 */
	private static function keys(): ?array {
		/**
		 * The custom-field keys read (SPEC §12 F10). Null, the default, reads every key that does not begin
		 * with an underscore; an array reads only those keys, underscore keys included.
		 *
		 * @param string[]|null $keys Null for the default.
		 */
		$keys = apply_filters( 'perflinks_meta_keys', null );
		return null === $keys ? null : array_map( 'strval', (array) $keys );
	}

	/**
	 * The SQL condition on a postmeta alias `m` and its placeholder values.
	 *
	 * @param string[]|null $keys The keys read, or null for the default.
	 * @return array{0: string, 1: string[]}
	 */
	private static function key_rule( ?array $keys ): array {
		global $wpdb;
		if ( null === $keys ) {
			return array( 'm.meta_key NOT LIKE %s', array( $wpdb->esc_like( '_' ) . '%' ) );
		}
		if ( ! $keys ) {
			return array( '0 = 1', array() );
		}
		$in = implode( ', ', array_fill( 0, count( $keys ), '%s' ) );
		return array( "m.meta_key IN ({$in})", $keys );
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
