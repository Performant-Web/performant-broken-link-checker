<?php
/**
 * Covers Settings: F9's two switches and the address (SPEC §6 F9).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Tests;

use Performant\BrokenLinkChecker\Settings;
use WP_UnitTestCase;

/**
 * The defaults and what is stored.
 */
class SettingsTest extends WP_UnitTestCase {

	public function tear_down() {
		delete_option( Settings::OPTION );
		parent::tear_down();
	}

	public function test_the_defaults_are_weekly_on_email_off_and_the_admin_email() {
		$this->assertTrue( Settings::get( 'weekly' ) );
		$this->assertFalse( Settings::get( 'email' ) );
		$this->assertSame( '', Settings::get( 'email_to' ) );
		$this->assertSame( get_option( 'admin_email' ), Settings::email_to() );
	}

	public function test_saving_the_admin_email_stores_an_empty_address_so_a_change_is_followed() {
		Settings::update(
			array(
				'weekly'   => false,
				'email'    => true,
				'email_to' => get_option( 'admin_email' ),
			)
		);
		$this->assertSame( '', Settings::get( 'email_to' ) );
		$this->assertFalse( Settings::get( 'weekly' ) );
		$this->assertTrue( Settings::get( 'email' ) );

		update_option( 'admin_email', 'new-owner@example.org' );
		$this->assertSame( 'new-owner@example.org', Settings::email_to() );
	}

	public function test_another_address_is_stored_and_the_option_is_not_autoloaded() {
		Settings::update( array( 'email_to' => 'links@example.org' ) );

		$this->assertSame( 'links@example.org', Settings::email_to() );
		$this->assertTrue( Settings::get( 'weekly' ), 'A key not given keeps its value.' );
		$this->assertArrayNotHasKey( Settings::OPTION, wp_load_alloptions() );
	}

	public function test_keep_data_is_off_by_default_and_stored_without_touching_the_rest() {
		$this->assertFalse( Settings::keep_data() );

		Settings::update(
			array(
				'weekly'   => false,
				'email'    => true,
				'email_to' => 'links@example.org',
			)
		);
		Settings::update( array( 'keep_data' => true ) );

		$this->assertTrue( Settings::keep_data() );
		$this->assertTrue( Settings::get( 'keep_data' ) );
		$this->assertFalse( Settings::get( 'weekly' ) );
		$this->assertTrue( Settings::get( 'email' ) );
		$this->assertSame( 'links@example.org', Settings::get( 'email_to' ) );

		Settings::update( array( 'weekly' => true ) );
		$this->assertTrue( Settings::keep_data(), 'Updating weekly alone keeps Keep data.' );
	}

	public function test_excluded_categories_are_unique_ints_and_a_deleted_one_is_dropped() {
		$a = self::factory()->category->create();
		$b = self::factory()->category->create();
		Settings::update( array( 'email_to' => 'links@example.org' ) );

		Settings::update( array( 'excluded_categories' => array( (string) $a, $a, $b, 0, -3 ) ) );
		$this->assertSame( array( $a, $b ), Settings::excluded_categories() );
		$this->assertSame( 'links@example.org', Settings::get( 'email_to' ) );
		$this->assertTrue( Settings::get( 'weekly' ) );
		$this->assertFalse( Settings::get( 'email' ) );
		$this->assertFalse( Settings::keep_data() );

		wp_delete_term( $b, 'category' );
		Settings::update( array( 'weekly' => false ) );
		$this->assertSame( array( $a ), Settings::excluded_categories() );
	}
}
