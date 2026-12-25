<?php
/**
 * The Edit URL and Unlink pages, and the notice an action leaves for the next page load.
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Admin;

use Performant\BrokenLinkChecker\Links;
use Performant\BrokenLinkChecker\Places;

/**
 * What the user sees before and after an action of LinkActions (SPEC §6 F5): the posts a change will
 * touch, the form that confirms it, and the count with each skipped post and its reason.
 */
final class LinkActionPages {

	/**
	 * The notice's transient, per user.
	 */
	private const NOTICE = 'perflinks_action_notice_';

	/**
	 * Draw the Edit URL or Unlink page when one is asked for.
	 *
	 * @return bool Whether a page was drawn (the list is not drawn then).
	 */
	public static function render(): bool {
		$action = LinkActions::action();
		if ( ! in_array( $action, array( 'edit', 'unlink' ), true ) ) {
			return false;
		}
		$links = new Links();
		$rows  = array_filter( array_map( array( $links, 'get' ), LinkActions::ids() ) );
		if ( ! $rows ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Link not found.', 'performant-broken-link-checker' ) . '</p></div>';
			return true;
		}
		$places = $links->places_for( array_map( 'intval', array_column( $rows, 'id' ) ) );
		printf( '<form method="post" action="%s" class="perflinks-link-action">', esc_url( LinksScreen::url() ) );
		printf( '<input type="hidden" name="action" value="%s"><input type="hidden" name="perflinks_confirm" value="1">', esc_attr( $action ) );
		LinkActions::hidden_fields();
		if ( 'edit' === $action ) {
			self::edit_fields( reset( $rows ) );
		} else {
			echo '<h2>' . esc_html__( 'Unlink', 'performant-broken-link-checker' ) . '</h2><p>' . esc_html__( 'The link text stays; only the link is removed.', 'performant-broken-link-checker' ) . '</p><ul>';
			foreach ( $rows as $row ) {
				echo '<li><code>' . esc_html( (string) $row['url'] ) . '</code></li>';
			}
			echo '</ul>';
		}
		self::places( $places );
		submit_button( 'edit' === $action ? __( 'Save', 'performant-broken-link-checker' ) : __( 'Unlink', 'performant-broken-link-checker' ), 'primary', 'submit', false );
		printf( ' <a class="button" href="%s">%s</a></form>', esc_url( add_query_arg( LinkActions::kept(), LinksScreen::url() ) ), esc_html__( 'Cancel', 'performant-broken-link-checker' ) );
		return true;
	}

