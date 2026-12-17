<?php
/**
 * Site Health → Info: the plugin's section.
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Tests;

use Performant\BrokenLinkChecker\Diagnostics;
use Performant\BrokenLinkChecker\Lifecycle;
use Performant\BrokenLinkChecker\SiteHealth;
use WP_UnitTestCase;

/**
 * Covers SiteHealth.
 */
class SiteHealthTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Lifecycle::install();
	}

	public function tear_down() {
		perflinks_drop_tables();
		parent::tear_down();
	}

	public function test_debug_information_gets_the_section_and_its_fields_match_diagnostics() {
		$this->assertNotFalse( has_filter( 'debug_information', array( SiteHealth::class, 'add_section' ) ) );

		$info     = apply_filters( 'debug_information', array( 'wp-core' => array( 'fields' => array() ) ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter.
		$sections = ( new Diagnostics() )->sections();

		$this->assertArrayHasKey( 'wp-core', $info );
		$section = $info[ SiteHealth::SECTION ];
		$this->assertSame( 'Performant Broken Link Checker', $section['label'] );
		$fields = array_column( $section['fields'], 'value', 'label' );
		$this->assertSame(
			$sections[ Diagnostics::PLUGIN ] + array(
				'Problems'      => 'None found.',
				'Recent events' => implode( "\n", $sections[ Diagnostics::LOG ] ),
			),
			$fields
		);
		$this->assertSame( 'No events yet.', $fields['Recent events'] );
	}
}
