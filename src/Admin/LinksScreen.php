<?php
/**
 * Tools → Broken Links: the menu entry, the page and its notices.
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Admin;

use Performant\BrokenLinkChecker\Diagnostics;
use Performant\BrokenLinkChecker\IgnoreList;
use Performant\BrokenLinkChecker\Lifecycle;
use Performant\BrokenLinkChecker\Links;

/**
 * The results screen (SPEC §6 F4, Decision 6). Server-rendered with WordPress's own list table, below
 * the scan controls (ScanControls); nothing runs outside this screen but the menu entry.
 */
final class LinksScreen {

	public const SLUG          = 'performant-broken-link-checker';
	public const IGNORE_NONCE  = 'perflinks_ignore';
	public const IGNORE_ADD    = 'perflinks_ignore_add';
	public const IGNORE_REMOVE = 'perflinks_ignore_remove';
	public const COPY_SCRIPT   = 'perflinks-copy-diagnostics';

	/**
	 * Add the menu entry and the ignore list's form handlers. On multisite, each site's own Tools menu; nothing in the network admin.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_menu' ) );
		add_action( 'admin_post_' . self::IGNORE_ADD, array( self::class, 'handle_ignore_add' ) );
		add_action( 'admin_post_' . self::IGNORE_REMOVE, array( self::class, 'handle_ignore_remove' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * The capability that opens the screen.
	 */
	public static function capability(): string {
		/**
		 * The capability needed to see the Broken Links screen.
		 *
		 * @param string $capability Default `manage_options`.
		 */
		return (string) apply_filters( 'perflinks_capability', 'manage_options' );
	}

	/**
	 * Tools → Broken Links.
	 */
	public static function add_menu(): void {
		$hook = add_management_page(
			__( 'Broken Links', 'performant-broken-link-checker' ),
			__( 'Broken Links', 'performant-broken-link-checker' ),
			self::capability(),
			self::SLUG,
			array( self::class, 'render' )
		);
		if ( $hook ) {
			add_action( 'load-' . $hook, array( Lifecycle::class, 'maybe_upgrade' ) );
			add_action( 'load-' . $hook, array( LinkActions::class, 'handle' ) );
		}
	}

	/**
	 * The screen's address.
	 */
	public static function url(): string {
		return admin_url( 'tools.php?page=' . self::SLUG );
	}

