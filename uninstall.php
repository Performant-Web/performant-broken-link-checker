<?php
/**
 * Uninstall: on every site, drop both tables and remove our options, transients and events, unless
 * Keep data is ticked on that site (SPEC §10). Lifecycle::uninstall() does the work.
 *
 * @package Performant\BrokenLinkChecker
 */

// This file must parse on old PHP, as the bootstrap does: no PHP 8 syntax here.

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/src/Requirements.php';

if ( ! Performant\BrokenLinkChecker\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\BrokenLinkChecker\Autoloader::register( __DIR__ . '/src' );

Performant\BrokenLinkChecker\Lifecycle::uninstall();
