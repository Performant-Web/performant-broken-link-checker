<?php
/**
 * Dev-only link lab (SPEC §9): fixed paths on the tests site that answer with the responses the
 * link checker must tell apart. tests/ never ships (.distignore).
 *
 * tests/e2e/global-setup.ts copies this file into the tests site's wp-content/mu-plugins for the
 * run and its teardown removes it, with the perflinks_lab_* options it writes. It answers on
 * parse_request, before WordPress routes the request, so there is no theme output.
 *
 * @package Performant\BrokenLinkChecker
 */

add_action(
	'parse_request',
	static function () {
		$path   = (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH );
		$prefix = '/perflinks-lab/';
		if ( ! str_starts_with( $path, $prefix ) ) {
			return;
		}
		perflinks_lab_answer(
			substr( $path, strlen( $prefix ) ),
			(string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' )
		);
	}
);

/**
 * Sends one answer and ends the request. Unknown paths are WordPress's own 404.
 *
 * @param string $slug   The path after /perflinks-lab/.
 * @param string $method The request method.
 */
function perflinks_lab_answer( string $slug, string $method ): void {
	$name = explode( '/', $slug, 2 );
	switch ( $name[0] ) {
		case '200':
			perflinks_lab_send( 200, 'OK' );
		case '301':
			perflinks_lab_send( 301, 'Moved', '/perflinks-lab/200' );
		case '302':
			perflinks_lab_send( 302, 'Found', '/perflinks-lab/200' );
		case 'redirect-loop':
			perflinks_lab_send( 302, 'Found', '/perflinks-lab/redirect-loop' );
		case '404':
			perflinks_lab_send( 404, 'Not here' );
		case '410':
			perflinks_lab_send( 410, 'Gone' );
		case '500':
			perflinks_lab_send( 500, 'Server error' );
		case '403':
			perflinks_lab_send( 403, 'Forbidden' );
		case '429':
			perflinks_lab_send( 429, 'Too many requests' );
		case 'slow':
			sleep( 15 );
			perflinks_lab_send( 200, 'OK, slowly' );
		case 'head-405':
			if ( 'HEAD' === $method ) {
				perflinks_lab_send( 405, 'Method not allowed' );
			}
			perflinks_lab_send( 200, 'OK' );
		case 'flaky':
			perflinks_lab_flaky( $name[1] ?? '' );
		case 'img.png':
			perflinks_lab_send_png();
	}
}

/**
 * The first request for a token gets 500; every later one gets 200. The count is the option's
 * existence, so a new token starts fresh and the teardown deletes the options.
 *
 * @param string $token A-Z, a-z, 0-9, hyphen or underscore, up to 64 characters.
 */
function perflinks_lab_flaky( string $token ): void {
	if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $token ) ) {
		perflinks_lab_send( 404, 'Not here' );
	}
	$option = 'perflinks_lab_' . $token;
	if ( false === get_option( $option, false ) ) {
		add_option( $option, 1, '', 'no' );
		perflinks_lab_send( 500, 'Fails once' );
	}
	perflinks_lab_send( 200, 'OK after one failure' );
}

/*
 * Lab links count as external, so they are checked over HTTP like any other site's (SPEC §9).
 * Takes effect once the plugin's perflinks_link_kind filter exists (issue #5).
 */
add_filter(
	'perflinks_link_kind',
	static function ( $kind, $url ) {
		return str_starts_with( (string) wp_parse_url( (string) $url, PHP_URL_PATH ), '/perflinks-lab/' ) ? 'external' : $kind;
	},
	10,
	2
);

/**
 * @param int         $code     HTTP status.
 * @param string      $body     Plain-text body.
 * @param string|null $location Location header, for redirects.
 */
function perflinks_lab_send( int $code, string $body, ?string $location = null ): void {
	status_header( $code );
	header( 'Content-Type: text/plain; charset=utf-8' );
	header( 'Cache-Control: no-store' );
	if ( null !== $location ) {
		header( 'Location: ' . $location );
	}
	echo esc_html( $body );
	exit;
}

/** A 1×1 transparent PNG, so an <img src> has something to check. */
function perflinks_lab_send_png(): void {
	status_header( 200 );
	header( 'Content-Type: image/png' );
	header( 'Cache-Control: no-store' );
	echo base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- a fixed test image.
	exit;
}
