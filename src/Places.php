<?php
/**
 * Re-reads a post's or a menu item's links when it is saved (SPEC §6 F1).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker;

/**
 * On save, replaces one object's places with what Extractor finds now. No HTTP and at most three
 * queries (SPEC §8); nothing is checked here. Links left with no place stay until the scan removes them.
 */
final class Places {

	/**
	 * Kinds of place we only read: the user changes them where they live (SPEC §12).
	 */
	public const READ_ONLY_TYPES = array( 'comment', 'postmeta', 'widget', 'template_part' );

	/**
	 * Whether Edit URL, Unlink and Update may change this place: a post's own content or media tag.
	 * An embed block's URL is shown read-only; so is every kind in READ_ONLY_TYPES.
	 *
	 * @param array<string, mixed> $place A place row; `object_type` and `field`.
	 */
	public static function is_editable( array $place ): bool {
		return 'post' === ( $place['object_type'] ?? '' ) && 'embed_block' !== ( $place['field'] ?? '' );
	}

	/**
	 * A read-only place in words, with where to change it, for notices and the confirmation pages.
	 *
	 * @param array<string, mixed> $place A row of Links::places_for().
	 */
	public static function label( array $place ): string {
		$type  = (string) ( $place['object_type'] ?? '' );
		$title = (string) ( 'post' === $type ? ( $place['post_title'] ?? '' ) : ( $place['parent_title'] ?? '' ) );
		$title = '' !== $title ? $title : __( '(no title)', 'performant-broken-link-checker' );
		if ( 'post' === $type ) {
			/* translators: %s: a post's title. */
			return sprintf( __( '%s, embed block (edit it in the editor)', 'performant-broken-link-checker' ), $title );
		}
		if ( 'comment' === $type ) {
			/* translators: %s: the title of the post a comment is on. */
			$label = sprintf( __( 'Comment on %s', 'performant-broken-link-checker' ), $title );
		} elseif ( 'postmeta' === $type ) {
			/* translators: %s: the title of the post a custom field belongs to. */
			$label = sprintf( __( 'Custom field on %s', 'performant-broken-link-checker' ), $title );
		} else {
			$label = 'widget' === $type ? __( 'Widget', 'performant-broken-link-checker' ) : __( 'Template part', 'performant-broken-link-checker' );
		}
		/* translators: %s: where a link is, e.g. "Widget". */
		return sprintf( __( '%s (edit it there)', 'performant-broken-link-checker' ), $label );
	}

	/**
	 * Hook into saves and deletes.
	 */
	public static function register(): void {
		add_action( 'save_post', array( self::class, 'on_save_post' ), 10, 2 );
		add_action( 'deleted_post', array( self::class, 'on_deleted_post' ), 10, 2 );
		add_action( 'wp_update_nav_menu_item', array( self::class, 'on_menu_item_saved' ), 10, 2 );
	}

	/**
	 * The post types whose content is read: every public type except attachments, after the filter.
	 *
	 * @return string[]
	 */
	public static function post_types(): array {
		$types = array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );

		/**
		 * The post types whose links are found and checked.
		 *
		 * @param string[] $types Default: public post types except `attachment`.
		 */
		return array_map( 'strval', (array) apply_filters( 'perflinks_post_types', $types ) );
	}

	/**
	 * A published post's places become what its content has now; any other status has none.
	 *
	 * @param int           $post_id The post's id.
	 * @param \WP_Post|null $post    The post.
	 */
	public static function on_save_post( $post_id, $post ): void {
		if ( ! $post instanceof \WP_Post || wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
			return;
		}
		if ( ! in_array( $post->post_type, self::post_types(), true ) ) {
			return;
		}
		$places = array();
		if ( Settings::excluded_categories() && ExcludedCategories::is_excluded( (int) $post_id ) ) {
			( new Links() )->replace_object( 'post', (int) $post_id, array() );
			return;
		}
		if ( 'publish' === $post->post_status ) {
			$base    = (string) get_permalink( $post );
			$content = (string) $post->post_content;
			foreach ( Extractor::from_html( $content, $base ) as $found ) {
				$places[] = array(
					'url'       => $found['url'],
					'field'     => in_array( $found['tag'], array( 'a', 'img' ), true ) ? 'post_content' : 'media:' . $found['tag'],
					'link_text' => $found['text'],
				);
			}
			foreach ( Extractor::from_blocks( $content, $base ) as $found ) {
				$places[] = array(
					'url'       => $found['url'],
					'field'     => 'embed_block',
					'link_text' => $found['text'],
				);
			}
		}
		( new Links() )->replace_object( 'post', (int) $post_id, $places );
	}

	/**
	 * A deleted post or menu item loses its places.
	 *
	 * @param int           $post_id The post's id.
	 * @param \WP_Post|null $post    The post.
	 */
	public static function on_deleted_post( $post_id, $post ): void {
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		if ( 'nav_menu_item' === $post->post_type ) {
			( new Links() )->replace_object( 'menu_item', (int) $post_id, array() );
		} elseif ( in_array( $post->post_type, self::post_types(), true ) ) {
			( new Links() )->replace_object( 'post', (int) $post_id, array() );
		}
	}

	/**
	 * A custom menu link is one place; other menu items (pages, terms) are not links we store.
	 *
	 * @param int $menu_id The menu's id.
	 * @param int $item_id The menu item's id.
	 */
	public static function on_menu_item_saved( $menu_id, $item_id ): void {
		$item = get_post( (int) $item_id );
		if ( ! $item instanceof \WP_Post || 'custom' !== get_post_meta( $item->ID, '_menu_item_type', true ) ) {
			return;
		}
		$places = array();
		if ( 'publish' === $item->post_status ) {
			// Through Extractor, so a menu URL is normalised and filtered exactly like one in content.
			$html = sprintf( '<a href="%s">%s</a>', esc_attr( (string) get_post_meta( $item->ID, '_menu_item_url', true ) ), esc_html( $item->post_title ) );
			foreach ( Extractor::from_html( $html, home_url( '/' ) ) as $found ) {
				$places[] = array(
					'url'       => $found['url'],
					'field'     => 'menu_url',
					'link_text' => $found['text'],
				);
			}
		}
		( new Links() )->replace_object( 'menu_item', $item->ID, $places );
	}
}
