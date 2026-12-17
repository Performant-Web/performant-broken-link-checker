<?php
/**
 * Covers Classifier: one Checker result becomes an outcome and a plain reason (SPEC §6 F3, Must never 2).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Tests;

use Performant\BrokenLinkChecker\Classifier;
use WP_UnitTestCase;

/**
 * Pure logic: the inputs are arrays shaped as Checker::check() returns them, so no request is made.
 */
class ClassifierTest extends WP_UnitTestCase {

	private const URL = 'https://93.184.215.14/page';

	/**
	 * A Checker result with the given fields changed.
	 *
	 * @param array<string, mixed> $overrides Fields to set.
	 * @return array<string, mixed>
	 */
	private static function result( array $overrides = array() ): array {
		return $overrides + array(
			'code'       => 200,
			'error_code' => null,
			'error'      => null,
			'headers'    => array(),
			'body'       => '',
			'method'     => 'GET',
			'final_url'  => self::URL,
			'redirects'  => array(),
		);
	}

	/**
	 * Asserts the outcome and code, and that a reason in words is given.
	 *
	 * @param string               $outcome Expected outcome.
	 * @param int                  $code    Expected code.
	 * @param array<string, mixed> $input   The Checker result.
	 * @return array<string, mixed> The classification, for further asserts.
	 */
	private function assertOutcome( string $outcome, int $code, array $input ): array {
		$classified = Classifier::classify( $input );
		$this->assertSame( $outcome, $classified['outcome'] );
		$this->assertSame( $code, $classified['code'] );
		$this->assertNotSame( '', $classified['reason'] );
		return $classified;
	}

	public function test_200_is_ok() {
		$classified = $this->assertOutcome( 'ok', 200, self::result() );
		$this->assertFalse( $classified['permanent'] );
	}

	public function test_301_then_200_is_a_permanent_redirect_with_the_final_url() {
		$classified = $this->assertOutcome(
			'redirect',
			200,
			self::result(
				array(
					'final_url' => 'https://93.184.215.14/new',
					'redirects' => array(
						array(
							'code' => 301,
							'url'  => 'https://93.184.215.14/new',
						),
					),
				)
			)
		);
		$this->assertTrue( $classified['permanent'] );
		$this->assertSame( 'https://93.184.215.14/new', $classified['final_url'] );
	}

	public function test_308_then_200_is_a_permanent_redirect() {
		$classified = $this->assertOutcome(
			'redirect',
			200,
			self::result(
				array(
					'redirects' => array(
						array(
							'code' => 308,
							'url'  => self::URL,
						),
					),
				)
			)
		);
		$this->assertTrue( $classified['permanent'] );
	}

	public function test_302_then_200_is_ok_and_keeps_the_final_url() {
		$classified = $this->assertOutcome(
			'ok',
			200,
			self::result(
				array(
					'final_url' => 'https://93.184.215.14/temp',
					'redirects' => array(
						array(
							'code' => 302,
							'url'  => 'https://93.184.215.14/temp',
						),
					),
				)
			)
		);
		$this->assertFalse( $classified['permanent'] );
		$this->assertSame( 'https://93.184.215.14/temp', $classified['final_url'] );
	}

	public function test_head_405_then_get_200_is_ok() {
		$this->assertOutcome( 'ok', 200, self::result( array( 'method' => 'GET' ) ) );
	}

	public function test_404_is_not_found() {
		$this->assertOutcome( 'not_found', 404, self::result( array( 'code' => 404 ) ) );
	}

	public function test_410_is_not_found() {
		$this->assertOutcome( 'not_found', 410, self::result( array( 'code' => 410 ) ) );
	}

	public function test_500_is_server_error() {
		$this->assertOutcome( 'server_error', 500, self::result( array( 'code' => 500 ) ) );
	}

	public function test_503_without_a_robot_check_is_server_error() {
		$this->assertOutcome( 'server_error', 503, self::result( array( 'code' => 503 ) ) );
	}

	/**
	 * Codes that mean "the site refused us", never a broken link (Must never 2).
	 *
	 * @return array<string, array{0: int}>
	 */
	public function refusal_codes(): array {
		return array(
			'401' => array( 401 ),
			'403' => array( 403 ),
			'429' => array( 429 ),
			'999' => array( 999 ),
		);
	}

	/**
	 * Runs once per refusal code.
	 *
	 * @param int $code The refused status code.
	 *
	 * @dataProvider refusal_codes
	 */
	public function test_refusal_codes_are_unverified_and_never_broken( int $code ) {
		$classified = $this->assertOutcome( 'unverified', $code, self::result( array( 'code' => $code ) ) );
		$this->assertStringContainsString( (string) $code, $classified['reason'] );
	}

