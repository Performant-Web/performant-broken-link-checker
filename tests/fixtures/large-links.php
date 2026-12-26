<?php
/**
 * The large fixture (SPEC §9, QUALITY §5): 50,000 links and 200,000 places, the plugin's caps.
 *
 * Run it on a dev site with `bin/dev wp eval-file wp-content/plugins/performant-broken-link-checker/tests/fixtures/large-links.php`,
 * or let tests/phpunit/LargeFixtureTest.php load it. It writes rows with batched multi-row INSERTs and
 * never makes an HTTP request. Re-running it replaces the rows of both tables.
 *
 * @package Performant\BrokenLinkChecker
 */

use Performant\BrokenLinkChecker\Lifecycle;

if ( ! function_exists( 'perflinks_seed_large_fixture' ) ) {
	/**
	 * Fill both tables.
	 *
	 * @param int[] $post_ids Posts the places point at; empty creates 50 posts.
	 * @param int   $links    Links to write.
	 * @param int   $places   Places to write.
	 * @return int[] The post ids used.
	 */
	function perflinks_seed_large_fixture( array $post_ids = array(), int $links = 50000, int $places = 200000 ): array {
		global $wpdb;
		if ( ! $post_ids ) {
			for ( $i = 0; $i < 50; $i++ ) {
				$post_ids[] = (int) wp_insert_post(
					array(
						'post_title'  => "Large fixture post {$i}",
						'post_status' => 'publish',
					)
				);
			}
		}
		$link_table  = Lifecycle::links_table();
		$place_table = Lifecycle::places_table();
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $place_table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $link_table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$statuses = array( 'broken', 'server_error', 'failed_once', 'failed_twice', 'unverified', 'redirected', 'ok', 'ok', 'ok', 'unchecked' );
		$now      = time();
		$rows     = array();
		for ( $i = 1; $i <= $links; $i++ ) {
			$status    = $statuses[ $i % count( $statuses ) ];
			// A date a row has no value for is a literal NULL in the tuple, never '' (a zero date).
			$checked   = 'unchecked' === $status ? null : gmdate( 'Y-m-d H:i:s', $now - ( ( $i * 7919 ) % ( 90 * DAY_IN_SECONDS ) ) );
			$failed    = in_array( $status, array( 'broken', 'server_error', 'failed_once', 'failed_twice' ), true ) ? gmdate( 'Y-m-d H:i:s', $now - ( ( $i * 104729 ) % ( 90 * DAY_IN_SECONDS ) ) ) : null;
			$url       = "https://host{$i}.example.com/page/{$i}";
			$rows[]    = $wpdb->prepare(
				'(%d, %s, %s, %s, %s, %s, %d, %s, %d, ' . ( null === $failed ? 'NULL' : '%s' ) . ', ' . ( null === $checked ? 'NULL' : '%s' ) . ', NULL, NULL, 0)',
				$i,
				sha1( $url ),
				$url,
				"host{$i}.example.com",
				'external',
				$status,
				'ok' === $status ? 200 : 404,
				'',
				'ok' === $status ? 0 : 2,
				...array_values( array_filter( array( $failed, $checked ), static fn( $date ) => null !== $date ) )
			);
			if ( 0 === $i % 1000 || $i === $links ) {
				perflinks_large_insert( $link_table, '(id, url_hash, url, host, kind, status, http_code, reason, fail_count, first_failed, last_checked, next_check, final_url, ignored)', $rows );
				$rows = array();
			}
		}
		$count       = count( $post_ids );
		// One real comment and one custom field on each post, so a place's label can join its parent post.
		$comment_ids = array();
		$meta_ids    = array();
		foreach ( $post_ids as $post_id ) {
			$comment_ids[] = (int) wp_insert_comment(
				array(
					'comment_post_ID' => $post_id,
					'comment_content' => 'Large fixture comment',
					'comment_author'  => 'Fixture',
				)
			);
			$meta_ids[]    = (int) add_post_meta( $post_id, 'perflinks_fixture', 'https://example.com/field', false );
		}
		for ( $i = 1; $i <= $places; $i++ ) {
			$link_id = ( $i % $links ) + 1;
			if ( $link_id <= 5000 ) {
				// Links 1-5000 sit in comments, 5001-10000 in custom fields (SPEC §12.6); the rest in post content.
				$rows[] = $wpdb->prepare( '(%d, %d, %s, %d, %s, %s)', $i, $link_id, 'comment', $comment_ids[ $i % $count ], 'comment_content', "Link {$i}" );
			} elseif ( $link_id <= 10000 ) {
				$rows[] = $wpdb->prepare( '(%d, %d, %s, %d, %s, %s)', $i, $link_id, 'postmeta', $meta_ids[ $i % $count ], 'perflinks_fixture', "Link {$i}" );
			} else {
				$rows[] = $wpdb->prepare( '(%d, %d, %s, %d, %s, %s)', $i, $link_id, 'post', $post_ids[ $i % $count ], 'post_content', "Link {$i}" );
			}
			if ( 0 === $i % 1000 || $i === $places ) {
				perflinks_large_insert( $place_table, '(id, link_id, object_type, object_id, field, link_text)', $rows );
				$rows = array();
			}
		}
		return $post_ids;
	}

	/**
	 * One multi-row INSERT.
	 *
	 * @param string   $table   Table name.
	 * @param string   $columns Column list in brackets.
	 * @param string[] $rows    Prepared value tuples.
	 */
	function perflinks_large_insert( string $table, string $columns, array $rows ): void {
		global $wpdb;
		// The tuples are prepared above; the table is ours.
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i ', $table ) . $columns . ' VALUES ' . implode( ', ', $rows ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}
}

if ( defined( 'WP_CLI' ) && WP_CLI && ! defined( 'PERFLINKS_LARGE_FIXTURE_TEST' ) ) {
	perflinks_seed_large_fixture();
	WP_CLI::success( 'Seeded 50,000 links and 200,000 places.' );
}
