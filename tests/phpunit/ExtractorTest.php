<?php
/**
 * Covers Extractor: the links and images in one post's HTML (SPEC §6 F1).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Tests;

use Performant\BrokenLinkChecker\Extractor;
use WP_UnitTestCase;

/**
 * Covers Extractor::from_html(), kind() and hash().
 */
class ExtractorTest extends WP_UnitTestCase {

	private const BASE = 'https://example.org/blog/post/';

	public function test_block_markup_gives_links_and_images_in_document_order() {
		$html = '<!-- wp:paragraph --><p>See <a href="https://example.com/one">the first</a>.</p><!-- /wp:paragraph -->'
			. '<!-- wp:image --><figure class="wp-block-image"><img src="https://example.com/pic.png" alt="A picture"/></figure><!-- /wp:image -->'
			. '<!-- wp:buttons --><div class="wp-block-buttons"><div class="wp-block-button"><a class="wp-block-button__link" href="https://example.com/two">Go</a></div></div><!-- /wp:buttons -->'
			. '<!-- wp:gallery --><figure class="wp-block-gallery"><figure class="wp-block-image"><img src="https://example.com/g1.jpg" alt=""/></figure></figure><!-- /wp:gallery -->';

		$this->assertSame(
			array(
				$this->row( 'https://example.com/one', 'the first', 'a' ),
				$this->row( 'https://example.com/pic.png', 'A picture', 'img' ),
				$this->row( 'https://example.com/two', 'Go', 'a' ),
				$this->row( 'https://example.com/g1.jpg', '', 'img' ),
			),
			Extractor::from_html( $html, self::BASE )
		);
	}

	public function test_media_tags_give_entries_with_the_decided_tag() {
		$html = '<iframe src="https://example.com/f" title=" Frame  one "></iframe>'
			. '<video src="https://example.com/v.mp4"></video>'
			. '<audio src="//example.com/a.mp3"></audio>'
			. '<video><source src="/s1.mp4"></video>'
			. '<audio><source src="s2.mp3"></audio>'
			. '<source src="https://example.com/s3.mp4">'
			. '<iframe src="data:text/html,x"></iframe><video src="javascript:x"></video>';

		$this->assertSame(
			array(
				$this->row( 'https://example.com/f', 'Frame one', 'iframe' ),
				$this->row( 'https://example.com/v.mp4', '', 'video' ),
				$this->row( 'https://example.com/a.mp3', '', 'audio' ),
				$this->row( 'https://example.org/s1.mp4', '', 'video' ),
				$this->row( 'https://example.org/blog/post/s2.mp3', '', 'audio' ),
				$this->row( 'https://example.com/s3.mp4', '', 'source' ),
			),
			Extractor::from_html( $html, self::BASE )
		);
	}

	public function test_embed_blocks_are_read_at_any_depth() {
		$html = '<!-- wp:embed {"url":"https://youtu.be/abc","providerNameSlug":"youtube"} --><figure></figure><!-- /wp:embed -->'
			. '<!-- wp:group --><div class="wp-block-group"><!-- wp:embed {"url":"https://vimeo.com/1"} --><figure></figure><!-- /wp:embed --></div><!-- /wp:group -->'
			. '<!-- wp:embed --><figure></figure><!-- /wp:embed -->';

		$this->assertSame(
			array(
				$this->row( 'https://youtu.be/abc', 'youtube', 'embed_block' ),
				$this->row( 'https://vimeo.com/1', '', 'embed_block' ),
			),
			Extractor::from_blocks( $html, self::BASE )
		);
	}

	public function test_classic_html_is_read_the_same_way() {
		$html = '<p><a href="https://example.com/c">Classic</a> and <img src="https://example.com/c.gif"></p>';

		$this->assertSame(
			array(
				$this->row( 'https://example.com/c', 'Classic', 'a' ),
				$this->row( 'https://example.com/c.gif', '', 'img' ),
			),
			Extractor::from_html( $html, self::BASE )
		);
	}

	public function test_img_text_is_the_alt_or_empty() {
		$found = Extractor::from_html( '<img src="https://example.com/a.png" alt="  Spaced   out  "><img src="https://example.com/b.png">', self::BASE );

		$this->assertSame( 'Spaced out', $found[0]['text'] );
		$this->assertSame( '', $found[1]['text'] );
	}

	public function test_relative_root_relative_and_protocol_relative_urls_are_made_absolute() {
		$html  = '<a href="sibling">a</a><a href="../up">b</a><a href="/root?x=1">c</a><a href="//cdn.example.net/lib.js">d</a>';
		$found = Extractor::from_html( $html, self::BASE );

		$this->assertSame(
			array(
				'https://example.org/blog/post/sibling',
				'https://example.org/blog/up',
				'https://example.org/root?x=1',
				'https://cdn.example.net/lib.js',
			),
			array_column( $found, 'url' )
		);
	}

