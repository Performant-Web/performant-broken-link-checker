import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { Locator, Page } from '@playwright/test';
import { clearDebugLog, ourLogLines, readDebugLog, runDueCron, testsCli, wpCli } from './utils/debug-log';
import { OUR_SCREEN, setPluginStatus } from './utils/main-flow';

// Alongside the factory conflict set (SPEC §9, #65): find, check and fix links with Classic Editor,
// Elementor, Yoast SEO and LiteSpeed Cache active, one at a time. bin/dev installs the four, inactive;
// each test activates its plugin and deactivates it afterwards, and leaves no debug.log line of ours.
const SCREEN = OUR_SCREEN as string;
const OURS_FIXTURE = 'wp-content/plugins/performant-broken-link-checker/tests/e2e/fixtures/our-queries.php';
const OURS_PLUGIN = 'wp-content/mu-plugins/perflinks-ours.php';
const OURS_LOG = 'wp-content/perflinks-ours.jsonl';

type OursLine = { method: string; uri: string; ours: number; tables: number };

/** The test-only query counter (tests/e2e/fixtures/our-queries.php): on with an empty log, or off. */
function oursCounter( on: boolean ): void {
	testsCli( on ? `mkdir -p wp-content/mu-plugins && cp ${ OURS_FIXTURE } ${ OURS_PLUGIN } && rm -f ${ OURS_LOG }` : `rm -f ${ OURS_PLUGIN } ${ OURS_LOG }` );
}

/** The counter's lines so far, then emptied. */
function oursLines(): OursLine[] {
	const lines = testsCli( `cat ${ OURS_LOG } 2>/dev/null || true; rm -f ${ OURS_LOG }` );
	return lines.split( '\n' ).filter( ( line ) => line.trim() ).map( ( line ) => JSON.parse( line ) as OursLine );
}

// A fresh query string per call: the links table outlives deleted posts on a reused stack, so a URL
// from an earlier run would already be Broken, not Failing. The lab answers by path only.
function lab( path: string ): string {
	return `${ wpCli( 'option get home' ).trim().replace( /\/$/, '' ) }/perflinks-lab/${ path }?run=${ Date.now() }`;
}

/** Run due cron events and reload until no scan runs: the Scan now button is enabled again. */
async function waitForScanEnd( page: Page ): Promise< void > {
	await expect( async () => {
		runDueCron();
		await page.goto( SCREEN );
		await expect( page.getByRole( 'button', { name: 'Scan now' } ) ).toBeEnabled( { timeout: 1_000 } );
	} ).toPass( { timeout: 120_000, intervals: [ 2_000 ] } );
}

async function scanToTheEnd( page: Page ): Promise< void > {
	await page.goto( SCREEN );
	await page.getByRole( 'button', { name: 'Scan now' } ).click();
	await waitForScanEnd( page );
}

/** The Failing tab's row for a URL, hovered so its row actions show. */
async function failingRow( page: Page, url: string ): Promise< Locator > {
	await page.goto( `${ SCREEN }&status=failing` );
	const found = page.locator( '.wp-list-table tbody tr', { has: page.locator( `a[href="${ url }"]` ) } );
	await expect( found ).toBeVisible();
	await found.hover();
	return found;
}

