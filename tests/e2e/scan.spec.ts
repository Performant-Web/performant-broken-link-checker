import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { Page } from '@playwright/test';
import { runDueCron, wpCli } from './utils/debug-log';
import { OUR_SCREEN, setPluginStatus } from './utils/main-flow';

// The screen's main flow (SPEC §9, §6 F2): one post links to each kind of link-lab path; Scan now runs
// to the end and each link lands in the right tab, one failure is never Broken, and Cancel works.
const SCREEN = OUR_SCREEN as string;

/** The screen with this tab open. */
async function openTab( page: Page, tab: string ): Promise< void > {
	await page.goto( `${ SCREEN }&status=${ tab }` );
}

/** Run due cron events and reload until no scan runs: the Scan now button is enabled again. */
async function waitForScanEnd( page: Page ): Promise< void > {
	await expect( async () => {
		runDueCron();
		await page.goto( SCREEN );
		await expect( page.getByRole( 'button', { name: 'Scan now' } ) ).toBeEnabled( { timeout: 1_000 } );
	} ).toPass( { timeout: 120_000, intervals: [ 2_000 ] } );
}

test.describe( 'Scan now', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		await requestUtils.deleteAllPosts();
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.deleteAllPosts();
	} );

	test( 'checks each kind of link into its tab, and Cancel stops a scan', async ( { page, requestUtils } ) => {
		test.setTimeout( 240_000 );
		const home = wpCli( 'option get home' ).trim().replace( /\/$/, '' );
		const token = `scan-${ Date.now() }-${ Math.random().toString( 36 ).slice( 2, 8 ) }`;
		const lab = ( path: string ) => `${ home }/perflinks-lab/${ path }`;
		const paths = [ '200', '301', '404', '410', '500', '403', '429', 'head-405', `flaky/${ token }` ];
		await requestUtils.createPost( {
			title: 'Scan flow',
			status: 'publish',
			content: paths.map( ( path ) => `<!-- wp:paragraph --><p><a href="${ lab( path ) }">${ path }</a></p><!-- /wp:paragraph -->` ).join( '' ),
		} );

		await page.goto( SCREEN );
		await page.getByRole( 'button', { name: 'Scan now' } ).click();
		await expect( page.getByText( 'Scan started.' ) ).toBeVisible();
		await waitForScanEnd( page );
		await expect( page.locator( '#perflinks-scan-progress' ) ).toContainText( 'Last scan:' );

		const expected: Record< string, string[] > = {
			ok: [ '200', 'head-405' ],
			redirected: [ '301' ],
			failing: [ '404', '410', '500', `flaky/${ token }` ],
			unverified: [ '403', '429' ],
		};
		for ( const [ tab, inTab ] of Object.entries( expected ) ) {
			await openTab( page, tab );
			for ( const path of inTab ) {
				await expect( page.locator( `.wp-list-table a[href="${ lab( path ) }"]` ).first(), `${ path } in ${ tab }` ).toBeVisible();
			}
		}
		await openTab( page, 'broken' );
		await expect( page.locator( `.wp-list-table a[href^="${ home }/perflinks-lab/"]` ) ).toHaveCount( 0 );

		await page.getByRole( 'button', { name: 'Scan now' } ).click();
		await expect( page.getByRole( 'button', { name: 'Scan now' } ) ).toBeDisabled();
		await page.getByRole( 'button', { name: 'Cancel' } ).click();
		await expect( page.getByText( 'Scan cancelled.' ) ).toBeVisible();
		await expect( page.getByRole( 'button', { name: 'Scan now' } ) ).toBeEnabled();
		await expect( page.getByRole( 'button', { name: 'Cancel' } ) ).toHaveCount( 0 );
	} );
} );
