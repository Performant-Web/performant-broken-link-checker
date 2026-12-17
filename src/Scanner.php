<?php
/**
 * The scan as a job: find every published post's links, then check each link once (SPEC §6 F1, F2).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Reads post ids in id order, past the last one read; WP_Query has no "ID greater than".

/**
 * Runs only in the job runner, in batches of at most 25 links or 20 seconds (Must never 4, §8). Finding
 * reads published posts, then custom menu links, 100 at a time, through the same code as a save. Checking
 * reads each link that is not ignored once, by id; every outcome goes through Rechecks.
 */
final class Scanner {

	public const JOB             = 'scan';
	public const LAST_SCAN       = 'perflinks_last_scan';
	public const TIME_LIMIT      = 20;
	public const OBJECTS_PER_RUN = 100;
	public const LINKS_PER_RUN   = 25;

	/**
	 * The clock for deadlines and the throttle; null for microtime(). Tests inject a fake.
	 *
	 * @var callable|null
	 */
	private static $clock = null;

	/**
	 * The sleep for the throttle; null for usleep(). Tests inject a fake.
	 *
	 * @var callable|null
	 */
	private static $sleep = null;

	/**
	 * The throttle of the batch running now, so check_links() carries host times across calls.
	 *
	 * @var HostThrottle|null
	 */
	private static ?HostThrottle $throttle = null;

	/**
	 * Register the scan with the job runner. Adds a hook only: no query.
	 */
	public static function register(): void {
		Jobs::register(
			self::JOB,
			array(
				'callback'   => array( self::class, 'run_batch' ),
				'time_limit' => self::TIME_LIMIT,
			)
		);
	}

	/**
	 * Use this clock and sleep instead of the real ones. For tests; null restores the real ones.
	 *
	 * @param callable|null $clock Returns the time in seconds.
	 * @param callable|null $sleep Sleeps for a number of seconds.
	 */
	public static function use_clock( ?callable $clock, ?callable $sleep ): void {
		self::$clock    = $clock;
		self::$sleep    = $sleep;
		self::$throttle = null;
	}

	/**
	 * Start a scan.
	 *
	 * @param string $trigger What started it: manual (Scan now, WP-CLI) or weekly (WeeklyScan).
	 * @return bool False when a scan is already running or the tables are missing.
	 */
	public static function start( string $trigger = 'manual' ): bool {
		if ( ! Lifecycle::tables_exist() ) {
			Jobs::record_error( self::JOB, __( "The plugin's tables are missing.", 'performant-broken-link-checker' ) );
			return false;
		}
		return Jobs::start(
			self::JOB,
			array(
				'phase'    => 'finding',
				'stage'    => 'posts',
				'after'    => 0,
				'carry'    => array(),
				'done'     => 0,
				'total'    => 0,
				'throttle' => array(),
				'trigger'  => sanitize_key( $trigger ),
				'since'    => gmdate( 'Y-m-d H:i:s' ),
			)
		);
	}

	/**
	 * Cancel a running scan before its next batch, and record it as the last scan.
	 */
	public static function cancel(): void {
		$status = Jobs::status( self::JOB );
		Jobs::cancel( self::JOB );
		if ( $status['running'] ) {
			self::record_last_scan( Jobs::state( self::JOB ), true );
			Rechecks::schedule();
			Notifier::maybe_send();
		}
	}

	/**
	 * The scan's status: the job's, plus its phase and progress.
	 *
	 * @return array<string, mixed>
	 */
	public static function status(): array {
		$state = Jobs::state( self::JOB );
		return Jobs::status( self::JOB ) + array(
			'phase' => 'checking' === ( $state['phase'] ?? '' ) ? 'checking' : 'finding',
			'done'  => (int) ( $state['done'] ?? 0 ),
			'total' => (int) ( $state['total'] ?? 0 ),
		);
	}

