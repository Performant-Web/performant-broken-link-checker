import { execFileSync } from 'node:child_process';

// wp-content/debug.log of the site under test, read and cleared through wp-env's tests-cli
// container, or directly when the tests run inside the site's own container (bin/check sets
// PERFLINKS_WP_ROOT to the WordPress folder).
const PLUGIN_PATH = 'plugins/performant-broken-link-checker/';

export function testsCli( script: string ): string {
	const options = { encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'ignore' ] } as const;
	const root = process.env.PERFLINKS_WP_ROOT;
	if ( root ) {
		return execFileSync( 'sh', [ '-c', script ], { ...options, cwd: root } );
	}
	return execFileSync( 'npx', [ 'wp-env', 'run', 'tests-cli', 'sh', '-c', script ], options );
}

export function clearDebugLog(): void {
	testsCli( ': > wp-content/debug.log' );
}

/** Test-only switch: a deliberate PHP notice from our plugin's folder (tests/e2e/fixtures/deliberate-notice.php). */
export function deliberateNotice( on: boolean ): void {
	testsCli(
		on
			? 'mkdir -p wp-content/mu-plugins && cp wp-content/plugins/performant-broken-link-checker/tests/e2e/fixtures/deliberate-notice-loader.php wp-content/mu-plugins/perflinks-deliberate-notice.php'
			: 'rm -f wp-content/mu-plugins/perflinks-deliberate-notice.php'
	);
}

export function readDebugLog(): string {
	return testsCli( 'cat wp-content/debug.log 2>/dev/null || true' );
}

/**
 * Lines that are ours: anything mentioning our plugin's files, and any fatal error.
 * Core and other plugins may log deprecations on trunk or new PHP versions; those aren't ours to fix.
 */
export function ourLogLines( log: string ): string[] {
	return log
		.split( '\n' )
		.filter( ( line ) => line.includes( PLUGIN_PATH ) || /PHP Fatal error/.test( line ) );
}

/**
 * Test-only performance harness (tests/e2e/fixtures/perf-mu-plugin.php, QUALITY §5): `on` copies it into
 * the tests site's mu-plugins with an empty log, `off` removes it and its log.
 */
export function perfHarness( action: 'on' | 'off' ): void {
	testsCli(
		action === 'on'
			? 'mkdir -p wp-content/mu-plugins && cp wp-content/plugins/performant-broken-link-checker/tests/e2e/fixtures/perf-mu-plugin.php wp-content/mu-plugins/perflinks-perf.php && rm -f wp-content/perflinks-perf.json'
			: 'rm -f wp-content/mu-plugins/perflinks-perf.php wp-content/perflinks-perf.json'
	);
}

/** The harness's samples so far, keyed by request URI, then emptied. */
export function perfSamples(): Record< string, { queries: number; query_ms: number; memory: number; total_ms: number }[] > {
	const json = testsCli( 'cat wp-content/perflinks-perf.json 2>/dev/null || true; rm -f wp-content/perflinks-perf.json' );
	return json.trim() ? JSON.parse( json ) : {};
}

/**
 * Test-only outbound request logger (tests/e2e/fixtures/outbound-logger.php, QUALITY §3): `on` copies it
 * into the tests site's mu-plugins with an empty log, `off` removes it and its log.
 */
export function outboundLogger( action: 'on' | 'off' ): void {
	testsCli(
		action === 'on'
			? 'mkdir -p wp-content/mu-plugins && cp wp-content/plugins/performant-broken-link-checker/tests/e2e/fixtures/outbound-logger.php wp-content/mu-plugins/perflinks-outbound.php && rm -f wp-content/perflinks-outbound.jsonl'
			: 'rm -f wp-content/mu-plugins/perflinks-outbound.php wp-content/perflinks-outbound.jsonl'
	);
}

export type OutboundRequest = { url: string; loopback: boolean; callers: string[] };

/** The requests the logger has seen so far, then emptied. */
export function outboundRequests(): OutboundRequest[] {
	const lines = testsCli( 'cat wp-content/perflinks-outbound.jsonl 2>/dev/null || true; rm -f wp-content/perflinks-outbound.jsonl' );
	return lines.split( '\n' ).filter( ( line ) => line.trim() ).map( ( line ) => JSON.parse( line ) as OutboundRequest );
}

