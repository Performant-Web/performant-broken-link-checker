<?php
/**
 * Scan now and Cancel on the screen, with the scan's progress.
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Admin;

use Performant\BrokenLinkChecker\Scanner;
use WP_REST_Response;

/**
 * The scan controls (SPEC §6 F2): two plain forms posting to admin-post.php, so Start and Cancel work
 * without JavaScript, and a REST route that a small script polls every 5 seconds while a scan runs.
 * A scan starts only from the owner's click (Must never 7).
 */
final class ScanControls {

	public const NONCE       = 'perflinks_scan';
	public const START       = 'perflinks_scan_start';
	public const CANCEL      = 'perflinks_scan_cancel';
	public const SCRIPT      = 'perflinks-scan-progress';
	public const NAMESPACE   = 'performant-links/v1';
	public const HOOK_SUFFIX = 'tools_page_' . LinksScreen::SLUG;

	/**
	 * Hook the form handlers, the route and the script. Adds hooks only: no query.
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::START, array( self::class, 'handle_start' ) );
		add_action( 'admin_post_' . self::CANCEL, array( self::class, 'handle_cancel' ) );
		add_action( 'rest_api_init', array( self::class, 'register_route' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Scan now: start the scan, then back to the screen.
	 */
	public static function handle_start(): void {
		self::verify();
		self::back( Scanner::start() ? 'started' : 'running' );
	}

	/**
	 * Cancel: stop the scan before its next batch, then back to the screen.
	 */
	public static function handle_cancel(): void {
		self::verify();
		Scanner::cancel();
		self::back( 'cancelled' );
	}

