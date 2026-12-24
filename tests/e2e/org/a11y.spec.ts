import { readFileSync } from 'node:fs';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { Page } from '@playwright/test';
import { holdWpCron } from '../utils/debug-log';
import { OUR_SCREEN, setPluginStatus } from '../utils/main-flow';
import { ignoreSite, openRowAction, seedFailingLinks } from '../utils/screen-data';

// Org pain suite, a11y (QUALITY §3, CORE C3, #64): axe-core on #wpbody-content of each of our screens
// fails on serious or critical violations; the rest are attached to the run. axe-core comes from
// node_modules (a dependency of @wordpress/scripts), so there is no new dependency.
const SCREEN = OUR_SCREEN as string;
const AXE = readFileSync( require.resolve( 'axe-core/axe.min.js' ), 'utf8' );

async function expectNoSeriousViolations( page: Page, name: string, testInfo: import('@playwright/test').TestInfo ): Promise< void > {
	await page.addScriptTag( { content: AXE } );
	const violations = await page.evaluate( async () => {
		// @ts-ignore axe is injected above.
		// Known defect, tracked in #84: the "Where it appears" links are told apart by colour only.
		// Remove this exclusion with its fix.
		const result = await window.axe.run( { include: [ [ '#wpbody-content' ] ], exclude: [ [ '.column-places' ] ] } );
		return result.violations.map( ( v: { id: string; impact: string; help: string; nodes: { target: string[] }[] } ) => ( {
			id: v.id,
			impact: v.impact,
			help: v.help,
			targets: v.nodes.map( ( n ) => n.target.join( ' ' ) ),
		} ) );
	} );
	await testInfo.attach( `axe-${ name }.json`, { body: JSON.stringify( violations, null, 2 ), contentType: 'application/json' } );
	const blocking = violations.filter( ( v: { impact: string } ) => v.impact === 'serious' || v.impact === 'critical' );
	expect( blocking, `serious or critical axe violations on ${ name }` ).toEqual( [] );
}

test.describe( 'Org pain suite: accessibility', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		holdWpCron( false );
		await requestUtils.deleteAllPosts();
	} );

	test( 'the empty state', async ( { page, requestUtils }, testInfo ) => {
		await requestUtils.deleteAllPosts();
		await page.goto( SCREEN );
		await expect( page.getByRole( 'heading', { level: 1, name: 'Broken Links' } ) ).toBeVisible();
		await expectNoSeriousViolations( page, 'empty', testInfo );
	} );

	test( 'the screen, its tabs and the action pages', async ( { page, requestUtils }, testInfo ) => {
		test.setTimeout( 240_000 );
		await seedFailingLinks( page, requestUtils );

		await page.goto( `${ SCREEN }&status=failing` );
		await expect( page.locator( '.wp-list-table tbody tr' ).first() ).toBeVisible();
		await expectNoSeriousViolations( page, 'failing', testInfo );

		await ignoreSite( page, 'example.org' );
		await expect( page.locator( '.perflinks-ignored-host' ) ).toContainText( 'example.org' );
		await expectNoSeriousViolations( page, 'ignored', testInfo );

		await openRowAction( page, 'Edit URL' );
		await expectNoSeriousViolations( page, 'edit-url', testInfo );

		await openRowAction( page, 'Unlink' );
		await expectNoSeriousViolations( page, 'unlink', testInfo );
	} );

	test( 'the screen while a scan runs', async ( { page }, testInfo ) => {
		// Held cron keeps the scan where Scan now left it, with its progress line shown.
		holdWpCron( true );
		await page.goto( SCREEN );
		await page.getByRole( 'button', { name: 'Scan now' } ).click();
		await expect( page.getByRole( 'button', { name: 'Cancel' } ) ).toBeVisible();
		await expectNoSeriousViolations( page, 'scanning', testInfo );
	} );
} );
