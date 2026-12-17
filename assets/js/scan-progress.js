/**
 * Tools → Broken Links: while a scan runs, ask for its progress every 5 seconds, update the line,
 * and reload the screen once it ends so the tabs show the new counts (SPEC §6 F2). Plain JS, no build.
 * The polls also keep WP-Cron moving on sites whose cron runs on visits.
 */
( function () {
	const line = document.getElementById( 'perflinks-scan-progress' );
	if (
		! line ||
		'1' !== line.dataset.running ||
		! window.wp ||
		! window.wp.apiFetch
	) {
		return;
	}

	function text( status ) {
		if ( 'checking' !== status.phase ) {
			return line.dataset.finding;
		}
		return line.dataset.checking
			.replace( '%1$d', String( status.done || 0 ) )
			.replace( '%2$d', String( status.total || 0 ) );
	}

	function reload() {
		const url = new URL( window.location.href );
		url.searchParams.delete( 'perflinks_notice' );
		window.location.replace( url.toString() );
	}

	function poll() {
		window.wp.apiFetch( { path: '/performant-links/v1/scan' } ).then(
			function ( status ) {
				if ( ! status.running ) {
					reload();
					return;
				}
				const next = text( status );
				if ( line.textContent !== next ) {
					line.textContent = next;
				}
				window.setTimeout( poll, 5000 );
			},
			function () {
				window.setTimeout( poll, 5000 );
			}
		);
	}

	window.setTimeout( poll, 5000 );
} )();
