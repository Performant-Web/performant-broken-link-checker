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

// The source of truth for the screen-accuracy spec (#169): WP-CLI and the table itself, never the screen's code.

/** A row of `wp performant-links list --format=json`. */
export type CliLink = { id: number; url: string; status: string; code: number; first_failed: string | null; places: number; ignored?: number };

/** `wp performant-links list --status=<status> --format=json`; an empty list prints nothing. */
export function cliLinks( status: string ): CliLink[] {
	const json = wpCli( `performant-links list --status=${ status } --format=json` ).trim();
	return json ? ( JSON.parse( json ) as CliLink[] ) : [];
}

/** Rows per status, not ignored, counted straight from the links table with `wp db query`. */
export function tableCounts(): Record< string, number > {
	const table = `${ wpCli( 'db prefix' ).trim() }perflinks_links`;
	const out = wpCli( `db query "SELECT status, COUNT(*) FROM ${ table } WHERE ignored = 0 GROUP BY status" --skip-column-names` );
	const counts: Record< string, number > = {};
	for ( const line of out.split( '\n' ) ) {
		const [ status, n ] = line.trim().split( /\s+/ );
		if ( status && /^\d+$/.test( n ?? '' ) ) {
			counts[ status ] = Number( n );
		}
	}
	return counts;
}

/** Entries on the ignore list (links and sites), from its option. */
export function ignoreEntries(): number {
	const json = wpCli( 'option get perflinks_ignore --format=json' ).trim();
	const stored = json.startsWith( '{' ) ? ( JSON.parse( json ) as { urls?: string[]; hosts?: string[] } ) : {};
	return ( stored.urls?.length ?? 0 ) + ( stored.hosts?.length ?? 0 );
}

/** A stored UTC time (`Y-m-d H:i:s`) in the site's time zone and date and time formats, by WordPress's wp_date(). */
export function siteDate( utc: string ): string {
	if ( ! /^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/.test( utc ) ) {
		throw new Error( `not a stored time: ${ utc }` );
	}
	return wpCli( `eval 'echo wp_date( get_option( "date_format" ) . " " . get_option( "time_format" ), strtotime( "${ utc } UTC" ) );'` ).trim();
}

/** When the last scan finished, as stored in its option (UTC). */
export function lastScanFinished(): string {
	return wpCli( 'option pluck perflinks_last_scan finished' ).trim();
}
