import { testsCli } from './debug-log';

// The link lab (SPEC §9, tests/e2e/fixtures/link-lab.php): a test-only mu-plugin on the tests site
// that answers fixed /perflinks-lab/ paths with the responses the link checker must tell apart.
const PLUGIN = 'plugins/performant-broken-link-checker/tests/e2e/fixtures/link-lab.php';
const INSTALLED = 'wp-content/mu-plugins/perflinks-link-lab.php';

/** Copies the lab into the tests site's mu-plugins; the spec and global setup use it for the whole run. */
export function installLab(): void {
	testsCli( `mkdir -p wp-content/mu-plugins && cp wp-content/${ PLUGIN } ${ INSTALLED }` );
}

/** Removes the lab and every token option it wrote (`perflinks_lab_*`). */
export function removeLab(): void {
	testsCli( `rm -f ${ INSTALLED }` );
	testsCli( 'for o in $(wp option list --search="perflinks_lab_*" --format=ids); do wp option delete "$o"; done' );
}
