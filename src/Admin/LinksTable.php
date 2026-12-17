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
	 * The most places listed in a row before "and N more".
	 */
	private const PLACES_SHOWN = 3;

	/**
	 * Statuses that have failed: their rows show the failure count and sort by first failure.
	 */
	private const FAILING = array( 'failed_once', 'failed_twice', 'broken', 'server_error' );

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
		submit_button( __( 'Filter', 'performant-broken-link-checker' ), '', 'filter_action', false );
		echo '</div>';
	}

	/**
	 * The text of an empty list.
	 */
	public function no_items(): void {
		$last_scan = get_option( Scanner::LAST_SCAN );
		if ( '' !== $this->search() ) {
			esc_html_e( 'No links match your search.', 'performant-broken-link-checker' );
		} elseif ( ! is_array( $last_scan ) ) {
			esc_html_e( 'No scan has run yet.', 'performant-broken-link-checker' );
		} elseif ( 'broken' === $this->current_tab() ) {
			/* translators: %s: the date and time the last scan finished. */
			echo esc_html( sprintf( __( 'No broken links found in the last scan (%s).', 'performant-broken-link-checker' ), self::date( (string) ( $last_scan['finished'] ?? '' ) ) ) );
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
		$html   = sprintf( '<a href="%s"%s>%s</a>', esc_url( $url ), $target, esc_html( $url ) );
		return $html . $this->row_actions( LinkActions::row_actions( $item, $this->places[ (int) $item['id'] ] ?? array() ) );
	}

	/**
	 * The status's label, its reason and the HTTP code.
	 *
	 * @param array<string, mixed> $item The row.
	 */
	protected function column_status( $item ): string {
		$html = '<strong>' . esc_html( self::status_label( (string) $item['status'] ) ) . '</strong>';
		$code = (int) $item['http_code'];
		if ( '' !== (string) $item['reason'] ) {
			$html .= '<br>' . esc_html( (string) $item['reason'] );
		}
		if ( 0 !== $code ) {
			/* translators: %d: an HTTP status code. */
			$html .= '<br>' . esc_html( sprintf( __( 'HTTP %d', 'performant-broken-link-checker' ), $code ) );
		}
		return $html;
	}

	/**
	 * Where the link appears: up to three places, then "and N more".
	 *
	 * @param array<string, mixed> $item The row.
	 */
	protected function column_places( $item ): string {
		$places = $this->places[ (int) $item['id'] ] ?? array();
		$lines  = array_map( array( self::class, 'place' ), array_slice( $places, 0, self::PLACES_SHOWN ) );
		$more   = count( $places ) - self::PLACES_SHOWN;
		if ( $more > 0 ) {
			/* translators: %s: how many more places. */
			$lines[] = esc_html( sprintf( __( 'and %s more', 'performant-broken-link-checker' ), number_format_i18n( $more ) ) );
		}
		return implode( '<br>', $lines );
	}

	/**
	 * When the link first failed, or a dash.
	 *
	 * @param array<string, mixed> $item The row.
	 */
	protected function column_first_failed( $item ): string {
		return esc_html( empty( $item['first_failed'] ) ? '—' : self::date( (string) $item['first_failed'] ) );
	}

	/**
	 * When it was last checked and, for a failing link, how many times it failed.
	 *
	 * @param array<string, mixed> $item The row.
	 */
	protected function column_checked( $item ): string {
		if ( empty( $item['last_checked'] ) ) {
			return esc_html__( 'Not checked yet', 'performant-broken-link-checker' );
		}
		/* translators: %s: a date and time. */
		$text = sprintf( __( 'Last checked %s', 'performant-broken-link-checker' ), self::date( (string) $item['last_checked'] ) );
		if ( in_array( $item['status'], self::FAILING, true ) ) {
			$fails = (int) $item['fail_count'];
			/* translators: %s: how many times the link failed. */
			$text .= ', ' . sprintf( _n( 'failed %s time', 'failed %s times', $fails, 'performant-broken-link-checker' ), number_format_i18n( $fails ) );
		}
		return esc_html( $text );
	}

	/**
	 * A status's label.
	 *
	 * @param string $status A status from SPEC §6 F3.
	 */
	public static function status_label( string $status ): string {
		$labels = array(
			'failed_once'  => __( 'Failed once', 'performant-broken-link-checker' ),
			'failed_twice' => __( 'Failed twice', 'performant-broken-link-checker' ),
			'broken'       => __( 'Broken', 'performant-broken-link-checker' ),
			'server_error' => __( 'Server error', 'performant-broken-link-checker' ),
			'unverified'   => __( 'Could not verify', 'performant-broken-link-checker' ),
			'redirected'   => __( 'Redirected', 'performant-broken-link-checker' ),
			'ok'           => __( 'OK', 'performant-broken-link-checker' ),
		);
		return $labels[ $status ] ?? __( 'Not checked yet', 'performant-broken-link-checker' );
	}

	/**
	 * One place: a post's title linked to its edit screen, or a menu's name; then the link text.
	 *
	 * @param array<string, mixed> $place A row of Links::places_for().
	 */
	private static function place( array $place ): string {
		if ( 'menu_item' === $place['object_type'] ) {
			/* translators: %s: a navigation menu's name. */
			$where = sprintf( __( 'Menu: %s', 'performant-broken-link-checker' ), (string) $place['menu_name'] );
			$html  = sprintf( '<a href="%s">%s</a>', esc_url( admin_url( 'nav-menus.php?action=edit&menu=' . (int) $place['menu_id'] ) ), esc_html( $where ) );
		} else {
			$title = '' !== (string) $place['post_title'] ? (string) $place['post_title'] : __( '(no title)', 'performant-broken-link-checker' );
			// The edit URL is built here rather than with get_edit_post_link(), which would load each post: one query per row.
			$html = sprintf( '<a href="%s">%s</a>', esc_url( admin_url( 'post.php?action=edit&post=' . (int) $place['object_id'] ) ), esc_html( $title ) );
		}
		if ( '' !== (string) $place['link_text'] ) {
			/* translators: %s: the link's text. */
			$html .= ' ' . esc_html( sprintf( __( '“%s”', 'performant-broken-link-checker' ), (string) $place['link_text'] ) );
		}
		return $html;
	}

	/**
	 * A stored UTC time in the site's time zone and formats.
	 *
	 * @param string $utc `Y-m-d H:i:s` in UTC.
	 */
	private static function date( string $utc ): string {
		$time = strtotime( $utc . ' UTC' );
		return false === $time ? '—' : (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time );
	}
}
