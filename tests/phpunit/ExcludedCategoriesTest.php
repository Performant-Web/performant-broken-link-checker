<?php
/**
 * Covers ExcludedCategories (SPEC §6 F13).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Tests;

use Performant\BrokenLinkChecker\ExcludedCategories;
use Performant\BrokenLinkChecker\Settings;
use WP_UnitTestCase;

/**
 * Ticked categories, their children, and which posts they exclude.
 */
class ExcludedCategoriesTest extends WP_UnitTestCase {

	public function tear_down() {
		delete_option( Settings::OPTION );
		ExcludedCategories::reset();
		parent::tear_down();
	}

	private function post_in( array $cats ): int {
		return self::factory()->post->create( array( 'post_category' => $cats ) );
	}

	public function test_posts_in_a_ticked_category_or_its_descendants_are_excluded() {
		$parent = self::factory()->category->create();
		$child  = self::factory()->category->create( array( 'parent' => $parent ) );
		$grand  = self::factory()->category->create( array( 'parent' => $child ) );
		Settings::update( array( 'excluded_categories' => array( $parent ) ) );

		$this->assertSame( array( $parent ), ExcludedCategories::ids() );
		$this->assertEqualsCanonicalizing( array( $parent, $child, $grand ), ExcludedCategories::expanded() );
		$this->assertTrue( ExcludedCategories::is_excluded( $this->post_in( array( $parent ) ) ) );
		$this->assertTrue( ExcludedCategories::is_excluded( $this->post_in( array( $child ) ) ) );
		$this->assertTrue( ExcludedCategories::is_excluded( $this->post_in( array( $grand ) ) ) );
	}

	public function test_a_post_also_in_an_unticked_category_is_excluded_and_one_only_in_unticked_is_not() {
		$ticked   = self::factory()->category->create();
		$unticked = self::factory()->category->create();
		Settings::update( array( 'excluded_categories' => array( $ticked ) ) );

		$this->assertTrue( ExcludedCategories::is_excluded( $this->post_in( array( $ticked, $unticked ) ) ) );
		$this->assertFalse( ExcludedCategories::is_excluded( $this->post_in( array( $unticked ) ) ) );
	}

	public function test_a_page_is_never_excluded() {
		$ticked = self::factory()->category->create();
		Settings::update( array( 'excluded_categories' => array( $ticked ) ) );
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		wp_set_object_terms( $page, array( $ticked ), 'category' );

		$this->assertFalse( ExcludedCategories::is_excluded( $page ) );
	}
}
