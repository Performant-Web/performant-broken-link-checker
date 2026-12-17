import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { Locator, Page } from '@playwright/test';
import { runDueCron, wpCli } from './utils/debug-log';
import { OUR_SCREEN, setPluginStatus } from './utils/main-flow';

// Fixing links (SPEC §9, §6 F5): Edit URL and Unlink change the post and leave a revision.
const SCREEN = OUR_SCREEN as string;

/** Run due cron events and reload until no scan runs: the Scan now button is enabled again. */
async function waitForScanEnd( page: Page ): Promise< void > {
	await expect( async () => {
		runDueCron();
		await page.goto( SCREEN );
		await expect( page.getByRole( 'button', { name: 'Scan now' } ) ).toBeEnabled( { timeout: 1_000 } );
	} ).toPass( { timeout: 120_000, intervals: [ 2_000 ] } );
}

/** The table row of a URL, hovered so its row actions show. */
async function row( page: Page, url: string ): Promise< Locator > {
	const found = page.locator( '.wp-list-table tbody tr', { has: page.locator( `a[href="${ url }"]` ) } );
	await found.hover();
	return found;
}

test.describe( 'Fix links', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		await requestUtils.deleteAllPosts();
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.deleteAllPosts();
	} );

	test( 'Edit URL and Unlink change the post and leave a revision', async ( { page, requestUtils } ) => {
		test.setTimeout( 240_000 );
		const home = wpCli( 'option get home' ).trim().replace( /\/$/, '' );
		const lab = ( path: string ) => `${ home }/perflinks-lab/${ path }`;
		const post = await requestUtils.createPost( {
			title: 'Fix flow',
			status: 'publish',
			content:
				`<!-- wp:paragraph --><p>Edit <a href="${ lab( '404' ) }">the missing page</a>.</p><!-- /wp:paragraph -->` +
				`<!-- wp:paragraph --><p>Unlink <a href="${ lab( '410' ) }">the gone page</a>.</p><!-- /wp:paragraph -->`,
		} );
		const content = async (): Promise< string > => {
			const saved = await requestUtils.rest< { content: { raw: string } } >( { path: `/wp/v2/posts/${ post.id }`, params: { context: 'edit' } } );
			return saved.content.raw;
		};
		const revisions = async (): Promise< { content: { raw: string } }[] > =>
			requestUtils.rest( { path: `/wp/v2/posts/${ post.id }/revisions`, params: { context: 'edit' } } );

		await page.goto( SCREEN );
		await page.getByRole( 'button', { name: 'Scan now' } ).click();
		await waitForScanEnd( page );

		// Edit URL: the 404 link now points to the lab's 200 path.
		await page.goto( `${ SCREEN }&status=failing` );
		await ( await row( page, lab( '404' ) ) ).getByRole( 'link', { name: 'Edit URL' } ).click();
		await expect( page.locator( '.perflinks-posts' ) ).toContainText( 'Fix flow' );
		await page.getByLabel( 'New URL' ).fill( lab( '200' ) );
		await page.getByRole( 'button', { name: 'Save' } ).click();
		await expect( page.locator( '.perflinks-action-notice' ) ).toContainText( 'Updated 1 post. Each has a revision you can restore.' );
		await expect( page ).toHaveURL( /status=failing/ );
		expect( await content() ).toContain( `href="${ lab( '200' ) }"` );
		expect( await content() ).not.toContain( lab( '404' ) );
		expect( ( await revisions() ).some( ( revision ) => revision.content.raw.includes( lab( '404' ) ) ) ).toBe( true );

		// Unlink: the 410 link's text stays, without its <a>.
		await ( await row( page, lab( '410' ) ) ).getByRole( 'link', { name: 'Unlink' } ).click();
		await expect( page.locator( '.perflinks-posts' ) ).toContainText( 'Fix flow' );
		await page.getByRole( 'button', { name: 'Unlink' } ).click();
		await expect( page.locator( '.perflinks-action-notice' ) ).toContainText( 'Updated 1 post.' );
		const unlinked = await content();
		expect( unlinked ).toContain( 'Unlink the gone page.' );
		expect( unlinked ).not.toContain( lab( '410' ) );
		expect( ( await revisions() ).some( ( revision ) => revision.content.raw.includes( lab( '410' ) ) ) ).toBe( true );
	} );
} );
