<?php
/**
 * The job runner (CORE C5).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker;

/**
 * Runs long work in time-limited batches on WP-Cron: resumable, with progress, cancel and a lock (SPEC Must never 4, §8).
 *
 * Generic: it knows nothing about links. Each job keeps one option, `perflinks_job_<name>` (autoload off), holding its
 * state, progress and lock; each batch is a single WP-Cron event, `perflinks_job_<name>`, and the next one is scheduled
 * as soon as a batch ends. While a batch runs, a watchdog event sits on the same hook, due after its lock goes stale:
 * WP-Cron removes an event before it fires, so a batch that dies (fatal, memory, killed request) would otherwise leave
 * nothing scheduled. Registering a job only adds a hook, so a page load runs no job code and no query.
 */
final class Jobs {

	public const PREFIX             = 'perflinks_job_';
	public const DEFAULT_TIME_LIMIT = 20;

	/** A lock younger than the time limit plus this many seconds belongs to a batch that may still be running. */
	public const LOCK_GRACE = 60;

	/** Failed batches in a row that stop a job. */
	public const MAX_FAILURES = 3;

	/** The last error when a batch never returned and left its lock behind. */
	private const CRASHED = 'A batch stopped without finishing (a fatal error, a memory limit or a killed request).';

	/**
	 * Registered jobs, by name.
	 *
	 * @var array<string, array{callback: callable, time_limit: int}>
	 */
	private static array $jobs = array();

	/**
	 * Register a job and hook its batch to its cron event.
	 *
	 * @param string               $name A short name: lower-case letters, digits, `_` and `-`.
	 * @param array<string, mixed> $args `callback` (gets the state and the batch's deadline as a microtime,
	 *                                   returns `state`, `done` and `progress`), `time_limit` (seconds, default 20).
	 */
	public static function register( string $name, array $args ): void {
		$name = sanitize_key( $name );
		if ( '' === $name || ! isset( $args['callback'] ) || ! is_callable( $args['callback'] ) ) {
			return;
		}
		self::$jobs[ $name ] = array(
			'callback'   => $args['callback'],
			'time_limit' => max( 1, (int) ( $args['time_limit'] ?? self::DEFAULT_TIME_LIMIT ) ),
		);

		$hook = self::PREFIX . $name;
		if ( ! has_action( $hook, array( self::class, 'run_current' ) ) ) {
			add_action( $hook, array( self::class, 'run_current' ) );
		}
	}

	/**
	 * Start a job from the given state.
	 *
	 * @param string               $name  The job.
	 * @param array<string, mixed> $state Its initial state.
	 * @return bool False if the job is not registered or is already running.
	 */
	public static function start( string $name, array $state = array() ): bool {
		$name = sanitize_key( $name );
		if ( ! isset( self::$jobs[ $name ] ) || self::is_running( $name, self::load( $name ) ) ) {
			return false;
		}
		$record            = self::blank();
		$record['running'] = true;
		$record['started'] = time();
		$record['state']   = $state;
		// The lock is an option, not an atomic lock: two batches overlap only if WP-Cron fires the event twice
		// within the grace period, which lock_is_fresh() guards against. That is acceptable for resumable batches.
		self::save( $name, $record );
		self::schedule( $name );
		return true;
	}

	/**
	 * A job's status.
	 *
	 * @param string $name The job.
	 * @return array{running: bool, progress: array{done: int, total: int}, started: ?int, finished: ?int, last_error: string, cancelled: bool, failures: int}
	 */
	public static function status( string $name ): array {
		$name   = sanitize_key( $name );
		$record = self::load( $name );
		return array(
			'running'    => self::is_running( $name, $record ),
			'progress'   => $record['progress'],
			'started'    => $record['started'],
			'finished'   => $record['finished'],
			'last_error' => $record['last_error'],
			'cancelled'  => $record['cancelled'],
			'failures'   => (int) $record['failures'],
		);
	}

	/**
	 * A job's saved state: what its callback returned last, or what start() was given.
	 *
	 * @param string $name The job.
	 * @return array<string, mixed>
	 */
	public static function state( string $name ): array {
		return (array) self::load( sanitize_key( $name ) )['state'];
	}

	/**
	 * Record why a job could not start, for its status. The job is left as it is.
	 *
	 * @param string $name    The job.
	 * @param string $message The reason, in plain words.
	 */
	public static function record_error( string $name, string $message ): void {
		$name                 = sanitize_key( $name );
		$record               = self::load( $name );
		$record['last_error'] = $message;
		self::save( $name, $record );
	}