	public function test_protocol_relative_url_takes_the_base_scheme() {
		$found = Extractor::from_html( '<a href="//cdn.example.net/x">x</a>', 'http://example.org/' );

		$this->assertSame( 'http://cdn.example.net/x', $found[0]['url'] );
	}

	public function test_fragment_is_dropped_and_fragment_only_links_are_skipped() {
		$found = Extractor::from_html( '<a href="https://Example.COM/Page#section">p</a><a href="#top">top</a>', self::BASE );

		$this->assertSame( array( 'https://example.com/Page' ), array_column( $found, 'url' ) );
	}

	public function test_scheme_and_host_are_lower_cased() {
		$found = Extractor::from_html( '<a href="HTTPS://EXAMPLE.com/Path">x</a>', self::BASE );

		$this->assertSame( 'https://example.com/Path', $found[0]['url'] );
	}

	public function test_schemes_other_than_http_and_https_are_skipped() {
		$html = '<a href="mailto:me@example.com">mail</a>'
			. '<a href="tel:+100">tel</a>'
			. '<a href="javascript:void(0)">js</a>'
			. '<a href="data:text/plain,hi">data</a>'
			. '<a href="ftp://example.com/file">ftp</a>'
			. '<img src="data:image/gif;base64,R0lGOD">'
			. '<a href="https://example.com/kept">kept</a>';

		$this->assertSame( array( 'https://example.com/kept' ), array_column( Extractor::from_html( $html, self::BASE ), 'url' ) );
	}

	/**
	 * One expected result row.
	 *
	 * @param string $url  Normalised URL.
	 * @param string $text Link text or alt.
	 * @param string $tag  'a' or 'img'.
	 * @return array{url: string, text: string, tag: string}
	 */
	private function row( string $url, string $text, string $tag ): array {
		return array(
			'url'  => $url,
			'text' => $text,
			'tag'  => $tag,
		);
	}

	public function test_empty_href_is_skipped() {
		$this->assertSame( array(), Extractor::from_html( '<a href="">nothing</a><a href="   ">blank</a>', self::BASE ) );
	}

	public function test_nested_markup_inside_a_link_is_stripped_from_its_text() {
		$found = Extractor::from_html( "<a href=\"/x\"><strong>Bold</strong>   <em>and\n  italic</em></a>", self::BASE );

		$this->assertSame( 'Bold and italic', $found[0]['text'] );
	}

	public function test_link_text_is_cut_to_200_characters() {
		$long  = str_repeat( 'é', 250 );
		$found = Extractor::from_html( '<a href="/x">' . $long . '</a>', self::BASE );

		$this->assertSame( 200, mb_strlen( $found[0]['text'] ) );
	}

	public function test_each_occurrence_is_listed_once_per_place() {
		$found = Extractor::from_html( '<a href="/same">one</a><a href="/same">two</a>', self::BASE );

		$this->assertSame( array( 'one', 'two' ), array_column( $found, 'text' ) );
	}

	public function test_empty_html_gives_an_empty_list() {
		$this->assertSame( array(), Extractor::from_html( '', self::BASE ) );
	}

	public function test_malformed_html_does_not_raise_notices() {
		$html = '<<<>>> <a href="/ok">unclosed <img src= alt="x <p><a href=">';

		$found = Extractor::from_html( $html, self::BASE );

		$this->assertIsArray( $found );
		$this->assertContains( 'https://example.org/ok', array_column( $found, 'url' ) );
	}

	public function test_kind_is_internal_for_the_home_host_and_its_www_variant() {
		$this->assertSame( 'internal', Extractor::kind( home_url( '/some-page/' ) ) );
		$this->assertSame( 'internal', Extractor::kind( 'https://www.example.org/x' ) );
	}

	public function test_kind_is_external_for_a_subdomain_or_another_host() {
		$this->assertSame( 'external', Extractor::kind( 'https://blog.example.org/x' ) );
		$this->assertSame( 'external', Extractor::kind( 'https://example.com/x' ) );
	}

	public function test_perflinks_link_kind_filter_can_change_the_kind() {
		add_filter(
			'perflinks_link_kind',
			static function ( $kind, $url ) {
				return false !== strpos( $url, 'example.org' ) ? 'external' : $kind;
			},
			10,
			2
		);

		$this->assertSame( 'external', Extractor::kind( home_url( '/lab/200' ) ) );
		$this->assertSame( 'external', Extractor::kind( 'https://example.com/x' ) );
	}

	public function test_hash_is_the_sha1_of_the_normalised_url() {
		$this->assertSame( sha1( 'https://example.com/a' ), Extractor::hash( 'https://example.com/a' ) );
		$this->assertSame( 40, strlen( Extractor::hash( 'https://example.com/a' ) ) );
	}
}