	/**
	 * One batch: the job runner's callback.
	 *
	 * @param array<string, mixed> $state    The state the last batch returned.
	 * @param float                $deadline When the batch must end, as a microtime.
	 * @return array{state: array<string, mixed>, done: bool, progress: array{done: int, total: int}}
	 */
	public static function run_batch( array $state, float $deadline ): array {
		$state = 'checking' === ( $state['phase'] ?? '' ) ? self::check_batch( $state, $deadline ) : self::find_batch( $state );
		$done  = ! empty( $state['finished'] );
		if ( $done ) {
			self::record_last_scan( $state, false );
			// The rechecks event did nothing while the scan ran; schedule it for what is due now.
			Rechecks::schedule();
			Notifier::maybe_send();
		}
		return array(
			'state'    => $state,
			'done'     => $done,
			'progress' => array(
				'done'  => (int) $state['done'],
				'total' => (int) $state['total'],
			),
		);
	}

	/**
	 * Check these links, internal ones without HTTP and external ones through the throttle, and record
	 * each outcome. Shared with the rechecks job.
	 *
	 * @param array<int, array<string, mixed>> $links    Link rows.
	 * @param float                            $deadline When to stop, in the clock's seconds.
	 * @return array<int, array<string, mixed>> The links not reached before the deadline.
	 */
	public static function check_links( array $links, float $deadline ): array {
		$left     = array();
		$external = array();
		$ignored  = array();
		foreach ( $links as $link ) {
			if ( IgnoreList::matches( (string) $link['url'], (string) ( $link['host'] ?? '' ) ) ) {
				// Never contacted (Must never 7); marked so the next queries leave it out.
				$ignored[] = (int) $link['id'];
			} elseif ( 'external' === ( $link['kind'] ?? '' ) ) {
				$external[] = array(
					'host' => (string) $link['host'],
					'row'  => $link,
				);
			} elseif ( self::now() > $deadline ) {
				$left[] = $link;
			} else {
				Rechecks::record( (int) $link['id'], InternalResolver::resolve( (string) $link['url'] ) );
			}
		}
		( new Links() )->set_ignored( $ignored, true );
		$throttle = self::throttle();
		foreach ( $throttle->order( $external ) as $queued ) {
			$host = $queued['host'];
			$link = $queued['row'];
			if ( ! $throttle->wait( $host, $deadline ) ) {
				$left[] = $link;
				continue;
			}
			$outcome = Classifier::classify( Checker::check( (string) $link['url'] ) );
			$throttle->done( $host );
			Rechecks::record( (int) $link['id'], $outcome );
		}
		return $left;
	}

	/**
	 * Finding: one chunk of posts or menu items; after the last, remove orphans and start checking.
	 *
	 * @param array<string, mixed> $state The scan's state.
	 * @return array<string, mixed>
	 */
	private static function find_batch( array $state ): array {
		$stage = 'menu' === ( $state['stage'] ?? '' ) ? 'menu' : 'posts';
		$ids   = 'menu' === $stage ? self::menu_item_ids( (int) $state['after'] ) : self::post_ids( (int) $state['after'] );
		foreach ( $ids as $id ) {
			if ( 'menu' === $stage ) {
				Places::on_menu_item_saved( 0, $id );
			} else {
				Places::on_save_post( $id, get_post( $id ) );
			}
			$state['after'] = $id;
		}
		if ( count( $ids ) === self::OBJECTS_PER_RUN ) {
			return $state;
		}
		if ( 'posts' === $stage ) {
			return array_merge(
				$state,
				array(
					'stage' => 'menu',
					'after' => 0,
				)
			);
		}
		$links = new Links();
		$links->delete_orphans();
		return array_merge(
			$state,
			array(
				'phase' => 'checking',
				'after' => 0,
				'done'  => 0,
				'total' => $links->count_checkable(),
			)
		);
	}

