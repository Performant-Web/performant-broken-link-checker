<?php
/**
 * Scan now, Cancel, the progress route and the script's enqueue (SPEC §6 F2).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Tests;

use Performant\BrokenLinkChecker\Admin\ScanControls;
use Performant\BrokenLinkChecker\Jobs;
use Performant\BrokenLinkChecker\Lifecycle;
use Performant\BrokenLinkChecker\Scanner;
use Performant\BrokenLinkChecker\Settings;
use RuntimeException;
use WP_REST_Request;
use WP_UnitTestCase;
use WPDieException;

/**
 * Covers Admin\ScanControls.
 */
class ScanControlsTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Lifecycle::install();
		Scanner::register();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		add_filter( 'wp_redirect', array( $this, 'stop_redirect' ) );
		$_POST    = array();
		$_REQUEST = array();
	}

	public function tear_down() {
		remove_filter( 'wp_redirect', array( $this, 'stop_redirect' ) );
		Jobs::cancel( Scanner::JOB );
		delete_option( Jobs::PREFIX . Scanner::JOB );
		delete_option( Settings::OPTION );
		$_POST    = array();
		$_GET     = array();
		$_REQUEST = array();
		wp_dequeue_script( ScanControls::SCRIPT );
		perflinks_drop_tables();
		parent::tear_down();
	}

	/**
	 * Throw the redirect's address instead of sending it, so the handler stops before exit.
	 *
	 * @param string $location The address.
	 * @throws RuntimeException Always.
	 */
	public function stop_redirect( $location ) {
		throw new RuntimeException( esc_url_raw( (string) $location ) );
	}

	public function test_start_starts_the_scan_and_a_second_start_says_already_running() {
		$this->assertStringContainsString( 'perflinks_notice=started', $this->post( 'handle_start', wp_create_nonce( ScanControls::NONCE ) ) );
		$this->assertTrue( Scanner::status()['running'] );

		$this->assertStringContainsString( 'perflinks_notice=running', $this->post( 'handle_start', wp_create_nonce( ScanControls::NONCE ) ) );
	}

	public function test_cancel_stops_the_scan() {
		Scanner::start();

		$this->assertStringContainsString( 'perflinks_notice=cancelled', $this->post( 'handle_cancel', wp_create_nonce( ScanControls::NONCE ) ) );
		$this->assertFalse( Scanner::status()['running'] );
		$this->assertTrue( Scanner::status()['cancelled'] );
	}

	public function test_a_bad_nonce_or_an_editor_gets_403_and_starts_nothing() {
		$this->assertSame( 403, $this->post( 'handle_start', 'bad-nonce' ) );
		$this->assertFalse( Scanner::status()['running'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->post( 'handle_start', wp_create_nonce( ScanControls::NONCE ) ) );
		$this->assertFalse( Scanner::status()['running'] );

		Scanner::start();
		$this->assertSame( 403, $this->post( 'handle_cancel', wp_create_nonce( ScanControls::NONCE ) ) );
		$this->assertTrue( Scanner::status()['running'] );
	}

	public function test_the_route_answers_an_administrator_an_editor_and_a_visitor() {
		$response = $this->get_status();
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'running'    => false,
				'phase'      => null,
				'done'       => null,
				'total'      => null,
				'started'    => null,
				'finished'   => null,
				'cancelled'  => false,
				'last_error' => null,
			),
			$response->get_data()
		);

		Scanner::start();
		$data = $this->get_status()->get_data();
		$this->assertTrue( $data['running'] );
		$this->assertSame( 'finding', $data['phase'] );
		$this->assertSame( 0, $data['done'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->get_status()->get_status() );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->get_status()->get_status() );
	}

	public function test_the_script_is_enqueued_only_on_our_screen() {
		ScanControls::enqueue( 'index.php' );
		$this->assertFalse( wp_script_is( ScanControls::SCRIPT, 'enqueued' ) );

		ScanControls::enqueue( 'tools_page_performant-broken-link-checker' );
		$this->assertTrue( wp_script_is( ScanControls::SCRIPT, 'enqueued' ) );
		$this->assertContains( 'wp-api-fetch', wp_scripts()->registered[ ScanControls::SCRIPT ]->deps );
	}

	public function test_the_controls_show_the_button_the_last_scan_and_cancel_while_running() {
		$html = $this->controls();
		$this->assertStringContainsString( 'Scan now', $html );
		$this->assertStringContainsString( 'No scan has run yet.', $html );
		$this->assertStringNotContainsString( 'Cancel', $html );

		Scanner::start();
		$html = $this->controls();
		$this->assertMatchesRegularExpression( '/<button[^>]*disabled[^>]*>Scan now/', $html );
		$this->assertStringContainsString( 'Cancel', $html );
		$this->assertStringContainsString( 'aria-live="polite"', $html );
		$this->assertStringContainsString( 'Finding links…', $html );
	}

	public function test_saving_stores_both_switches_and_the_address() {
		$_POST = array(
			'perflinks_email'    => '1',
			'perflinks_email_to' => 'links@example.org',
		);
		$this->assertStringContainsString( 'perflinks_notice=saved', $this->post( 'handle_settings', wp_create_nonce( ScanControls::SETTINGS_NONCE ) ) );

		$this->assertFalse( Settings::get( 'weekly' ), 'An unchecked box is off.' );
		$this->assertTrue( Settings::get( 'email' ) );
		$this->assertSame( 'links@example.org', Settings::email_to() );
	}

	public function test_an_invalid_address_is_refused_with_the_message_and_nothing_changes() {
		$_POST    = array(
			'perflinks_weekly'   => '1',
			'perflinks_email'    => '1',
			'perflinks_email_to' => 'not-an-email',
		);
		$location = $this->post( 'handle_settings', wp_create_nonce( ScanControls::SETTINGS_NONCE ) );

		$this->assertStringContainsString( 'perflinks_notice=invalid_email', $location );
		$this->assertFalse( get_option( Settings::OPTION ) );

		$_GET = array(
			'perflinks_notice'   => 'invalid_email',
			'perflinks_email_to' => 'not-an-email',
		);
		$html = $this->controls();
		$this->assertStringContainsString( 'Enter a valid email address.', $html );
		$this->assertStringContainsString( 'value="not-an-email"', $html );
	}

	public function test_saving_with_a_bad_nonce_or_as_an_editor_gets_403_and_changes_nothing() {
		$_POST = array( 'perflinks_email' => '1' );
		$this->assertSame( 403, $this->post( 'handle_settings', 'bad-nonce' ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->post( 'handle_settings', wp_create_nonce( ScanControls::SETTINGS_NONCE ) ) );
		$this->assertFalse( get_option( Settings::OPTION ) );
	}

	public function test_the_two_checkboxes_render_beside_scan_now_with_email_unchecked_on_a_fresh_install() {
		$html = $this->controls();

		$this->assertStringContainsString( 'Scan automatically every week', $html );
		$this->assertStringContainsString( 'Email me about new broken links', $html );
		$this->assertMatchesRegularExpression( '/<input[^>]*name="perflinks_weekly"[^>]*checked/', $html );
		$this->assertDoesNotMatchRegularExpression( '/<input[^>]*name="perflinks_email"[^>]*checked/', $html );
		$this->assertStringContainsString( 'value="' . get_option( 'admin_email' ) . '"', $html );
		$this->assertLessThan( strpos( $html, 'Scan automatically every week' ), strpos( $html, 'Scan now' ) );
	}

	public function test_the_address_field_never_grows_wider_than_a_phone_screen() {
		$this->assertMatchesRegularExpression( '/<input[^>]*id="perflinks-email-to"[^>]*style="[^"]*max-width:\s*100%/', $this->controls() );
	}

	public function test_the_settings_form_is_capped_to_its_row_so_the_field_cannot_stretch_it() {
		// The form is a flex item; without its own cap it sizes to the 25em field and widens the page.
		$this->assertMatchesRegularExpression( '/<form[^>]*action="[^"]*admin-post\.php"[^>]*style="[^"]*max-width:\s*100%/', $this->controls() );
	}

	public function test_keep_data_renders_after_the_address_unticked_by_default() {
		$html = $this->controls();

		$this->assertMatchesRegularExpression( '/<label><input type="checkbox" name="perflinks_keep_data" value="1"> Keep data when the plugin is deleted<\/label>/', $html );
		$this->assertLessThan( strpos( $html, 'Keep data when the plugin is deleted' ), strpos( $html, 'name="perflinks_email_to"' ) );
	}

	public function test_saving_stores_keep_data_ticked_and_unticked() {
		$_POST = array( 'perflinks_keep_data' => '1' );
		$this->post( 'handle_settings', wp_create_nonce( ScanControls::SETTINGS_NONCE ) );
		$this->assertTrue( Settings::keep_data() );

		$_POST = array();
		$this->post( 'handle_settings', wp_create_nonce( ScanControls::SETTINGS_NONCE ) );
		$this->assertFalse( Settings::keep_data() );
	}

	public function test_the_screen_lists_categories_with_ticked_ones_checked_or_says_none_are_skipped() {
		$a = self::factory()->category->create( array( 'name' => 'Alpha' ) );
		$b = self::factory()->category->create( array( 'name' => 'Beta' ) );
		$this->assertStringContainsString( 'No categories are skipped.', $this->controls() );
		$this->assertStringContainsString( 'Unticked categories come back at the next scan.', $this->controls() );

		Settings::update( array( 'excluded_categories' => array( $b ) ) );
		$html = $this->controls();
		$this->assertStringNotContainsString( 'No categories are skipped.', $html );
		$this->assertMatchesRegularExpression( '/value="' . $b . '"[^>]*checked/', $html );
		$this->assertDoesNotMatchRegularExpression( '/value="' . $a . '"[^>]*checked/', $html );
	}

	public function test_saving_two_ticked_categories_stores_them_and_keeps_the_other_settings() {
		$a = self::factory()->category->create();
		$b = self::factory()->category->create();
		Settings::update( array( 'weekly' => true ) );
		$_POST = array(
			'perflinks_weekly'    => '1',
			'perflinks_email'     => '1',
			'perflinks_email_to'  => 'me@example.org',
			'perflinks_keep_data' => '1',
			'post_category'       => array( (string) $a, (string) $b ),
		);
		$this->assertStringContainsString( 'perflinks_notice=saved_skipped', $this->post( 'handle_settings', wp_create_nonce( ScanControls::SETTINGS_NONCE ) ) );
		$this->assertSame( array( $a, $b ), get_option( Settings::OPTION )['excluded_categories'] );
		$this->assertTrue( Settings::get( 'weekly' ) );
		$this->assertTrue( Settings::get( 'email' ) );
		$this->assertSame( 'me@example.org', Settings::email_to() );
		$this->assertTrue( Settings::keep_data() );
	}

	public function test_more_than_100_ticked_categories_store_nothing() {
		$_POST = array(
			'perflinks_weekly' => '1',
			'post_category'    => range( 1, 101 ),
		);
		$this->assertStringContainsString( 'perflinks_notice=too_many_categories', $this->post( 'handle_settings', wp_create_nonce( ScanControls::SETTINGS_NONCE ) ) );
		$this->assertFalse( get_option( Settings::OPTION ) );
	}

	public function test_saving_categories_without_the_nonce_or_the_capability_stores_nothing() {
		$a     = self::factory()->category->create();
		$_POST = array( 'post_category' => array( (string) $a ) );
		$this->assertSame( 403, $this->post( 'handle_settings', 'bad-nonce' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->post( 'handle_settings', wp_create_nonce( ScanControls::SETTINGS_NONCE ) ) );
		$this->assertSame( array(), Settings::excluded_categories() );
	}

	/**
	 * Call a form handler as a POST with this nonce.
	 *
	 * @param string $handler handle_start, handle_cancel or handle_settings.
	 * @param string $nonce   The nonce.
	 * @return string|int The redirect's address, or the wp_die() code.
	 */
	private function post( string $handler, string $nonce ) {
		$_POST['_wpnonce']    = $nonce;
		$_REQUEST['_wpnonce'] = $nonce;
		try {
			ScanControls::$handler();
		} catch ( RuntimeException $e ) {
			return $e->getMessage();
		} catch ( WPDieException $e ) {
			return (int) $e->getCode();
		}
		$this->fail( 'The handler neither redirected nor died.' );
	}

	/**
	 * GET the progress route as the current user.
	 */
	private function get_status(): \WP_REST_Response {
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook, so the route is registered on the test server.
		return rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/performant-links/v1/scan' ) );
	}

	/**
	 * The controls' HTML.
	 */
	private function controls(): string {
		ob_start();
		ScanControls::render();
		return (string) ob_get_clean();
	}
}
