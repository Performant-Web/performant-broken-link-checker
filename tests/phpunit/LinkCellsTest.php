<?php
/**
 * The results screen's cell formatting: places, status and dates.
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Tests;

use Performant\BrokenLinkChecker\Admin\LinkCells;
use WP_UnitTestCase;

/**
 * Covers Admin\LinkCells.
 */
class LinkCellsTest extends WP_UnitTestCase {

	/**
	 * A post place, as Links::places_for() returns it.
	 *
	 * @param int    $id   The post id.
	 * @param string $text The link text.
	 * @return array<string, mixed>
	 */
	private function post_place( int $id, string $text = '' ): array {
		return array(
			'object_type' => 'post',
			'object_id'   => $id,
			'post_title'  => 'Post ' . $id,
			'menu_id'     => 0,
			'menu_name'   => '',
			'link_text'   => $text,
		);
	}

	public function test_five_places_show_three_then_and_two_more() {
		$places = array();
		for ( $i = 1; $i <= 5; $i++ ) {
			$places[] = $this->post_place( $i );
		}
		$html = LinkCells::places( $places );

		$this->assertSame(
			implode(
				'<br>',
				array(
					'<a href="' . esc_url( admin_url( 'post.php?action=edit&post=1' ) ) . '" style="text-decoration: underline">Post 1</a>',
					'<a href="' . esc_url( admin_url( 'post.php?action=edit&post=2' ) ) . '" style="text-decoration: underline">Post 2</a>',
					'<a href="' . esc_url( admin_url( 'post.php?action=edit&post=3' ) ) . '" style="text-decoration: underline">Post 3</a>',
					'and 2 more',
				)
			),
			$html
		);
	}

	public function test_a_menu_place_links_to_the_menu_with_its_link_text() {
		$html = LinkCells::places(
			array(
				array(
					'object_type' => 'menu_item',
					'object_id'   => 9,
					'post_title'  => '',
					'menu_id'     => 4,
					'menu_name'   => 'Main',
					'link_text'   => 'Home',
				),
			)
		);

		$this->assertSame(
			'<a href="' . esc_url( admin_url( 'nav-menus.php?action=edit&menu=4' ) ) . '" style="text-decoration: underline">Menu: Main</a> “Home”',
			$html
		);
	}

	public function test_a_post_place_uses_its_title_and_the_link_text_after_it() {
		$html = LinkCells::places( array( $this->post_place( 7, 'Read more' ) ) );

		$this->assertSame(
			'<a href="' . esc_url( admin_url( 'post.php?action=edit&post=7' ) ) . '" style="text-decoration: underline">Post 7</a> “Read more”',
			$html
		);
	}

	/**
	 * Every link in the Where it appears cell is underlined, whichever kind of place it is. States
	 * the rule rather than the markup, so a change to the markup does not break it.
	 */
	public function test_every_place_link_is_underlined() {
		$style = ( new \ReflectionClassConstant( LinkCells::class, 'LINK_STYLE' ) )->getValue();
		$html  = LinkCells::places(
			array(
				$this->post_place( 7, 'Read more' ),
				array(
					'object_type' => 'menu_item',
					'object_id'   => 9,
					'post_title'  => '',
					'menu_id'     => 4,
					'menu_name'   => 'Main',
					'link_text'   => 'Home',
				),
			)
		);

		preg_match_all( '/<a\b[^>]*>/', $html, $tags );
		$this->assertCount( 2, $tags[0] );
		foreach ( $tags[0] as $tag ) {
			$this->assertStringContainsString( $style, $tag );
		}
	}

	public function test_no_places_is_an_empty_cell() {
		$this->assertSame( '', LinkCells::places( array() ) );
	}

	/**
	 * Each status has its own label; anything else is not checked yet.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function status_labels(): array {
		return array(
			'failed once'    => array( 'failed_once', 'Failed once' ),
			'failed twice'   => array( 'failed_twice', 'Failed twice' ),
			'broken'         => array( 'broken', 'Broken' ),
			'server error'   => array( 'server_error', 'Server error' ),
			'unverified'     => array( 'unverified', 'Could not verify' ),
			'redirected'     => array( 'redirected', 'Redirected' ),
			'ok'             => array( 'ok', 'OK' ),
			'unknown status' => array( 'unheard_of', 'Not checked yet' ),
		);
	}

	/**
	 * Each status shows its own label.
	 *
	 * @dataProvider status_labels
	 *
	 * @param string $status The status stored on the row.
	 * @param string $label  The label the screen shows.
	 */
	public function test_status_label( string $status, string $label ) {
		$this->assertSame( $label, LinkCells::status_label( $status ) );
	}
}
