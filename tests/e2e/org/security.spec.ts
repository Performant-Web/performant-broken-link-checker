import { randomBytes } from 'node:crypto';
import type { APIRequestContext } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { holdWpCron, securityProbe, wpCli } from '../utils/debug-log';
import { setPluginStatus } from '../utils/main-flow';
import { submitLoginForm } from '../utils/login';

// Org pain suite, security (QUALITY §3, SPEC §10): every entry point of ours refuses anonymous users,
// subscribers and requests without a valid nonce, and nothing changes. The PR that adds one (a REST
// route, an admin-ajax or admin-post action) lists it here and adds its refusals: anonymous, a
// subscriber with their own valid nonce, and the administrator with a missing or wrong one.
// tests/e2e/fixtures/security-probe.php lists our hooks and routes, and gives a user's own nonce for
// an action (`nonce_for`). The entry points: the scan's status route and Scan now and Cancel (#44),
// the ignore list's Add and Remove (#46), and the settings' Save (#52, Keep data #60).
const ROUTE = '/performant-links/v1/scan';
const REST = [ '/performant-links/v1', ROUTE ];
const AJAX: string[] = [];

// Each admin-post action, the nonce action its form carries, and what a refused request tries to do.
const ACTIONS = {
	perflinks_scan_start: { nonce: 'perflinks_scan', form: {} },
	perflinks_scan_cancel: { nonce: 'perflinks_scan', form: {} },
	perflinks_settings_save: {
		nonce: 'perflinks_settings',
		form: { perflinks_weekly: '1', perflinks_email: '1', perflinks_email_to: 'refused@example.com', perflinks_keep_data: '1' },
	},
	perflinks_ignore_add: { nonce: 'perflinks_ignore', form: { kind: 'host', value: 'refused.example' } },
	perflinks_ignore_remove: { nonce: 'perflinks_ignore', form: { kind: 'host', value: 'kept.example' } },
} as const;
type Action = keyof typeof ACTIONS;
const ACTION_NAMES = Object.keys( ACTIONS ) as Action[];
const ADMIN_POST = ACTION_NAMES.map( ( action ) => `admin_post_${ action }` ).sort();
const NOT_ALLOWED = 'Sorry, you are not allowed to do that.';

type Probe = { ajax: string[]; admin_post: string[]; rest: string[]; nonce: string };

async function probe( request: APIRequestContext, nonceFor = '' ): Promise< Probe > {
	const response = await request.get( `/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=${ nonceFor }` );
	expect( response.status(), 'the security probe answers' ).toBe( 200 );
	return ( await response.json() ) as Probe;
}

/** POST to admin-post.php as the request's user, without following the redirect. No nonce when `nonce` is null. */
function adminPost( request: APIRequestContext, action: Action, nonce: string | null ) {
	const form: Record< string, string > = { action, ...ACTIONS[ action ].form };
	if ( null !== nonce ) {
		form._wpnonce = nonce;
	}
	return request.post( '/wp-admin/admin-post.php', { form, maxRedirects: 0 } );
}

/** GET the scan's status route, with an X-WP-Nonce header unless `nonce` is null. */
function scanRoute( request: APIRequestContext, nonce: string | null ) {
	return request.get( `/wp-json${ ROUTE }`, { headers: null === nonce ? {} : { 'X-WP-Nonce': nonce } } );
}

/** Every option of ours with its stored value: what a refused request must leave as it was. */
function ourOptions(): string {
	const options = wpCli( "option list --search='perflinks_*' --fields=option_name,option_value --format=json" );
	// The ignore list always has the entry beforeAll adds: an empty answer would compare equal to itself.
	expect( options, 'our options are read' ).toContain( 'perflinks_ignore' );
	return options;
}

/** Whether a scan runs and was cancelled, read as the administrator through the route. */
async function scan( request: APIRequestContext ): Promise< { running: boolean; cancelled: boolean } > {
	const response = await scanRoute( request, ( await probe( request, 'wp_rest' ) ).nonce );
	expect( response.status(), 'the administrator reads the scan' ).toBe( 200 );
	return ( await response.json() ) as { running: boolean; cancelled: boolean };
}

