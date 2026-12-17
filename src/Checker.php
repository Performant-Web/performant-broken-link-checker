<?php
/**
 * Fetches one external URL safely and reports what happened (SPEC §6 F2, §7 Requests, CORE C7).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker;

/**
 * The plugin's only HTTP caller. It doesn't decide a link's status (Classifier) or pace hosts
 * (HostThrottle); it asks once, politely and safely, and returns the answer as it came.
 */
final class Checker {

	public const MAX_REDIRECTS = 5;
	public const MAX_BODY      = 65536;

	private const DEFAULT_TIMEOUT = 10;

	/** Codes some servers give to HEAD when GET would work (SPEC §6 F2). */
	private const GET_FALLBACK_CODES = array( 405, 501, 403 );

	/**
	 * Checks one URL: HEAD first, GET on 405, 501 or 403; redirects followed one hop at a time.
	 *
	 * @param string $url The absolute URL to check.
	 * @return array{code: int, error_code: string|null, error: string|null, headers: array<string, mixed>, body: string, method: string, final_url: string, redirects: list<array{code: int, url: string}>, ms: int}
	 */
	public static function check( string $url ): array {
		$started   = microtime( true );
		$redirects = array();
		$current   = $url;

		while ( true ) {
			$refusal = self::refusal( $current );
			if ( null !== $refusal ) {
				$result = self::failure( $refusal[0], $refusal[1], 'HEAD' );
				break;
			}
			$result = self::fetch( $current );
			$next   = self::redirect_target( $result, $current );
			if ( null === $next ) {
				break;
			}
			$redirects[] = array(
				'code' => $result['code'],
				'url'  => $next,
			);
			if ( count( $redirects ) > self::MAX_REDIRECTS ) {
				$result = self::failure( 'perflinks_redirects', 'Too many redirects.', $result['method'] );
				break;
			}
			$current = $next;
		}

		$result['final_url'] = $current;
		$result['redirects'] = $redirects;
		$result['ms']        = (int) round( ( microtime( true ) - $started ) * 1000 );
		return $result;
	}

	/**
	 * One hop: HEAD, then GET when the server won't answer HEAD.
	 *
	 * @param string $url A URL that passed refusal().
	 * @return array{code: int, error_code: string|null, error: string|null, headers: array<string, mixed>, body: string, method: string}
	 */
	private static function fetch( string $url ): array {
		$result = self::request( $url, 'HEAD' );
		if ( in_array( $result['code'], self::GET_FALLBACK_CODES, true ) ) {
			$result = self::request( $url, 'GET' );
		}
		return $result;
	}

	/**
	 * One request through wp_safe_remote_request, so WordPress validates the address too.
	 *
	 * @param string $url    The URL.
	 * @param string $method HEAD or GET.
	 * @return array{code: int, error_code: string|null, error: string|null, headers: array<string, mixed>, body: string, method: string}
	 */
	private static function request( string $url, string $method ): array {
		$response = wp_safe_remote_request( $url, self::request_args( $method ) );
		if ( is_wp_error( $response ) ) {
			return self::failure( self::error_code( $response ), $response->get_error_message(), $method );
		}

		$headers = wp_remote_retrieve_headers( $response );
		$headers = is_array( $headers ) ? $headers : $headers->getAll();
		$body    = 'GET' === $method ? substr( (string) wp_remote_retrieve_body( $response ), 0, self::MAX_BODY ) : '';
		return array(
			'code'       => (int) wp_remote_retrieve_response_code( $response ),
			'error_code' => null,
			'error'      => null,
			'headers'    => array_change_key_case( $headers, CASE_LOWER ),
			'body'       => $body,
			'method'     => $method,
		);
	}

	/**
	 * The arguments every request carries (SPEC §7 Requests, Must never 6).
	 *
	 * @param string $method HEAD or GET.
	 * @return array<string, mixed>
	 */
	public static function request_args( string $method ): array {
		/** This filter is documented in SPEC.md §7 (Settings). */
		$timeout = (int) apply_filters( 'perflinks_timeout', self::DEFAULT_TIMEOUT );
		return array(
			'method'              => $method,
			'timeout'             => max( 1, $timeout ),
			'redirection'         => 0,
			'limit_response_size' => self::MAX_BODY,
			'cookies'             => array(),
			'headers'             => array(),
			'sslverify'           => true,
			'user-agent'          => self::user_agent(),
		);
	}

	/**
	 * Names the plugin and its version, never the site (SPEC Decision 4).
	 */
	public static function user_agent(): string {
		return 'Mozilla/5.0 (compatible; PerformantLinkChecker/' . PERFLINKS_VERSION . ')';
	}

	/**
	 * Why a URL must not be requested at all, or null when it may be.
	 *
	 * @param string $url The URL.
	 * @return array{0: string, 1: string}|null Error code and message.
	 */
	private static function refusal( string $url ): ?array {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! in_array( strtolower( $parts['scheme'] ?? '' ), array( 'http', 'https' ), true ) ) {
			return array( 'perflinks_refused', 'Only http and https links are checked.' );
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return array( 'perflinks_refused', 'Links with a user name or password are not checked.' );
		}
		if ( false !== wp_http_validate_url( $url ) ) {
			return null;
		}
		// wp_http_validate_url() also fails when the name doesn't resolve: that is a DNS failure
		// (cURL error 6), which Classifier reads as broken, not a refusal.
		$host = trim( (string) ( $parts['host'] ?? '' ), '.' );
		if ( '' !== $host && ! filter_var( $host, FILTER_VALIDATE_IP ) && gethostbyname( $host ) === $host ) {
			return array( 'curl_6', 'Could not resolve host: ' . $host );
		}
		return array( 'perflinks_refused', 'The address is private, reserved or not allowed.' );
	}

	/**
	 * The absolute URL a redirect points to, or null when the response isn't a redirect.
	 *
	 * @param array<string, mixed> $result  What request() returned.
	 * @param string               $current The URL that gave this response.
	 */
	private static function redirect_target( array $result, string $current ): ?string {
		if ( $result['code'] < 300 || $result['code'] > 399 ) {
			return null;
		}
		$location = $result['headers']['location'] ?? '';
		if ( is_array( $location ) ) {
			$location = (string) end( $location );
		}
		if ( ! is_string( $location ) || '' === trim( $location ) ) {
			return null;
		}
		return \WP_Http::make_absolute_url( trim( $location ), $current );
	}

	/**
	 * The cURL error number as curl_<n> when the message carries one, else the WP_Error code.
	 *
	 * @param \WP_Error $error The failed request.
	 */
	private static function error_code( \WP_Error $error ): string {
		if ( preg_match( '/cURL error (\d+)/i', $error->get_error_message(), $match ) ) {
			return 'curl_' . $match[1];
		}
		return (string) $error->get_error_code();
	}

	/**
	 * A result with no response.
	 *
	 * @param string $code    Error code.
	 * @param string $message Error message.
	 * @param string $method  The method that failed, or would have been used.
	 * @return array{code: int, error_code: string, error: string, headers: array<string, mixed>, body: string, method: string}
	 */
	private static function failure( string $code, string $message, string $method ): array {
		return array(
			'code'       => 0,
			'error_code' => $code,
			'error'      => $message,
			'headers'    => array(),
			'body'       => '',
			'method'     => $method,
		);
	}
}