	/**
	 * GET performant-links/v1/scan: the scan's status.
	 */
	public static function register_route(): void {
		register_rest_route(
			self::NAMESPACE,
			'/scan',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'rest_status' ),
				'permission_callback' => static fn() => current_user_can( LinksScreen::capability() ),
			)
		);
	}

	/**
	 * The route's answer. Every field is null or false when no scan has run.
	 */
	public static function rest_status(): WP_REST_Response {
		return new WP_REST_Response( self::status() );
	}

	/**
	 * The progress script, on our screen only.
	 *
	 * @param string $hook_suffix The screen's hook suffix.
	 */
	public static function enqueue( $hook_suffix ): void {
		if ( self::HOOK_SUFFIX !== $hook_suffix ) {
			return;
		}
		wp_enqueue_script( self::SCRIPT, plugins_url( 'assets/js/scan-progress.js', PERFLINKS_FILE ), array( 'wp-api-fetch' ), PERFLINKS_VERSION, array( 'in_footer' => true ) );
	}

	/**
	 * The notices, the buttons, the progress line and the last scan's date, above the tabs.
	 */
	public static function render(): void {
		$status  = self::status();
		$running = $status['running'];
		self::notices( (string) $status['last_error'] );
		echo '<div class="perflinks-scan" style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin:12px 0;">';
		self::form( self::START, __( 'Scan now', 'performant-broken-link-checker' ), 'button-primary', $running );
		if ( $running ) {
			self::form( self::CANCEL, __( 'Cancel', 'performant-broken-link-checker' ), 'button-secondary', false );
		}
		printf(
			'<span id="perflinks-scan-progress" aria-live="polite" data-running="%1$s" data-finding="%2$s" data-checking="%3$s">%4$s</span>',
			$running ? '1' : '0',
			esc_attr__( 'Finding links…', 'performant-broken-link-checker' ),
			/* translators: 1: links checked, 2: links to check. Kept as %1$d and %2$d for the script. */
			esc_attr__( 'Checked %1$d of %2$d links', 'performant-broken-link-checker' ),
			esc_html( $running ? self::progress( $status ) : self::last_scan() )
		);
		echo '</div>';
	}

	/**
	 * The scan's status for the route and the screen.
	 *
	 * @return array{running: bool, phase: ?string, done: ?int, total: ?int, started: ?int, finished: ?int, cancelled: bool, last_error: ?string}
	 */
	private static function status(): array {
		$status = Scanner::status();
		$ran    = null !== $status['started'];
		return array(
			'running'    => (bool) $status['running'],
			'phase'      => $ran ? (string) $status['phase'] : null,
			'done'       => $ran ? (int) $status['done'] : null,
			'total'      => $ran ? (int) $status['total'] : null,
			'started'    => $ran ? (int) $status['started'] : null,
			'finished'   => null === $status['finished'] ? null : (int) $status['finished'],
			'cancelled'  => (bool) $status['cancelled'],
			'last_error' => '' === (string) $status['last_error'] ? null : (string) $status['last_error'],
		);
	}

	/**
	 * The line while a scan runs.
	 *
	 * @param array<string, mixed> $status The status.
	 */
	private static function progress( array $status ): string {
		if ( 'checking' !== $status['phase'] ) {
			return __( 'Finding links…', 'performant-broken-link-checker' );
		}
		/* translators: 1: links checked, 2: links to check. */
		return sprintf( __( 'Checked %1$d of %2$d links', 'performant-broken-link-checker' ), (int) $status['done'], (int) $status['total'] );
	}

	/**
	 * The line when no scan runs.
	 */
	private static function last_scan(): string {
		$last = get_option( Scanner::LAST_SCAN );
		$time = is_array( $last ) ? strtotime( (string) ( $last['finished'] ?? '' ) . ' UTC' ) : false;
		if ( false === $time ) {
			return __( 'No scan has run yet.', 'performant-broken-link-checker' );
		}
		/* translators: %s: the date and time the last scan ended. */
		return sprintf( __( 'Last scan: %s', 'performant-broken-link-checker' ), (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time ) );
	}

	/**
	 * The notice a handler asked for, and the scan's last error.
	 *
	 * @param string $last_error The scan's last error, or ''.
	 */
	private static function notices( string $last_error ): void {
		$messages = array(
			'started'   => __( 'Scan started.', 'performant-broken-link-checker' ),
			'running'   => __( 'A scan is already running.', 'performant-broken-link-checker' ),
			'cancelled' => __( 'Scan cancelled.', 'performant-broken-link-checker' ),
		);
		$notice   = isset( $_GET['perflinks_notice'] ) ? sanitize_key( wp_unslash( $_GET['perflinks_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks which fixed message to show.
		if ( isset( $messages[ $notice ] ) ) {
			printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', 'running' === $notice ? 'warning' : 'success', esc_html( $messages[ $notice ] ) );
		}
		if ( '' !== $last_error ) {
			printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $last_error ) );
		}
	}

	/**
	 * One button in its own form.
	 *
	 * @param string $action   The admin-post action.
	 * @param string $label    The button's text.
	 * @param string $classes  The button's class.
	 * @param bool   $disabled Whether the button is disabled.
	 */
	private static function form( string $action, string $label, string $classes, bool $disabled ): void {
		printf( '<form method="post" action="%s" style="margin:0;">', esc_url( admin_url( 'admin-post.php' ) ) );
		printf( '<input type="hidden" name="action" value="%s">', esc_attr( $action ) );
		wp_nonce_field( self::NONCE );
		printf( '<button type="submit" class="button %1$s"%2$s>%3$s</button></form>', esc_attr( $classes ), $disabled ? ' disabled' : '', esc_html( $label ) );
	}

	/**
	 * Stop with 403 unless the user may run scans and the nonce is good.
	 */
	private static function verify(): void {
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( ! current_user_can( LinksScreen::capability() ) || ! wp_verify_nonce( $nonce, self::NONCE ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'performant-broken-link-checker' ), 403 );
		}
	}

	/**
	 * Back to the screen with a notice.
	 *
	 * @param string $notice started, running or cancelled.
	 */
	private static function back( string $notice ): void {
		wp_safe_redirect( add_query_arg( 'perflinks_notice', $notice, LinksScreen::url() ) );
		exit;
	}
}
