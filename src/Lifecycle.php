<?php
/**
 * Activation, deactivation, uninstall and the plugin's two tables.
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker;

/**
 * Creates and versions `perflinks_links` and `perflinks_places` (SPEC §7), per site.
 *
 * The stored version is compared only on our screen and at the start of a job batch (maybe_upgrade()),
 * never on other requests, so the front end and other admin screens stay at +0 queries (SPEC §8).
 */
final class Lifecycle {

	public const DB_VERSION        = '2';
	public const DB_VERSION_OPTION = 'perflinks_db_version';

	/**
	 * Hooks that must run on every request: only the new-site hook, which costs no query.
	 */
	public static function register(): void {
		add_action( 'wp_initialize_site', array( self::class, 'install_new_site' ), 900 );
	}

	/**
	 * Activation hook: the tables, the rechecks event when links are due, and the weekly event.
	 *
	 * @param bool $network_wide Whether the plugin is being network-activated.
	 */
	public static function activate( $network_wide = false ): void {
		self::each_site(
			$network_wide,
			static function (): void {
				self::install();
				Rechecks::schedule();
				WeeklyScan::schedule();
			}
		);
	}

	/**
	 * Deactivation hook: unschedule every job event, the rechecks event and the weekly event. The data stays (SPEC §10).
	 *
	 * @param bool $network_wide Whether the plugin is being network-deactivated.
	 */
	public static function deactivate( $network_wide = false ): void {
		self::each_site(
			$network_wide,
			static function (): void {
				Jobs::deactivate();
				Rechecks::unschedule();
				WeeklyScan::unschedule();
			}
		);
	}

	/**
	 * Uninstall: clean up every site (each site's Keep data decides for that site), 100 sites at a time
	 * so a large network is never loaded at once (STANDARDS N8).
	 */
	public static function uninstall(): void {
		if ( ! is_multisite() ) {
			self::uninstall_site();
			return;
		}
		$offset = 0;
		do {
			$site_ids = get_sites(
				array(
					'fields'  => 'ids',
					'number'  => 100,
					'offset'  => $offset,
					'orderby' => 'id',
					'order'   => 'ASC',
				)
			);
			foreach ( $site_ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::uninstall_site();
				restore_current_blog();
			}
			$offset += 100;
			$full    = 100 === count( $site_ids );
		} while ( $full );
	}

	/**
	 * Remove everything this plugin created on the current site: both tables, every `perflinks_` option and
	 * transient, and every event. Nothing at all when Keep data is ticked here (SPEC §10). Posts are untouched.
	 */
	public static function uninstall_site(): void {
		if ( Settings::keep_data() ) {
			return;
		}
		global $wpdb;

		Jobs::deactivate();
		wp_unschedule_hook( Rechecks::EVENT );
		wp_unschedule_hook( WeeklyScan::EVENT );

		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i, %i', self::links_table(), self::places_table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Our own tables, on uninstall.

		// A prefix sweep, so an option a later release adds is never left behind (CORE C12). delete_option()
		// on each name, transients included, so the object cache forgets them too.
		$names = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Uninstall reads the names once.
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( 'perflinks_' ) . '%',
				$wpdb->esc_like( '_transient_perflinks_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_perflinks_' ) . '%'
			)
		);
		array_map( 'delete_option', $names );
	}

	/**
	 * Run $task on the current site, or on every site when network-wide.
	 *
	 * @param bool     $network_wide Whether on every site of the network.
	 * @param callable $task         The work for one site.
	 */
	private static function each_site( $network_wide, callable $task ): void {
		if ( ! is_multisite() || ! $network_wide ) {
			$task();
			return;
		}
		$site_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);
		foreach ( $site_ids as $site_id ) {
			switch_to_blog( (int) $site_id );
			$task();
			restore_current_blog();
		}
	}

	/**
	 * A site created after network activation gets the tables and the weekly event too.
	 *
	 * @param \WP_Site $site The new site.
	 */
	public static function install_new_site( $site ): void {
		$network_plugins = (array) get_site_option( 'active_sitewide_plugins', array() );
		if ( ! isset( $network_plugins[ plugin_basename( PERFLINKS_FILE ) ] ) ) {
			return;
		}
		switch_to_blog( (int) $site->blog_id );
		self::install();
		WeeklyScan::schedule();
		restore_current_blog();
	}

	/**
	 * Install the tables when the stored version is not the current one.
	 */
	public static function maybe_upgrade(): void {
		if ( self::DB_VERSION !== get_option( self::DB_VERSION_OPTION ) ) {
			self::install();
		}
	}

	/**
	 * Create or update both tables on the current site and store the version. Safe to run again.
	 */
	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();
		$links           = self::links_table();
		$places          = self::places_table();

		// dbDelta's format: lower-case types, two spaces after PRIMARY KEY, one key per line.
		dbDelta(
			"CREATE TABLE {$links} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
url_hash char(40) NOT NULL,
url text NOT NULL,
host varchar(191) NOT NULL DEFAULT '',
kind varchar(10) NOT NULL,
status varchar(20) NOT NULL DEFAULT 'unchecked',
http_code smallint(5) unsigned NOT NULL DEFAULT 0,
reason varchar(255) NOT NULL DEFAULT '',
fail_count tinyint(3) unsigned NOT NULL DEFAULT 0,
first_failed datetime NULL,
last_checked datetime NULL,
next_check datetime NULL,
final_url text NULL,
ignored tinyint(1) NOT NULL DEFAULT 0,
PRIMARY KEY  (id),
UNIQUE KEY url_hash (url_hash),
KEY status_last_checked (status,last_checked),
KEY next_check (next_check),
KEY host (host)
) {$charset_collate};
CREATE TABLE {$places} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
link_id bigint(20) unsigned NOT NULL,
object_type varchar(20) NOT NULL,
object_id bigint(20) unsigned NOT NULL,
field varchar(40) NOT NULL,
link_text varchar(200) NOT NULL DEFAULT '',
PRIMARY KEY  (id),
KEY link_id (link_id),
KEY object (object_type,object_id),
KEY object_link (object_type,object_id,link_id)
) {$charset_collate};"
		);

		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
	}

	/**
	 * Whether both tables exist on the current site. One cheap query; for the status line and Repair.
	 */
	public static function tables_exist(): bool {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		// SELECT rather than SHOW TABLES, which can't see the temporary tables the test suite makes. LIMIT 0
		// reads no row, and the query fails if either table is missing.
		$wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i, %i LIMIT 0', self::links_table(), self::places_table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our own tables; an existence probe is not cached.
		$exists = '' === $wpdb->last_error;
		$wpdb->suppress_errors( $suppress );
		return $exists;
	}

	/**
	 * The links table name on the current site.
	 */
	public static function links_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'perflinks_links';
	}

	/**
	 * The places table name on the current site.
	 */
	public static function places_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'perflinks_places';
	}
}
