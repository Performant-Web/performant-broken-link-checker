<?php
/**
 * The row and bulk actions of the results screen: Edit URL, Unlink, Update to the final URL, Recheck, Not broken.
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Admin;

use Performant\BrokenLinkChecker\Editor;
use Performant\BrokenLinkChecker\IgnoreList;
use Performant\BrokenLinkChecker\Links;
use Performant\BrokenLinkChecker\Places;
use Performant\BrokenLinkChecker\Rechecks;

/**
 * Handles each action on the screen's load, before any output (SPEC §6 F5). Plain links and forms, no JS.
 * Posts change only on an explicit action: Edit URL and Unlink go through a page that names the posts
 * (Must never 3). Recheck only moves next_check: the check runs in the job runner (Must never 4).
 */
final class LinkActions {

	public const BULK_NONCE = 'bulk-links';
	public const BULK_FIELD = '_perflinks_nonce';

	/**
	 * The actions this class answers; edit and unlink show a page first.
	 */
	private const ACTIONS = array( 'edit', 'unlink', 'update_final', 'recheck', 'not_broken' );

	/**
	 * The actions the bulk dropdown offers; any other action takes one row, with its own nonce.
	 */
	private const BULK_ACTIONS = array( 'recheck', 'unlink', 'not_broken' );

	/**
	 * The arguments that bring the user back to the same tab, search and page.
	 */
	private const KEEP = array( 'status', 's', 'link_type', 'found_in', 'paged' );

	/**
	 * The edit page's validation error, shown when the page is drawn in this request.
	 *
	 * @var string
	 */
	public static string $error = '';

