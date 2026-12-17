<?php
/**
 * Test-only German translation of one string (#63). tests/ never ships (.distignore).
 *
 * tests/e2e/org/textdomain.spec.ts copies it into the tests site's wp-content/languages/plugins and
 * removes it afterwards. WordPress loads a domain's translations just in time only when a file for
 * the site's locale exists, so without one an early __() call goes unnoticed. A copy also stands in
 * as core's wp-content/languages/de_DE.l10n.php: WordPress takes a site language only if core has it.
 *
 * @package Performant\BrokenLinkChecker
 */

return array(
	'project-id-version' => 'Performant Broken Link Checker (e2e fixture)',
	'language'           => 'de_DE',
	'messages'           => array(
		'Broken Links' => 'Defekte Links',
	),
);
