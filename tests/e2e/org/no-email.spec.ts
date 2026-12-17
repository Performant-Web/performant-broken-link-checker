import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { Page } from '@playwright/test';
import { mailCalls, mailLogger, runDueCron, wpCli } from '../utils/debug-log';
import { mainFlow, OUR_SCREEN, setPluginStatus } from '../utils/main-flow';

// Org pain suite, no-email (QUALITY §3, SPEC §6 F9 "the email is off until the owner ticks …", #63,
// copied from Activity Log's): with the settings at their defaults (email off), activating the plugin,
// the main flow, a scan that finds a broken internal link and a failing one, a save of the settings
// beside Scan now and the due cron events make no wp_mail() call. The test-only mu-plugin
// tests/e2e/fixtures/mail-logger.php short-circuits every wp_mail() on pre_wp_mail, so nothing is
// sent, and notes each call with its call stack. None of these flows makes core send mail either, so
// the whole log must stay empty: a mail core sends because of us is caught too. The email switched on
// is SPEC F9's own email, tested by its own spec (#39).
const OURS = 'plugins/performant-broken-link-checker/';
const SCREEN = OUR_SCREEN as string;

/** Back to the default settings: weekly on, email off. */
function resetSettings(): void {
	wpCli( 'option delete perflinks_settings' );
}

/** Run due cron events and reload until no scan runs: the Scan now button is enabled again (as scan.spec.ts). */
async function waitForScanEnd( page: Page ): Promise< void > {
	await expect( async () => {
		runDueCron();
		await page.goto( SCREEN );
		await expect( page.getByRole( 'button', { name: 'Scan now' } ) ).toBeEnabled( { timeout: 1_000 } );
	} ).toPass( { timeout: 120_000, intervals: [ 2_000 ] } );
}

test.describe( 'Org pain suite: no email', () => {
	test.describe.configure( { timeout: 300_000 } );

	test.beforeAll( async ( { requestUtils } ) => {
		resetSettings();
		await requestUtils.deleteAllPosts();
		mailLogger( 'on' );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		mailLogger( 'off' );
		resetSettings();
		await setPluginStatus( requestUtils, 'active' );
		await requestUtils.deleteAllPosts();
		await requestUtils.deleteAllPages();
	} );

	test( 'activation, the main flow, a scan, a settings save and cron send no email', async ( { browser, page, admin, editor, requestUtils } ) => {
		await setPluginStatus( requestUtils, 'inactive' );
		mailCalls();

		await setPluginStatus( requestUtils, 'active' );
		await mainFlow( { browser, page, admin, editor, requestUtils } );

		// A post linking to a trashed post (Broken at once, SPEC Must never 1) and to the lab's 404.
		const home = wpCli( 'option get home' ).trim().replace( /\/$/, '' );
		const gone = await requestUtils.createPost( { title: 'No-email gone', status: 'publish' } );
		const goneUrl = ( await requestUtils.rest< { link: string } >( { path: `/wp/v2/posts/${ gone.id }` } ) ).link;
		await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/posts/${ gone.id }` } );
		await requestUtils.createPost( {
			title: 'No-email scan',
			status: 'publish',
			content: [ goneUrl, `${ home }/perflinks-lab/404` ]
				.map( ( url ) => `<!-- wp:paragraph --><p><a href="${ url }">${ url }</a></p><!-- /wp:paragraph -->` )
				.join( '' ),
		} );

		await page.goto( SCREEN );
		await page.getByRole( 'button', { name: 'Scan now' } ).click();
		await expect( page.getByText( 'Scan started.' ) ).toBeVisible();
		await waitForScanEnd( page );
		await page.goto( `${ SCREEN }&status=broken` );
		await expect( page.locator( `.wp-list-table a[href="${ goneUrl }"]` ).first(), 'the trashed post is Broken' ).toBeVisible();

		await page.goto( SCREEN );
		await page.getByLabel( 'Scan automatically every week' ).uncheck();
		await expect( page.getByLabel( 'Email me about new broken links' ) ).not.toBeChecked();
		await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Settings saved.' );

		runDueCron();

		const calls = mailCalls();
		console.table( calls.map( ( call ) => ( { subject: call.subject, recipients: call.recipients } ) ) );
		const ours = calls.filter( ( call ) => call.callers.some( ( file ) => file.startsWith( OURS ) ) );
		expect( ours, 'wp_mail() calls made from our files (SPEC §6 F9: the email is off by default)' ).toEqual( [] );
		expect( calls, 'wp_mail() calls during flows where core sends none either' ).toEqual( [] );
	} );
} );
