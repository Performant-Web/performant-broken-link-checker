<?php
/**
 * Turns one Checker result into an outcome, a code and a reason in plain words (SPEC §6 F3, Must never 2).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker;

/**
 * Pure logic: no request, no database. Counting failures over time is Rechecks' job, and a link is
 * only called broken after that count, never from one result here.
 */
final class Classifier {

	/** Codes that mean the site refused an automated check, so the link is not known to be broken. */
	private const REFUSED_CODES = array( 401, 403, 429, 999 );

	/** Codes that mean the page is gone (SPEC §6 F3). */
	private const NOT_FOUND_CODES = array( 404, 410 );

	/** Certificate problems (cURL TLS errors): unverified, never broken. */
	private const TLS_ERRORS = array( 'curl_35', 'curl_51', 'curl_58', 'curl_60' );

	/**
	 * Decides what a Checker result means.
	 *
	 * @param array<string, mixed> $result What Checker::check() returned.
	 * @return array{outcome: string, code: int, reason: string, final_url: string|null, permanent: bool}
	 */
	public static function classify( array $result ): array {
		$code = (int) ( $result['code'] ?? 0 );

		if ( ! empty( $result['error_code'] ) ) {
			return self::failure( (string) $result['error_code'], (string) ( $result['error'] ?? '' ), $code );
		}
		if ( self::is_robot_check( $result ) ) {
			return self::verdict( 'unverified', $code, __( 'The site showed a robot check.', 'performant-broken-link-checker' ) );
		}
		return self::response( $result, $code );
	}

	/**
	 * A result with no response: DNS, connection, timeout, TLS, refused address or redirect loop.
	 *
	 * @param string $error_code cURL-style code or Checker's own code.
	 * @param string $message    The message from the request.
	 * @param int    $code       The code, 0 when there was no response.
	 * @return array{outcome: string, code: int, reason: string, final_url: string|null, permanent: bool}
	 */
	private static function failure( string $error_code, string $message, int $code ): array {
		switch ( $error_code ) {
			case 'curl_6':
				return self::verdict( 'not_found', $code, __( "The site's address could not be found.", 'performant-broken-link-checker' ) );
			case 'curl_7':
				return self::verdict( 'not_found', $code, __( "Nothing answered at the site's address.", 'performant-broken-link-checker' ) );
			case 'curl_28':
				return self::verdict( 'unverified', $code, __( 'The site took longer than 10 seconds to answer.', 'performant-broken-link-checker' ) );
			case 'perflinks_refused':
				return self::verdict( 'unverified', $code, __( 'Not checked: the address is private or not a web address.', 'performant-broken-link-checker' ) );
			case 'perflinks_ipv6_only':
				return self::verdict( 'unverified', $code, __( 'Not checked: the site has only an IPv6 address, which WordPress cannot check safely.', 'performant-broken-link-checker' ) );
			case 'perflinks_redirects':
				return self::verdict( 'unverified', $code, __( 'Too many redirects.', 'performant-broken-link-checker' ) );
		}
		if ( in_array( $error_code, self::TLS_ERRORS, true ) ) {
			return self::verdict( 'unverified', $code, __( "The site's security certificate could not be checked.", 'performant-broken-link-checker' ) );
		}
		$reason = '' !== $message ? $message : __( 'The site could not be checked.', 'performant-broken-link-checker' );
		return self::verdict( 'unverified', $code, $reason );
	}

	/**
	 * A result with a response, by its status code.
	 *
	 * @param array<string, mixed> $result What Checker::check() returned.
	 * @param int                  $code   The status code.
	 * @return array{outcome: string, code: int, reason: string, final_url: string|null, permanent: bool}
	 */
	private static function response( array $result, int $code ): array {
		if ( in_array( $code, self::REFUSED_CODES, true ) ) {
			/* translators: %d: the HTTP status code the site returned. */
			return self::verdict( 'unverified', $code, sprintf( __( 'The site refused automated checks (code %d).', 'performant-broken-link-checker' ), $code ) );
		}
		if ( in_array( $code, self::NOT_FOUND_CODES, true ) ) {
			/* translators: %d: the HTTP status code the site returned. */
			return self::verdict( 'not_found', $code, sprintf( __( 'The page was not found (code %d).', 'performant-broken-link-checker' ), $code ) );
		}
		if ( $code >= 500 && $code <= 599 ) {
			/* translators: %d: the HTTP status code the site returned. */
			return self::verdict( 'server_error', $code, sprintf( __( 'The site returned a server error (code %d).', 'performant-broken-link-checker' ), $code ) );
		}
		if ( $code >= 200 && $code <= 299 ) {
			return self::success( $result, $code );
		}
		/* translators: %d: the HTTP status code the site returned. */
		return self::verdict( 'unverified', $code, sprintf( __( 'The site answered with code %d, which is not clear.', 'performant-broken-link-checker' ), $code ) );
	}

	/**
	 * A 2xx: a permanent redirect when a 301 or 308 led here, otherwise OK (a 302 or 307 chain counts as OK).
	 *
	 * @param array<string, mixed> $result What Checker::check() returned.
	 * @param int                  $code   The status code.
	 * @return array{outcome: string, code: int, reason: string, final_url: string|null, permanent: bool}
	 */
	private static function success( array $result, int $code ): array {
		$final_url = isset( $result['final_url'] ) ? (string) $result['final_url'] : null;
		$hops      = array_column( (array) ( $result['redirects'] ?? array() ), 'code' );
		if ( array_intersect( $hops, array( 301, 308 ) ) ) {
			return array(
				'outcome'   => 'redirect',
				'code'      => $code,
				'reason'    => __( 'The link redirects to another address.', 'performant-broken-link-checker' ),
				'final_url' => $final_url,
				'permanent' => true,
			);
		}
		return array(
			'outcome'   => 'ok',
			'code'      => $code,
			'reason'    => __( 'The link works.', 'performant-broken-link-checker' ),
			'final_url' => $final_url,
			'permanent' => false,
		);
	}

	/**
	 * A challenge page from a bot shield: a cf-mitigated header, or a 403 or 503 whose body shows a challenge.
	 *
	 * @param array<string, mixed> $result What Checker::check() returned.
	 */
	private static function is_robot_check( array $result ): bool {
		$headers = (array) ( $result['headers'] ?? array() );
		if ( isset( $headers['cf-mitigated'] ) ) {
			return true;
		}
		$code = (int) ( $result['code'] ?? 0 );
		return in_array( $code, array( 403, 503 ), true )
			&& str_contains( (string) ( $result['body'] ?? '' ), 'challenge-platform' );
	}

	/**
	 * Builds the classification without a final URL.
	 *
	 * @param string $outcome ok, redirect, not_found, server_error or unverified.
	 * @param int    $code    The status code, 0 when there was no response.
	 * @param string $reason  One sentence in plain words.
	 * @return array{outcome: string, code: int, reason: string, final_url: string|null, permanent: bool}
	 */
	private static function verdict( string $outcome, int $code, string $reason ): array {
		return array(
			'outcome'   => $outcome,
			'code'      => $code,
			'reason'    => $reason,
			'final_url' => null,
			'permanent' => false,
		);
	}
}