	/**
	 * Cancel a job: the next batch sees the flag and does nothing, and its event is unscheduled.
	 *
	 * @param string $name The job.
	 */
	public static function cancel( string $name ): void {
		$name   = sanitize_key( $name );
		$record = self::load( $name );
		if ( $record['running'] ) {
			$record['running']   = false;
			$record['cancelled'] = true;
			$record['finished']  = time();
			self::save( $name, $record );
			self::log( $name, 'cancelled', $record );
		}
		wp_clear_scheduled_hook( self::PREFIX . $name );
	}

	/**
	 * Deactivation: unschedule every job event, on every site when network-wide. State stays (SPEC §10).
	 *
	 * @param bool $network_wide Whether the plugin is being network-deactivated.
	 */
	public static function deactivate( $network_wide = false ): void {
		if ( ! is_multisite() || ! $network_wide ) {
			self::unschedule_all();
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
			self::unschedule_all();
			restore_current_blog();
		}
	}

	/**
	 * The cron callback: runs one batch of the job whose hook is firing.
	 */
	public static function run_current(): void {
		self::run( substr( (string) current_action(), strlen( self::PREFIX ) ) );
	}

	/**
	 * Run one batch of a job, then schedule the next unless it is done, cancelled or failed too often.
	 *
	 * @param string $name The job.
	 */
	public static function run( string $name ): void {
		if ( ! isset( self::$jobs[ $name ] ) ) {
			return;
		}
		$job    = self::$jobs[ $name ];
		$record = self::load( $name );
		if ( ! $record['running'] || $record['cancelled'] || self::lock_is_fresh( $record, $job['time_limit'] ) ) {
			return;
		}
		// A lock left behind means the batch that took it never returned: count it as a failed batch, then resume.
		if ( (int) $record['lock'] > 0 ) {
			$record = self::failed( $record, self::CRASHED );
			self::log( $name, 'failed', $record );
			if ( ! $record['running'] ) {
				$record['lock'] = 0;
				self::finish( $name, $record );
				return;
			}
		}
		$record['lock'] = time();
		self::save( $name, $record );
		self::watch( $name, $job['time_limit'] );

		try {
			$result = call_user_func( $job['callback'], $record['state'], microtime( true ) + $job['time_limit'] );
			$record = self::succeeded( $record, is_array( $result ) ? $result : array() );
			if ( ! $record['running'] ) {
				self::log( $name, 'finished', $record );
			}
		} catch ( \Throwable $error ) {
			$record = self::failed( $record, $error->getMessage() );
			self::log( $name, 'failed', $record );
		}
		$record['lock'] = 0;

		// A cancel that came in while the batch ran wins: keep the new state, schedule nothing.
		if ( self::load( $name, true )['cancelled'] ) {
			$record['running']   = false;
			$record['cancelled'] = true;
		}
		self::finish( $name, $record );
	}

	/**
	 * Forget every registered job. For tests.
	 */
	public static function reset_registry(): void {
		foreach ( array_keys( self::$jobs ) as $name ) {
			remove_action( self::PREFIX . $name, array( self::class, 'run_current' ) );
		}
		self::$jobs = array();
	}

	/**
	 * The record after a batch returned.
	 *
	 * @param array<string, mixed> $record The job's record.
	 * @param array<string, mixed> $result What the callback returned.
	 * @return array<string, mixed>
	 */
	private static function succeeded( array $record, array $result ): array {
		$progress           = (array) ( $result['progress'] ?? array() );
		$record['state']    = (array) ( $result['state'] ?? array() );
		$record['progress'] = array(
			'done'  => (int) ( $progress['done'] ?? 0 ),
			'total' => (int) ( $progress['total'] ?? 0 ),
		);
		$record['failures'] = 0;
		if ( ! empty( $result['done'] ) ) {
			$record['running']  = false;
			$record['finished'] = time();
		}
		return $record;
	}

	/**
	 * The record after a batch failed (it threw, or it never returned): the state saved before it is kept, so the next
	 * batch resumes from it.
	 *
	 * @param array<string, mixed> $record  The job's record.
	 * @param string               $message Why the batch failed, in plain words.
	 * @return array<string, mixed>
	 */
	private static function failed( array $record, string $message ): array {
		$record['last_error'] = $message;
		$record['failures']   = (int) $record['failures'] + 1;
		if ( $record['failures'] >= self::MAX_FAILURES ) {
			$record['running']  = false;
			$record['finished'] = time();
		}
		return $record;
	}

