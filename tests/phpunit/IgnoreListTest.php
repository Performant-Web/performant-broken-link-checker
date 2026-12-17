<?php
/**
 * The ignore list: storage, matching, the ignored column and the scan's skip.
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Tests;

use Performant\BrokenLinkChecker\IgnoreList;
use Performant\BrokenLinkChecker\Jobs;
use Performant\BrokenLinkChecker\Lifecycle;
use Performant\BrokenLinkChecker\Links;
use Performant\BrokenLinkChecker\Scanner;
use WP_UnitTestCase;

/**
 * Covers IgnoreList.
 */
class IgnoreListTest extends WP_UnitTestCase {

	/**
	 * The data access.
	 *
	 * @var Links
	 */
	private Links $links;

	/**
	 * URLs requested over HTTP.
	 *
	 * @var string[]
	 */
	private array $requests = array();

	public function set_up() {
		parent::set_up();
		Lifecycle::install();
		$this->links = new Links();
		delete_option( IgnoreList::OPTION );
	}

	public function tear_down() {
		Jobs::deactivate();
		Jobs::reset_registry();
		Scanner::use_clock( null, null );
		delete_option( IgnoreList::OPTION );
		perflinks_drop_tables();
		parent::tear_down();
	}

	public function test_a_host_covers_itself_and_its_subdomains_only() {
		$ids = $this->links->upsert_many( array( 'https://example.com/a', 'https://www.example.com/b', 'https://a.b.EXAMPLE.com/c', 'https://notexample.com/d' ) );

		$this->assertTrue( IgnoreList::add_host( 'example.com' ) );

		$this->assertSame( 1, (int) $this->links->get( $ids['https://example.com/a'] )['ignored'] );
		$this->assertSame( 1, (int) $this->links->get( $ids['https://www.example.com/b'] )['ignored'] );
		$this->assertSame( 0, (int) $this->links->get( $ids['https://notexample.com/d'] )['ignored'] );
		$this->assertTrue( IgnoreList::matches( 'https://a.b.example.com/c', 'A.B.Example.com:8080' ) );
		$this->assertFalse( IgnoreList::matches( 'https://notexample.com/d', 'notexample.com' ) );
		$this->assertArrayNotHasKey( IgnoreList::OPTION, wp_load_alloptions(), 'The option is not autoloaded.' );
	}

	public function test_removing_a_host_unmarks_its_links_unless_a_url_entry_still_matches() {
		$ids = $this->links->upsert_many( array( 'https://example.com/a', 'https://www.example.com/b' ) );
		$this->links->update_check( $ids['https://example.com/a'], array( 'status' => 'broken' ) );
		IgnoreList::add_host( 'example.com' );
		IgnoreList::add_url( 'https://www.example.com/b' );

		$this->assertTrue( IgnoreList::remove_host( 'example.com' ) );

		$this->assertSame( 0, (int) $this->links->get( $ids['https://example.com/a'] )['ignored'] );
		$this->assertSame( 'broken', $this->links->get( $ids['https://example.com/a'] )['status'], 'The status stays until the next check.' );
		$this->assertSame( 1, (int) $this->links->get( $ids['https://www.example.com/b'] )['ignored'] );

		$this->assertTrue( IgnoreList::remove_url( 'https://www.example.com/b' ) );
		$this->assertSame( 0, (int) $this->links->get( $ids['https://www.example.com/b'] )['ignored'] );
		$this->assertSame(
			array(
				'urls'  => array(),
				'hosts' => array(),
			),
			IgnoreList::all()
		);
	}

	public function test_input_is_trimmed_normalised_and_a_url_gives_its_host() {
		$this->assertTrue( IgnoreList::add_host( '  https://Shop.Example.org:8443/path  ' ) );
		$this->assertTrue( IgnoreList::add_url( ' /about/../contact ' ) );

		$this->assertSame( array( 'shop.example.org' ), IgnoreList::all()['hosts'] );
		$this->assertSame( array( home_url( '/contact' ) ), IgnoreList::all()['urls'] );
	}

	public function test_a_javascript_entry_and_other_non_addresses_are_refused() {
		foreach ( array( 'javascript:alert(1)', 'not a host', '', 'example.com/path' ) as $input ) {
			$this->assertFalse( IgnoreList::add_host( $input ), $input );
			$this->assertSame( 'invalid', IgnoreList::last_error() );
		}
		$this->assertFalse( IgnoreList::add_url( 'javascript:alert(1)' ) );
		$this->assertSame( 'invalid', IgnoreList::last_error() );
		$this->assertSame( 0, IgnoreList::count() );
	}

	public function test_the_1001st_entry_is_refused() {
		$hosts = array();
		for ( $i = 1; $i <= IgnoreList::MAX; $i++ ) {
			$hosts[] = 'host' . $i . '.example';
		}
		update_option(
			IgnoreList::OPTION,
			array(
				'urls'  => array(),
				'hosts' => $hosts,
			),
			false
		);

		$this->assertFalse( IgnoreList::add_host( 'one-more.example' ) );
		$this->assertSame( 'full', IgnoreList::last_error() );
		$this->assertTrue( IgnoreList::add_url( 'https://example.com/' ), 'Links have their own 1,000.' );
		$this->assertCount( IgnoreList::MAX, IgnoreList::all()['hosts'] );
	}

	public function test_a_scan_makes_no_request_to_an_ignored_host() {
		Jobs::reset_registry();
		Scanner::register();
		Scanner::use_clock( null, '__return_null' );
		add_filter( 'pre_http_request', array( $this, 'respond' ), 10, 3 );
		IgnoreList::add_host( 'ignored.example' );
		self::factory()->post->create( array( 'post_content' => '<a href="https://www.ignored.example/x">x</a> <a href="https://93.184.215.2/">y</a>' ) );

		$this->assertTrue( Scanner::start() );
		for ( $i = 0; $i < 20; $i++ ) {
			if ( ! Scanner::status()['running'] ) {
				break;
			}
			do_action( 'perflinks_job_scan' );
		}

		$this->assertFalse( Scanner::status()['running'] );
		$this->assertSame( array( 'https://93.184.215.2/' ), array_values( array_unique( $this->requests ) ) );
		$ignored = $this->links->find_by_urls( array( 'https://www.ignored.example/x' ) );
		$this->assertSame( 1, (int) $this->links->get( (int) $ignored[0]['id'] )['ignored'] );
	}

	/**
	 * Records the request and answers 200.
	 *
	 * @param false|array $pre  Unused.
	 * @param array       $args Unused.
	 * @param string      $url  Request URL.
	 * @return array
	 */
	public function respond( $pre, $args, $url ) {
		$this->requests[] = $url;
		return array(
			'headers'  => array(),
			'body'     => '',
			'response' => array(
				'code'    => 200,
				'message' => '',
			),
			'cookies'  => array(),
		);
	}
}
