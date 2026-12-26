<?php
/**
 * Edits a link in every post that has it: a new URL, unlink, or its final URL (SPEC §6 F5).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker;

/**
 * Changes posts only when asked about one link, and only with a revision to undo it (Must never 3).
 * Reads and writes `post_content` with the HTML tag processor, so block comment delimiters and every
 * other byte of the content stay as they were. Menu items are never edited: they keep no revision.
 * The new URL is not checked here (Must never 7): its row waits for the next scan or a Recheck.
 */
final class Editor {

	/**
	 * Set the link's URL to a new one in every post that has it.
	 *
	 * @param int    $link_id The link's id.
	 * @param string $new_url An http(s) URL or a root-relative path.
	 * @return array{changed: int[], skipped: array<int, string>, read_only: string[]} Post ids changed; post id => why it was not; the read-only places left as they are.
	 * @throws \InvalidArgumentException When the link is unknown or the new URL is not a web address.
	 */
	public static function replace_url( int $link_id, string $new_url ): array {
		$link    = self::link( $link_id );
		$new_url = self::clean_url( $new_url );
		return self::edit_posts(
			$link,
			fn( string $html, string $base ) => self::set_url( $html, $base, (string) $link['url'], $new_url )
		);
	}

	/**
	 * Remove the link's `<a>` tags in every post that has it, keeping their text and inner markup; a matching
	 * iframe, video or audio element goes whole, and a matching source tag alone.
	 *
	 * @param int $link_id The link's id.
	 * @return array{changed: int[], skipped: array<int, string>, read_only: string[]} Post ids changed; post id => why it was not; the read-only places left as they are.
	 * @throws \InvalidArgumentException When the link is unknown.
	 */
	public static function unlink( int $link_id ): array {
		$link = self::link( $link_id );
		return self::edit_posts(
			$link,
			fn( string $html, string $base ) => self::remove_anchors( $html, $base, (string) $link['url'] )
		);
	}

	/**
	 * Replace a permanently redirected link with the URL it redirects to.
	 *
	 * @param int $link_id The link's id.
	 * @return array{changed: int[], skipped: array<int, string>, read_only: string[]} Post ids changed; post id => why it was not; the read-only places left as they are.
	 * @throws \InvalidArgumentException When the link is unknown or has no permanent redirect.
	 */
	public static function update_to_final( int $link_id ): array {
		$link = self::link( $link_id );
		if ( 'redirected' !== ( $link['status'] ?? '' ) || '' === (string) ( $link['final_url'] ?? '' ) ) {
			throw new \InvalidArgumentException( esc_html__( 'This link has no permanent redirect to follow.', 'performant-broken-link-checker' ) );
		}
		return self::replace_url( $link_id, (string) $link['final_url'] );
	}

	/**
	 * Rewrite and save each post that has the link, then drop links left with no place.
	 *
	 * @param array<string, mixed>                         $link    The link's row.
	 * @param callable(string, string): (string|\WP_Error) $rewrite Content and permalink => new content, or why not.
	 * @return array{changed: int[], skipped: array<int, string>, read_only: string[]}
	 */
	private static function edit_posts( array $link, callable $rewrite ): array {
		$links  = new Links();
		$places = $links->places_for( array( (int) $link['id'] ) )[ (int) $link['id'] ] ?? array();
		$result = array(
			'changed'   => array(),
			'skipped'   => array(),
			'read_only' => self::read_only( $places ),
		);
		foreach ( self::post_ids( $places ) as $post_id ) {
			$outcome = self::edit_post( $post_id, $rewrite );
			if ( true === $outcome ) {
				$result['changed'][] = $post_id;
			} else {
				$result['skipped'][ $post_id ] = $outcome->get_error_message();
			}
		}
		if ( $result['changed'] ) {
			$links->delete_orphans();
		}
		return $result;
	}

