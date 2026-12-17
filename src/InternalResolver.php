<?php
/**
 * Decides whether an internal URL's target exists, in PHP (SPEC §6 F3, Must never 1 and 5).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker;

/**
 * Uses WordPress's own lookups (the home URL, the uploads folder, url_to_postid(), old slugs and
 * terms) so that checking a link to our own site never sends a request to it. Routes it can't look
 * up are "Could not verify", never a guess. The result has the same shape as Classifier::classify().
 */
final class InternalResolver {

	/** Query vars that name one post: when a URL maps to them and no post exists, the page is gone. */
	private const POST_VARS = array( 'p', 'page_id', 'attachment_id', 'name', 'pagename', 'attachment' );

	/**
	 * The query vars url_to_postid() asked WP_Query for, captured on pre_get_posts.
	 *
	 * @var array<int|string, mixed>|null
	 */
	private static $vars = null;

	/**
	 * Looks up an internal URL's target.
	 *
	 * @param string $url An absolute URL on this site.
	 * @return array{outcome: string, code: int, reason: string, final_url: string|null, permanent: bool}
	 */
	public static function resolve( string $url ): array {
		$url = (string) strtok( $url, '#' );
		if ( self::same_url( $url, home_url( '/' ) ) ) {
			return self::ok();
		}
		$file = self::upload( $url );
		if ( null !== $file ) {
			return $file;
		}
		if ( self::is_file_route( $url ) ) {
			return self::unverified();
		}
		return self::post( $url ) ?? self::term( $url ) ?? self::unverified();
	}

	/**
	 * A URL under the uploads base URL: OK when the file is on disk.
	 *
	 * @param string $url The URL.
	 * @return array{outcome: string, code: int, reason: string, final_url: string|null, permanent: bool}|null Null when not in uploads.
	 */
	private static function upload( string $url ): ?array {
		$uploads = wp_get_upload_dir();
		$base    = self::strip_scheme( trailingslashit( $uploads['baseurl'] ) );
		$path    = self::strip_scheme( (string) strtok( $url, '?' ) );
		if ( 0 !== strncasecmp( $path, $base, strlen( $base ) ) ) {
			return null;
		}
		$relative = rawurldecode( substr( $path, strlen( $base ) ) );
		if ( str_contains( $relative, '..' ) || str_contains( $relative, "\0" ) ) {
			return self::unverified();
		}
		if ( '' !== $relative && is_file( trailingslashit( $uploads['basedir'] ) . $relative ) ) {
			return self::ok();
		}
		return self::gone( __( 'The file is not in your uploads folder.', 'performant-broken-link-checker' ) );
	}

	/**
	 * A path that is a file or folder of WordPress itself (wp-admin, wp-login.php): not a post.
	 *
	 * @param string $url The URL.
	 */
	private static function is_file_route( string $url ): bool {
		$path = self::relative_path( $url );
		if ( '' === $path || str_contains( $path, '..' ) ) {
			return false;
		}
		return str_starts_with( $path, 'wp-admin' ) || str_starts_with( $path, 'wp-content' ) || file_exists( ABSPATH . $path );
	}

	/**
	 * A post, page, attachment or custom post type, through url_to_postid() and, for plain
	 * permalinks, the post type's query var.
	 *
	 * @param string $url The URL.
	 * @return array{outcome: string, code: int, reason: string, final_url: string|null, permanent: bool}|null Null when the URL is not a post's.
	 */
	private static function post( string $url ): ?array {
		self::$vars = null;
		add_action( 'pre_get_posts', array( self::class, 'any_status' ) );
		$id = url_to_postid( $url );
		remove_action( 'pre_get_posts', array( self::class, 'any_status' ) );

		$vars = self::$vars ?? self::query_args( $url );
		if ( ! $id ) {
			$id = self::post_from_query_var( $vars );
		}
		if ( $id ) {
			return self::post_status( $id );
		}
		$slug = self::post_slug( $vars );
		return null === $slug ? null : self::missing_post( $slug );
	}

