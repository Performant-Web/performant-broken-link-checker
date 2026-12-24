import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli, wpCli } from '../utils/debug-log';
import { OUR_SCREEN, setPluginStatus } from '../utils/main-flow';
import { ignoreSite, openRowAction, seedFailingLinks } from '../utils/screen-data';

// Org pain suite, admin visual (QUALITY §3, #64): screenshots of Tools → Broken Links with rows, the
// Ignored tab and the Edit URL page, left-to-right and right-to-left, attached to the run for a person
// to look at. No committed baseline and no pixel assertion. Right-to-left comes from a test-only
// mu-plugin (tests/e2e/fixtures/rtl.php) and the option perflinks_e2e_rtl.
const SCREEN = OUR_SCREEN as string;
const MU = 'wp-content/mu-plugins/perflinks-rtl.php';

test.describe( 'Org pain suite: admin visual', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		testsCli( `mkdir -p wp-content/mu-plugins && cp wp-content/plugins/performant-broken-link-checker/tests/e2e/fixtures/rtl.php ${ MU }` );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		testsCli( `rm -f ${ MU }` );
		wpCli( 'option delete perflinks_e2e_rtl' );
		await requestUtils.deleteAllPosts();
	} );

	test( 'rows, the Ignored tab and Edit URL, left-to-right and right-to-left', async ( { page, requestUtils }, testInfo ) => {
		test.setTimeout( 300_000 );
		wpCli( 'option delete perflinks_e2e_rtl' );
		await seedFailingLinks( page, requestUtils );
		await ignoreSite( page, 'example.org' );

		for ( const direction of [ 'ltr', 'rtl' ] ) {
			if ( direction === 'rtl' ) {
				wpCli( 'option update perflinks_e2e_rtl 1' );
			}
			const shoot = async ( name: string ) => {
				await expect( page.locator( 'body' ) ).toHaveClass( direction === 'rtl' ? /\brtl\b/ : /^(?!.*\brtl\b)/ );
				await testInfo.attach( `${ name }-${ direction }.png`, { body: await page.screenshot( { fullPage: true } ), contentType: 'image/png' } );
			};
			await page.goto( `${ SCREEN }&status=failing` );
			await expect( page.locator( '.wp-list-table tbody tr' ).first() ).toBeVisible();
			await shoot( 'rows' );
			await page.goto( `${ SCREEN }&status=ignored` );
			await shoot( 'ignored' );
			await openRowAction( page, 'Edit URL' );
			await shoot( 'edit-url' );
		}
	} );
} );