	/**
	 * Run the asked action, then redirect back with a notice; nothing when no action was asked.
	 */
	public static function handle(): void {
		$action = self::action();
		if ( '' === $action ) {
			return;
		}
		$ids = self::verify();
		if ( in_array( $action, array( 'edit', 'unlink' ), true ) && ! isset( $_POST['perflinks_confirm'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in verify().
			return;
		}
		if ( 'edit' === $action ) {
			$new_url = isset( $_POST['new_url'] ) ? trim( wp_unslash( (string) $_POST['new_url'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Checked in verify(); Editor cleans and validates the URL.
			try {
				$result = Editor::replace_url( $ids[0], $new_url );
			} catch ( \InvalidArgumentException $e ) {
				self::$error = $e->getMessage();
				return;
			}
			self::done( self::edited_notice( $result ) );
		}
		self::done( self::run( $action, $ids ) );
	}

	/**
	 * Run an action on these links.
	 *
	 * @param string $action unlink, update_final, recheck or not_broken.
	 * @param int[]  $ids    Link ids.
	 * @return array{message: string, skipped: array<int, string>, error: bool, read_only: string[]}
	 */
	public static function run( string $action, array $ids ): array {
		if ( 'recheck' === $action ) {
			return self::recheck( $ids );
		}
		if ( 'not_broken' === $action ) {
			$links = new Links();
			$added = 0;
			foreach ( $ids as $id ) {
				$link   = $links->get( $id );
				$added += $link && IgnoreList::add_url( (string) $link['url'] ) ? 1 : 0;
			}
			/* translators: %s: how many links. */
			return self::notice( sprintf( _n( 'Added %s link to the ignore list.', 'Added %s links to the ignore list.', $added, 'performant-broken-link-checker' ), number_format_i18n( $added ) ), array(), $added < count( $ids ) );
		}
		$result = array(
			'changed'   => array(),
			'skipped'   => array(),
			'read_only' => array(),
		);
		foreach ( $ids as $id ) {
			try {
				$one = 'unlink' === $action ? Editor::unlink( $id ) : Editor::update_to_final( $id );
			} catch ( \InvalidArgumentException $e ) {
				return self::notice( $e->getMessage(), array(), true );
			}
			$result['changed']   = array_merge( $result['changed'], $one['changed'] );
			$result['skipped']   = $one['skipped'] + $result['skipped'];
			$result['read_only'] = array_values( array_unique( array_merge( $result['read_only'], $one['read_only'] ) ) );
		}
		return self::edited_notice( $result );
	}

	/**
	 * The row's actions, as WP_List_Table::row_actions() takes them.
	 *
	 * @param array<string, mixed>             $item   The row.
	 * @param array<int, array<string, mixed>> $places The row's places.
	 * @return array<string, string>
	 */
	public static function row_actions( array $item, array $places ): array {
		$id = (int) $item['id'];
		// A link with only read-only places (a comment, a field) cannot be edited from here (SPEC §12).
		$editable = ! $places || array() !== array_filter( $places, array( Places::class, 'is_editable' ) );
		$actions  = array();
		if ( $editable ) {
			$actions['edit']   = self::link( self::url( 'edit', $id, false ), __( 'Edit URL', 'performant-broken-link-checker' ) );
			$actions['unlink'] = self::link( self::url( 'unlink', $id, false ), __( 'Unlink', 'performant-broken-link-checker' ) );
		}
		if ( $editable && 'redirected' === $item['status'] && '' !== (string) ( $item['final_url'] ?? '' ) ) {
			/* translators: %s: the URL the link redirects to. */
			$actions['update_final'] = self::link( self::url( 'update_final', $id ), sprintf( __( 'Update links to %s', 'performant-broken-link-checker' ), (string) $item['final_url'] ) );
		}
		$actions['recheck']    = self::link( self::url( 'recheck', $id ), __( 'Recheck', 'performant-broken-link-checker' ) );
		$actions['not_broken'] = self::link( self::url( 'not_broken', $id ), __( 'Not broken', 'performant-broken-link-checker' ) );
		if ( in_array( 'menu_item', array_column( $places, 'object_type' ), true ) ) {
			$actions['menus'] = self::link( admin_url( 'nav-menus.php' ), __( 'Edit in Appearance → Menus', 'performant-broken-link-checker' ) );
		}
		return $actions;
	}

	/**
	 * The address of an action on one link, keeping the tab, search and page.
	 *
	 * @param string $action An action of ACTIONS.
	 * @param int    $id     The link's id.
	 * @param bool   $nonce  Whether the address carries the nonce (pages that only show get it in their form).
	 */
	public static function url( string $action, int $id, bool $nonce = true ): string {
		$args = array_merge(
			self::kept(),
			array(
				'action' => $action,
				'link'   => $id,
			)
		);
		if ( $nonce ) {
			$args['_wpnonce'] = wp_create_nonce( 'perflinks_link_' . $id );
		}
		return add_query_arg( $args, LinksScreen::url() );
	}

	/**
	 * The asked action, or empty: `action`, or the bottom dropdown's `action2`, when it is one of ours.
	 */
	public static function action(): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Only reads which action; verify() checks the nonce.
		if ( isset( $_REQUEST['filter_action'] ) ) {
			return '';
		}
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
		if ( ( '' === $action || '-1' === $action ) && isset( $_REQUEST['action2'] ) ) {
			$action = sanitize_key( wp_unslash( $_REQUEST['action2'] ) );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		return in_array( $action, self::ACTIONS, true ) ? $action : '';
	}

	/**
	 * The chosen link ids: one for a row, the ticked ones for bulk.
	 *
	 * @return int[]
	 */
	public static function ids(): array {
		$raw = isset( $_REQUEST['link'] ) ? wp_unslash( $_REQUEST['link'] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Cast to ints below; verify() checks the nonce.
		return array_values( array_unique( array_filter( array_map( 'intval', (array) $raw ) ) ) );
	}

	/**
	 * Whether the ids came from the ticked rows.
	 */
	public static function is_bulk(): bool {
		return isset( $_REQUEST['link'] ) && is_array( $_REQUEST['link'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only the shape of the request.
	}

	/**
	 * The hidden fields that carry the nonce, the ids, the tab, search and page into a form.
	 */
	public static function hidden_fields(): void {
		foreach ( self::kept() as $key => $value ) {
			printf( '<input type="hidden" name="%s" value="%s">', esc_attr( $key ), esc_attr( (string) $value ) );
		}
		$ids = self::ids();
		if ( self::is_bulk() ) {
			foreach ( $ids as $id ) {
				printf( '<input type="hidden" name="link[]" value="%d">', (int) $id );
			}
			wp_nonce_field( self::BULK_NONCE, self::BULK_FIELD, false );
			return;
		}
		printf( '<input type="hidden" name="link" value="%d">', (int) ( $ids[0] ?? 0 ) );
		wp_nonce_field( 'perflinks_link_' . (int) ( $ids[0] ?? 0 ), '_wpnonce', false );
	}

	/**
	 * The tab, search, filter and page of the request.
	 *
	 * @return array<string, string>
	 */
	public static function kept(): array {
		$kept = array( 'page' => LinksScreen::SLUG );
		foreach ( self::KEEP as $key ) {
			$value = isset( $_REQUEST[ $key ] ) && is_string( $_REQUEST[ $key ] ) ? sanitize_text_field( wp_unslash( $_REQUEST[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation arguments.
			if ( '' !== $value ) {
				$kept[ $key ] = $value;
			}
		}
		return $kept;
	}

	/**
	 * Stop with 403 unless the user may use the screen, the nonce is good and links were chosen; the ids.
	 * The edit and unlink pages are shown only from a link with the nonce, or once their form is posted.
	 *
	 * @return int[]
	 */
	private static function verify(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- This is the nonce check.
		$ids   = self::ids();
		$field = self::is_bulk() ? self::BULK_FIELD : '_wpnonce';
		$nonce = isset( $_REQUEST[ $field ] ) ? sanitize_text_field( wp_unslash( $_REQUEST[ $field ] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$action = self::is_bulk() ? self::BULK_NONCE : 'perflinks_link_' . (int) ( $ids[0] ?? 0 );
		$open   = in_array( self::action(), array( 'edit', 'unlink' ), true ) && ! self::is_bulk() && ! isset( $_POST['perflinks_confirm'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Showing a page changes nothing; its form carries the nonce.

		// A row action never takes a bulk request, so a bulk nonce cannot reach its first id.
		$row_on_bulk = self::is_bulk() && ! in_array( self::action(), self::BULK_ACTIONS, true );
		if ( $row_on_bulk || ! current_user_can( LinksScreen::capability() ) || ( ! $open && ! wp_verify_nonce( $nonce, $action ) ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'performant-broken-link-checker' ), 403 );
		}
		if ( ! $ids ) {
			self::done( self::notice( __( 'No links were chosen.', 'performant-broken-link-checker' ), array(), true ) );
		}
		return $ids;
	}

	/**
	 * Recheck these links: due now, and the rechecks event moved to now. Nothing is fetched here.
	 *
	 * @param int[] $ids Link ids.
	 * @return array{message: string, skipped: array<int, string>, error: bool, read_only: string[]}
	 */
	private static function recheck( array $ids ): array {
		$links = new Links();
		$now   = gmdate( 'Y-m-d H:i:s' );
		$count = 0;
		foreach ( $ids as $id ) {
			$count += $links->update_check( $id, array( 'next_check' => $now ) );
		}
		Rechecks::schedule();
		/* translators: %s: how many links. */
		return self::notice( sprintf( _n( 'Recheck queued for %s link. Results appear in a minute or two.', 'Recheck queued for %s links. Results appear in a minute or two.', $count, 'performant-broken-link-checker' ), number_format_i18n( $count ) ) );
	}

	/**
	 * The notice after posts were edited. A link with no place we edit is refused: nothing was written.
	 *
	 * @param array{changed: int[], skipped: array<int, string>, read_only: string[]} $result What Editor returned.
	 * @return array{message: string, skipped: array<int, string>, error: bool, read_only: string[]}
	 */
	private static function edited_notice( array $result ): array {
		$count = count( array_unique( $result['changed'] ) );
		if ( ! $count && ! $result['skipped'] && $result['read_only'] ) {
			return self::notice( __( "This link is only in places this plugin doesn't edit; edit it there.", 'performant-broken-link-checker' ), array(), true, $result['read_only'] );
		}
		/* translators: %s: how many posts. */
		return self::notice( sprintf( _n( 'Updated %s post. Each has a revision you can restore.', 'Updated %s posts. Each has a revision you can restore.', $count, 'performant-broken-link-checker' ), number_format_i18n( $count ) ), $result['skipped'], false, $result['read_only'] );
	}

	/**
	 * A notice.
	 *
	 * @param string             $message The message.
	 * @param array<int, string> $skipped Post id => why it was not changed.
	 * @param bool               $error     Whether it is an error.
	 * @param string[]           $read_only Read-only places left as they are, each with where to edit it.
	 * @return array{message: string, skipped: array<int, string>, error: bool, read_only: string[]}
	 */
	private static function notice( string $message, array $skipped = array(), bool $error = false, array $read_only = array() ): array {
		return array(
			'message'   => $message,
			'skipped'   => $skipped,
			'error'     => $error,
			'read_only' => $read_only,
		);
	}

	/**
	 * Keep the notice for the next page this user loads, then go back to the same tab, search and page.
	 *
	 * @param array{message: string, skipped: array<int, string>, error: bool, read_only: string[]} $notice The notice.
	 */
	private static function done( array $notice ): void {
		LinkActionPages::store_notice( $notice );
		wp_safe_redirect( add_query_arg( self::kept(), LinksScreen::url() ) );
		exit;
	}

	/**
	 * A row-action link.
	 *
	 * @param string $url   The address.
	 * @param string $label The text.
	 */
	private static function link( string $url, string $label ): string {
		return sprintf( '<a href="%s">%s</a>', esc_url( $url ), esc_html( $label ) );
	}
}
