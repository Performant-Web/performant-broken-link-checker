import { request, type FullConfig } from '@playwright/test';
import { RequestUtils } from '@wordpress/e2e-test-utils-playwright';
import { installLab, removeLab } from './utils/link-lab';

// Log in once as the administrator (wp-stack's account in CI, see playwright.config.ts;
// admin / password in plain wp-env) and save the session for every test.
// The link lab (SPEC §9) is installed on the tests site for the run; the returned teardown removes it.
export default async function globalSetup( config: FullConfig ) {
	const { storageState, baseURL } = config.projects[ 0 ].use;
	installLab();
	const requestContext = await request.newContext( { baseURL } );
	const requestUtils = new RequestUtils( requestContext, {
		storageStatePath: typeof storageState === 'string' ? storageState : undefined,
	} );
	await requestUtils.setupRest();
	await requestContext.dispose();
	return async () => {
		removeLab();
	};
}
