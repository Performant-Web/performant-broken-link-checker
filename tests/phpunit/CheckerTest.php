<?php
/**
 * Covers Checker: one URL fetched safely (SPEC §6 F2, §7 Requests, Must never 6).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Tests;

use Performant\BrokenLinkChecker\Checker;
use Performant\BrokenLinkChecker\EventLog;
use WP_Error;
use WP_UnitTestCase;

/**
 * Responses come from pre_http_request, so no request leaves the test. Public hosts are IP
 * literals so the tests don't depend on DNS.
 */
class CheckerTest extends WP_UnitTestCase {

	private const PUBLIC_URL = 'https://93.184.215.14/page';

	/**
	 * Responses to give, in order; the last one repeats.
	 *
	 * @var array<int, array|WP_Error>
	 */
	private array $responses = array();

	/**
	 * Each request made: [ 'url' => string, 'args' => array ].
	 *
	 * @var array<int, array{url: string, args: array}>
	 */
	private array $requests = array();

	public function set_up(): void {
		parent::set_up();
		EventLog::reset();
		delete_option( EventLog::OPTION );
		add_filter( 'pre_http_request', array( $this, 'respond' ), 10, 3 );
		// A stack may define WP_HOME as localhost; core allows a private address for the site's own host.
		add_filter( 'pre_option_home', array( $this, 'home' ) );
	}

	/**
	 * A home URL that is not localhost, whatever the stack's WP_HOME says.
	 */
	public function home(): string {
		return 'https://mysite.test';
	}

	/**
	 * Records the request and gives the next queued response.
	 *
	 * @param false|array $pre  Unused.
	 * @param array       $args Request arguments.
	 * @param string      $url  Request URL.
	 * @return array|WP_Error
	 */
	public function respond( $pre, $args, $url ) {
		$this->requests[] = array(
			'url'  => $url,
			'args' => $args,
		);
		return count( $this->responses ) > 1 ? array_shift( $this->responses ) : $this->responses[0];
	}

	private static function response( int $code, array $headers = array(), string $body = '' ): array {
		return array(
			'headers'  => $headers,
			'body'     => $body,
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'cookies'  => array(),
		);
	}

	public function test_200_to_head_is_one_request() {
		$this->responses = array( self::response( 200, array( 'Content-Type' => 'text/html' ) ) );

		$result = Checker::check( self::PUBLIC_URL );

		$this->assertCount( 1, $this->requests );
		$this->assertSame( 'HEAD', $this->requests[0]['args']['method'] );
		$this->assertSame( 200, $result['code'] );
		$this->assertNull( $result['error_code'] );
		$this->assertSame( 'HEAD', $result['method'] );
		$this->assertSame( self::PUBLIC_URL, $result['final_url'] );
		$this->assertSame( array(), $result['redirects'] );
		$this->assertSame( 'text/html', $result['headers']['content-type'] );
		$this->assertSame( '', $result['body'] );
		$this->assertIsInt( $result['ms'] );
	}

	/**
	 * A server that won't answer HEAD is asked again with GET.
	 *
	 * @dataProvider head_refusals
	 *
	 * @param int $code The answer to HEAD.
	 */
	public function test_head_refusal_falls_back_to_get( int $code ) {
		$this->responses = array( self::response( $code ), self::response( 200, array(), 'hello' ) );

		$result = Checker::check( self::PUBLIC_URL );

		$this->assertSame( array( 'HEAD', 'GET' ), array_column( array_column( $this->requests, 'args' ), 'method' ) );
		$this->assertSame( 200, $result['code'] );
		$this->assertSame( 'GET', $result['method'] );
		$this->assertSame( 'hello', $result['body'] );
	}

	public static function head_refusals(): array {
		return array(
			'405' => array( 405 ),
			'501' => array( 501 ),
			'403' => array( 403 ),
		);
	}

	public function test_404_to_head_is_not_retried_with_get() {
		$this->responses = array( self::response( 404 ) );

		$this->assertSame( 404, Checker::check( self::PUBLIC_URL )['code'] );
		$this->assertCount( 1, $this->requests );
	}