test.describe( 'Org pain suite: our entry points', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		securityProbe( 'on' );
		// An entry for Remove to try to take away, and no scan running for Scan now to try to start.
		wpCli( "eval 'Performant\\BrokenLinkChecker\\IgnoreList::add_host( \"kept.example\" ); Performant\\BrokenLinkChecker\\Scanner::cancel();'" );
	} );

	test.afterAll( () => {
		wpCli( "eval 'Performant\\BrokenLinkChecker\\IgnoreList::remove_host( \"kept.example\" ); Performant\\BrokenLinkChecker\\Scanner::cancel();'" );
		securityProbe( 'off' );
	} );

	test.describe( 'as the administrator', () => {
		test( 'are the ones this spec checks', async ( { page } ) => {
			const found = await probe( page.request );
			expect( found.rest, 'REST routes of ours (add them to this spec)' ).toEqual( REST );
			expect( found.ajax, 'admin-ajax actions of ours (add them to this spec)' ).toEqual( AJAX );
			expect( found.admin_post, 'admin-post actions of ours (add them to this spec)' ).toEqual( ADMIN_POST );
		} );

		test( 'each admin-post action without a nonce, or with a wrong one: 403, nothing changes', async ( { page } ) => {
			const before = ourOptions();
			for ( const action of ACTION_NAMES ) {
				for ( const nonce of [ null, '', 'a1b2c3d4e5' ] ) {
					const response = await adminPost( page.request, action, nonce );
					expect( response.status(), `${ action }, nonce ${ JSON.stringify( nonce ) }` ).toBe( 403 );
					expect( await response.text() ).toContain( NOT_ALLOWED );
				}
			}
			expect( ourOptions(), 'our options after the refusals' ).toBe( before );
		} );

		test( 'Cancel without a nonce, or with a wrong one, leaves a running scan running', async ( { page } ) => {
			// The same requests with the nonce do start and cancel: the refusals are the nonce's. WP-Cron is held:
			// each of these requests would otherwise spawn a batch, and a small site's scan ends in about four.
			holdWpCron( true );
			try {
				const valid = ( await probe( page.request, ACTIONS.perflinks_scan_start.nonce ) ).nonce;
				expect( ( await adminPost( page.request, 'perflinks_scan_start', valid ) ).status() ).toBe( 302 );
				expect( await scan( page.request ) ).toMatchObject( { running: true, cancelled: false } );
				for ( const nonce of [ null, '', 'a1b2c3d4e5' ] ) {
					expect( ( await adminPost( page.request, 'perflinks_scan_cancel', nonce ) ).status() ).toBe( 403 );
				}
				expect( await scan( page.request ), 'still running after the refused cancels' ).toMatchObject( { running: true, cancelled: false } );
				expect( ( await adminPost( page.request, 'perflinks_scan_cancel', valid ) ).status() ).toBe( 302 );
				expect( await scan( page.request ) ).toMatchObject( { running: false, cancelled: true } );
			} finally {
				holdWpCron( false );
			}
		} );

		test( 'Add and Remove with a valid nonce do change the ignore list: the refusals are the nonce\'s', async ( { page } ) => {
			const valid = ( await probe( page.request, ACTIONS.perflinks_ignore_add.nonce ) ).nonce;
			expect( ( await adminPost( page.request, 'perflinks_ignore_add', valid ) ).status() ).toBe( 302 );
			expect( ourOptions() ).toContain( 'refused.example' );
			expect( ( await adminPost( page.request, 'perflinks_ignore_remove', valid ) ).status() ).toBe( 302 );
			expect( ourOptions() ).not.toContain( 'kept.example' );
			wpCli( "eval 'Performant\\BrokenLinkChecker\\IgnoreList::remove_host( \"refused.example\" ); Performant\\BrokenLinkChecker\\IgnoreList::add_host( \"kept.example\" );'" );
		} );

		test( 'the scan route without a nonce: 401, with a wrong one: 403, no status', async ( { page } ) => {
			for ( const [ nonce, status ] of [ [ null, 401 ], [ 'a1b2c3d4e5', 403 ] ] as const ) {
				const response = await scanRoute( page.request, nonce );
				expect( response.status(), `nonce ${ JSON.stringify( nonce ) }` ).toBe( status );
				expect( await response.json() ).not.toHaveProperty( 'running' );
			}
		} );
	} );

	test.describe( 'as a subscriber', () => {
		test.use( { storageState: { cookies: [], origins: [] } } );
		const login = 'perflinks_e2e_subscriber';
		const password = `E2e${ randomBytes( 16 ).toString( 'hex' ) }`;

		test.beforeAll( () => {
			wpCli( `user delete ${ login } --yes` );
			expect( wpCli( `user create ${ login } ${ login }@example.com --role=subscriber --user_pass=${ password }` ) ).toContain( 'Success' );
		} );

		test.afterAll( () => {
			wpCli( `user delete ${ login } --yes` );
		} );

		test.beforeEach( async ( { page } ) => {
			await submitLoginForm( page, login, password );
		} );

		test( 'each admin-post action, even with the subscriber\'s own valid nonce: 403, nothing changes', async ( { page } ) => {
			const before = ourOptions();
			for ( const action of ACTION_NAMES ) {
				const response = await adminPost( page.request, action, ( await probe( page.request, ACTIONS[ action ].nonce ) ).nonce );
				expect( response.status(), action ).toBe( 403 );
				expect( await response.text() ).toContain( NOT_ALLOWED );
			}
			expect( ourOptions(), 'our options after the refusals' ).toBe( before );
		} );

		test( 'the scan route, even with the subscriber\'s own valid nonce: 403, no status', async ( { page } ) => {
			const response = await scanRoute( page.request, ( await probe( page.request, 'wp_rest' ) ).nonce );
			expect( response.status() ).toBe( 403 );
			expect( await response.json() ).not.toHaveProperty( 'running' );
		} );
	} );

	test.describe( 'anonymous', () => {
		test.use( { storageState: { cookies: [], origins: [] } } );

		// We register no admin_post_nopriv_ action (the first test checks), so WordPress answers 400.
		test( 'each admin-post action: refused, nothing changes', async ( { page } ) => {
			const before = ourOptions();
			for ( const action of ACTION_NAMES ) {
				expect( ( await adminPost( page.request, action, null ) ).status(), action ).toBe( 400 );
			}
			expect( ourOptions(), 'our options after the refusals' ).toBe( before );
		} );

		test( 'the scan route: 401, no status', async ( { page } ) => {
			const response = await scanRoute( page.request, null );
			expect( response.status() ).toBe( 401 );
			expect( await response.json() ).not.toHaveProperty( 'running' );
		} );
	} );
} );
