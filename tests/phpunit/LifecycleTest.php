<?php
/**
 * The tables: install, indexes, versions, multisite.
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Tests;

use Performant\BrokenLinkChecker\Jobs;
use Performant\BrokenLinkChecker\Lifecycle;
use Performant\BrokenLinkChecker\Rechecks;
use Performant\BrokenLinkChecker\Settings;
use Performant\BrokenLinkChecker\WeeklyScan;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Test inspection of our own tables.

/**
 * Covers Lifecycle.
 */
class LifecycleTest extends WP_UnitTestCase {

	public function tear_down() {
		perflinks_drop_tables();
		parent::tear_down();
	}

	public function test_install_creates_both_tables_with_the_spec_indexes() {
		perflinks_drop_tables();
		$this->assertFalse( Lifecycle::tables_exist() );

		Lifecycle::install();

		$this->assertTrue( Lifecycle::tables_exist() );
		$this->assertSame(
			array(
				'PRIMARY'             => array( 'id' ),
				'url_hash'            => array( 'url_hash' ),
				'status_last_checked' => array( 'status', 'last_checked' ),
				'next_check'          => array( 'next_check' ),
				'host'                => array( 'host' ),
			),
			$this->indexes( Lifecycle::links_table() )
		);
		$this->assertSame(
			array(
				'PRIMARY'     => array( 'id' ),
				'link_id'     => array( 'link_id' ),
				'object'      => array( 'object_type', 'object_id' ),
				'object_link' => array( 'object_type', 'object_id', 'link_id' ),
			),
			$this->indexes( Lifecycle::places_table() )
		);
		$this->assertSame( Lifecycle::DB_VERSION, get_option( Lifecycle::DB_VERSION_OPTION ) );
	}

	public function test_upgrading_from_version_one_adds_the_covering_places_index() {
		global $wpdb;
		Lifecycle::install();
		$wpdb->query( 'ALTER TABLE ' . Lifecycle::places_table() . ' DROP INDEX object_link' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		update_option( Lifecycle::DB_VERSION_OPTION, '1', false );

		Lifecycle::maybe_upgrade();

		$this->assertArrayHasKey( 'object_link', $this->indexes( Lifecycle::places_table() ) );
		$this->assertSame( Lifecycle::DB_VERSION, get_option( Lifecycle::DB_VERSION_OPTION ) );
	}

	public function test_url_hash_is_unique() {
		global $wpdb;
		Lifecycle::install();
		$unique = $wpdb->get_row( 'SHOW INDEX FROM ' . Lifecycle::links_table() . " WHERE Key_name = 'url_hash'", ARRAY_A );
		$this->assertSame( '0', (string) $unique['Non_unique'] );
	}

	public function test_installing_twice_changes_nothing() {
		global $wpdb;
		Lifecycle::install();
		$wpdb->insert(
			Lifecycle::links_table(),
			array(
				'url_hash' => sha1( 'https://example.com/' ),
				'url'      => 'https://example.com/',
				'kind'     => 'external',
			)
		);
		$before = $this->schema();

		Lifecycle::install();

		$this->assertSame( $before, $this->schema() );
		$this->assertSame( '1', $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Lifecycle::links_table() ) );
	}

	public function test_the_version_option_is_not_autoloaded() {
		Lifecycle::install();
		$this->assertArrayNotHasKey( Lifecycle::DB_VERSION_OPTION, wp_load_alloptions() );
	}

	public function test_maybe_upgrade_installs_when_the_version_differs() {
		perflinks_drop_tables();
		update_option( Lifecycle::DB_VERSION_OPTION, '0', false );

		Lifecycle::maybe_upgrade();

		$this->assertTrue( Lifecycle::tables_exist() );
		$this->assertSame( Lifecycle::DB_VERSION, get_option( Lifecycle::DB_VERSION_OPTION ) );
	}

	/**
	 * Network activation, then a site created afterwards.
	 *
	 * @group ms-required
	 */
	public function test_network_activation_installs_on_every_site_and_on_new_sites() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$existing = self::factory()->blog->create();
		update_site_option( 'active_sitewide_plugins', array( plugin_basename( PERFLINKS_FILE ) => time() ) );

		Lifecycle::activate( true );

		$this->assertTrue( Lifecycle::tables_exist() );
		switch_to_blog( $existing );
		$this->assertTrue( Lifecycle::tables_exist() );
		restore_current_blog();

		$later = self::factory()->blog->create();
		switch_to_blog( $later );
		$exists = Lifecycle::tables_exist();
		$this->assertSame( Lifecycle::DB_VERSION, get_option( Lifecycle::DB_VERSION_OPTION ) );
		perflinks_drop_tables();
		restore_current_blog();
		$this->assertTrue( $exists );

