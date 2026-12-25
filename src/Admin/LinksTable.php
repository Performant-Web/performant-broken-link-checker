<?php
/**
 * The rows of the results screen.
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Admin;

use Performant\BrokenLinkChecker\IgnoreList;
use Performant\BrokenLinkChecker\Links;
use Performant\BrokenLinkChecker\Places;
use Performant\BrokenLinkChecker\Scanner;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Tabs, search, filter and paging are read-only GET arguments.

/**
 * WordPress's own list of links (SPEC §6 F4): tabs by status with counts, search, a post-type
 * filter and paging, read from Links in at most five queries a page (SPEC §8).
 */
final class LinksTable extends \WP_List_Table {

	public const PER_PAGE = 50;

	/**
	 * The last tab: the ignore list, which LinksScreen draws instead of rows.
	 */
	public const IGNORED_TAB = 'ignored';

	/**
	 * Statuses that have failed: their rows show the failure count and sort by first failure.
	 */
	public const FAILING = array( 'failed_once', 'failed_twice', 'broken', 'server_error' );

	/**
	 * Each tab's statuses, in the tabs' order; All has every status.
	 */
	private const TAB_STATUSES = array(
		'broken'       => array( 'broken' ),
		'server_error' => array( 'server_error' ),
		'failing'      => array( 'failed_once', 'failed_twice' ),
		'unverified'   => array( 'unverified' ),
		'redirected'   => array( 'redirected' ),
		'ok'           => array( 'ok' ),
		'all'          => array(),
	);

	/**
	 * The data access.
	 *
	 * @var Links
	 */
	private Links $links;

	/**
	 * Rows per status, from Links::counts().
	 *
	 * @var array<string, int>
	 */
	private array $counts = array();

	/**
	 * Each row's places, by link id.
	 *
	 * @var array<int, array<int, array<string, mixed>>>
	 */
	private array $places = array();

	/**
	 * Set up the list.
	 *
	 * @param Links $links The data access.
	 */
	public function __construct( Links $links ) {
		$this->links = $links;
		parent::__construct(
			array(
				'plural'   => 'perflinks-links',
				'singular' => 'perflinks-link',
				'ajax'     => false,
				'screen'   => 'tools_page_performant-broken-link-checker',
			)
		);
	}

	/**
	 * The tabs, in order: key => label and statuses (none: every status).
	 *
	 * @return array<string, array{label: string, statuses: string[]}>
	 */
	public static function tabs(): array {
		$labels = array(
			'broken'       => __( 'Broken', 'performant-broken-link-checker' ),
			'server_error' => __( 'Server errors', 'performant-broken-link-checker' ),
			'failing'      => __( 'Failing', 'performant-broken-link-checker' ),
			'unverified'   => __( 'Could not verify', 'performant-broken-link-checker' ),
			'redirected'   => __( 'Redirects', 'performant-broken-link-checker' ),
			'ok'           => __( 'OK', 'performant-broken-link-checker' ),
			'all'          => __( 'All', 'performant-broken-link-checker' ),
		);
		$tabs   = array();
		foreach ( self::TAB_STATUSES as $key => $statuses ) {
			$tabs[ $key ] = array(
				'label'    => $labels[ $key ],
				'statuses' => $statuses,
			);
		}
		return $tabs;
	}

	/**
	 * The tab asked for, or Broken.
	 */
	public function current_tab(): string {
		$tab = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		return isset( self::tabs()[ $tab ] ) || self::IGNORED_TAB === $tab ? $tab : 'broken';
	}

	/**
	 * The search asked for.
	 */
	public function search(): string {
		return isset( $_GET['s'] ) ? trim( sanitize_text_field( wp_unslash( $_GET['s'] ) ) ) : '';
	}

	/**
	 * The post-type filter asked for: a type of Places::post_types(), `menus`, or empty.
	 */
	public function type(): string {
		$type = isset( $_GET['link_type'] ) ? sanitize_key( wp_unslash( $_GET['link_type'] ) ) : '';
		return 'menus' === $type || in_array( $type, Places::post_types(), true ) ? $type : '';
	}

	/**
	 * The Found in filter asked for: a key of Links::FOUND_IN, or empty.
	 */
	public function found_in(): string {
		$value = isset( $_GET['found_in'] ) ? sanitize_key( wp_unslash( $_GET['found_in'] ) ) : '';
		return isset( Links::FOUND_IN[ $value ] ) ? $value : '';
	}

