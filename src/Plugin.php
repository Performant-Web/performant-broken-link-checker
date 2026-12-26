<?php
/**
 * Plugin entry point.
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker;

/**
 * Wires the components together on plugins_loaded. Components are added as they're built (SPEC §7, ROADMAP).
 */
final class Plugin {

	/**
	 * Whether boot() has run.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Hook everything up, once.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		Lifecycle::register();
		Places::register();
		Sources\Comments::register();
		Scanner::register();
		ExcludedCategories::register();
		Rechecks::register();
		WeeklyScan::register();
		Admin\LinksScreen::register();
		Admin\ScanControls::register();
		SiteHealth::register();
		Cli::register();

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perflinks_loaded' );
	}
}