	/**
	 * Checking: the links carried from the last batch, then the next ones by id, at most 25. A link this
	 * scan already checked is not checked again when a batch is replayed; it counts as done.
	 *
	 * @param array<string, mixed> $state    The scan's state.
	 * @param float                $deadline When the batch must end, as a microtime.
	 * @return array<string, mixed>
	 */
	private static function check_batch( array $state, float $deadline ): array {
		$carry = array_values( (array) ( $state['carry'] ?? array() ) );
		$fresh = ( new Links() )->after_id( (int) $state['after'], self::LINKS_PER_RUN - count( $carry ) );
		if ( ! $carry && ! $fresh ) {
			$state['finished'] = true;
			return $state;
		}
		$since   = (string) ( $state['since'] ?? '' );
		$batch   = array();
		$skipped = 0;
		foreach ( $fresh as $link ) {
			if ( self::checked_since( $link, $since ) ) {
				++$skipped;
			} else {
				$batch[] = $link;
			}
		}
		$batch = array_merge( $carry, $batch );
		$left  = array();
		if ( $batch ) {
			self::$throttle    = HostThrottle::from_state( (array) ( $state['throttle'] ?? array() ), self::$clock, self::$sleep );
			$left              = self::check_links( $batch, $deadline );
			$state['throttle'] = self::$throttle->state();
		}

		$state['carry'] = $left;
		$state['done']  = (int) $state['done'] + count( $batch ) - count( $left ) + $skipped;
		if ( $fresh ) {
			$state['after'] = (int) end( $fresh )['id'];
		}
		return $state;
	}

	/**
	 * Whether this scan already checked the link: its last_checked is at or after the scan's start. Without
	 * a start (a state saved before 'since' existed) nothing is skipped. Counting it again would turn one
	 * failure into two, and the +1 hour recheck would be skipped (SPEC §5.1, Must never 1).
	 *
	 * @param array<string, mixed> $link  The link row.
	 * @param string               $since The scan's start, UTC Y-m-d H:i:s, or ''.
	 */
	private static function checked_since( array $link, string $since ): bool {
		return '' !== $since && ! empty( $link['last_checked'] ) && (string) $link['last_checked'] >= $since;
	}

	/**
	 * The next published posts of the scanned types, by id.
	 *
	 * @param int $after The last id read.
	 * @return int[]
	 */
	private static function post_ids( int $after ): array {
		global $wpdb;
		$types = Places::post_types();
		if ( ! $types ) {
			return array();
		}
		$in  = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		$sql = "SELECT ID FROM %i WHERE post_status = 'publish' AND post_type IN ({$in}) AND ID > %d ORDER BY ID ASC LIMIT %d";
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, $wpdb->posts, ...array_merge( $types, array( $after, self::OBJECTS_PER_RUN ) ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is fixed text and placeholders built above.
	}

	/**
	 * The next custom menu links, by id.
	 *
	 * @param int $after The last id read.
	 * @return int[]
	 */
	private static function menu_item_ids( int $after ): array {
		global $wpdb;
		$sql = "SELECT p.ID FROM %i p JOIN %i m ON m.post_id = p.ID AND m.meta_key = '_menu_item_type' AND m.meta_value = 'custom' WHERE p.post_type = 'nav_menu_item' AND p.ID > %d ORDER BY p.ID ASC LIMIT %d";
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, $wpdb->posts, $wpdb->postmeta, $after, self::OBJECTS_PER_RUN ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql is fixed text.
	}

	/**
	 * Save the last scan's summary, not autoloaded, for the screen's empty state and status line.
	 *
	 * @param array<string, mixed> $state     The scan's state.
	 * @param bool                 $cancelled Whether it was cancelled.
	 */
	private static function record_last_scan( array $state, bool $cancelled ): void {
		$started = Jobs::status( self::JOB )['started'];
		update_option(
			self::LAST_SCAN,
			array(
				'started'   => gmdate( 'Y-m-d H:i:s', $started ? (int) $started : time() ),
				'finished'  => gmdate( 'Y-m-d H:i:s' ),
				'checked'   => (int) ( $state['done'] ?? 0 ),
				'cancelled' => $cancelled,
				'trigger'   => (string) ( $state['trigger'] ?? 'manual' ),
			),
			false
		);
	}

	/**
	 * The throttle of this batch, or a new one outside a scan batch.
	 */
	private static function throttle(): HostThrottle {
		if ( null === self::$throttle ) {
			self::$throttle = new HostThrottle( self::$clock, self::$sleep );
		}
		return self::$throttle;
	}

	/**
	 * The time, from the injected clock or microtime().
	 */
	private static function now(): float {
		return null === self::$clock ? microtime( true ) : (float) ( self::$clock )();
	}
}
