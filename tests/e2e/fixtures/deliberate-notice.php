<?php
/**
 * Test-only switch (the pilot plugins): a PHP notice from this plugin's own folder,
 * so the e2e debug.log check can prove it catches one. tests/ never ships (.distignore).
 *
 * The e2e test turns it on by copying deliberate-notice-loader.php into the tests site's
 * mu-plugins, and off by removing it. Only requests carrying ?perflinks-deliberate-notice
 * trigger it, so WP-CLI calls in between stay quiet.
 *
 * @package Performant\BrokenLinkChecker
 */

if ( isset( $_GET['perflinks-deliberate-notice'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	trigger_error( 'perflinks-deliberate-notice: the e2e debug.log check must catch this', E_USER_NOTICE ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error
}
