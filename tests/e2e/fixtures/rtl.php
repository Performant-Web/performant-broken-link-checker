<?php
/**
 * Test-only right-to-left switch (tests/e2e/org/admin-visual.spec.ts): while the option
 * perflinks_e2e_rtl is on, WordPress lays the admin out right to left, with no translation files.
 * The spec copies this file into the tests site's mu-plugins and removes it after.
 *
 * @package Performant\BrokenLinkChecker
 */

add_action(
	'init',
	static function () {
		if ( get_option( 'perflinks_e2e_rtl' ) && isset( $GLOBALS['wp_locale'] ) ) {
			$GLOBALS['wp_locale']->text_direction = 'rtl';
		}
	},
	0
);
