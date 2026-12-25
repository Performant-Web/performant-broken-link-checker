<?php
/**
 * The WP-CLI command: `wp performant-links scan` and `wp performant-links list` (SPEC §6 F7).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker;

/**
 * Finds and checks links, and lists them, from the shell.
 *
 * Registered only when WP-CLI runs, so no CLI code loads on web requests. The scan is the same job as
 * Scan now, run batch after batch in this process: the lock, the batch limits and the host throttle apply.
 */
final class Cli {

	/** Rows read per query by `list`, so memory stays flat however many links there are. */
	public const PAGE_SIZE = 500;

	/** `--status` values and the stored statuses each one lists; none means every status. */
	public const STATUSES = array(
		'broken'       => array( 'broken' ),
		'server_error' => array( 'server_error' ),
		'failing'      => array( 'failed_once', 'failed_twice' ),
		'unverified'   => array( 'unverified' ),
		'redirected'   => array( 'redirected' ),
		'ok'           => array( 'ok' ),
		'unchecked'    => array( 'unchecked' ),
		'all'          => array(),
	);

	/** The fields `list` prints. */
	public const FIELDS = array( 'id', 'url', 'status', 'code', 'reason', 'first_failed', 'last_checked', 'places' );

	/** Seconds the scan loop waits when another process holds the batch lock; replaced in tests. */
	private const WAIT = 1;