	/**
	 * The Found in options: value => label, in the order shown.
	 *
	 * @return array<string, string>
	 */
	private static function found_in_labels(): array {
		return array(
			''               => __( 'All places', 'performant-broken-link-checker' ),
			'posts'          => __( 'Posts and pages', 'performant-broken-link-checker' ),
			'comments'       => __( 'Comments', 'performant-broken-link-checker' ),
			'fields'         => __( 'Custom fields', 'performant-broken-link-checker' ),
			'widgets'        => __( 'Widgets', 'performant-broken-link-checker' ),
			'template-parts' => __( 'Template parts', 'performant-broken-link-checker' ),
		);
	}

	/**
	 * Rows per status, once prepare_items() has read them; for the status line.
	 *
	 * @return array<string, int>
	 */
	public function counts(): array {
		return $this->counts;
	}

	/**
	 * Read the counts, one page of rows and their places.
	 */
	public function prepare_items(): void {
		$this->_column_headers = array( $this->get_columns(), array(), array() );
		$this->counts          = $this->links->counts();
		if ( self::IGNORED_TAB === $this->current_tab() ) {
			return;
		}
		$statuses     = self::tabs()[ $this->current_tab() ]['statuses'];
		$page         = $this->links->page(
			array(
				'statuses'   => $statuses,
				'search'     => $this->search(),
				'type'       => $this->type(),
				'found_in'   => $this->found_in(),
				'by_failure' => (bool) array_intersect( $statuses, self::FAILING ),
			),
			self::PER_PAGE,
			( $this->get_pagenum() - 1 ) * self::PER_PAGE
		);
		$this->items  = $page['rows'];
		$this->places = $this->links->places_for( array_map( 'intval', array_column( $this->items, 'id' ) ), $this->type() );
		$this->set_pagination_args(
			array(
				'total_items' => $page['total'],
				'per_page'    => self::PER_PAGE,
			)
		);
	}

	/**
	 * The columns.
	 *
	 * @return array<string, string>
	 */
	public function get_columns(): array {
		return array(
			'cb'           => '<input type="checkbox">',
			'url'          => __( 'URL', 'performant-broken-link-checker' ),
			'status'       => __( 'Status', 'performant-broken-link-checker' ),
			'places'       => __( 'Where it appears', 'performant-broken-link-checker' ),
			'first_failed' => __( 'First failed', 'performant-broken-link-checker' ),
			'checked'      => __( 'Checked', 'performant-broken-link-checker' ),
		);
	}

	/**
	 * The tabs as views, each with its count.
	 *
	 * @return array<string, string>
	 */
	protected function get_views(): array {
		$views = array();
		foreach ( self::tabs() as $key => $tab ) {
			$count         = 'all' === $key ? array_sum( $this->counts ) : array_sum( array_intersect_key( $this->counts, array_flip( $tab['statuses'] ) ) );
			$views[ $key ] = sprintf(
				'<a href="%s"%s>%s <span class="count">(%s)</span></a>',
				esc_url( add_query_arg( 'status', $key, LinksScreen::url() ) ),
				$this->current_tab() === $key ? ' class="current" aria-current="page"' : '',
				esc_html( $tab['label'] ),
				esc_html( number_format_i18n( $count ) )
			);
		}
		$views[ self::IGNORED_TAB ] = sprintf(
			'<a href="%s"%s>%s <span class="count">(%s)</span></a>',
			esc_url( add_query_arg( 'status', self::IGNORED_TAB, LinksScreen::url() ) ),
			self::IGNORED_TAB === $this->current_tab() ? ' class="current" aria-current="page"' : '',
			esc_html__( 'Ignored', 'performant-broken-link-checker' ),
			esc_html( number_format_i18n( IgnoreList::count() ) )
		);
		return $views;
	}

