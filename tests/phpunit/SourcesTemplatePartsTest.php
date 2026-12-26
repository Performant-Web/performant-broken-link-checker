<?php
/**
 * The template-parts source (SPEC §12 F11).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Tests;

use Performant\BrokenLinkChecker\EventLog;
use Performant\BrokenLinkChecker\Lifecycle;
use Performant\BrokenLinkChecker\Links;
use Performant\BrokenLinkChecker\Sources;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Test inspection of our own tables.

/**
 * Covers Sources\TemplateParts.
 */
class SourcesTemplatePartsTest extends WP_UnitTestCase {

	private const URL = 'https://93.184.215.14/f';

	/**
	 * The theme to switch back to.
	 *
	 * @var string
	 */
	private string $original = '';

	public function set_up() {
		parent::set_up();
		perflinks_install_real_tables( $this );
		EventLog::reset();
		$this->original = get_stylesheet();
	}

	public function tear_down() {
		// The real tables commit the test's transaction, so saved parts outlive it.
		$ids = get_posts(
			array(
				'post_type'   => 'wp_template_part',
				'post_status' => 'any',
				'numberposts' => -1,
				'fields'      => 'ids',
			)
		);
		foreach ( $ids as $id ) {
			wp_delete_post( $id, true );
		}
		switch_theme( $this->original );
		delete_option( 'widget_text' );
		delete_option( 'sidebars_widgets' );
		perflinks_drop_tables();
		parent::tear_down();
	}

	private function block_theme_with_footer_link(): void {
		switch_theme( 'twentytwentyfive' );
		$id = self::factory()->post->create(
			array(
				'post_type'    => 'wp_template_part',
				'post_name'    => 'footer',
				'post_title'   => 'Footer',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:paragraph --><p><a href="' . self::URL . '">f</a></p><!-- /wp:paragraph -->',
			)
		);
		wp_set_object_terms( $id, 'twentytwentyfive', 'wp_theme' );
	}

	private function scan( string $stage ): void {
		unset( $GLOBALS['_wp_sidebars_widgets'] ); // Core caches the placement for the request.
		$state = array(
			'stage' => $stage,
			'after' => 0,
			'seen'  => array(),
		);
		for ( $i = 0; $i < 20; $i++ ) {
			$step  = Sources::step( $state );
			$state = $step['state'];
			if ( $step['done'] ) {
				break;
			}
		}
		( new Links() )->delete_orphans();
	}

	private function places( string $type ): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT p.object_id, p.field, p.link_text, l.url FROM %i p JOIN %i l ON l.id = p.link_id WHERE p.object_type = %s AND l.url = %s ORDER BY p.id', Lifecycle::places_table(), Lifecycle::links_table(), $type, self::URL ), ARRAY_A );
	}

	public function test_the_footer_part_link_is_a_place_with_the_part_title() {
		$this->block_theme_with_footer_link();
		$this->scan( 'template_parts' );

		$places = $this->places( 'template_part' );
		$this->assertCount( 1, $places );
		$this->assertSame( 'footer', $places[0]['field'] );
		$this->assertSame( 'Footer', $places[0]['link_text'] );
		$this->assertSame( self::URL, $places[0]['url'] );
	}

	public function test_the_same_url_in_a_widget_and_the_footer_is_one_link_with_two_places() {
		global $wpdb;
		$this->block_theme_with_footer_link();
		update_option(
			'widget_text',
			array(
				2              => array(
					'title' => 'T',
					'text'  => '<a href="' . self::URL . '">t</a>',
				),
				'_multiwidget' => 1,
			)
		);
		update_option(
			'sidebars_widgets',
			array(
				'sidebar-1'     => array( 'text-2' ),
				'array_version' => 3,
			)
		);
		$this->scan( 'widgets' );

		$this->assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE url = %s', Lifecycle::links_table(), self::URL ) ) );
		$this->assertSame( 2, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i p JOIN %i l ON l.id = p.link_id WHERE l.url = %s', Lifecycle::places_table(), Lifecycle::links_table(), self::URL ) ) );
	}

	public function test_a_classic_theme_reads_nothing_logs_nothing_and_prunes_old_places() {
		$this->block_theme_with_footer_link();
		$this->scan( 'template_parts' );
		$this->assertCount( 1, $this->places( 'template_part' ) );

		switch_theme( $this->original );
		$this->assertFalse( wp_is_block_theme() );
		$this->scan( 'template_parts' );
		EventLog::flush();

		$this->assertSame( array(), $this->places( 'template_part' ) );
		$this->assertSame( array(), EventLog::recent( 10 ) );
	}
}
