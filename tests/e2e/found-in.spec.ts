import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { Locator, Page } from '@playwright/test';
import { wpCli } from './utils/debug-log';
import { OUR_SCREEN, setPluginStatus } from './utils/main-flow';
import { waitForScanEnd } from './utils/screen-data';

// The v0.2 places on Tools → Broken Links (SPEC §12.6; F10, F11, F12): a comment, a custom field, a widget
// and an iframe each with a dead lab link show in Failing and in their Found in option; the read-only rows
// offer no Edit URL or Unlink; Edit URL on a link in a post and a comment changes the post only.
const SCREEN = OUR_SCREEN as string;
const WIDGET = 9139; // A text widget instance number no real site uses, so restoring the options is exact.

/** A value quoted for `sh -c`, so JSON and HTML pass through as they are. */
const quote = ( value: string ): string => `'${ value.replace( /'/g, `'\\''` ) }'`;

/** The table row of a URL, hovered so its row actions show. */
async function row( page: Page, url: string ): Promise< Locator > {
	const found = page.locator( '.wp-list-table tbody tr', { has: page.locator( `a[href="${ url }"]` ) } );
	await expect( found ).toHaveCount( 1 );
	await found.hover();
	return found;
}

const revisionCount = ( postId: number ): number =>
	Number( wpCli( `post list --post_type=revision --post_status=inherit --post_parent=${ postId } --format=count` ).trim() );

test.describe( 'Found in: comments, custom fields, widgets and iframes', () => {
	const saved: Record< string, string > = {};
	let commentId = '';

	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		await requestUtils.deleteAllPosts();
		for ( const option of [ 'widget_text', 'sidebars_widgets' ] ) {
			saved[ option ] = wpCli( `option get ${ option } --format=json` ).trim();
		}
	} );

	test.afterAll( async ( { requestUtils } ) => {
		if ( /^\d+$/.test( commentId ) ) {
			wpCli( `comment delete ${ commentId } --force` );
		}
		await requestUtils.deleteAllPosts();
		for ( const [ option, value ] of Object.entries( saved ) ) {
			wpCli( value ? `option update ${ option } ${ quote( value ) } --format=json` : `option delete ${ option }` );
		}
	} );

	test( 'each place is in its filter, read-only rows cannot be edited, and a mixed link edits only the post', async ( { page, requestUtils } ) => {
		test.setTimeout( 300_000 );
		const home = wpCli( 'option get home' ).trim().replace( /\/$/, '' );
		const token = `found-${ Date.now() }-${ Math.random().toString( 36 ).slice( 2, 8 ) }`;
		const dead = ( place: string ) => `${ home }/perflinks-lab/404?r=${ token }-${ place }`;
		const urls = { iframe: dead( 'iframe' ), comment: dead( 'comment' ), field: dead( 'field' ), widget: dead( 'widget' ), mixed: dead( 'mixed' ) };
		const fixed = `${ home }/perflinks-lab/200?r=${ token }`;
		const title = `Found in ${ token }`;

		const post = await requestUtils.createPost( {
			title,
			status: 'publish',
			content:
				`<!-- wp:html --><iframe src="${ urls.iframe }" title="Lab frame"></iframe><!-- /wp:html -->` +
				`<!-- wp:paragraph --><p>See <a href="${ urls.mixed }">the mixed page</a>.</p><!-- /wp:paragraph -->`,
		} );
		const commentText = `Two links: <a href="${ urls.comment }">one</a> and <a href="${ urls.mixed }">two</a>.`;
		commentId = wpCli( `comment create --comment_post_ID=${ post.id } --comment_approved=1 --comment_content=${ quote( commentText ) } --porcelain` ).trim();
		expect( commentId, 'the comment was created' ).toMatch( /^\d+$/ );
		const commentStored = wpCli( `comment get ${ commentId } --field=comment_content` ).trim(); // Core adds rel="nofollow ugc" on save.
		expect( commentStored ).toContain( urls.mixed );
		wpCli( `post meta add ${ post.id } video_url ${ quote( urls.field ) }` );

		// No classic theme on the dev site to `wp widget add` under, so the text widget is placed through its options (#125 reads those).
		const widgets = JSON.parse( saved.widget_text || '{}' );
		widgets[ WIDGET ] = { title: 'Lab widget', text: `<a href="${ urls.widget }">lab</a>`, filter: true, visual: true };
		widgets._multiwidget = 1;
		const sidebars = JSON.parse( saved.sidebars_widgets || '{"wp_inactive_widgets":[],"array_version":3}' );
		sidebars[ 'perflinks-e2e' ] = [ `text-${ WIDGET }` ];
		wpCli( `option update widget_text ${ quote( JSON.stringify( widgets ) ) } --format=json` );
		wpCli( `option update sidebars_widgets ${ quote( JSON.stringify( sidebars ) ) } --format=json` );

		await page.goto( SCREEN );
		await page.getByRole( 'button', { name: 'Scan now' } ).click();
		await expect( page.getByText( 'Scan started.' ) ).toBeVisible();
		await waitForScanEnd( page );

		// One failure is never Broken (SPEC Must never 1): each link is in Failing, and in its own Found in option.
		const filters: [ string, string ][] = [
			[ 'posts', urls.iframe ],
			[ 'comments', urls.comment ],
			[ 'fields', urls.field ],
			[ 'widgets', urls.widget ],
		];
		for ( const [ foundIn, url ] of filters ) {
			await page.goto( `${ SCREEN }&status=failing` );
			await expect( page.locator( `.wp-list-table a[href="${ url }"]` ).first(), `${ url } in Failing` ).toBeVisible();
			await page.goto( `${ SCREEN }&status=failing&found_in=${ foundIn }` );
			await expect( page.locator( `.wp-list-table a[href="${ url }"]` ).first(), `${ url } in ${ foundIn }` ).toBeVisible();
		}
		await page.goto( `${ SCREEN }&status=failing&found_in=posts` );
		for ( const url of [ urls.comment, urls.field, urls.widget ] ) {
			await expect( page.locator( `.wp-list-table a[href="${ url }"]` ), `${ url } not in Posts and pages` ).toHaveCount( 0 );
		}

		// The read-only rows: no Edit URL or Unlink, and their place says where to edit it.
		await page.goto( `${ SCREEN }&status=failing` );
		for ( const url of [ urls.comment, urls.field, urls.widget ] ) {
			const readOnly = await row( page, url );
			await expect( readOnly ).toContainText( '(edit it there)' );
			await expect( readOnly.getByRole( 'link', { name: 'Edit URL' } ), `no Edit URL for ${ url }` ).toHaveCount( 0 );
			await expect( readOnly.getByRole( 'link', { name: 'Unlink' } ), `no Unlink for ${ url }` ).toHaveCount( 0 );
		}

		// The iframe row: Edit URL changes the post's frame.
		await ( await row( page, urls.iframe ) ).getByRole( 'link', { name: 'Edit URL' } ).click();
		await expect( page.locator( '.perflinks-posts' ) ).toContainText( title );
		await page.getByLabel( 'New URL' ).fill( fixed );
		await page.getByRole( 'button', { name: 'Save' } ).click();
		await expect( page.locator( '.perflinks-action-notice' ) ).toContainText( 'Updated 1 post. Each has a revision you can restore.' );
		const afterFrame = wpCli( `post get ${ post.id } --field=post_content` );
		expect( afterFrame ).toContain( `src="${ fixed }"` );
		expect( afterFrame ).not.toContain( urls.iframe );

		// The mixed row: Edit URL changes the post, leaves one more revision, and leaves the comment as it was.
		const revisionsBefore = revisionCount( post.id );
		await page.goto( `${ SCREEN }&status=failing` );
		await ( await row( page, urls.mixed ) ).getByRole( 'link', { name: 'Edit URL' } ).click();
		await expect( page.locator( '.perflinks-posts' ) ).toContainText( title );
		await page.getByLabel( 'New URL' ).fill( fixed );
		await page.getByRole( 'button', { name: 'Save' } ).click();
		const notice = page.locator( '.perflinks-action-notice' );
		await expect( notice ).toContainText( 'Updated 1 post. Each has a revision you can restore.' );
		await expect( notice ).toContainText( `Not changed: Comment on ${ title } (edit it there)` );
		const afterMixed = wpCli( `post get ${ post.id } --field=post_content` );
		expect( afterMixed ).toContain( `href="${ fixed }"` );
		expect( afterMixed ).not.toContain( urls.mixed );
		expect( revisionCount( post.id ) ).toBe( revisionsBefore + 1 );
		expect( wpCli( `comment get ${ commentId } --field=comment_content` ).trim() ).toBe( commentStored );
	} );
} );