	/**
	 * Rewrite and save one post, unless it may not be changed.
	 *
	 * @param int                                          $post_id The post's id.
	 * @param callable(string, string): (string|\WP_Error) $rewrite See edit_posts().
	 * @return true|\WP_Error
	 */
	private static function edit_post( int $post_id, callable $rewrite ) {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return new \WP_Error( 'perflinks_gone', self::gone() );
		}
		$refusal = self::refusal( $post );
		if ( null !== $refusal ) {
			return $refusal;
		}
		$content = $rewrite( (string) $post->post_content, (string) get_permalink( $post ) );
		return is_string( $content ) ? self::save( $post, $content ) : $content;
	}

	/**
	 * The labels of the places we only read (comment, field, widget, template part, embed block), once each.
	 * Menu items are not listed: the Edit URL page points to Appearance → Menus for them.
	 *
	 * @param array<int, array<string, mixed>> $places From Links::places_for().
	 * @return string[]
	 */
	private static function read_only( array $places ): array {
		$labels = array();
		foreach ( $places as $place ) {
			if ( 'menu_item' !== $place['object_type'] && ! Places::is_editable( $place ) ) {
				$labels[] = Places::label( $place );
			}
		}
		return array_values( array_unique( $labels ) );
	}

	/**
	 * The distinct post ids among a link's places we edit; menu items and embed blocks are left out.
	 *
	 * @param array<int, array<string, mixed>> $places From Links::places_for().
	 * @return int[]
	 */
	private static function post_ids( array $places ): array {
		$ids = array();
		foreach ( $places as $place ) {
			if ( Places::is_editable( $place ) ) {
				$ids[ (int) $place['object_id'] ] = (int) $place['object_id'];
			}
		}
		return array_values( $ids );
	}

	/**
	 * Why this post must not be changed, or null when it may.
	 *
	 * @param \WP_Post $post The post.
	 */
	private static function refusal( \WP_Post $post ): ?\WP_Error {
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return new \WP_Error( 'perflinks_cannot_edit', __( "You can't edit this post.", 'performant-broken-link-checker' ) );
		}
		if ( ! wp_revisions_enabled( $post ) ) {
			return new \WP_Error( 'perflinks_no_revisions', __( 'This post keeps no revisions, so it was not changed.', 'performant-broken-link-checker' ) );
		}
		return null;
	}

	/**
	 * Store the current content as a revision when the latest one differs, then save the new content
	 * as an editor's own save would (content filters for the current user, the save hooks, a revision).
	 *
	 * @param \WP_Post $post    The post.
	 * @param string   $content The new content.
	 * @return true|\WP_Error
	 */
	private static function save( \WP_Post $post, string $content ) {
		$latest = wp_get_post_revisions( $post->ID, array( 'posts_per_page' => 1 ) );
		$latest = reset( $latest );
		if ( ! $latest instanceof \WP_Post || $latest->post_content !== $post->post_content ) {
			wp_save_post_revision( $post->ID );
		}
		$updated = wp_update_post(
			wp_slash(
				array(
					'ID'           => $post->ID,
					'post_content' => $content,
				)
			),
			true
		);
		return is_wp_error( $updated ) ? $updated : true;
	}

	/**
	 * Set every matching `a href`, `img src` and iframe, video, audio or source `src` to the new URL.
	 *
	 * @param string $html    The content.
	 * @param string $base    The post's permalink.
	 * @param string $url     The stored URL.
	 * @param string $new_url The new URL.
	 * @return string|\WP_Error
	 */
	private static function set_url( string $html, string $base, string $url, string $new_url ) {
		$processor = new \WP_HTML_Tag_Processor( $html );
		$matched   = false;
		while ( $processor->next_tag() ) {
			$attribute = array(
				'A'      => 'href',
				'IMG'    => 'src',
				'IFRAME' => 'src',
				'VIDEO'  => 'src',
				'AUDIO'  => 'src',
				'SOURCE' => 'src',
			)[ $processor->get_tag() ] ?? null;
			if ( null !== $attribute && self::matches( $processor->get_attribute( $attribute ), $base, $url ) ) {
				$processor->set_attribute( $attribute, $new_url );
				$matched = true;
			}
		}
		return $matched ? $processor->get_updated_html() : new \WP_Error( 'perflinks_gone', self::gone() );
	}

	/**
	 * Remove each matching `<a>` opening tag and the next `</a>` after it (anchors cannot nest), keeping
	 * what is between. A matching iframe, video or audio goes whole and a matching source tag alone: there
	 * is no text to keep. Images are left alone. A post the processor can't read to its end (an iframe
	 * with no closer) or with a matching video or audio that has no closer is not changed at all, so a
	 * malformed tag never removes the rest of the post.
	 *
	 * @param string $html The content.
	 * @param string $base The post's permalink.
	 * @param string $url  The stored URL.
	 * @return string|\WP_Error
	 */
	private static function remove_anchors( string $html, string $base, string $url ) {
		$processor = new \WP_HTML_Tag_Processor( $html );
		$spans     = array();
		$open      = false;
		$images    = false;
		while ( $processor->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			$tag = $processor->get_tag();
			if ( 'A' === $tag ) {
				$closer = $processor->is_tag_closer();
				$hit    = $closer ? $open : self::matches( $processor->get_attribute( 'href' ), $base, $url );
				if ( $hit ) {
					$spans[] = self::span( $processor );
				}
				$open = ! $closer && $hit;
			} elseif ( 'IMG' === $tag ) {
				$images = $images || self::matches( $processor->get_attribute( 'src' ), $base, $url );
			} elseif ( self::is_matching_media( $processor, $base, $url ) ) {
				$span = self::media_span( $processor );
				if ( null === $span ) {
					return self::unclosed();
				}
				$spans[] = $span;
			}
		}
		if ( $processor->paused_at_incomplete_token() ) {
			return self::unclosed();
		}
		if ( ! $spans ) {
			$reason = $images ? __( "Images can't be unlinked; edit the URL instead.", 'performant-broken-link-checker' ) : self::gone();
			return new \WP_Error( 'perflinks_not_unlinked', $reason );
		}
		return self::cut( $html, $spans );
	}

	/**
	 * Whether the current tag is an iframe, video, audio or source opener with the stored URL as its `src`.
	 *
	 * @param \WP_HTML_Tag_Processor $processor At a tag.
	 * @param string                 $base      The post's permalink.
	 * @param string                 $url       The stored URL.
	 */
	private static function is_matching_media( \WP_HTML_Tag_Processor $processor, string $base, string $url ): bool {
		return ! $processor->is_tag_closer()
			&& in_array( $processor->get_tag(), array( 'IFRAME', 'VIDEO', 'AUDIO', 'SOURCE' ), true )
			&& self::matches( $processor->get_attribute( 'src' ), $base, $url );
	}

	/**
	 * The bytes a matching media tag takes. A source tag stands alone. An iframe is already one token from
	 * its opener to its closer: the processor reads its content as raw text and finds the closer as HTML
	 * does, in any case and with space before `>` (WP_HTML_Tag_Processor::skip_rawtext()). A video or
	 * audio runs to its own closer, counted by depth past any nested element of the same name.
	 *
	 * @param \WP_HTML_Tag_Processor $processor At the matching opener; moved past its closer.
	 * @return array{0: int, 1: int}|null Offset and length, or null when a video or audio has no closer.
	 */
	private static function media_span( \WP_HTML_Tag_Processor $processor ): ?array {
		$start = self::span( $processor );
		if ( in_array( $processor->get_tag(), array( 'IFRAME', 'SOURCE' ), true ) ) {
			return $start;
		}
		$tag   = 'VIDEO' === $processor->get_tag() ? 'VIDEO' : 'AUDIO';
		$depth = 1;
		while ( $processor->next_tag(
			array(
				'tag_name'    => $tag,
				'tag_closers' => 'visit',
			)
		) ) {
			$depth += $processor->is_tag_closer() ? -1 : 1;
			if ( 0 === $depth ) {
				$end = self::span( $processor );
				return array( $start[0], $end[0] + $end[1] - $start[0] );
			}
		}
		return null;
	}

	/**
	 * The current token's byte offset and length. The processor keeps them in its bookmarks, which only
	 * code in its class scope can read, so a closure is bound to that scope to read one.
	 *
	 * @param \WP_HTML_Tag_Processor $processor At a tag.
	 * @return array{0: int, 1: int}
	 */
	private static function span( \WP_HTML_Tag_Processor $processor ): array {
		$processor->set_bookmark( 'perflinks' );
		$read = \Closure::bind( static fn( \WP_HTML_Tag_Processor $from ) => $from->bookmarks['perflinks'], null, \WP_HTML_Tag_Processor::class );
		$span = $read( $processor );
		$processor->release_bookmark( 'perflinks' );
		return array( $span->start, $span->length );
	}

	/**
	 * The content with each span removed.
	 *
	 * @param string                      $html  The content.
	 * @param array<int, array{int, int}> $spans Offsets and lengths, in document order.
	 */
	private static function cut( string $html, array $spans ): string {
		// From the end, so earlier offsets stay right.
		foreach ( array_reverse( $spans ) as [ $start, $length ] ) {
			$html = substr_replace( $html, '', $start, $length );
		}
		return $html;
	}

	/**
	 * Whether an attribute's value is the stored URL, normalised as Places stored it.
	 *
	 * @param string|true|null $value The attribute value.
	 * @param string           $base  The post's permalink.
	 * @param string           $url   The stored URL.
	 */
	private static function matches( $value, string $base, string $url ): bool {
		return Extractor::url_from_attribute( $value, $base ) === $url;
	}

	/**
	 * The link's row.
	 *
	 * @param int $link_id The link's id.
	 * @return array<string, mixed>
	 * @throws \InvalidArgumentException When there is no such link.
	 */
	private static function link( int $link_id ): array {
		$link = ( new Links() )->get( $link_id );
		if ( ! $link ) {
			throw new \InvalidArgumentException( esc_html__( 'Link not found.', 'performant-broken-link-checker' ) );
		}
		return $link;
	}

	/**
	 * A new URL, trimmed and cleaned: http(s) with a host, or a root-relative path.
	 *
	 * @param string $url As typed.
	 * @throws \InvalidArgumentException When it is neither.
	 */
	private static function clean_url( string $url ): string {
		$url    = esc_url_raw( trim( $url ) );
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		$valid  = in_array( $scheme, array( 'http', 'https' ), true )
			? '' !== (string) wp_parse_url( $url, PHP_URL_HOST )
			: str_starts_with( $url, '/' ) && ! str_starts_with( $url, '//' );
		if ( ! $valid ) {
			throw new \InvalidArgumentException( esc_html__( 'Enter a web address starting with http:// or https://.', 'performant-broken-link-checker' ) );
		}
		return $url;
	}

	/**
	 * Why a post with an unclosed tag was not unlinked.
	 */
	private static function unclosed(): \WP_Error {
		return new \WP_Error( 'perflinks_unclosed', __( 'A tag in this post has no closing tag, so it was not changed.', 'performant-broken-link-checker' ) );
	}

	/**
	 * The reason for a post whose content no longer has the link.
	 */
	private static function gone(): string {
		return __( 'The link is no longer in this post.', 'performant-broken-link-checker' );
	}
}
