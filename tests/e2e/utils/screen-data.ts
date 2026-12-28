import { expect, type Page } from '@playwright/test';
import type { RequestUtils } from '@wordpress/e2e-test-utils-playwright';
import { runDueCron, wpCli } from './debug-log';
import { OUR_SCREEN } from './main-flow';

// Shared by the a11y and visual specs of the org suite: a site with failing links on Tools → Broken Links.
const SCREEN = OUR_SCREEN as string;

/** Run due cron events and reload until no scan runs: the Scan now button is enabled again. */
export async function waitForScanEnd( page: Page ): Promise< void > {
	await expect( async () => {
		runDueCron();
		await page.goto( SCREEN );
		await expect( page.getByRole( 'button', { name: 'Scan now' } ) ).toBeEnabled( { timeout: 1_000 } );
	} ).toPass( { timeout: 120_000, intervals: [ 2_000 ] } );
}

/** One post with links the link lab answers 404 and 410 to, scanned, so the Failing tab has rows. */
export async function seedFailingLinks( page: Page, requestUtils: RequestUtils ): Promise< void > {
	const home = wpCli( 'option get home' ).trim().replace( /\/$/, '' );
	await requestUtils.deleteAllPosts();
	await requestUtils.createPost( {
		title: 'Screen data',
		status: 'publish',
		content:
			`<!-- wp:paragraph --><p>See <a href="${ home }/perflinks-lab/404">the missing page</a> and <a href="${ home }/perflinks-lab/410">the gone page</a>.</p><!-- /wp:paragraph -->`,
	} );
	// A scan an earlier spec left running disables the button (nightly run 52095574848): let it end first.
	await waitForScanEnd( page );
	await page.goto( SCREEN );
	await page.getByRole( 'button', { name: 'Scan now' } ).click();
	await waitForScanEnd( page );
}

/** Put one site on the ignore list, so the Ignored tab has an entry. */
export async function ignoreSite( page: Page, site: string ): Promise< void > {
	await page.goto( `${ SCREEN }&status=ignored` );
	await page.getByLabel( 'What to ignore' ).selectOption( 'host' );
	await page.getByLabel( 'Web address or site name' ).fill( site );
	await page.getByRole( 'button', { name: 'Add', exact: true } ).click();
	await expect( page.locator( '.notice-success' ) ).toContainText( 'Added to the ignore list.' );
}

/** The address of the Edit URL (or Unlink) page of the first failing link, opened from its row action. */
export async function openRowAction( page: Page, action: 'Edit URL' | 'Unlink' ): Promise< void > {
	await page.goto( `${ SCREEN }&status=failing` );
	const row = page.locator( '.wp-list-table tbody tr' ).first();
	await row.hover();
	await row.getByRole( 'link', { name: action } ).click();
	await expect( page.locator( '.perflinks-posts' ) ).toBeVisible();
}
