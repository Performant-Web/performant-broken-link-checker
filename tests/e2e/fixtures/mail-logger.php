<?php
/**
 * Test-only mail logger (QUALITY §3 `no-email.spec`, SPEC §6 F9, #63).
 * tests/ never ships (.distignore).
 *
 * tests/e2e/org/no-email.spec.ts copies this file into the tests site's wp-content/mu-plugins and
 * removes it, and its log, afterwards. On `pre_wp_mail` (WordPress 5.7+) it short-circuits every
 * wp_mail() call, so nothing is sent, and notes the call's subject, how many recipients it had and
 * every PHP file on the call stack (relative to wp-content), so the spec can tell our mail from
 * core's and other plugins'. One JSON object per line in wp-content/perflinks-mail.jsonl.
 *
 * @package Performant\BrokenLinkChecker
 */

add_filter(
	'pre_wp_mail',
	static function ( $short_circuit, $atts ) {
		$to       = $atts['to'] ?? array();
		$to       = is_array( $to ) ? $to : explode( ',', (string) $to );
		$callers  = array();
		$content  = wp_normalize_path( WP_CONTENT_DIR ) . '/';
		$includes = wp_normalize_path( ABSPATH );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- naming the caller is this logger's job.
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) {
			$file = wp_normalize_path( (string) ( $frame['file'] ?? '' ) );
			if ( '' === $file || __FILE__ === $frame['file'] ) {
				continue;
			}
			$callers[] = str_starts_with( $file, $content ) ? substr( $file, strlen( $content ) ) : str_replace( $includes, '', $file );
		}
		$line = array(
			'subject'    => (string) ( $atts['subject'] ?? '' ),
			'recipients' => count( array_filter( array_map( 'trim', $to ) ) ),
			'callers'    => array_values( array_unique( $callers ) ),
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test-only log.
		file_put_contents( WP_CONTENT_DIR . '/perflinks-mail.jsonl', wp_json_encode( $line ) . "\n", FILE_APPEND | LOCK_EX );
		return true;
	},
	PHP_INT_MAX,
	2
);
