import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { Page } from '@playwright/test';
import { runDueCron, wpCli } from './utils/debug-log';
import { OUR_SCREEN, setPluginStatus } from './utils/main-flow';

// The results table on a phone (SPEC §8): each collapsed row shows its URL and its status without a tap.
const SCREEN = OUR_SCREEN as string;

async function waitForScanEnd( page: Page ): Promise< void > {
	await expect( async () => {
		runDueCron();
		await page.goto( SCREEN );
		await expect( page.getByRole( 'button', { name: 'Scan now' } ) ).toBeEnabled( { timeout: 1_000 } );
	} ).toPass( { timeout: 120_000, intervals: [ 2_000 ] } );
}

test.describe( 'Results table on a phone', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		await requestUtils.deleteAllPosts();
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.deleteAllPosts();
	} );

	test( 'the status shows beside the URL at 390 px, and the table is unchanged at 1280 px', async ( { page, requestUtils } ) => {
		test.setTimeout( 240_000 );
		const home = wpCli( 'option get home' ).trim().replace( /\/$/, '' );
		const url = `${ home }/perflinks-lab/404`;
		await requestUtils.createPost( {
			title: 'Phone table',
			status: 'publish',
			content: `<!-- wp:paragraph --><p><a href="${ url }">missing</a></p><!-- /wp:paragraph -->`,
		} );
		await page.goto( SCREEN );
		await page.getByRole( 'button', { name: 'Scan now' } ).click();
		await waitForScanEnd( page );

		await page.setViewportSize( { width: 390, height: 844 } );
		await page.goto( `${ SCREEN }&status=failing` );
		const row = page.locator( '.wp-list-table tbody tr', { has: page.locator( `a[href="${ url }"]` ) } );
		await expect( row.locator( '.column-url' ) ).toBeVisible();
		await expect( row.locator( 'td.column-status' ) ).toBeVisible();
		await expect( row.locator( 'td.column-status' ) ).toContainText( /Failed.*not found/ );
		await expect( row.locator( 'td.column-places' ) ).toBeHidden();

		await page.setViewportSize( { width: 1280, height: 800 } );
		await expect( row.locator( 'td.column-places' ) ).toBeVisible();
	} );
} );
