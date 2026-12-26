<?php
/**
 * Test-only query counter for the conflict-set spec (tests/e2e/alongside.spec.ts, #65). tests/ never ships.
 *
 * The spec copies this file into the tests site's mu-plugins and removes it afterwards. For each web
 * request it adds one line to wp-content/perflinks-ours.jsonl: the method, the URI, and how many of
 * the request's queries were made from our code (a caller in our namespace), so another plugin's own
 * queries don't count against our budgets (SPEC §8).
 *
 * @package Performant\BrokenLinkChecker
 */

if ( defined( 'WP_CLI' ) ) {
	return;
}

// wpdb records each query's caller only with SAVEQUERIES.
if ( ! defined( 'SAVEQUERIES' ) ) {
	define( 'SAVEQUERIES', true );
}

add_action(
	'shutdown',
	static function () {
		register_shutdown_function( 'perflinks_ours_record' );
	},
	PHP_INT_MAX
);

/**
 * Add this request's line to the log.
 */
function perflinks_ours_record(): void {
	global $wpdb;
	$ours   = 0;
	$tables = 0;
	foreach ( (array) $wpdb->queries as $query ) {
		// SHOW FULL COLUMNS is wpdb's own charset lookup, made once per table per request before its
		// first write and cached after; the PHPUnit budget tests (PlacesTest) measure warm, without it.
		if ( str_contains( (string) ( $query[2] ?? '' ), 'Performant\\BrokenLinkChecker' ) && ! str_starts_with( (string) $query[0], 'SHOW FULL COLUMNS' ) ) {
			++$ours;
			// Reads of our own options and of the category list (F13, core's get_terms) are cached by an object
			// cache; LinksScreenTest measures with them warm. `tables` leaves them out; `ours` counts them.
			$cached = array( $wpdb->options, $wpdb->terms, $wpdb->term_taxonomy );
			if ( array() === array_filter( $cached, static fn( $name ) => str_contains( (string) $query[0], $name ) ) ) {
				++$tables;
			}
		}
	}
	$line = array(
		'method' => isset( $_SERVER['REQUEST_METHOD'] ) ? (string) $_SERVER['REQUEST_METHOD'] : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		'uri'    => isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		'ours'   => $ours,
		'tables' => $tables,
	);
	// phpcs:ignore WordPress.WP.AlternativeFunctions -- a test-only log, written after WordPress has shut down.
	file_put_contents( WP_CONTENT_DIR . '/perflinks-ours.jsonl', wp_json_encode( $line ) . "\n", FILE_APPEND | LOCK_EX );
}
