<?php
/**
 * The facts support needs, as a plain-text block and as Site Health fields.
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker;

/**
 * Copy diagnostics (SPEC §6 F8, CORE C8): versions, tables against their caps, counts, the last scan,
 * the jobs, the settings in effect and the problems found, each with its fix. Read-only. Nothing
 * personal: no stored URL, link text, post title or ignore-list entry, and of the site's own address
 * only its scheme and host.
 */
final class Diagnostics {

	public const WORDPRESS = 'WordPress';
	public const PLUGIN    = 'Performant Broken Link Checker';
	public const PLUGINS   = 'Plugins';
	public const PROBLEMS  = 'Problems';
	public const LOG       = 'Log';

	/**
	 * The data access.
	 *
	 * @var Links
	 */
	private Links $links;

	/**
	 * Rows per status, when the caller has read them already.
	 *
	 * @var array<string, int>|null
	 */
	private ?array $counts;

	/**
	 * Whether the tables exist, when the caller has asked already.
	 *
	 * @var bool|null
	 */
	private ?bool $tables;

	/**
	 * Takes what the screen has already read, so the box adds no query for it.
	 *
	 * @param Links|null              $links  The data access (its row counts are cached).
	 * @param array<string, int>|null $counts Links::counts(), if read.
	 * @param bool|null               $tables Lifecycle::tables_exist(), if asked.
	 */
	public function __construct( ?Links $links = null, ?array $counts = null, ?bool $tables = null ) {
		$this->links  = $links ?? new Links();
		$this->counts = $counts;
		$this->tables = $tables;
	}

	/**
	 * Every section: label => value, except Problems, a list of lines.
	 *
	 * @return array<string, array<int|string, string>>
	 */
	public function sections(): array {
		return array(
			self::WORDPRESS => $this->wordpress(),
			self::PLUGIN    => $this->plugin(),
			self::PLUGINS   => $this->plugins(),
			self::PROBLEMS  => $this->problems(),
			self::LOG       => EventLog::lines( 20 ),
		);
	}

	/**
	 * The block to paste into a support request.
	 */
	public function text(): string {
		$lines = array();
		foreach ( $this->sections() as $section => $facts ) {
			$lines[] = '### ' . $section;
			if ( self::PROBLEMS === $section ) {
				$lines = array_merge( $lines, $facts ? array_values( $facts ) : array( 'None found.' ) );
			} elseif ( self::LOG === $section ) {
				$lines = array_merge( $lines, $facts );
			} else {
				foreach ( $facts as $label => $value ) {
					$lines[] = $label . ': ' . $value;
				}
			}
			$lines[] = '';
		}
		return rtrim( implode( "\n", $lines ) ) . "\n";
	}

	/**
	 * WordPress, PHP, the server and the site's setup.
	 *
	 * @return array<string, string>
	 */
	private function wordpress(): array {
		global $wpdb;
		$home   = (string) get_option( 'home' );
		$server = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '';
		return array(
			'WordPress'            => (string) get_bloginfo( 'version' ),
			'PHP'                  => PHP_VERSION,
			'Database'             => (string) $wpdb->db_server_info(),
			'Web server'           => '' === $server ? 'unknown' : $server,
			'Multisite'            => self::yes_no( is_multisite() ),
			'Object cache drop-in' => self::yes_no( wp_using_ext_object_cache() ),
			'DISABLE_WP_CRON'      => self::yes_no( self::cron_disabled() ),
			'Home URL'             => wp_parse_url( $home, PHP_URL_SCHEME ) . '://' . wp_parse_url( $home, PHP_URL_HOST ),
		);
	}

	/**
	 * The plugin: versions, tables, counts, the last scan, the jobs and the settings in effect.
	 *
	 * @return array<string, string>
	 */
	private function plugin(): array {
		$tables = $this->tables();
		$facts  = array(
			'Version'          => PERFLINKS_VERSION,
			'Database version' => (string) get_option( Lifecycle::DB_VERSION_OPTION, 'none' ),
			'Tables present'   => self::yes_no( $tables ),
			'Links table'      => $tables ? $this->rows( 'links' ) : 'missing',
			'Places table'     => $tables ? $this->rows( 'places' ) : 'missing',
			'Links by status'  => $tables ? $this->by_status() : 'missing',
		);
		$facts += $this->last_scan();
		foreach ( array( Scanner::JOB, Rechecks::JOB ) as $job ) {
			$facts[ 'Job ' . $job ]             = self::job( $job );
			$facts[ 'Next ' . $job . ' batch' ] = self::next( Jobs::PREFIX . $job );
		}
		$ignored = IgnoreList::all();
		return $facts + array(
			'Next rechecks due'             => self::next( Rechecks::EVENT ),
			'Ignore list'                   => sprintf( '%d URLs, %d hosts', count( $ignored['urls'] ), count( $ignored['hosts'] ) ),
			'perflinks_timeout'             => (string) Checker::request_args( 'HEAD' )['timeout'],
			'perflinks_host_delay'          => (string) ( new HostThrottle() )->delay(),
			'perflinks_max_links'           => (string) $this->links->max( 'links' ),
			'perflinks_max_places'          => (string) $this->links->max( 'places' ),
			'perflinks_post_types'          => implode( ', ', Places::post_types() ),
			'perflinks_link_kind callbacks' => self::yes_no( has_filter( 'perflinks_link_kind' ) ),
		);
	}