	/**
	 * Keep a notice for this user's next page load.
	 *
	 * @param array{message: string, skipped: array<int, string>, error: bool, read_only?: string[]} $notice The notice.
	 */
	public static function store_notice( array $notice ): void {
		set_transient( self::NOTICE . get_current_user_id(), $notice, 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * Show and forget the notice kept for this user, if any.
	 */
	public static function render_notice(): void {
		$key    = self::NOTICE . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! is_array( $notice ) ) {
			return;
		}
		delete_transient( $key );
		printf( '<div class="notice notice-%s is-dismissible perflinks-action-notice"><p>%s</p>', empty( $notice['error'] ) ? 'success' : 'error', esc_html( (string) $notice['message'] ) );
		if ( ! empty( $notice['skipped'] ) && is_array( $notice['skipped'] ) ) {
			echo '<p>' . esc_html__( 'Not changed:', 'performant-broken-link-checker' ) . '</p><ul>';
			foreach ( $notice['skipped'] as $post_id => $reason ) {
				printf( '<li>%s: %s</li>', esc_html( self::title( (int) $post_id ) ), esc_html( (string) $reason ) );
			}
			echo '</ul>';
		}
		foreach ( (array) ( $notice['read_only'] ?? array() ) as $label ) {
			/* translators: %s: a place we do not edit, with where to edit it, e.g. "Widget (edit it there)". */
			echo '<p>' . esc_html( sprintf( __( 'Not changed: %s', 'performant-broken-link-checker' ), (string) $label ) ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * The Edit URL fields: the current URL and the new one, prefilled, or as typed after an error.
	 *
	 * @param array<string, mixed> $row The link's row.
	 */
	private static function edit_fields( array $row ): void {
		$typed = isset( $_POST['new_url'] ) ? wp_unslash( (string) $_POST['new_url'] ) : (string) $row['url']; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Shown back escaped; LinkActions checked the nonce.
		echo '<h2>' . esc_html__( 'Edit URL', 'performant-broken-link-checker' ) . '</h2>';
		if ( '' !== LinkActions::$error ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( LinkActions::$error ) . '</p></div>';
		}
		echo '<p>' . esc_html__( 'Current URL:', 'performant-broken-link-checker' ) . ' <code>' . esc_html( (string) $row['url'] ) . '</code></p>';
		echo '<p><label for="perflinks-new-url">' . esc_html__( 'New URL', 'performant-broken-link-checker' ) . '</label><br>';
		printf( '<input type="text" name="new_url" id="perflinks-new-url" class="large-text" value="%s" required></p>', esc_attr( $typed ) );
	}

	/**
	 * The posts the change will touch; menus are edited in Appearance → Menus.
	 *
	 * @param array<int, array<int, array<string, mixed>>> $places Link id => its places.
	 */
	private static function places( array $places ): void {
		$titles    = array();
		$read_only = array();
		$media     = false;
		$menus     = false;
		foreach ( $places as $link_places ) {
			foreach ( $link_places as $place ) {
				if ( 'menu_item' === $place['object_type'] ) {
					$menus = true;
					continue;
				}
				if ( ! Places::is_editable( $place ) ) {
					$read_only[ Places::label( $place ) ] = true;
					continue;
				}
				$media                               = $media || str_starts_with( (string) $place['field'], 'media:' );
				$titles[ (int) $place['object_id'] ] = '' !== (string) $place['post_title'] ? (string) $place['post_title'] : __( '(no title)', 'performant-broken-link-checker' );
			}
		}
		echo '<p>' . esc_html__( 'Posts that will change (each keeps a revision):', 'performant-broken-link-checker' ) . '</p><ul class="perflinks-posts">';
		foreach ( $titles as $title ) {
			echo '<li>' . esc_html( $title ) . '</li>';
		}
		echo $titles ? '' : '<li>' . esc_html__( 'None.', 'performant-broken-link-checker' ) . '</li>';
		echo '</ul>';
		if ( $read_only ) {
			echo '<p>' . esc_html__( 'These places will not change:', 'performant-broken-link-checker' ) . '</p><ul class="perflinks-read-only">';
			foreach ( array_keys( $read_only ) as $label ) {
				echo '<li>' . esc_html( (string) $label ) . '</li>';
			}
			echo '</ul>';
		}
		if ( $media && 'unlink' === LinkActions::action() ) {
			echo '<p>' . esc_html__( 'Unlink removes the embedded frame, video or audio player itself, because it has no text to keep.', 'performant-broken-link-checker' ) . '</p>';
		}
		if ( $menus ) {
			printf( '<p>%s <a href="%s">%s</a></p>', esc_html__( 'Menus are not changed here.', 'performant-broken-link-checker' ), esc_url( admin_url( 'nav-menus.php' ) ), esc_html__( 'Edit in Appearance → Menus', 'performant-broken-link-checker' ) );
		}
	}

	/**
	 * A post's title, or its id when it has none.
	 *
	 * @param int $post_id The post.
	 */
	private static function title( int $post_id ): string {
		$title = get_the_title( $post_id );
		/* translators: %d: a post id. */
		return '' !== $title ? $title : sprintf( __( 'Post %d', 'performant-broken-link-checker' ), $post_id );
	}
}
