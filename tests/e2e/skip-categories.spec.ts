import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { Page } from '@playwright/test';
import { runDueCron, wpCli } from './utils/debug-log';
import { OUR_SCREEN, setPluginStatus } from './utils/main-flow';

// F13 main flow (SPEC §12): a ticked category hides its post's link; unticking brings it back at the next scan.
const SCREEN = OUR_SCREEN as string;

async function scanToEnd( page: Page ): Promise< void > {
	await page.goto( SCREEN );
	await page.getByRole( 'button', { name: 'Scan now' } ).click();
	await expect( page.getByText( 'Scan started.' ) ).toBeVisible();
	await expect( async () => {
		runDueCron();
		await page.goto( SCREEN );
		await expect( page.getByRole( 'button', { name: 'Scan now' } ) ).toBeEnabled( { timeout: 1_000 } );
	} ).toPass( { timeout: 120_000, intervals: [ 2_000 ] } );
}

test.describe( 'Skip posts in these categories', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		await requestUtils.deleteAllPosts();
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.deleteAllPosts();
		wpCli( 'option delete perflinks_settings' );
	} );

	test( 'a ticked category hides its post link, and unticking brings it back', async ( { page, requestUtils } ) => {
		test.setTimeout( 300_000 );
		const home = wpCli( 'option get home' ).trim().replace( /\/$/, '' );
		const name = `Skip ${ Date.now() }`;
		const id = wpCli( `term create category "${ name }" --porcelain` ).trim();
		const link = `${ home }/perflinks-lab/404`;
		await requestUtils.createPost( {
			title: 'Skipped post',
			status: 'publish',
			categories: [ Number( id ) ],
			content: `<!-- wp:paragraph --><p><a href="${ link }">lab</a></p><!-- /wp:paragraph -->`,
		} );
		const row = page.locator( `.wp-list-table a[href="${ link }"]` ).first();

		await scanToEnd( page );
		await page.goto( `${ SCREEN }&status=failing` );
		await expect( row ).toBeVisible();

		await page.goto( SCREEN );
		await page.getByRole( 'group', { name: 'Skip posts in these categories' } ).getByLabel( name ).check();
		await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
		await expect( page.getByText( 'Links in the skipped categories are being removed' ) ).toBeVisible();
		await expect( async () => {
			runDueCron();
			await page.goto( `${ SCREEN }&status=failing` );
			await expect( row ).toHaveCount( 0, { timeout: 1_000 } );
		} ).toPass( { timeout: 60_000, intervals: [ 2_000 ] } );

		await page.goto( SCREEN );
		await page.getByRole( 'group', { name: 'Skip posts in these categories' } ).getByLabel( name ).uncheck();
		await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
		await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();
		await scanToEnd( page );
		await page.goto( `${ SCREEN }&status=failing` );
		await expect( row ).toBeVisible();
	} );
} );