	/**
	 * The active theme and plugins: names and versions only.
	 *
	 * @return array<string, string>
	 */
	private function plugins(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$theme  = wp_get_theme();
		$facts  = array( 'Theme' => $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ) );
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		foreach ( get_plugins() as $file => $data ) {
			if ( in_array( $file, $active, true ) ) {
				$facts[ (string) $data['Name'] ] = (string) $data['Version'];
			}
		}
		return $facts;
	}

	/**
	 * What is wrong, one line each with the cause and the fix.
	 *
	 * @return string[]
	 */
	private function problems(): array {
		if ( ! $this->tables() ) {
			return array( "The plugin's tables are missing: deactivate and activate the plugin to create them." );
		}
		$problems = array();
		foreach ( $this->links->at_cap() as $table ) {
			$problems[] = sprintf( 'The %1$s limit is reached (%2$s): new links are not being found. Ignore sites you don\'t need checked, or raise the limit with the perflinks_max_%1$s filter.', $table, $this->rows( $table ) );
		}
		$scan = Jobs::status( Scanner::JOB );
		if ( $scan['failures'] >= Jobs::MAX_FAILURES ) {
			$problems[] = 'The last scan stopped after three failed batches (' . $scan['last_error'] . '). Check the PHP error log, then run Scan now again.';
		}
		if ( self::cron_disabled() && self::cron_late() ) {
			$problems[] = 'WP-Cron is off; make sure a server cron calls wp-cron.php.';
		}
		return $problems;
	}

	/**
	 * The last scan's summary, or that none has run.
	 *
	 * @return array<string, string>
	 */
	private function last_scan(): array {
		$last = get_option( Scanner::LAST_SCAN );
		if ( ! is_array( $last ) ) {
			return array(
				'Last scan'        => 'none',
				'Places by source' => 'not yet counted',
			);
		}
		$by_source = array();
		foreach ( (array) ( $last['places_by_source'] ?? array() ) as $type => $count ) {
			$by_source[] = $type . ' ' . (int) $count;
		}
		return array(
			'Last scan started (UTC)'  => (string) ( $last['started'] ?? '' ),
			'Last scan finished (UTC)' => (string) ( $last['finished'] ?? '' ),
			'Last scan checked'        => (string) (int) ( $last['checked'] ?? 0 ),
			'Last scan cancelled'      => self::yes_no( ! empty( $last['cancelled'] ) ),
			'Last scan trigger'        => (string) ( $last['trigger'] ?? '' ),
			'Places by source'         => isset( $last['places_by_source'] ) ? ( $by_source ? implode( ', ', $by_source ) : 'none' ) : 'not yet counted',
		);
	}

	/**
	 * Rows in a table against its cap.
	 *
	 * @param string $table `links` or `places`.
	 */
	private function rows( string $table ): string {
		return sprintf( '%d of %d', $this->links->count_rows( $table ), $this->links->max( $table ) );
	}

	/**
	 * Rows per status, ignored rows left out.
	 */
	private function by_status(): string {
		$this->counts ??= $this->links->counts();
		$parts          = array();
		foreach ( $this->counts as $status => $rows ) {
			$parts[] = $status . ' ' . $rows;
		}
		return $parts ? implode( ', ', $parts ) : 'none';
	}

	/**
	 * Whether the tables exist, asked once.
	 */
	private function tables(): bool {
		$this->tables ??= Lifecycle::tables_exist();
		return $this->tables;
	}

	/**
	 * A job's status on one line.
	 *
	 * @param string $job The job.
	 */
	private static function job( string $job ): string {
		$status = Jobs::status( $job );
		return sprintf(
			'running %1$s; progress %2$d of %3$d; failures %4$d; last error %5$s',
			self::yes_no( $status['running'] ),
			$status['progress']['done'],
			$status['progress']['total'],
			$status['failures'],
			'' === $status['last_error'] ? 'none' : $status['last_error']
		);
	}

	/**
	 * When an event is next due, in UTC.
	 *
	 * @param string $hook The event's hook.
	 */
	private static function next( string $hook ): string {
		$time = wp_next_scheduled( $hook );
		return false === $time ? 'not scheduled' : gmdate( 'Y-m-d H:i:s', $time );
	}

	/**
	 * Whether DISABLE_WP_CRON is on. The filter lets a test set it; it is not documented.
	 */
	private static function cron_disabled(): bool {
		return (bool) apply_filters( 'perflinks_cron_disabled', defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON );
	}

	/**
	 * Whether an event was due more than an hour ago: nothing has run WP-Cron in that time.
	 */
	private static function cron_late(): bool {
		$crons = _get_cron_array();
		return $crons && min( array_keys( $crons ) ) < time() - HOUR_IN_SECONDS;
	}

	/**
	 * Yes or no.
	 *
	 * @param mixed $value The value.
	 */
	private static function yes_no( $value ): string {
		return $value ? 'yes' : 'no';
	}
}