	/**
	 * The page: the status line, the scan controls, the tabs and the list, then Copy diagnostics.
	 */
	public static function render(): void {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'performant-broken-link-checker' ), 403 );
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Broken Links', 'performant-broken-link-checker' ) . '</h1>';
		self::render_body();
		echo '</div>';
	}

	/**
	 * Our table's stylesheet and Copy diagnostics' script, on our screen only.
	 *
	 * @param string $hook_suffix The screen's hook suffix.
	 */
	public static function enqueue( $hook_suffix ): void {
		if ( ScanControls::HOOK_SUFFIX === $hook_suffix ) {
			wp_enqueue_style( 'perflinks-links-table', plugins_url( 'assets/css/links-table.css', PERFLINKS_FILE ), array(), PERFLINKS_VERSION );
			wp_enqueue_script( self::COPY_SCRIPT, plugins_url( 'assets/js/copy-diagnostics.js', PERFLINKS_FILE ), array(), PERFLINKS_VERSION, array( 'in_footer' => true ) );
		}
	}

	/**
	 * Everything under the title. The status line reuses the tabs' counts, and the box the same reads.
	 */
	private static function render_body(): void {
		if ( ! Lifecycle::tables_exist() ) {
			echo '<p class="perflinks-status">' . esc_html__( "The plugin's tables are missing.", 'performant-broken-link-checker' ) . '</p>';
			echo '<div class="notice notice-error"><p>' . esc_html__( "The plugin's tables are missing. Deactivate and activate the plugin to create them.", 'performant-broken-link-checker' ) . '</p></div>';
			Status::render_diagnostics( new Diagnostics( null, null, false ) );
			return;
		}
		LinkActionPages::render_notice();
		if ( LinkActionPages::render() ) {
			return;
		}
		$links = new Links();
		$table = new LinksTable( $links );
		$table->prepare_items();
		Status::render( $links, $table->counts() );
		ScanControls::render();
		$table->views();
		if ( LinksTable::IGNORED_TAB === $table->current_tab() ) {
			self::render_ignored();
		} else {
			echo '<form method="get">';
			printf( '<input type="hidden" name="page" value="%s">', esc_attr( self::SLUG ) );
			printf( '<input type="hidden" name="status" value="%s">', esc_attr( $table->current_tab() ) );
			$table->search_box( __( 'Search links', 'performant-broken-link-checker' ), 'perflinks-search' );
			$table->display();
			echo '</form>';
		}
		Status::render_diagnostics( new Diagnostics( $links, $table->counts(), true ) );
	}

	/**
	 * Add to the ignore list: a link (`kind=url`) or a site (`kind=host`), then back to the Ignored tab.
	 */
	public static function handle_ignore_add(): void {
		self::verify_ignore();
		[ $kind, $value ] = self::posted_entry();
		$added            = 'host' === $kind ? IgnoreList::add_host( $value ) : IgnoreList::add_url( $value );
		self::back_to_ignored( $added ? 'added' : IgnoreList::last_error() );
	}

	/**
	 * Remove an entry from the ignore list, then back to the Ignored tab.
	 */
	public static function handle_ignore_remove(): void {
		self::verify_ignore();
		[ $kind, $value ] = self::posted_entry();
		if ( 'host' === $kind ) {
			IgnoreList::remove_host( $value );
		} else {
			IgnoreList::remove_url( $value );
		}
		self::back_to_ignored( 'removed' );
	}

	/**
	 * The Ignored tab: its notice, the add form, then the links and the sites, each with Remove.
	 */
	private static function render_ignored(): void {
		$messages = array(
			'added'   => __( 'Added to the ignore list.', 'performant-broken-link-checker' ),
			'removed' => __( 'Removed from the ignore list.', 'performant-broken-link-checker' ),
			/* translators: %s: the most entries of one kind. */
			'full'    => sprintf( __( 'The ignore list is full (%s). Remove some entries first.', 'performant-broken-link-checker' ), number_format_i18n( IgnoreList::MAX ) ),
			'invalid' => __( 'Enter a web address or a site name such as example.com.', 'performant-broken-link-checker' ),
		);
		$notice   = isset( $_GET['perflinks_ignore'] ) ? sanitize_key( wp_unslash( $_GET['perflinks_ignore'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks which fixed message to show.
		if ( isset( $messages[ $notice ] ) ) {
			printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', in_array( $notice, array( 'added', 'removed' ), true ) ? 'success' : 'error', esc_html( $messages[ $notice ] ) );
		}
		printf( '<form method="post" action="%s" class="perflinks-ignore-add" style="clear:both;margin:12px 0;padding-top:8px;">', esc_url( admin_url( 'admin-post.php' ) ) );
		printf( '<input type="hidden" name="action" value="%s">', esc_attr( self::IGNORE_ADD ) );
		wp_nonce_field( self::IGNORE_NONCE );
		echo '<label class="screen-reader-text" for="perflinks-ignore-kind">' . esc_html__( 'What to ignore', 'performant-broken-link-checker' ) . '</label>';
		echo '<select name="kind" id="perflinks-ignore-kind"><option value="url">' . esc_html__( 'Link', 'performant-broken-link-checker' ) . '</option><option value="host">' . esc_html__( 'Site', 'performant-broken-link-checker' ) . '</option></select> ';
		echo '<label class="screen-reader-text" for="perflinks-ignore-value">' . esc_html__( 'Web address or site name', 'performant-broken-link-checker' ) . '</label>';
		echo '<input type="text" name="value" id="perflinks-ignore-value" class="regular-text" required> ';
		submit_button( __( 'Add', 'performant-broken-link-checker' ), 'secondary', 'submit', false );
		echo '</form>';

		$all = IgnoreList::all();
		if ( ! $all['urls'] && ! $all['hosts'] ) {
			echo '<p>' . esc_html__( 'Nothing is ignored. Links you mark as Not broken appear here.', 'performant-broken-link-checker' ) . '</p>';
			return;
		}
		self::ignored_list( __( 'Links', 'performant-broken-link-checker' ), 'url', $all['urls'] );
		self::ignored_list( __( 'Sites', 'performant-broken-link-checker' ), 'host', $all['hosts'] );
	}

	/**
	 * One list of entries, each with a Remove button in its own form.
	 *
	 * @param string   $heading The list's heading.
	 * @param string   $kind    `url` or `host`.
	 * @param string[] $entries The entries.
	 */
	private static function ignored_list( string $heading, string $kind, array $entries ): void {
		echo '<h2>' . esc_html( $heading ) . '</h2>';
		if ( ! $entries ) {
			echo '<p>' . esc_html__( 'None.', 'performant-broken-link-checker' ) . '</p>';
			return;
		}
		echo '<ul class="perflinks-ignored-' . esc_attr( $kind ) . '">';
		foreach ( $entries as $entry ) {
			printf( '<li><code>%1$s</code> <form method="post" action="%2$s" style="display:inline;">', esc_html( $entry ), esc_url( admin_url( 'admin-post.php' ) ) );
			printf( '<input type="hidden" name="action" value="%1$s"><input type="hidden" name="kind" value="%2$s"><input type="hidden" name="value" value="%3$s">', esc_attr( self::IGNORE_REMOVE ), esc_attr( $kind ), esc_attr( $entry ) );
			wp_nonce_field( self::IGNORE_NONCE );
			/* translators: %s: an ignored link or site. */
			printf( '<button type="submit" class="button-link" aria-label="%1$s">%2$s</button></form></li>', esc_attr( sprintf( __( 'Remove %s', 'performant-broken-link-checker' ), $entry ) ), esc_html__( 'Remove', 'performant-broken-link-checker' ) );
		}
		echo '</ul>';
	}

	/**
	 * Stop with 403 unless the user may use the screen and the nonce is good.
	 */
	private static function verify_ignore(): void {
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( ! current_user_can( self::capability() ) || ! wp_verify_nonce( $nonce, self::IGNORE_NONCE ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'performant-broken-link-checker' ), 403 );
		}
	}

	/**
	 * The posted kind and value. The value keeps its percent-encoding (sanitize_text_field() would drop it);
	 * IgnoreList validates it.
	 *
	 * @return array{0: string, 1: string}
	 */
	private static function posted_entry(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked in verify_ignore().
		$kind  = isset( $_POST['kind'] ) ? sanitize_key( wp_unslash( $_POST['kind'] ) ) : '';
		$value = isset( $_POST['value'] ) ? trim( wp_strip_all_tags( wp_unslash( $_POST['value'] ), true ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		return array( $kind, $value );
	}

	/**
	 * Back to the Ignored tab with a notice.
	 *
	 * @param string $notice added, removed, full or invalid.
	 */
	private static function back_to_ignored( string $notice ): void {
		wp_safe_redirect(
			add_query_arg(
				array(
					'status'           => LinksTable::IGNORED_TAB,
					'perflinks_ignore' => $notice,
				),
				self::url()
			)
		);
		exit;
	}
}
