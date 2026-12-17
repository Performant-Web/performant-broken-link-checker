<?php
/**
 * Constants PHPStan can't see (defined by WordPress at runtime).
 *
 * @package Performant\BrokenLinkChecker
 */

define( 'WP_UNINSTALL_PLUGIN', 'performant-broken-link-checker/performant-broken-link-checker.php' );

// WP-CLI is not installed for PHPStan: stub the parts Cli uses.
require __DIR__ . '/phpstan-wp-cli-stubs.php';
