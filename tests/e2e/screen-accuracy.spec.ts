import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { Page } from '@playwright/test';
import { wpCli } from './utils/debug-log';
import { OUR_SCREEN, setPluginStatus } from './utils/main-flow';
import { cliLinks, ignoreEntries, lastScanFinished, siteDate, tableCounts, waitForScanEnd, type CliLink } from './utils/screen-data';

// QUALITY §9 accuracy (#169): what Tools → Broken Links says about the site, compared with its source of
// truth. The state is built with WP-CLI and the link lab: broken, failing, could-not-verify, OK, redirected
// and ignored links, one of them in a post and a comment. Then the status line, every tab's count and the
// Broken tab's rows must equal what `wp performant-links list` and the links table itself say.
const SCREEN = OUR_SCREEN as string;

/** A value quoted for `sh -c`. */
const quote = ( value: string ): string => `'${ value.replace( /'/g, `'\\''` ) }'`;

/** A count as number_format_i18n() prints it on an English site. */
const shown = ( n: number ): string => n.toLocaleString( 'en-US' );

/** The status tabs and the CLI `--status` value each one matches (the same keys, SPEC §6 F4, F7). */
const TABS = [ 'broken', 'server_error', 'failing', 'unverified', 'redirected', 'ok', 'all' ];

/** The number in a tab's "(n)". */
async function tabCount( page: Page, tab: string ): Promise< string > {
	const text = await page.locator( `.subsubsub li.${ tab } .count` ).innerText();
	return text.replace( /[()]/g, '' ).trim();
}

/** Newest failure first, then the newest row: the Broken tab's order (SPEC F4). */
const byFailure = ( a: CliLink, b: CliLink ): number =>
	String( b.first_failed ?? '' ).localeCompare( String( a.first_failed ?? '' ) ) || b.id - a.id;

test.describe( 'Screen accuracy', () => {
	let commentId = '';

	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		await requestUtils.deleteAllPosts();
	} );

	test.afterAll( async ( { requestUtils } ) => {
		if ( /^\d+$/.test( commentId ) ) {
			wpCli( `comment delete ${ commentId } --force` );
		}
		await requestUtils.deleteAllPosts();
	} );

	test( 'the status line, the tab counts and the Broken rows match WP-CLI and the table', async ( { page, requestUtils } ) => {
		test.setTimeout( 300_000 );
		const home = wpCli( 'option get home' ).trim().replace( /\/$/, '' );
		const token = `accuracy-${ Date.now() }-${ Math.random().toString( 36 ).slice( 2, 8 ) }`;
		const lab = ( path: string ) => `${ home }/perflinks-lab/${ path }?r=${ token }`;

		// Links to trashed posts are Broken at once (SPEC §5.1); one of them is then ignored.
		const gone: string[] = [];
		for ( const name of [ 'one', 'two', 'ignored' ] ) {
			const post = await requestUtils.createPost( { title: `Accuracy gone ${ name } ${ token }`, status: 'publish' } );
			gone.push( ( await requestUtils.rest< { link: string } >( { path: `/wp/v2/posts/${ post.id }` } ) ).link );
			await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/posts/${ post.id }` } );
		}
		const [ goneOne, goneTwo, goneIgnored ] = gone;
		const inPost = [ goneOne, goneIgnored, ...[ '200', '301', '404', '410', '500', '403', '429' ].map( lab ) ];
		const post = await requestUtils.createPost( {
			title: `Accuracy ${ token }`,
			status: 'publish',
			content: inPost.map( ( url ) => `<!-- wp:paragraph --><p><a href="${ url }">link</a></p><!-- /wp:paragraph -->` ).join( '' ),
		} );
		// The same broken link in a comment too: places of more than one kind.
		const comment = `See <a href="${ goneOne }">one</a> and <a href="${ goneTwo }">two</a>.`;
		commentId = wpCli( `comment create --comment_post_ID=${ post.id } --comment_approved=1 --comment_content=${ quote( comment ) } --porcelain` ).trim();
		expect( commentId, 'the comment was created' ).toMatch( /^\d+$/ );

		await waitForScanEnd( page );
		await page.goto( SCREEN );
		await page.getByRole( 'button', { name: 'Scan now' } ).click();
		await expect( page.getByText( 'Scan started.' ) ).toBeVisible();
		await waitForScanEnd( page );
		wpCli( `eval ${ quote( `var_export( Performant\\BrokenLinkChecker\\IgnoreList::add_url( "${ goneIgnored }" ) );` ) }` );

		// The source of truth: WP-CLI's lists, and the table counted directly.
		const cli: Record< string, CliLink[] > = {};
		for ( const tab of TABS ) {
			cli[ tab ] = cliLinks( tab );
		}
		const all = cli.all.filter( ( link ) => ! link.ignored );
		const table = tableCounts();
		const total = Object.values( table ).reduce( ( sum, n ) => sum + n, 0 );
		expect( all.length, 'WP-CLI and the table agree on the links' ).toBe( total );
		expect( cli.broken.length, 'WP-CLI and the table agree on broken' ).toBe( table.broken ?? 0 );
		expect( cli.unverified.length, 'WP-CLI and the table agree on could not verify' ).toBe( table.unverified ?? 0 );

		// The state is the one built: our links are where they should be, and the ignored one in no status.
		const statusOf = ( url: string ) => cli.all.find( ( link ) => link.url === url );
		expect( statusOf( goneOne )?.status ).toBe( 'broken' );
		expect( statusOf( goneOne )?.places, 'in the post and the comment' ).toBe( 2 );
		expect( statusOf( goneTwo )?.status ).toBe( 'broken' );
		expect( statusOf( goneIgnored )?.ignored ).toBe( 1 );
		expect( cli.failing.map( ( link ) => link.url ) ).toEqual( expect.arrayContaining( [ lab( '404' ), lab( '410' ) ] ) );
		expect( cli.unverified.map( ( link ) => link.url ) ).toEqual( expect.arrayContaining( [ lab( '403' ), lab( '429' ) ] ) );
		for ( const tab of TABS.filter( ( key ) => key !== 'all' ) ) {
			expect( cli[ tab ].map( ( link ) => link.url ), `WP-CLI has the ignored link in ${ tab }` ).not.toContain( goneIgnored );
		}

		// The status line.
		await page.goto( SCREEN );
		const finished = lastScanFinished();
		await expect( page.locator( '.perflinks-status' ) ).toHaveText(
			`Last scan: ${ siteDate( finished ) } · ${ shown( total ) } links · ${ shown( table.broken ?? 0 ) } broken · ${ shown( table.unverified ?? 0 ) } could not verify`
		);

		// Each tab's count, and the Ignored tab's: the entries on the ignore list.
		for ( const tab of TABS ) {
			const expected = tab === 'all' ? all.length : cli[ tab ].length;
			expect( await tabCount( page, tab ), `the ${ tab } tab's count` ).toBe( shown( expected ) );
		}
		expect( await tabCount( page, 'ignored' ), 'the Ignored tab\'s count' ).toBe( shown( ignoreEntries() ) );

		// The ignored link shows in no status tab (as LinksScreenTest asserts), searched for by its address.
		for ( const tab of TABS ) {
			await page.goto( `${ SCREEN }&status=${ tab }&s=${ encodeURIComponent( goneIgnored ) }` );
			await expect( page.locator( `.wp-list-table a[href="${ goneIgnored }"]` ), `the ignored link in ${ tab }` ).toHaveCount( 0 );
		}

		// The Broken rows, in the screen's order (first failure, newest first), matched to WP-CLI by URL.
		const expected = [ ...cli.broken ].sort( byFailure ).slice( 0, 50 );
		await page.goto( `${ SCREEN }&status=broken` );
		const rows = page.locator( '.wp-list-table tbody tr' );
		await expect( rows ).toHaveCount( expected.length );
		const urls = await rows.locator( '.column-url > a' ).allInnerTexts();
		expect( urls, 'the Broken rows, newest failure first' ).toEqual( expected.map( ( link ) => link.url ) );
		for ( const [ i, link ] of expected.entries() ) {
			const row = rows.nth( i );
			await expect( row.locator( '.column-status' ), `${ link.url } status` ).toContainText( 'Broken' );
			await expect( row.locator( '.column-first_failed' ), `${ link.url } first failed` ).toHaveText( siteDate( String( link.first_failed ) ) );
			const lines = ( await row.locator( '.column-places' ).innerHTML() ).split( /<br\s*\/?>/ ).length;
			expect( lines, `${ link.url } places` ).toBe( link.places > 3 ? 4 : link.places );
		}
		const oneRow = rows.filter( { has: page.locator( `a[href="${ goneOne }"]` ) } );
		await expect( oneRow.locator( '.column-places' ) ).toContainText( `Accuracy ${ token }` );
		await expect( oneRow.locator( '.column-places' ) ).toContainText( 'Comment on' );
	} );
} );
