<?php
/**
 * Test-only: the leftover scan of QUALITY §3.1 for tests/e2e/org/lifecycle.spec.ts. Run with
 * `wp eval-file <this file>`, with the plugin inactive or uninstalled: it uses no plugin code.
 *
 * Prints a JSON list of what still carries our prefix, each as `<where>:<name>`: options and network
 * options, user and post meta keys, cron hooks on any site, Action Scheduler groups, tables, and an
 * uploads folder.
 *
 * @package Performant\BrokenLinkChecker
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.NamingConventions.PrefixAllGlobals -- a test-only scan.

global $wpdb;
$perflinks_like  = '%' . $wpdb->esc_like( 'perflinks' ) . '%';
$perflinks_found = array();
$perflinks_scan  = static function ( string $where, string $sql ) use ( $wpdb, &$perflinks_found ) {
	foreach ( (array) $wpdb->get_col( $sql ) as $name ) {
		$perflinks_found[] = $where . ':' . $name;
	}
};

$perflinks_sites = is_multisite() ? get_sites(
	array(
		'fields' => 'ids',
		'number' => 0,
	)
) : array( get_current_blog_id() );
foreach ( $perflinks_sites as $perflinks_site ) {
	if ( is_multisite() ) {
		switch_to_blog( (int) $perflinks_site );
	}
	$perflinks_scan( 'option', $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $perflinks_like ) );
	$perflinks_scan( 'postmeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $perflinks_like ) );
	wp_cache_delete( 'cron', 'options' );
	foreach ( (array) _get_cron_array() as $perflinks_hooks ) {
		foreach ( array_keys( (array) $perflinks_hooks ) as $perflinks_hook ) {
			if ( false !== strpos( (string) $perflinks_hook, 'perflinks' ) ) {
				$perflinks_found[] = 'cron:' . $perflinks_hook;
			}
		}
	}
	// Tables named with this site's prefix: the database also holds other installs' (Plugin Check's `wp_pc_`).
	$perflinks_scan( 'table', $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'perflinks' ) . '%' ) );
	$perflinks_groups = $wpdb->prefix . 'actionscheduler_groups';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $perflinks_groups ) ) ) ) {
		$perflinks_scan( 'actionscheduler_group', $wpdb->prepare( "SELECT slug FROM {$perflinks_groups} WHERE slug LIKE %s", $perflinks_like ) );
	}
	if ( is_multisite() ) {
		restore_current_blog();
	}
}
if ( is_multisite() ) {
	$perflinks_scan( 'sitemeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $perflinks_like ) );
}
$perflinks_scan( 'usermeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $perflinks_like ) );
foreach ( (array) glob( wp_upload_dir( null, false )['basedir'] . '/*perflinks*' ) as $perflinks_path ) {
	$perflinks_found[] = 'uploads:' . basename( (string) $perflinks_path );
}

$perflinks_found = array_values( array_unique( $perflinks_found ) );
sort( $perflinks_found );
echo wp_json_encode( $perflinks_found );
