<?php
/**
 * The plugin's section in Site Health → Info.
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker;

/**
 * Site Health → Info (SPEC §6 F8, CORE C8): the plugin's facts and problems from Diagnostics, so the
 * section and the Copy diagnostics block never differ. The filter runs on that screen only.
 */
final class SiteHealth {

	public const SECTION = 'performant-broken-link-checker';

	/**
	 * Hook the section. Adds a hook only: no query.
	 */
	public static function register(): void {
		add_filter( 'debug_information', array( self::class, 'add_section' ) );
	}

	/**
	 * Add the section.
	 *
	 * @param array<string, mixed> $info Site Health's sections.
	 * @return array<string, mixed>
	 */
	public static function add_section( $info ): array {
		$sections = ( new Diagnostics() )->sections();
		$fields   = array();
		foreach ( $sections[ Diagnostics::PLUGIN ] as $label => $value ) {
			$fields[ sanitize_key( str_replace( ' ', '_', (string) $label ) ) ] = array(
				'label' => (string) $label,
				'value' => $value,
			);
		}
		$problems = $sections[ Diagnostics::PROBLEMS ];

		$fields['problems'] = array(
			'label' => 'Problems',
			'value' => $problems ? implode( "\n", $problems ) : 'None found.',
		);

		$fields['recent_events'] = array(
			'label' => 'Recent events',
			'value' => implode( "\n", $sections[ Diagnostics::LOG ] ),
		);

		$info                  = (array) $info;
		$info[ self::SECTION ] = array(
			'label'  => __( 'Performant Broken Link Checker', 'performant-broken-link-checker' ),
			'fields' => $fields,
		);
		return $info;
	}
}