		switch_to_blog( $existing );
		perflinks_drop_tables();
		restore_current_blog();
	}

	public function test_uninstall_site_removes_tables_options_transients_and_events() {
		$this->leave_data_behind();

		Lifecycle::uninstall_site();

		$this->assertFalse( Lifecycle::tables_exist() );
		$this->assertSame( array(), $this->our_options() );
		$this->assertFalse( get_option( Settings::OPTION ) );
		$this->assertFalse( get_transient( 'perflinks_action_notice_1' ) );
		$this->assertSame( array(), $this->our_events() );
	}

	public function test_uninstall_site_keeps_everything_when_keep_data_is_ticked() {
		$this->leave_data_behind();
		Settings::update( array( 'keep_data' => true ) );
		$options = $this->our_options();
		$events  = $this->our_events();

		Lifecycle::uninstall_site();

		$this->assertTrue( Lifecycle::tables_exist() );
		$this->assertSame( $options, $this->our_options() );
		$this->assertSame( $events, $this->our_events() );
		$this->assertTrue( Settings::keep_data() );
	}

	public function test_uninstall_site_without_tables_raises_nothing() {
		global $wpdb;
		perflinks_drop_tables();
		$wpdb->last_error = '';

		Lifecycle::uninstall_site();

		$this->assertSame( '', $wpdb->last_error );
		$this->assertFalse( Lifecycle::tables_exist() );
	}

	/**
	 * The uninstall loop: each site's Keep data decides for that site.
	 *
	 * @group ms-required
	 */
	public function test_uninstall_on_a_network_honours_each_sites_keep_data() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$keep = self::factory()->blog->create();
		$drop = self::factory()->blog->create();
		foreach ( array( $keep, $drop ) as $site ) {
			switch_to_blog( $site );
			Lifecycle::install();
			Settings::update( array( 'keep_data' => $keep === $site ) );
			restore_current_blog();
		}

		Lifecycle::uninstall();

		switch_to_blog( $keep );
		$kept = Lifecycle::tables_exist();
		perflinks_drop_tables();
		restore_current_blog();
		switch_to_blog( $drop );
		$dropped = ! Lifecycle::tables_exist() && false === get_option( Settings::OPTION );
		restore_current_blog();
		$this->assertTrue( $kept );
		$this->assertTrue( $dropped );
	}

	/**
	 * Tables, a scan record, a job option, a transient and every kind of event.
	 */
	private function leave_data_behind(): void {
		Lifecycle::install();
		Settings::update( array( 'keep_data' => false ) );
		update_option( 'perflinks_last_scan', array( 'links' => 3 ), false );
		update_option( Jobs::PREFIX . 'scan', array( 'status' => 'done' ), false );
		set_transient( 'perflinks_action_notice_1', array( 'x' ), 300 );
		wp_schedule_single_event( time() + 60, Jobs::PREFIX . 'scan' );
		wp_schedule_single_event( time() + 60, Rechecks::EVENT );
		WeeklyScan::schedule();
		$this->assertCount( 3, $this->our_events() );
	}

	/**
	 * Every option and transient named `perflinks_%` on this site, by name.
	 *
	 * @return array<string, string>
	 */
	private function our_options(): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s ORDER BY option_name",
				'perflinks\_%',
				'\_transient%perflinks\_%'
			),
			ARRAY_A
		);
		return array_column( $rows, 'option_value', 'option_name' );
	}

	/**
	 * Our cron hooks on this site.
	 *
	 * @return string[]
	 */
	private function our_events(): array {
		$hooks = array();
		foreach ( (array) _get_cron_array() as $events ) {
			foreach ( array_keys( (array) $events ) as $hook ) {
				if ( str_starts_with( (string) $hook, 'perflinks_' ) ) {
					$hooks[] = (string) $hook;
				}
			}
		}
		sort( $hooks );
		return $hooks;
	}

	/**
	 * Index name => columns in order.
	 *
	 * @param string $table Table name.
	 * @return array<string, string[]>
	 */
	private function indexes( string $table ): array {
		global $wpdb;
		$indexes = array();
		foreach ( $wpdb->get_results( "SHOW INDEX FROM {$table}", ARRAY_A ) as $row ) {
			$indexes[ $row['Key_name'] ][ (int) $row['Seq_in_index'] - 1 ] = $row['Column_name'];
		}
		return $indexes;
	}

	/**
	 * Both tables' CREATE statements.
	 *
	 * @return string[]
	 */
	private function schema(): array {
		global $wpdb;
		return array(
			$wpdb->get_var( 'SHOW CREATE TABLE ' . Lifecycle::links_table(), 1 ),
			$wpdb->get_var( 'SHOW CREATE TABLE ' . Lifecycle::places_table(), 1 ),
		);
	}
}
