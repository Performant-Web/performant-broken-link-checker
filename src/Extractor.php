<?php
/**
 * Finds the links and images in one HTML string (SPEC §6 F1).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker;

/**
 * Pure PHP: no database and no HTTP. Reads with the HTML API rather than regular expressions, so
 * block markup, classic HTML and broken HTML all come out the same way.
 */
final class Extractor {

	private const TEXT_LENGTH = 200;

	/**
	 * Every link and image in document order, one entry per occurrence.
	 *
	 * @param string $html     The post content (or any HTML fragment).
	 * @param string $base_url The post's permalink, for relative URLs.
	 * @return array<int, array{url: string, text: string, tag: string}>
	 */
	public static function from_html( string $html, string $base_url ): array {
		$processor = \WP_HTML_Processor::create_fragment( $html );
		if ( null === $processor ) {
			return array();
		}

		$found     = array();
		$link_url  = null;
		$link_text = '';
		$media     = '';
		while ( $processor->next_token() ) {
			$tag = strtolower( (string) $processor->get_tag() );
			if ( '#text' === $processor->get_token_type() ) {
				if ( null !== $link_url ) {
					$link_text .= $processor->get_modifiable_text();
				}
				continue;
			}
			if ( 'A' === strtoupper( $tag ) && $processor->is_tag_closer() ) {
				if ( null !== $link_url ) {
					$found[]   = self::entry( $link_url, $link_text, 'a' );
					$link_url  = null;
					$link_text = '';
				}
				continue;
			}
			if ( $processor->is_tag_closer() ) {
				if ( 'video' === $tag || 'audio' === $tag ) {
					$media = '';
				}
				continue;
			}
			if ( in_array( $tag, array( 'iframe', 'video', 'audio', 'source' ), true ) ) {
				if ( 'video' === $tag || 'audio' === $tag ) {
					$media = $tag;
				}
				$url = self::url_from_attribute( $processor->get_attribute( 'src' ), $base_url );
				if ( null !== $url ) {
					$title   = $processor->get_attribute( 'title' );
					$found[] = self::entry( $url, is_string( $title ) ? $title : '', 'source' === $tag && '' !== $media ? $media : $tag );
				}
			} elseif ( 'A' === strtoupper( $tag ) ) {
				$link_url  = self::url_from_attribute( $processor->get_attribute( 'href' ), $base_url );
				$link_text = '';
			} elseif ( 'IMG' === strtoupper( $tag ) ) {
				$url = self::url_from_attribute( $processor->get_attribute( 'src' ), $base_url );
				if ( null !== $url ) {
					$alt     = $processor->get_attribute( 'alt' );
					$found[] = self::entry( $url, is_string( $alt ) ? $alt : '', 'img' );
				}
			}
		}

		return $found;
	}

	/**
	 * The URL of every core/embed block, inner blocks included, in document order.
	 *
	 * @param string $content  The post content.
	 * @param string $base_url The post's permalink, for relative URLs.
	 * @return array<int, array{url: string, text: string, tag: string}>
	 */
	public static function from_blocks( string $content, string $base_url ): array {
		if ( ! str_contains( $content, '<!-- wp:embed' ) ) {
			return array();
		}
		return self::embeds_in( parse_blocks( $content ), $base_url );
	}

	/**
	 * Walk parsed blocks for embeds.
	 *
	 * @param array<int|string, array<string, mixed>> $blocks   Parsed blocks.
	 * @param string                                  $base_url The post's permalink.
	 * @return array<int, array{url: string, text: string, tag: string}>
	 */
	private static function embeds_in( array $blocks, string $base_url ): array {
		$found = array();
		foreach ( $blocks as $block ) {
			if ( 'core/embed' === ( $block['blockName'] ?? '' ) ) {
				$attrs = (array) ( $block['attrs'] ?? array() );
				$url   = self::url_from_attribute( $attrs['url'] ?? null, $base_url );
				if ( null !== $url ) {
					$slug    = $attrs['providerNameSlug'] ?? '';
					$found[] = self::entry( $url, is_string( $slug ) ? $slug : '', 'embed_block' );
				}
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$found = array_merge( $found, self::embeds_in( (array) $block['innerBlocks'], $base_url ) );
			}
		}
		return $found;
	}

