<?php
/**
 * The tables: install, indexes, versions, multisite.
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Tests;

use Performant\BrokenLinkChecker\Lifecycle;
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
				'PRIMARY' => array( 'id' ),
				'link_id' => array( 'link_id' ),
				'object'  => array( 'object_type', 'object_id' ),
			),
			$this->indexes( Lifecycle::places_table() )
		);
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
