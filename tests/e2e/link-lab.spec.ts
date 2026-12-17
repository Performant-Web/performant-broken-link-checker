import { test, expect } from '@playwright/test';
import { installLab, removeLab } from './utils/link-lab';


// The link lab (SPEC §9): every HTTP test checks links on the tests site itself, so each fixed
// path must answer exactly what the link checker is supposed to tell apart. Requests do not follow
// redirects here, so the 301 and 302 answers themselves are what is checked.
const LAB = '/perflinks-lab/';

// tests/e2e/global-setup.ts installs the lab for the run and removes it afterwards.
test.describe( 'Link lab', () => {
	test( 'each fixed path answers its code and Location', async ( { request } ) => {
		const cases: [ string, number, string | undefined ][] = [
			[ '200', 200, undefined ],
			[ '301', 301, `${ LAB }200` ],
			[ '302', 302, `${ LAB }200` ],
			[ '404', 404, undefined ],
			[ '410', 410, undefined ],
			[ '500', 500, undefined ],
			[ '403', 403, undefined ],
			[ '429', 429, undefined ],
			[ 'redirect-loop', 302, `${ LAB }redirect-loop` ],
		];
		for ( const [ slug, status, location ] of cases ) {
			const response = await request.get( LAB + slug, { maxRedirects: 0 } );
			expect( response.status(), slug ).toBe( status );
			expect( response.headers()[ 'location' ], slug ).toBe( location );
		}
	} );

	test( 'img.png is a 200 PNG', async ( { request } ) => {
		const response = await request.get( `${ LAB }img.png`, { maxRedirects: 0 } );
		expect( response.status() ).toBe( 200 );
		expect( response.headers()[ 'content-type' ] ).toBe( 'image/png' );
		expect( ( await response.body() ).length ).toBeGreaterThan( 0 );
	} );

	test( 'head-405 refuses HEAD and answers GET with 200', async ( { request } ) => {
		const head = await request.head( `${ LAB }head-405`, { maxRedirects: 0 } );
		expect( head.status() ).toBe( 405 );
		const get = await request.get( `${ LAB }head-405`, { maxRedirects: 0 } );
		expect( get.status() ).toBe( 200 );
	} );

	test( 'flaky/<token> fails once with 500, then answers 200', async ( { request } ) => {
		const token = `run-${ Date.now() }-${ Math.random().toString( 36 ).slice( 2, 8 ) }`;
		const first = await request.get( `${ LAB }flaky/${ token }`, { maxRedirects: 0 } );
		expect( first.status(), 'first request' ).toBe( 500 );
		const second = await request.get( `${ LAB }flaky/${ token }`, { maxRedirects: 0 } );
		expect( second.status(), 'second request' ).toBe( 200 );
		const third = await request.get( `${ LAB }flaky/${ token }`, { maxRedirects: 0 } );
		expect( third.status(), 'third request' ).toBe( 200 );
	} );

	test( 'slow takes at least 15 seconds, then answers 200', async ( { request } ) => {
		test.setTimeout( 60_000 );
		const started = Date.now();
		// The request's own timeout is 10 s by default; the lab sleeps 15 s.
		const response = await request.get( `${ LAB }slow`, { maxRedirects: 0, timeout: 30_000 } );
		expect( response.status() ).toBe( 200 );
		expect( Date.now() - started ).toBeGreaterThanOrEqual( 15_000 );
	} );

	test( 'without the lab, /perflinks-lab/404 is WordPress’s own 404', async ( { request } ) => {
		removeLab();
		try {
			const response = await request.get( `${ LAB }404`, { maxRedirects: 0 } );
			expect( response.status() ).toBe( 404 );
			expect( response.headers()[ 'content-type' ] ).toContain( 'text/html' );
		} finally {
			installLab();
		}
	} );
} );