	/**
	 * On pre_get_posts inside url_to_postid(): find posts of every status, and remember the query.
	 *
	 * @param \WP_Query $query The query url_to_postid() runs.
	 */
	public static function any_status( \WP_Query $query ): void {
		self::$vars = $query->query;
		$query->set( 'post_status', array_values( get_post_stati() ) );
	}

	/**
	 * A plain-permalink custom post type link (?book=slug): url_to_postid() can't map it.
	 *
	 * @param array<int|string, mixed> $vars The query vars.
	 */
	private static function post_from_query_var( array $vars ): int {
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
			if ( ! empty( $type->query_var ) && isset( $vars[ $type->query_var ] ) && is_string( $vars[ $type->query_var ] ) ) {
				$post = get_page_by_path( $vars[ $type->query_var ], OBJECT, $type->name );
				return $post instanceof \WP_Post ? $post->ID : 0;
			}
		}
		return 0;
	}

	/**
	 * The outcome for a post that exists, by its status.
	 *
	 * @param int $id The post ID.
	 * @return array{outcome: string, code: int, reason: string, final_url: string|null, permanent: bool}
	 */
	private static function post_status( int $id ): array {
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post ) {
			return self::gone( __( 'The page does not exist.', 'performant-broken-link-checker' ) );
		}
		if ( 'publish' === $post->post_status || ( 'attachment' === $post->post_type && 'inherit' === $post->post_status ) ) {
			return self::ok();
		}
		if ( 'trash' === $post->post_status ) {
			return self::gone( __( 'The page is in the trash.', 'performant-broken-link-checker' ) );
		}
		return self::gone( __( 'The page is not published.', 'performant-broken-link-checker' ) );
	}

	/**
	 * The slug a post URL asks for, or null when the URL isn't shaped like one post's.
	 *
	 * @param array<int|string, mixed> $vars The query vars.
	 */
	private static function post_slug( array $vars ): ?string {
		$keys = self::POST_VARS;
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
			if ( ! empty( $type->query_var ) ) {
				$keys[] = $type->query_var;
			}
		}
		foreach ( $keys as $key ) {
			if ( isset( $vars[ $key ] ) && is_scalar( $vars[ $key ] ) && '' !== (string) $vars[ $key ] ) {
				return basename( (string) $vars[ $key ] );
			}
		}
		return null;
	}

	/**
	 * A post URL with no post: a trashed post (its slug was given "__trashed"), a renamed slug
	 * (WordPress redirects it with a 301), or gone.
	 *
	 * @param string $slug The slug the URL asks for.
	 * @return array{outcome: string, code: int, reason: string, final_url: string|null, permanent: bool}
	 */
	private static function missing_post( string $slug ): array {
		if ( self::post_by_meta( '_wp_desired_post_slug', $slug, 'trash' ) ) {
			return self::gone( __( 'The page is in the trash.', 'performant-broken-link-checker' ) );
		}
		$renamed = self::post_by_meta( '_wp_old_slug', $slug, 'publish' );
		if ( $renamed ) {
			return self::verdict( 'redirect', 301, __( 'The page has moved to a new address.', 'performant-broken-link-checker' ), (string) get_permalink( $renamed ) );
		}
		return self::gone( __( 'The page does not exist.', 'performant-broken-link-checker' ) );
	}

	/**
	 * One post ID with the given meta value and status, or 0.
	 *
	 * @param string $key    The meta key.
	 * @param string $value  The meta value.
	 * @param string $status The post status.
	 */
	private static function post_by_meta( string $key, string $value, string $status ): int {
		$ids = get_posts(
			array(
				'post_type'      => 'any',
				'post_status'    => $status,
				'meta_key'       => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One lookup per internal link, in the job runner only.
				'meta_value'     => $value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- As above.
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		return $ids ? (int) $ids[0] : 0;
	}

	/**
	 * A term archive of a public taxonomy: OK when the term exists, gone when its slug isn't a term.
	 *
	 * @param string $url The URL.
	 * @return array{outcome: string, code: int, reason: string, final_url: string|null, permanent: bool}|null Null when not a term archive.
	 */
	private static function term( string $url ): ?array {
		global $wp_rewrite;
		$args = self::query_args( $url );
		$path = (string) preg_replace( '#/page/\d+$#', '', self::relative_path( $url ) );
		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $taxonomy ) {
			$term = false;
			if ( 'category' === $taxonomy->name && isset( $args['cat'] ) ) {
				$term = get_term( (int) $args['cat'], 'category' );
			} elseif ( $taxonomy->query_var && isset( $args[ $taxonomy->query_var ] ) ) {
				$term = get_term_by( 'slug', (string) $args[ $taxonomy->query_var ], $taxonomy->name );
			} else {
				$base = trim( str_replace( '%' . $taxonomy->name . '%', '', (string) $wp_rewrite->get_extra_permastruct( $taxonomy->name ) ), '/' );
				if ( '' === $base || ! str_starts_with( $path, $base . '/' ) ) {
					continue;
				}
				$term = get_term_by( 'slug', basename( $path ), $taxonomy->name );
				$link = $term ? get_term_link( $term ) : '';
				$term = is_string( $link ) && self::same_url( $link, home_url( $path ) ) ? $term : false;
			}
			return $term instanceof \WP_Term ? self::ok() : self::gone( __( 'The category or tag does not exist.', 'performant-broken-link-checker' ) );
		}
		return null;
	}

	/**
	 * The URL's query arguments.
	 *
	 * @param string $url The URL.
	 * @return array<int|string, mixed>
	 */
	private static function query_args( string $url ): array {
		$args = array();
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $args );
		return $args;
	}

	/**
	 * The URL's path below the home URL, without slashes at either end.
	 *
	 * @param string $url The URL.
	 */
	private static function relative_path( string $url ): string {
		$home = trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
		$path = trim( rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) ), '/' );
		if ( '' !== $home && str_starts_with( $path . '/', $home . '/' ) ) {
			$path = trim( substr( $path, strlen( $home ) ), '/' );
		}
		return $path;
	}

	/**
	 * Whether two URLs are the same page, ignoring http or https and a trailing slash.
	 *
	 * @param string $a One URL.
	 * @param string $b The other.
	 */
	private static function same_url( string $a, string $b ): bool {
		return 0 === strcasecmp( untrailingslashit( self::strip_scheme( $a ) ), untrailingslashit( self::strip_scheme( $b ) ) );
	}

	/**
	 * The URL without http: or https:, so that either scheme matches.
	 *
	 * @param string $url The URL.
	 */
	private static function strip_scheme( string $url ): string {
		return (string) preg_replace( '#^https?:#i', '', $url );
	}

	/**
	 * The target exists.
	 *
	 * @return array{outcome: string, code: int, reason: string, final_url: string|null, permanent: bool}
	 */
	private static function ok(): array {
		return self::verdict( 'ok', 200, __( 'The link works.', 'performant-broken-link-checker' ) );
	}

	/**
	 * The target is gone.
	 *
	 * @param string $reason Why, in plain words.
	 * @return array{outcome: string, code: int, reason: string, final_url: string|null, permanent: bool}
	 */
	private static function gone( string $reason ): array {
		return self::verdict( 'not_found', 404, $reason );
	}

	/**
	 * A route the checker can't look up without a request.
	 *
	 * @return array{outcome: string, code: int, reason: string, final_url: string|null, permanent: bool}
	 */
	private static function unverified(): array {
		return self::verdict( 'unverified', 0, __( 'This address on your site is not a post, page, category or file the checker can look up.', 'performant-broken-link-checker' ) );
	}

	/**
	 * Builds the result; a redirect (WordPress's 301 for an old slug) is permanent.
	 *
	 * @param string      $outcome   ok, redirect, not_found or unverified.
	 * @param int         $code      200, 301 or 404 as a browser would see it, or 0 when unknown.
	 * @param string      $reason    One sentence in plain words.
	 * @param string|null $final_url Where a redirect leads.
	 * @return array{outcome: string, code: int, reason: string, final_url: string|null, permanent: bool}
	 */
	private static function verdict( string $outcome, int $code, string $reason, ?string $final_url = null ): array {
		return array(
			'outcome'   => $outcome,
			'code'      => $code,
			'reason'    => $reason,
			'final_url' => $final_url,
			'permanent' => 'redirect' === $outcome,
		);
	}
}