	public function test_cf_mitigated_header_is_a_robot_check() {
		$classified = $this->assertOutcome(
			'unverified',
			403,
			self::result(
				array(
					'code'    => 403,
					'headers' => array( 'cf-mitigated' => 'challenge' ),
				)
			)
		);
		$this->assertStringContainsString( 'robot check', $classified['reason'] );
	}

	public function test_challenge_body_on_503_is_a_robot_check() {
		$this->assertOutcome(
			'unverified',
			503,
			self::result(
				array(
					'code' => 503,
					'body' => '<div data-src="/cdn-cgi/challenge-platform/x"></div>',
				)
			)
		);
	}

	public function test_challenge_body_on_403_is_a_robot_check() {
		$this->assertOutcome(
			'unverified',
			403,
			self::result(
				array(
					'code' => 403,
					'body' => '<div data-src="/cdn-cgi/challenge-platform/x"></div>',
				)
			)
		);
	}

	public function test_dns_failure_is_not_found() {
		$this->assertOutcome(
			'not_found',
			0,
			self::result(
				array(
					'code'       => 0,
					'error_code' => 'curl_6',
					'error'      => 'Could not resolve host: example.invalid',
				)
			)
		);
	}

	public function test_ipv6_only_host_is_unverified_not_broken() {
		$classified = $this->assertOutcome(
			'unverified',
			0,
			self::result(
				array(
					'code'       => 0,
					'error_code' => 'perflinks_ipv6_only',
					'error'      => 'The site has only an IPv6 address.',
				)
			)
		);
		$this->assertStringContainsString( 'IPv6', $classified['reason'] );
	}

	public function test_connection_refused_is_not_found() {
		$this->assertOutcome(
			'not_found',
			0,
			self::result(
				array(
					'code'       => 0,
					'error_code' => 'curl_7',
					'error'      => 'Failed to connect',
				)
			)
		);
	}

	public function test_timeout_is_unverified() {
		$classified = $this->assertOutcome(
			'unverified',
			0,
			self::result(
				array(
					'code'       => 0,
					'error_code' => 'curl_28',
					'error'      => 'Operation timed out',
				)
			)
		);
		$this->assertStringContainsString( 'longer than 10 seconds', $classified['reason'] );
	}

	/**
	 * TLS failures (curl 35, 51, 58, 60) are unverified, never broken.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function tls_error_codes(): array {
		return array(
			'curl_35' => array( 'curl_35' ),
			'curl_51' => array( 'curl_51' ),
			'curl_58' => array( 'curl_58' ),
			'curl_60' => array( 'curl_60' ),
		);
	}

	/**
	 * Runs once per TLS error code.
	 *
	 * @param string $error_code The cURL error code.
	 *
	 * @dataProvider tls_error_codes
	 */
	public function test_tls_errors_are_unverified( string $error_code ) {
		$classified = $this->assertOutcome(
			'unverified',
			0,
			self::result(
				array(
					'code'       => 0,
					'error_code' => $error_code,
					'error'      => 'SSL problem',
				)
			)
		);
		$this->assertStringContainsString( 'certificate', $classified['reason'] );
	}

	public function test_other_wp_error_is_unverified_with_its_message() {
		$classified = $this->assertOutcome(
			'unverified',
			0,
			self::result(
				array(
					'code'       => 0,
					'error_code' => 'http_request_failed',
					'error'      => 'Something odd happened',
				)
			)
		);
		$this->assertSame( 'Something odd happened', $classified['reason'] );
	}

	public function test_refused_address_is_unverified() {
		$classified = $this->assertOutcome(
			'unverified',
			0,
			self::result(
				array(
					'code'       => 0,
					'error_code' => 'perflinks_refused',
					'error'      => 'The address is private, reserved or not allowed.',
				)
			)
		);
		$this->assertStringContainsString( 'private', $classified['reason'] );
	}

	public function test_too_many_redirects_is_unverified() {
		$classified = $this->assertOutcome(
			'unverified',
			0,
			self::result(
				array(
					'code'       => 0,
					'error_code' => 'perflinks_redirects',
					'error'      => 'Too many redirects.',
				)
			)
		);
		$this->assertStringContainsString( 'Too many redirects', $classified['reason'] );
	}

	public function test_unexpected_code_is_unverified() {
		$this->assertOutcome( 'unverified', 418, self::result( array( 'code' => 418 ) ) );
	}
}
