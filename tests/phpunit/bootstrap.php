<?php
/**
 * PHPUnit bootstrap: loads the WordPress test suite (wp-env tests-cli sets WP_TESTS_DIR) and the plugin.
 *
 * @package Performant\BrokenLinkChecker
 */

$perflinks_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $perflinks_tests_dir ) {
	$perflinks_tests_dir = '/wordpress-phpunit';
}

if ( ! file_exists( $perflinks_tests_dir . '/includes/functions.php' ) ) {
	fwrite( STDERR, "WordPress test suite not found in {$perflinks_tests_dir}. Run the tests inside wp-env (see CLAUDE.md).\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.Security.EscapeOutput.OutputNotEscaped
	exit( 1 );
}

// The WordPress test suite reads this exact name.
define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__, 2 ) . '/vendor/yoast/phpunit-polyfills' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound

require_once $perflinks_tests_dir . '/includes/functions.php';
require_once __DIR__ . '/accessible.php';

// WooCommerce, when the site has it (bin/dev up with WOOCOMMERCE=on); its tests skip without it.
$perflinks_woocommerce = dirname( __DIR__, 3 ) . '/woocommerce/woocommerce.php';

tests_add_filter(
	'muplugins_loaded',
	static function () use ( $perflinks_woocommerce ) {
		if ( file_exists( $perflinks_woocommerce ) ) {
			require $perflinks_woocommerce;
		}
		require dirname( __DIR__, 2 ) . '/performant-broken-link-checker.php';
	}
);

// WooCommerce's tables in the test database, as its own test suite creates them.
tests_add_filter(
	'setup_theme',
	static function () {
		if ( class_exists( 'WC_Install' ) ) {
			WC_Install::install();
			// Headers are already sent in a test run: no session cookie at logout.
			add_filter( 'woocommerce_set_cookie_enabled', '__return_false' );
		}
	}
);

require $perflinks_tests_dir . '/includes/bootstrap.php';

// get_plugin_data() for the header tests.
require_once ABSPATH . 'wp-admin/includes/plugin.php';

/**
 * Drop the plugin's tables on the current site. The test suite turns them into temporary tables,
 * which live for the whole connection, so tests that install them drop them afterwards.
 */
function perflinks_drop_tables() {
	global $wpdb;
	foreach ( array( 'perflinks_links', 'perflinks_places' ) as $perflinks_table ) {
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}{$perflinks_table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Test clean-up of our own tables.
	}
}

/**
 * Install the plugin's tables as real tables. Links::replace_object() names a table twice in one
 * statement (the cap check), which MySQL refuses for temporary tables. Creating a table commits the
 * open transaction, so call this in set_up() and drop the tables after parent::tear_down() rolls back.
 *
 * @param WP_UnitTestCase $test The running test.
 */
function perflinks_install_real_tables( $test ) {
	remove_filter( 'query', array( $test, '_create_temporary_tables' ) );
	remove_filter( 'query', array( $test, '_drop_temporary_tables' ) );
	perflinks_drop_tables();
	Performant\BrokenLinkChecker\Lifecycle::install();
}