	/**
	 * The post-type filter beside the pagination.
	 *
	 * @param string $which `top` or `bottom`.
	 */
	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}
		wp_nonce_field( LinkActions::BULK_NONCE, LinkActions::BULK_FIELD, false );
		$options = array( '' => __( 'All places', 'performant-broken-link-checker' ) );
		foreach ( Places::post_types() as $type ) {
			$object           = get_post_type_object( $type );
			$options[ $type ] = $object ? (string) $object->labels->name : $type;
		}
		$options['menus'] = __( 'Menus', 'performant-broken-link-checker' );
		echo '<div class="alignleft actions"><label class="screen-reader-text" for="perflinks-link-type">' . esc_html__( 'Filter by where the link appears', 'performant-broken-link-checker' ) . '</label>';
		echo '<select name="link_type" id="perflinks-link-type">';
		foreach ( $options as $value => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( (string) $value ), selected( $this->type(), (string) $value, false ), esc_html( $label ) );
		}
		echo '</select>';
		$this->found_in_select();
		submit_button( __( 'Filter', 'performant-broken-link-checker' ), '', 'filter_action', false );
		echo '</div>';
	}

	/**
	 * The Found in select; counts come from the last scan, so it adds no query.
	 */
	private function found_in_select(): void {
		$last   = get_option( Scanner::LAST_SCAN );
		$counts = is_array( $last ) && isset( $last['places_by_source'] ) && is_array( $last['places_by_source'] ) ? $last['places_by_source'] : null;
		echo '<label class="screen-reader-text" for="perflinks-found-in">' . esc_html__( 'Filter by kind of place', 'performant-broken-link-checker' ) . '</label>';
		echo '<select name="found_in" id="perflinks-found-in">';
		foreach ( self::found_in_labels() as $value => $label ) {
			if ( null !== $counts && '' !== $value ) {
				$label .= ' (' . number_format_i18n( (int) ( $counts[ Links::FOUND_IN[ $value ] ] ?? 0 ) ) . ')';
			}
			printf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( $this->found_in(), $value, false ), esc_html( $label ) );
		}
		echo '</select>';
	}

	/**
	 * The text of an empty list.
	 */
	public function no_items(): void {
		$last_scan = get_option( Scanner::LAST_SCAN );
		if ( '' !== $this->search() ) {
			esc_html_e( 'No links match your search.', 'performant-broken-link-checker' );
		} elseif ( '' !== $this->found_in() ) {
			/* translators: %s: a kind of place, such as Comments. */
			echo esc_html( sprintf( __( 'No links found in %s.', 'performant-broken-link-checker' ), self::found_in_labels()[ $this->found_in() ] ) );
		} elseif ( ! is_array( $last_scan ) ) {
			esc_html_e( 'No scan has run yet.', 'performant-broken-link-checker' );
		} elseif ( 'broken' === $this->current_tab() ) {
			/* translators: %s: the date and time the last scan finished. */
			echo esc_html( sprintf( __( 'No broken links found in the last scan (%s).', 'performant-broken-link-checker' ), LinkCells::date( (string) ( $last_scan['finished'] ?? '' ) ) ) );
		} else {
			esc_html_e( 'Nothing here.', 'performant-broken-link-checker' );
		}
	}

	/**
	 * The bulk actions (SPEC §6 F5): bulk fixes are free (Decision 9).
	 *
	 * @return array<string, string>
	 */
	protected function get_bulk_actions(): array {
		return array(
			'recheck'    => __( 'Recheck', 'performant-broken-link-checker' ),
			'unlink'     => __( 'Unlink', 'performant-broken-link-checker' ),
			'not_broken' => __( 'Not broken', 'performant-broken-link-checker' ),
		);
	}

	/**
	 * The row's checkbox.
	 *
	 * @param array<string, mixed> $item The row.
	 */
	protected function column_cb( $item ): string {
		/* translators: %s: a link's URL. */
		$label = sprintf( __( 'Select %s', 'performant-broken-link-checker' ), (string) $item['url'] );
		return sprintf( '<input type="checkbox" name="link[]" value="%d" aria-label="%s">', (int) $item['id'], esc_attr( $label ) );
	}

	/**
	 * The URL, with the row's actions; an external one opens in a new tab.
	 *
	 * @param array<string, mixed> $item The row.
	 */
	protected function column_url( $item ): string {
		$url    = (string) $item['url'];
		$target = 'external' === $item['kind'] ? ' target="_blank" rel="noopener noreferrer"' : '';
		$html   = sprintf( '<a href="%s" style="overflow-wrap:anywhere"%s>%s</a>', esc_url( $url ), $target, esc_html( $url ) );
		return $html . $this->row_actions( LinkActions::row_actions( $item, $this->places[ (int) $item['id'] ] ?? array() ) );
	}

	/**
	 * The status's label, its reason and the HTTP code.
	 *
	 * @param array<string, mixed> $item The row.
	 */
	protected function column_status( $item ): string {
		return LinkCells::status( $item );
	}

	/**
	 * Where the link appears: up to three places, then "and N more".
	 *
	 * @param array<string, mixed> $item The row.
	 */
	protected function column_places( $item ): string {
		return LinkCells::places( $this->places[ (int) $item['id'] ] ?? array() );
	}

	/**
	 * When the link first failed, or a dash.
	 *
	 * @param array<string, mixed> $item The row.
	 */
	protected function column_first_failed( $item ): string {
		return LinkCells::first_failed( $item );
	}

	/**
	 * When it was last checked and, for a failing link, how many times it failed.
	 *
	 * @param array<string, mixed> $item The row.
	 */
	protected function column_checked( $item ): string {
		return LinkCells::checked( $item );
	}
}