	/**
	 * Whether a URL points at this site (the home host, with or without `www.`) or elsewhere.
	 * Filter `perflinks_link_kind` lets a site (the link lab, SPEC §9) change the answer.
	 *
	 * @param string $url A normalised URL.
	 * @return string 'internal' or 'external'.
	 */
	public static function kind( string $url ): string {
		$home_host = self::bare_host( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$url_host  = self::bare_host( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$kind      = ( '' !== $url_host && $url_host === $home_host ) ? 'internal' : 'external';

		return (string) apply_filters( 'perflinks_link_kind', $kind, $url );
	}

	/**
	 * The key `Links` stores for a URL.
	 *
	 * @param string $url A normalised URL.
	 * @return string 40 hex characters.
	 */
	public static function hash( string $url ): string {
		return sha1( $url );
	}

	/**
	 * Build one result row.
	 *
	 * @param string $url  Normalised URL.
	 * @param string $text Raw text or alt.
	 * @param string $tag  'a' or 'img'.
	 * @return array{url: string, text: string, tag: string}
	 */
	private static function entry( string $url, string $text, string $tag ): array {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		return array(
			'url'  => $url,
			'text' => mb_substr( $text, 0, self::TEXT_LENGTH ),
			'tag'  => $tag,
		);
	}

	/**
	 * The normalised URL for an href or src value, or null when it is not one we check. Editor matches
	 * content against stored URLs with this, so a link is found exactly as it was stored.
	 *
	 * @param string|true|null $value The attribute value.
	 * @param string           $base_url The post's permalink.
	 * @return string|null
	 */
	public static function url_from_attribute( $value, string $base_url ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}
		$value = trim( $value );
		if ( '' === $value || '#' === $value[0] ) {
			return null;
		}

		$parts = wp_parse_url( $value );
		if ( false === $parts ) {
			return null;
		}
		$base = wp_parse_url( $base_url );
		$base = is_array( $base ) ? $base : array();

		// A protocol-relative or relative link takes the post's scheme.
		$scheme = strtolower( $parts['scheme'] ?? $base['scheme'] ?? 'https' );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return null;
		}

		// A link with its own host brings its own port; otherwise the post's host and port apply.
		$authority = isset( $parts['host'] ) ? $parts : $base;
		$host      = strtolower( (string) ( $authority['host'] ?? '' ) );
		if ( '' === $host ) {
			return null;
		}

		$port  = isset( $authority['port'] ) ? ':' . $authority['port'] : '';
		$path  = self::path_for( $parts, $base, isset( $parts['host'] ) );
		$query = isset( $parts['query'] ) ? '?' . $parts['query'] : '';

		return $scheme . '://' . $host . $port . $path . $query;
	}

	/**
	 * The absolute path of a link, with dot segments removed. A link with its own host keeps its path as it is.
	 *
	 * @param array<string, mixed> $parts         parse_url() of the link.
	 * @param array<string, mixed> $base          parse_url() of the post's permalink.
	 * @param bool                 $has_authority Whether the link names its own host.
	 * @return string
	 */
	private static function path_for( array $parts, array $base, bool $has_authority ): string {
		$path = (string) ( $parts['path'] ?? '' );
		if ( '' === $path && $has_authority ) {
			return '/';
		}
		if ( str_starts_with( $path, '/' ) ) {
			return self::remove_dot_segments( $path );
		}

		$base_path = (string) ( $base['path'] ?? '/' );
		$directory = substr( $base_path, 0, (int) strrpos( $base_path, '/' ) + 1 );
		return self::remove_dot_segments( $directory . $path );
	}

	/**
	 * Resolve `.` and `..` in a path, as RFC 3986 section 5.2.4 does.
	 *
	 * @param string $path An absolute path.
	 * @return string
	 */
	private static function remove_dot_segments( string $path ): string {
		$out = array();
		foreach ( explode( '/', $path ) as $segment ) {
			if ( '..' === $segment ) {
				if ( count( $out ) > 1 ) {
					array_pop( $out );
				}
			} elseif ( '.' !== $segment ) {
				$out[] = $segment;
			}
		}
		$resolved = implode( '/', $out );
		return '' === $resolved ? '/' : $resolved;
	}

	/**
	 * The host without a leading `www.`, lower-cased.
	 *
	 * @param string $host A host name.
	 * @return string
	 */
	private static function bare_host( string $host ): string {
		return (string) preg_replace( '/^www\./', '', strtolower( $host ) );
	}
}