	public function test_301_then_200_keeps_the_final_url_and_the_hop() {
		$this->responses = array(
			self::response( 301, array( 'location' => '/moved' ) ),
			self::response( 200 ),
		);

		$result = Checker::check( self::PUBLIC_URL );

		$this->assertSame( 200, $result['code'] );
		$this->assertSame( 'https://93.184.215.14/moved', $result['final_url'] );
		$this->assertSame(
			array(
				array(
					'code' => 301,
					'url'  => 'https://93.184.215.14/moved',
				),
			),
			$result['redirects']
		);
		$this->assertSame( array( self::PUBLIC_URL, 'https://93.184.215.14/moved' ), array_column( $this->requests, 'url' ) );
		$this->assertSame( 0, $this->requests[0]['args']['redirection'] );
	}

	public function test_six_redirects_stop_with_perflinks_redirects() {
		$hops            = array_map( fn( $n ) => 'https://93.184.215.14/hop' . $n, range( 1, 6 ) );
		$this->responses = array_map(
			fn( $i ) => self::response( 302, array( 'location' => $hops[ $i ] ) ),
			array_keys( $hops )
		);

		$result = Checker::check( self::PUBLIC_URL );

		$this->assertSame( 'perflinks_redirects', $result['error_code'] );
		$this->assertSame( 0, $result['code'] );
		$this->assertCount( 6, $this->requests );
		$this->assertCount( 6, $result['redirects'] );
		// The 6th redirect is recorded but never requested, so the last URL requested is the 5th hop.
		$this->assertSame( $hops[4], $result['final_url'] );
	}

	public function test_five_redirects_are_followed() {
		$this->responses = array_merge(
			array_fill( 0, 5, self::response( 301, array( 'location' => self::PUBLIC_URL ) ) ),
			array( self::response( 200 ) )
		);

		$result = Checker::check( self::PUBLIC_URL );

		$this->assertSame( 200, $result['code'] );
		$this->assertCount( 5, $result['redirects'] );
	}

