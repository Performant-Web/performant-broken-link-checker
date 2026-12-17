<?php
/**
 * Tools → Broken Links: the menu entry, the page and its notices.
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Admin;

use Performant\BrokenLinkChecker\Lifecycle;
use Performant\BrokenLinkChecker\Links;

/**
 * The results screen (SPEC §6 F4, Decision 6). Server-rendered with WordPress's own list table, below
 * the scan controls (ScanControls); nothing runs outside this screen but the menu entry.
 */
final class LinksScreen {

	public const SLUG = 'performant-broken-link-checker';

	/**
	 * Add the menu entry. On multisite, each site's own Tools menu; nothing in the network admin.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_menu' ) );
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
		}
	}

	/**
	 * The screen's address.
	 */
	public static function url(): string {
		return admin_url( 'tools.php?page=' . self::SLUG );
	}

	/**
	 * The page: the missing-tables notice, or the tabs, the search and the list.
	 */
	public static function render(): void {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'performant-broken-link-checker' ), 403 );
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Broken Links', 'performant-broken-link-checker' ) . '</h1>';
		if ( ! Lifecycle::tables_exist() ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( "The plugin's tables are missing. Deactivate and activate the plugin to create them.", 'performant-broken-link-checker' ) . '</p></div></div>';
			return;
		}
		ScanControls::render();
		$table = new LinksTable( new Links() );
		$table->prepare_items();
		$table->views();
		echo '<form method="get">';
		printf( '<input type="hidden" name="page" value="%s">', esc_attr( self::SLUG ) );
		printf( '<input type="hidden" name="status" value="%s">', esc_attr( $table->current_tab() ) );
		$table->search_box( __( 'Search links', 'performant-broken-link-checker' ), 'perflinks-search' );
		$table->display();
		echo '</form></div>';
	}
}