	/**
	 * Register the command, when WP-CLI is running.
	 */
	public static function register(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'performant-links', self::class );
		}
	}

	/**
	 * Find every published post's links and check each one, the same way as Scan now.
	 *
	 * ## EXAMPLES
	 *
	 *     wp performant-links scan
	 *
	 * @param array<int, string>    $args       Unused.
	 * @param array<string, string> $assoc_args Unused.
	 */
	public function scan( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WP-CLI passes both.
		$bar   = null;
		$shown = 0;
		try {
			$summary = self::run_scan(
				// The total is known once finding ends; the bar starts then.
				static function ( int $done, int $total ) use ( &$bar, &$shown ): void {
					if ( null === $bar && $total > 0 ) {
						$bar = \WP_CLI\Utils\make_progress_bar( __( 'Checking links', 'performant-broken-link-checker' ), $total );
					}
					if ( null !== $bar && $done > $shown ) {
						$bar->tick( $done - $shown );
						$shown = $done;
					}
				}
			);
		} catch ( \RuntimeException $error ) {
			\WP_CLI::error( $error->getMessage() );
			return;
		}
		if ( null !== $bar ) {
			$bar->finish();
		}
		\WP_CLI::success(
			sprintf(
				/* translators: 1: links checked, 2: broken links, 3: links that could not be verified. */
				__( 'Checked %1$d links: %2$d broken, %3$d could not verify.', 'performant-broken-link-checker' ),
				$summary['checked'],
				$summary['broken'],
				$summary['unverified']
			)
		);
	}

	/**
	 * List links by status.
	 *
	 * ## OPTIONS
	 *
	 * [--status=<status>]
	 * : broken, server_error, failing, unverified, redirected, ok, unchecked or all.
	 * ---
	 * default: broken
	 * ---
	 *
	 * [--found-in=<kind>]
	 * : Only links found in posts, comments, fields, widgets or template-parts.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp performant-links list --status=failing --format=csv
	 *
	 * @subcommand list
	 *
	 * @param array<int, string>    $args       Unused.
	 * @param array<string, string> $assoc_args `status` and `format`.
	 */
	public function list_( array $args, array $assoc_args ): void {
		$status = (string) ( $assoc_args['status'] ?? 'broken' );
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		$found  = (string) ( $assoc_args['found-in'] ?? '' );
		if ( '' !== $found && ! isset( Links::FOUND_IN[ $found ] ) ) {
			/* translators: %s: the values allowed, comma separated. */
			\WP_CLI::error( sprintf( __( '--found-in must be one of %s.', 'performant-broken-link-checker' ), implode( ', ', array_keys( Links::FOUND_IN ) ) ) );
			return;
		}
		try {
			$rows = self::rows( $status, self::PAGE_SIZE, $found );
		} catch ( \InvalidArgumentException $error ) {
			\WP_CLI::error( $error->getMessage() );
			return;
		}
		if ( 'table' === $format && ! $rows->valid() ) {
			return;
		}
		\WP_CLI\Utils\format_items( $format, $rows, self::fields( $status ) );
	}

	/**
	 * Start the scan job and run its batches here until it stops.
	 *
	 * @param callable|null $on_batch Called after each batch with the links checked and the total.
	 * @param callable|null $wait     Sleeps for a number of seconds while another process holds the lock; null for sleep().
	 * @return array{checked: int, broken: int, unverified: int}
	 * @throws \RuntimeException When a scan is already running or the tables are missing.
	 */
	public static function run_scan( ?callable $on_batch = null, ?callable $wait = null ): array {
		if ( ! Lifecycle::tables_exist() ) {
			throw new \RuntimeException( __( "The plugin's tables are missing.", 'performant-broken-link-checker' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Printed in the shell by WP_CLI::error(), never in HTML.
		}
		if ( ! Scanner::start() ) {
			throw new \RuntimeException( __( 'A scan is already running.', 'performant-broken-link-checker' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Printed in the shell by WP_CLI::error(), never in HTML.
		}
		do {
			$before = Jobs::state( Scanner::JOB );
			Jobs::run( Scanner::JOB );
			$status = Scanner::status();
			if ( $status['running'] && Jobs::state( Scanner::JOB ) === $before ) {
				// A batch from WP-Cron holds the lock: let it finish rather than spin.
				null === $wait ? sleep( self::WAIT ) : $wait( self::WAIT );
			}
			if ( null !== $on_batch ) {
				$on_batch( $status['done'], $status['total'] );
			}
		} while ( $status['running'] );
		$counts = ( new Links() )->counts();
		return array(
			'checked'    => $status['done'],
			'broken'     => (int) ( $counts['broken'] ?? 0 ),
			'unverified' => (int) ( $counts['unverified'] ?? 0 ),
		);
	}

	/**
	 * The rows `list` prints for a `--status` value, read a page at a time.
	 *
	 * @param string $status    A key of STATUSES.
	 * @param int    $page_size Rows per query.
	 * @param string $found_in  A key of Links::FOUND_IN, or empty.
	 * @return \Generator<int, array<string, mixed>>
	 * @throws \InvalidArgumentException For an unknown status.
	 */
	public static function rows( string $status, int $page_size = self::PAGE_SIZE, string $found_in = '' ): \Generator {
		if ( ! isset( self::STATUSES[ $status ] ) ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Printed in the shell by WP_CLI::error(), never in HTML.
			throw new \InvalidArgumentException(
				sprintf(
					/* translators: 1: the status given, 2: the statuses allowed. */
					__( 'Unknown status %1$s. Use one of: %2$s.', 'performant-broken-link-checker' ),
					$status,
					implode( ', ', array_keys( self::STATUSES ) )
				)
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
		return self::pages( self::STATUSES[ $status ], 'all' === $status, max( 1, $page_size ), $found_in );
	}

	/**
	 * The fields `list` prints for a `--status` value: ignored rows, and the field, only with `all`.
	 *
	 * @param string $status A key of STATUSES.
	 * @return string[]
	 */
	public static function fields( string $status ): array {
		return 'all' === $status ? array_merge( self::FIELDS, array( 'ignored' ) ) : self::FIELDS;
	}

	/**
	 * Every matching row, one query per page.
	 *
	 * @param string[] $statuses        Statuses; none for every status.
	 * @param bool     $include_ignored Whether ignored rows are included.
	 * @param int      $page_size       Rows per query.
	 * @param string   $found_in        A key of Links::FOUND_IN, or empty.
	 * @return \Generator<int, array<string, mixed>>
	 */
	private static function pages( array $statuses, bool $include_ignored, int $page_size, string $found_in ): \Generator {
		$links  = new Links();
		$offset = 0;
		do {
			$page = $links->export_page( $statuses, $include_ignored, $page_size, $offset, $found_in );
			foreach ( $page as $row ) {
				yield self::row( $row );
			}
			$offset += $page_size;
			$full    = count( $page ) === $page_size;
		} while ( $full );
	}

	/**
	 * A stored row as `list` prints it.
	 *
	 * @param array<string, mixed> $row A links row with its places count.
	 * @return array<string, mixed>
	 */
	private static function row( array $row ): array {
		return array(
			'id'           => (int) $row['id'],
			'url'          => (string) $row['url'],
			'status'       => (string) $row['status'],
			'code'         => (int) $row['http_code'],
			'reason'       => (string) $row['reason'],
			'first_failed' => $row['first_failed'],
			'last_checked' => $row['last_checked'],
			'places'       => (int) $row['places'],
			'ignored'      => (int) $row['ignored'],
		);
	}
}