test.describe( 'Alongside the conflict set', () => {
	let plugin = '';

	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		await requestUtils.deleteAllPosts();
		await requestUtils.deleteAllPages();
	} );

	test.beforeEach( () => {
		clearDebugLog();
	} );

	test.afterEach( async ( { requestUtils } ) => {
		oursCounter( false );
		if ( plugin ) {
			wpCli( `plugin deactivate ${ plugin }` );
		}
		await requestUtils.deleteAllPosts();
		await requestUtils.deleteAllPages();
		expect( ourLogLines( readDebugLog() ), `debug.log lines of ours with ${ plugin } active` ).toEqual( [] );
	} );

	/** Activate a conflict-set plugin for this test (bin/dev installed it), past its one-time welcome redirect. */
	async function activate( page: Page, slug: string ): Promise< void > {
		plugin = slug;
		expect( wpCli( `plugin activate ${ slug }` ), `${ slug } is installed (bin/dev installs it)` ).toMatch( /Success|already active/ );
		wpCli( 'transient delete elementor_activation_redirect' );
		await page.goto( '/wp-admin/' );
	}

	test( 'Classic Editor: a post saved there is found, checked and fixed, and still opens there', async ( { page, requestUtils } ) => {
		test.setTimeout( 240_000 );
		await activate( page, 'classic-editor' );
		const missing = lab( '404' );
		const fine = lab( '200' );

		await page.goto( '/wp-admin/post-new.php' );
		await page.locator( '#title' ).fill( 'Classic flow' );
		await page.locator( '#content-html' ).click();
		await page.locator( 'textarea#content' ).fill( `<a href="${ missing }">The missing page</a> and <a href="${ fine }">the fine page</a>.` );
		await page.locator( '#publish' ).click();
		await expect( page.locator( '#message' ) ).toContainText( 'Post published.' );
		const postId = Number( new URL( page.url() ).searchParams.get( 'post' ) );
		expect( postId ).toBeGreaterThan( 0 );

		await scanToTheEnd( page );
		await ( await failingRow( page, missing ) ).getByRole( 'link', { name: 'Edit URL' } ).click();
		await expect( page.locator( '.perflinks-posts' ) ).toContainText( 'Classic flow' );
		await page.getByLabel( 'New URL' ).fill( fine );
		await page.getByRole( 'button', { name: 'Save' } ).click();
		await expect( page.locator( '.perflinks-action-notice' ) ).toContainText( 'Updated 1 post.' );

		const saved = await requestUtils.rest< { content: { raw: string } } >( { path: `/wp/v2/posts/${ postId }`, params: { context: 'edit' } } );
		expect( saved.content.raw ).not.toContain( missing );
		expect( saved.content.raw ).toContain( `<a href="${ fine }">The missing page</a>` );
		const revisions = await requestUtils.rest< { content: { raw: string } }[] >( { path: `/wp/v2/posts/${ postId }/revisions`, params: { context: 'edit' } } );
		expect( revisions.some( ( revision ) => revision.content.raw.includes( missing ) ), 'a revision keeps the old link' ).toBe( true );

		// Still the classic editor: its textarea, no block editor.
		await page.goto( `/wp-admin/post.php?post=${ postId }&action=edit` );
		await expect( page.locator( 'textarea#content' ) ).toBeAttached();
		await expect( page.locator( '.block-editor' ) ).toHaveCount( 0 );
	} );

	test( 'Elementor: a link in a text-editor widget is found in Failing with its page', async ( { page, requestUtils } ) => {
		test.setTimeout( 240_000 );
		await activate( page, 'elementor' );
		const missing = lab( '404' );
		const created = await requestUtils.createPage( { title: 'Elementor flow', status: 'draft', content: '' } );

		// What Elementor's editor sends when you press Publish: the elements, through its Document::save().
		const elements = [
			{
				id: 'a1b2c3d',
				elType: 'section',
				settings: {},
				elements: [
					{
						id: 'b2c3d4e',
						elType: 'column',
						settings: { _column_size: 100 },
						elements: [
							{ id: 'c3d4e5f', elType: 'widget', widgetType: 'text-editor', settings: { editor: `<p>See <a href="${ missing }">the missing page</a>.</p>` }, elements: [] },
						],
					},
				],
			},
		];
		const encoded = Buffer.from( JSON.stringify( elements ) ).toString( 'base64' );
		const out = wpCli(
			`eval --user=1 '$document = \\Elementor\\Plugin::$instance->documents->get( ${ created.id } ); $document->set_is_built_with_elementor( true ); echo $document->save( array( "elements" => json_decode( base64_decode( "${ encoded }" ), true ), "settings" => array( "post_status" => "publish" ) ) ) ? "saved" : "failed";'`
		);
		expect( out, 'Elementor saved the page' ).toContain( 'saved' );

		const saved = await requestUtils.rest< { status: string; content: { raw: string } } >( { path: `/wp/v2/pages/${ created.id }`, params: { context: 'edit' } } );
		expect( saved.status ).toBe( 'publish' );
		// SPEC F1 reads post_content: record whether Elementor writes the link there too.
		const inContent = saved.content.raw.includes( missing );
		test.info().annotations.push( { type: 'elementor post_content', description: inContent ? 'has the link' : 'has no link' } );
		expect( inContent, 'Elementor writes the link to post_content too' ).toBe( true );

		await scanToTheEnd( page );
		await expect( await failingRow( page, missing ) ).toContainText( 'Elementor flow' );
	} );

	test( 'Yoast SEO: saving a post adds at most 3 queries of ours, and our screen keeps its count', async ( { page, requestUtils } ) => {
		test.setTimeout( 120_000 );
		oursCounter( true );
		const screenCount = async (): Promise< OursLine > => {
			const response = await page.goto( SCREEN );
			expect( response?.status() ).toBe( 200 );
			const screens = oursLines().filter( ( line ) => 'GET' === line.method && line.uri.includes( 'page=performant-broken-link-checker' ) );
			expect( screens, 'the screen request was counted' ).toHaveLength( 1 );
			return screens[ 0 ];
		};
		const without = await screenCount();

		await activate( page, 'wordpress-seo' );
		const missing = lab( '404' );
		oursLines();
		await requestUtils.createPost( {
			title: 'Yoast flow',
			status: 'publish',
			content: `<!-- wp:paragraph --><p>See <a href="${ missing }">the missing page</a>.</p><!-- /wp:paragraph -->`,
		} );
		const saves = oursLines().filter( ( line ) => 'POST' === line.method && line.uri.includes( 'wp/v2/posts' ) );
		expect( saves, 'the save request was counted' ).toHaveLength( 1 );
		// Table queries, as on our screen below: since F13 (#145) a save reads the not-autoloaded settings
		// option for the skipped categories, one more query only where no object cache holds it (SPEC §8).
		expect( saves[ 0 ].tables, 'table queries of ours on saving a post (Places, SPEC §8)' ).toBeLessThanOrEqual( 3 );
		expect( saves[ 0 ].ours, 'queries of ours on saving a post, with that one option read' ).toBeLessThanOrEqual( 4 );

		// Found on save; it shows in a tab only once checked, so look in the links table.
		const found = wpCli( `eval 'global $wpdb; echo (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}perflinks_links WHERE url = %s", "${ missing }" ) );'` );
		expect( found.trim(), 'the link is found on save' ).toBe( '1' );

		const withYoast = await screenCount();
		// The 6 is SPEC §8's count with our options and the category list (F13, #147) warm (LinksScreenTest),
		// not with a cold object cache, where each is one more query, the same with Yoast on or off.
		expect( withYoast.tables, "table queries of ours on our screen; SPEC §8's 6 is the count with options and terms warm" ).toBeLessThanOrEqual( 6 );
		expect( withYoast.ours, 'Yoast SEO adds no query of ours to our screen' ).toBeLessThanOrEqual( without.ours );
	} );

	test( 'LiteSpeed Cache: a visitor gets none of ours on front-end pages, and the progress route answers changing counts', async ( { page, browser, requestUtils } ) => {
		test.setTimeout( 240_000 );
		await activate( page, 'litespeed-cache' );
		wpCli( 'option update litespeed.conf.cache 1' );
		const post = await requestUtils.createPost( { title: 'Cached flow', status: 'publish', content: 'Cached.' } );

		// A visitor, twice. This does not show that LiteSpeed's page cache served the second load (on this
		// stack's Apache it may not); it shows that a visitor gets none of our queries with LiteSpeed active.
		oursCounter( true );
		const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const visitorPage = await visitor.newPage();
		for ( let i = 0; i < 2; i++ ) {
			const response = await visitorPage.goto( post.link );
			expect( response?.status() ).toBe( 200 );
			expect( await visitorPage.content() ).not.toContain( 'performant-broken-link-checker' );
		}
		await visitor.close();
		const visits = oursLines().filter( ( line ) => 'GET' === line.method && ! line.uri.includes( '/wp-admin/' ) && ! line.uri.includes( 'wp-json' ) );
		expect( visits.map( ( line ) => line.ours ), 'queries of ours on front-end pages (SPEC §8: +0)' ).toEqual( visits.map( () => 0 ) );
		oursCounter( false );

		// Several batches' worth of links (a batch ends at 25 links or 20 s), so the progress moves while the scan runs.
		const links = Array.from( { length: 60 }, ( _, i ) => `<a href="${ lab( '200' ) }&n=${ i }">${ i }</a>` ).join( ' ' );
		await requestUtils.createPost( { title: 'Many links', status: 'publish', content: `<!-- wp:paragraph --><p>${ links }</p><!-- /wp:paragraph -->` } );
		await page.goto( SCREEN );
		await page.getByRole( 'button', { name: 'Scan now' } ).click();

		// Poll as the screen's script does, running cron between answers, until two answers differ.
		const seen: number[] = [];
		await expect( async () => {
			runDueCron();
			const status = await requestUtils.rest< { running: boolean; phase: string | null; done: number | null } >( { path: '/performant-links/v1/scan' } );
			if ( status.running && 'checking' === status.phase ) {
				seen.push( status.done ?? 0 );
			}
			expect( new Set( seen ).size, `the progress route answers fresh counts during a scan (seen: ${ seen.join( ', ' ) })` ).toBeGreaterThan( 1 );
		} ).toPass( { timeout: 150_000, intervals: [ 2_000 ] } );
		await waitForScanEnd( page );
	} );
} );
