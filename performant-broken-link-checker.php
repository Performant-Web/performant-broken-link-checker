<?php
/**
 * Plugin Name:       Performant Broken Link Checker
 * Description:       Finds the links that are really broken. No false alarms, no database strain, no account or credit card.
 * Version:           0.1.0
 * Requires at least: 6.8
 * Requires PHP:      8.0
 * Author:            Performant
 * Author URI:        https://performantweb.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       performant-broken-link-checker
 *
 * @package Performant\BrokenLinkChecker
 */

// This file must parse on old PHP so the requirement check can run: no PHP 8 syntax here.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PERFLINKS_VERSION', '0.1.0' );
define( 'PERFLINKS_FILE', __FILE__ );
define( 'PERFLINKS_DIR', __DIR__ );

require_once __DIR__ . '/src/Requirements.php';

if ( ! Performant\BrokenLinkChecker\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	// The message is translated at display time (translations can't load this early), on the Plugins screen only.
	add_action( 'admin_notices', array( 'Performant\\BrokenLinkChecker\\Requirements', 'render_notice' ) );
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\BrokenLinkChecker\Autoloader::register( __DIR__ . '/src' );

register_activation_hook( __FILE__, array( Performant\BrokenLinkChecker\Lifecycle::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Performant\BrokenLinkChecker\Lifecycle::class, 'deactivate' ) );
add_action( 'plugins_loaded', array( Performant\BrokenLinkChecker\Plugin::class, 'boot' ) );