	/**
	 * One event-log entry for a job that finished, was cancelled or had a batch fail (CORE C6).
	 *
	 * @param string               $name   The job.
	 * @param string               $what   finished, cancelled or failed.
	 * @param array<string, mixed> $record The job's record after it.
	 */
	private static function log( string $name, string $what, array $record ): void {
		$message = 'failed' === $what
			? (string) $record['last_error']
			: sprintf( '%d of %d done', $record['progress']['done'], $record['progress']['total'] );
		EventLog::add( 'job', '', 0, 0, $name . ' ' . $what . ': ' . EventLog::clean( $message ) );
	}

	/**
	 * Whether a job is running: started, not finished, and with a batch scheduled or in progress.
	 *
	 * Deactivation removes the events but keeps the record, so a record alone does not make a job running.
	 *
	 * @param string               $name   The job.
	 * @param array<string, mixed> $record Its record.
	 */
	private static function is_running( string $name, array $record ): bool {
		if ( ! $record['running'] ) {
			return false;
		}
		$time_limit = self::$jobs[ $name ]['time_limit'] ?? self::DEFAULT_TIME_LIMIT;
		return false !== wp_next_scheduled( self::PREFIX . $name ) || self::lock_is_fresh( $record, $time_limit );
	}

	/**
	 * Whether a batch holds the lock: taken less than the time limit plus the grace period ago.
	 *
	 * @param array<string, mixed> $record     The job's record.
	 * @param int                  $time_limit The job's time limit.
	 */
	private static function lock_is_fresh( array $record, int $time_limit ): bool {
		$lock = (int) $record['lock'];
		return $lock > 0 && time() - $lock < $time_limit + self::LOCK_GRACE;
	}

	/**
	 * Save the record, drop the batch's watchdog, and schedule the next batch if the job is still running.
	 *
	 * @param string               $name   The job.
	 * @param array<string, mixed> $record The record.
	 */
	private static function finish( string $name, array $record ): void {
		self::save( $name, $record );
		wp_clear_scheduled_hook( self::PREFIX . $name );
		if ( $record['running'] ) {
			self::schedule( $name );
		}
	}

	/**
	 * Schedule the watchdog for a batch that is starting: due once its lock is stale, so a batch that dies is resumed.
	 *
	 * @param string $name       The job.
	 * @param int    $time_limit The job's time limit.
	 */
	private static function watch( string $name, int $time_limit ): void {
		wp_clear_scheduled_hook( self::PREFIX . $name );
		wp_schedule_single_event( time() + $time_limit + self::LOCK_GRACE + 1, self::PREFIX . $name );
	}

	/**
	 * Schedule the job's next batch now.
	 *
	 * @param string $name The job.
	 */
	private static function schedule( string $name ): void {
		if ( false === wp_next_scheduled( self::PREFIX . $name ) ) {
			wp_schedule_single_event( time(), self::PREFIX . $name );
		}
	}

	/**
	 * Remove every `perflinks_job_*` event on the current site, registered in this request or not.
	 */
	private static function unschedule_all(): void {
		$hooks = array();
		foreach ( (array) _get_cron_array() as $events ) {
			foreach ( array_keys( (array) $events ) as $hook ) {
				if ( str_starts_with( (string) $hook, self::PREFIX ) ) {
					$hooks[ $hook ] = true;
				}
			}
		}
		foreach ( array_keys( $hooks ) as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
	}

	/**
	 * A job's record, with every field present.
	 *
	 * @param string $name  The job.
	 * @param bool   $fresh Read past the options cache, to see a cancel from another request.
	 * @return array<string, mixed>
	 */
	private static function load( string $name, bool $fresh = false ): array {
		if ( $fresh ) {
			wp_cache_delete( self::PREFIX . $name, 'options' );
		}
		$stored = get_option( self::PREFIX . $name, array() );
		return array_merge( self::blank(), is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Save a job's record, not autoloaded.
	 *
	 * @param string               $name   The job.
	 * @param array<string, mixed> $record The record.
	 */
	private static function save( string $name, array $record ): void {
		update_option( self::PREFIX . $name, $record, false );
	}

	/**
	 * An empty record.
	 *
	 * @return array<string, mixed>
	 */
	private static function blank(): array {
		return array(
			'state'      => array(),
			'running'    => false,
			'progress'   => array(
				'done'  => 0,
				'total' => 0,
			),
			'started'    => null,
			'finished'   => null,
			'last_error' => '',
			'cancelled'  => false,
			'failures'   => 0,
			'lock'       => 0,
		);
	}
}