	public function test_timeout_is_returned_as_curl_28() {
		$this->responses = array( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 10001 milliseconds with 0 bytes received' ) );

		$result = Checker::check( self::PUBLIC_URL );

		$this->assertSame( 0, $result['code'] );
		$this->assertSame( 'curl_28', $result['error_code'] );
		$this->assertStringContainsString( 'timed out', $result['error'] );
	}

	public function test_error_without_a_curl_number_keeps_the_wp_error_code() {
		$this->responses = array( new WP_Error( 'http_request_failed', 'Something else.' ) );

		$this->assertSame( 'http_request_failed', Checker::check( self::PUBLIC_URL )['error_code'] );
	}

	public function test_every_request_carries_the_safe_arguments() {
		add_filter(
			'perflinks_timeout',
			static function () {
				return 7;
			}
		);
		$this->responses = array( self::response( 405 ), self::response( 200 ) );

		Checker::check( self::PUBLIC_URL );

		$this->assertCount( 2, $this->requests );
		$home_host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		foreach ( $this->requests as $request ) {
			$args = $request['args'];
			$this->assertSame( 'Mozilla/5.0 (compatible; PerformantLinkChecker/' . PERFLINKS_VERSION . ')', $args['user-agent'] );
			$this->assertStringNotContainsString( $home_host, $args['user-agent'] );
			$this->assertSame( 7, $args['timeout'] );
			$this->assertSame( 65536, $args['limit_response_size'] );
			$this->assertSame( array(), $args['cookies'] );
			$this->assertTrue( $args['sslverify'] );
			$this->assertTrue( $args['reject_unsafe_urls'] );
			$this->assertArrayNotHasKey( 'authorization', array_change_key_case( (array) $args['headers'], CASE_LOWER ) );
		}
	}

	public function test_timeout_defaults_to_ten_seconds() {
		$this->responses = array( self::response( 200 ) );

		Checker::check( self::PUBLIC_URL );

		$this->assertSame( 10, $this->requests[0]['args']['timeout'] );
	}

	/**
	 * Unsafe schemes, private addresses and credentials are refused before any request.
	 *
	 * @dataProvider unsafe_urls
	 *
	 * @param string $url The URL to refuse.
	 */
	public function test_unsafe_url_makes_no_request( string $url ) {
		$this->responses = array( self::response( 200 ) );

		$result = Checker::check( $url );

		$this->assertSame( array(), $this->requests );
		$this->assertSame( 0, $result['code'] );
		$this->assertSame( 'perflinks_refused', $result['error_code'] );
	}

	public static function unsafe_urls(): array {
		return array(
			'ftp'         => array( 'ftp://93.184.215.14/file' ),
			'file'        => array( 'file:///etc/passwd' ),
			'loopback'    => array( 'http://127.0.0.1/' ),
			'private'     => array( 'http://10.0.0.1/' ),
			'metadata'    => array( 'http://169.254.169.254/' ),
			'credentials' => array( 'http://user:pass@example.com/' ),
		);
	}

	public function test_redirect_to_a_private_address_is_refused_at_that_hop() {
		$this->responses = array( self::response( 302, array( 'location' => 'http://127.0.0.1/admin' ) ) );

		$result = Checker::check( self::PUBLIC_URL );

		$this->assertCount( 1, $this->requests );
		$this->assertSame( 'perflinks_refused', $result['error_code'] );
		$this->assertSame( 'http://127.0.0.1/admin', $result['final_url'] );
		$this->assertCount( 1, $result['redirects'] );
	}

	public function test_name_that_does_not_resolve_is_curl_6_and_makes_no_request() {
		$this->responses = array( self::response( 200 ) );

		$result = Checker::check( 'http://no-such-host.invalid/' );

		$this->assertSame( array(), $this->requests );
		$this->assertSame( 'curl_6', $result['error_code'] );
	}

	/**
	 * A name that resolves to a private address is refused, not reported as a DNS failure.
	 * localhost resolves to 127.0.0.1 through the system hosts file.
	 */
	public function test_name_that_resolves_to_a_private_address_is_refused() {
		$this->responses = array( self::response( 200 ) );

		$result = Checker::check( 'http://localhost/' );

		$this->assertSame( array(), $this->requests );
		$this->assertSame( 'perflinks_refused', $result['error_code'] );
	}

	/**
	 * Tells a refused address, an IPv6-only name and a name that doesn't resolve apart (SPEC §5.1, §6 F3).
	 *
	 * @dataProvider unresolved_hosts
	 *
	 * @param string $ipv4     What gethostbyname() returned.
	 * @param bool   $has_aaaa Whether the name has an IPv6 record.
	 * @param string $code     The error code expected.
	 */
	public function test_unresolved_chooses_the_error_code( string $ipv4, bool $has_aaaa, string $code ) {
		$this->assertSame( $code, Checker::unresolved( 'a.example', $ipv4, $has_aaaa )[0] );
	}

	public static function unresolved_hosts(): array {
		return array(
			'a private IPv4 address'       => array( '10.0.0.1', false, 'perflinks_refused' ),
			'an IPv6-only name'            => array( 'a.example', true, 'perflinks_ipv6_only' ),
			'a name that does not resolve' => array( 'a.example', false, 'curl_6' ),
		);
	}

	public function test_get_body_is_capped_at_64_kb() {
		$this->responses = array( self::response( 405 ), self::response( 200, array(), str_repeat( 'a', 70000 ) ) );

		$this->assertSame( 65536, strlen( Checker::check( self::PUBLIC_URL )['body'] ) );
	}

	/**
	 * An IP-literal host, so the test needs no DNS; the issue's example.com would be resolved by core first.
	 */
	public function test_a_check_logs_one_request_by_host_without_path_or_query() {
		$this->responses = array(
			self::response( 301, array( 'Location' => 'https://93.184.215.14/c/d?token=secret' ) ),
			self::response( 200 ),
		);

		Checker::check( 'https://93.184.215.14/a/b?token=secret' );
		EventLog::flush();

		$log = EventLog::recent( 10 );
		$this->assertCount( 1, $log );
		$this->assertSame( 'request', $log[0]['type'] );
		$this->assertSame( '93.184.215.14', $log[0]['host'] );
		$this->assertSame( 200, $log[0]['code'] );
		$this->assertSame( 'HEAD, 1 redirect', $log[0]['note'] );
		$stored = (string) wp_json_encode( get_option( EventLog::OPTION ) );
		foreach ( array( 'token', 'secret', '/a/b', '/c/d' ) as $part ) {
			$this->assertStringNotContainsString( $part, $stored );
		}
	}

	public function test_a_refused_check_logs_its_error_code() {
		$this->responses = array( self::response( 200 ) );

		Checker::check( 'https://10.0.0.1/x' );
		EventLog::flush();

		$entry = EventLog::recent( 1 )[0];
		$this->assertSame( '10.0.0.1', $entry['host'] );
		$this->assertSame( 0, $entry['code'] );
		$this->assertSame( 'perflinks_refused', $entry['note'] );
	}
}