/**
 * Test-only mail logger (tests/e2e/fixtures/mail-logger.php, QUALITY §3, #63): `on` copies it into
 * the tests site's mu-plugins with an empty log, `off` removes it and its log.
 */
export function mailLogger( action: 'on' | 'off' ): void {
	testsCli(
		action === 'on'
			? 'mkdir -p wp-content/mu-plugins && cp wp-content/plugins/performant-broken-link-checker/tests/e2e/fixtures/mail-logger.php wp-content/mu-plugins/perflinks-mail.php && rm -f wp-content/perflinks-mail.jsonl'
			: 'rm -f wp-content/mu-plugins/perflinks-mail.php wp-content/perflinks-mail.jsonl'
	);
}

export type MailCall = { subject: string; recipients: number; callers: string[] };

/** The wp_mail() calls the logger has seen so far, then emptied. */
export function mailCalls(): MailCall[] {
	const lines = testsCli( 'cat wp-content/perflinks-mail.jsonl 2>/dev/null || true; rm -f wp-content/perflinks-mail.jsonl' );
	return lines.split( '\n' ).filter( ( line ) => line.trim() ).map( ( line ) => JSON.parse( line ) as MailCall );
}

/**
 * The site language: `de_DE` with a test-only German translation of our domain
 * (tests/e2e/fixtures/performant-broken-link-checker-de_DE.l10n.php), or back to English with the file removed.
 */
export function siteLanguage( locale: 'de_DE' | 'en_US' ): void {
	// WordPress accepts a site language only if core has a translation file for it: the same file stands in.
	const fixture = 'wp-content/plugins/performant-broken-link-checker/tests/e2e/fixtures/performant-broken-link-checker-de_DE.l10n.php';
	testsCli(
		locale === 'de_DE'
			? `mkdir -p wp-content/languages/plugins && cp ${ fixture } wp-content/languages/plugins/ && cp ${ fixture } wp-content/languages/de_DE.l10n.php && wp option update WPLANG de_DE`
			: "wp option update WPLANG '' && rm -f wp-content/languages/plugins/performant-broken-link-checker-de_DE.l10n.php wp-content/languages/de_DE.l10n.php"
	);
}

/** Run every cron event that is due, as WP-Cron would. */
export function runDueCron(): void {
	testsCli( 'wp cron event run --due-now' );
}

/**
 * Hold WP-Cron off, or let it run again. Held, no page load spawns a cron run and a run already going stops
 * before its next event: WordPress's own lock (the doing_cron transient), taken for nine minutes, under core's
 * ten-minute cap. For a test that needs a job to stay where it left it between requests.
 */
export function holdWpCron( hold: boolean ): void {
	wpCli(
		hold
			? `eval 'set_transient( "doing_cron", sprintf( "%.22F", microtime( true ) + 9 * MINUTE_IN_SECONDS ) );'`
			: 'transient delete doing_cron'
	);
}

/** Each autoloaded option's size in bytes (name and value), keyed by name. */
export function autoloadedOptions(): Record< string, number > {
	return JSON.parse(
		testsCli( `wp eval '$sizes = array(); foreach ( wp_load_alloptions() as $name => $value ) { $sizes[ $name ] = strlen( $name ) + strlen( (string) $value ); } echo wp_json_encode( $sizes );'` )
	);
}

/** Delete our options (perflinks_*), so the next activation starts as a first one. */
export function forgetOurOptions(): void {
	testsCli( `wp option list --search='perflinks_*' --field=option_name | xargs -r -n1 wp option delete` );
}

/**
 * WP-CLI on the site under test, for a command the spec builds from its own constants (never from
 * test input). A failing command returns what it printed to stdout, so the spec can decide.
 */
export function wpCli( command: string ): string {
	return testsCli( `wp ${ command } || true` );
}

/**
 * Test-only security probe (tests/e2e/fixtures/security-probe.php, #42): `on` copies it into the tests
 * site's mu-plugins, `off` removes it.
 */
export function securityProbe( action: 'on' | 'off' ): void {
	testsCli(
		action === 'on'
			? 'mkdir -p wp-content/mu-plugins && cp wp-content/plugins/performant-broken-link-checker/tests/e2e/fixtures/security-probe.php wp-content/mu-plugins/perflinks-security-probe.php'
			: 'rm -f wp-content/mu-plugins/perflinks-security-probe.php'
	);
}
