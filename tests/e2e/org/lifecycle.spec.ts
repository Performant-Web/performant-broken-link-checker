import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, ourLogLines, readDebugLog, testsCli, wpCli } from '../utils/debug-log';
import { mainFlow, OUR_SCREEN, setPluginStatus } from '../utils/main-flow';

// Org pain suite, lifecycle (QUALITY §3 and §3.1, SPEC §10): activate → the main flow → deactivate →
// uninstall, with nothing of ours in debug.log and, after uninstall, nothing with our prefix left
// (tests/e2e/fixtures/leftovers.php). Uninstall runs uninstall.php through WP-CLI with --skip-delete:
// the plugin's folder is this checkout, which deleting would remove. A second run ticks "Keep data"
// first: uninstall then leaves the tables and the settings, and once it is unticked, nothing.
const KEEP_DATA = 'Keep data when the plugin is deleted';

function uninstall(): void {
	expect( wpCli( 'plugin uninstall performant-broken-link-checker --skip-delete' ) ).toContain( 'Success' );
}

function leftovers(): string[] {
	return JSON.parse( testsCli( 'wp eval-file wp-content/plugins/performant-broken-link-checker/tests/e2e/fixtures/leftovers.php' ) );
}

test.describe( 'Org pain suite: lifecycle', () => {
	test.describe.configure( { timeout: 300_000 } );

	test.afterAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		await requestUtils.deleteAllPages();
	} );

	test( 'activate, use, deactivate and uninstall leaves nothing behind', async ( { browser, page, admin, editor, requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		clearDebugLog();
		await mainFlow( { browser, page, admin, editor, requestUtils } );

		await setPluginStatus( requestUtils, 'inactive' );
		uninstall();

		expect( ourLogLines( readDebugLog() ), 'debug.log lines from our files' ).toEqual( [] );
		expect( leftovers(), 'nothing with our prefix after uninstall (QUALITY §3.1)' ).toEqual( [] );
	} );

	test( 'with Keep data ticked, uninstall keeps the tables and settings; unticked, it leaves nothing', async ( { page, requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		clearDebugLog();
		const setKeepData = async ( keep: boolean ) => {
			await page.goto( OUR_SCREEN! );
			await page.getByLabel( KEEP_DATA ).setChecked( keep );
			await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
			await expect( page.getByLabel( KEEP_DATA ) ).toBeChecked( { checked: keep } );
		};

		await setKeepData( true );
		await setPluginStatus( requestUtils, 'inactive' );
		uninstall();
		const kept = leftovers();
		expect( kept, 'Keep data ticked: the tables and settings stay' ).toEqual(
			expect.arrayContaining( [
				'option:perflinks_settings',
				expect.stringMatching( /^table:.*perflinks_links$/ ),
				expect.stringMatching( /^table:.*perflinks_places$/ ),
			] )
		);

		await setPluginStatus( requestUtils, 'active' );
		await setKeepData( false );
		await setPluginStatus( requestUtils, 'inactive' );
		uninstall();

		expect( ourLogLines( readDebugLog() ), 'debug.log lines from our files' ).toEqual( [] );
		expect( leftovers(), 'Keep data unticked: nothing with our prefix after uninstall' ).toEqual( [] );
	} );
} );
