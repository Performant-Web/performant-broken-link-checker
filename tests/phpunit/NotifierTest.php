<?php
/**
 * Covers Notifier: one email about newly broken links, once the scan's rechecks settle (SPEC §6 F9).
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Tests;

use Performant\BrokenLinkChecker\Admin\LinksScreen;
use Performant\BrokenLinkChecker\Lifecycle;
use Performant\BrokenLinkChecker\Links;
use Performant\BrokenLinkChecker\Notifier;
use Performant\BrokenLinkChecker\Rechecks;
use Performant\BrokenLinkChecker\Settings;
use WP_UnitTestCase;

/**
 * Links are written straight to the table and recorded through Rechecks; wp_mail is caught with pre_wp_mail.
 */
class NotifierTest extends WP_UnitTestCase {

	/**
	 * Emails caught, as wp_mail's attributes.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $mails = array();

	/**
	 * What pre_wp_mail returns: true sends (and catches), false fails.
	 *
	 * @var bool
	 */
	private bool $mail_works = true;

	public function set_up() {
		parent::set_up();
		Lifecycle::install();
		delete_option( Notifier::OPTION );
		add_filter( 'pre_wp_mail', array( $this, 'catch_mail' ), 10, 2 );
	}

	/**
	 * Catches the email instead of sending it.
	 *
	 * @param null|bool            $pre  Unused.
	 * @param array<string, mixed> $atts to, subject, message, headers, attachments.
	 */
	public function catch_mail( $pre, $atts ): bool {
		if ( $this->mail_works ) {
			$this->mails[] = $atts;
		}
		return $this->mail_works;
	}

	public function test_three_new_broken_links_give_one_email_to_the_address_and_empty_the_list() {
		Settings::update( array( 'email' => true ) );
		$ids = $this->links( 3 );
		foreach ( $ids as $id ) {
			$this->turn_broken( $id );
		}

		$this->assertTrue( Notifier::maybe_send() );

		$this->assertCount( 1, $this->mails );
		$mail = $this->mails[0];
		$this->assertSame( Settings::email_to(), $mail['to'] );
		$this->assertStringContainsString( '3 new broken links', $mail['subject'] );
		foreach ( $ids as $n => $id ) {
			$this->assertStringContainsString( 'https://example.com/gone-' . $n, $mail['message'] );
		}
		$this->assertStringContainsString( LinksScreen::url(), $mail['message'] );
		$this->assertSame( array(), Notifier::list()['ids'] );
		$this->assertFalse( Notifier::maybe_send(), 'Nothing new: no second email.' );
	}

	public function test_nothing_is_sent_while_a_link_is_failed_twice_then_one_email_when_it_settles() {
		Settings::update( array( 'email' => true ) );
		[ $broken, $failing ] = $this->links( 2 );
		$this->turn_broken( $broken );
		( new Links() )->update_check( $failing, array( 'status' => 'failed_twice' ) );

		$this->assertFalse( Notifier::maybe_send() );
		$this->assertCount( 0, $this->mails );

		$this->turn_broken( $failing );
		$this->assertTrue( Notifier::maybe_send() );
		$this->assertCount( 1, $this->mails );
		$this->assertStringContainsString( '2 new broken links', $this->mails[0]['subject'] );
	}

	public function test_with_the_email_off_nothing_is_sent_and_the_list_is_emptied() {
		$this->turn_broken( $this->links( 1 )[0] );

		$this->assertFalse( Notifier::maybe_send() );

		$this->assertCount( 0, $this->mails );
		$this->assertFalse( get_option( Notifier::OPTION ) );
	}

	public function test_a_link_already_broken_recorded_broken_again_is_not_added() {
		$id = $this->links( 1 )[0];
		( new Links() )->update_check( $id, array( 'status' => 'broken' ) );

		$this->turn_broken( $id );

		$this->assertSame( array(), Notifier::list()['ids'] );
	}

	public function test_a_link_ok_again_at_send_time_is_left_out_and_none_left_means_no_email() {
		Settings::update( array( 'email' => true ) );
		[ $first, $second ] = $this->links( 2 );
		$this->turn_broken( $first );
		$this->turn_broken( $second );
		( new Links() )->update_check( $second, array( 'status' => 'ok' ) );

		$this->assertTrue( Notifier::maybe_send() );
		$this->assertStringContainsString( '1 new broken link', $this->mails[0]['subject'] );
		$this->assertStringNotContainsString( 'gone-1', $this->mails[0]['message'] );

		$this->turn_broken( $first, 'ok' );
		Notifier::add( $first );
		$this->assertFalse( Notifier::maybe_send() );
		$this->assertCount( 1, $this->mails );
		$this->assertFalse( get_option( Notifier::OPTION ) );
	}

	public function test_25_new_links_list_20_and_and_5_more() {
		Settings::update( array( 'email' => true ) );
		foreach ( $this->links( 25 ) as $id ) {
			$this->turn_broken( $id );
		}

		Notifier::maybe_send();

		$message = $this->mails[0]['message'];
		$this->assertSame( 20, substr_count( $message, 'https://example.com/gone-' ) );
		$this->assertStringContainsString( 'and 5 more', $message );
		$this->assertStringContainsString( '25 new broken links', $this->mails[0]['subject'] );
	}

	public function test_a_failed_send_keeps_the_list_with_the_error_and_the_next_settle_point_sends_it() {
		Settings::update( array( 'email' => true ) );
		$id               = $this->links( 1 )[0];
		$this->mail_works = false;
		$this->turn_broken( $id );

		$this->assertFalse( Notifier::maybe_send() );
		$list = Notifier::list();
		$this->assertSame( array( $id ), $list['ids'] );
		$this->assertSame( 'The email about new broken links could not be sent.', $list['error'] );
		$this->assertNotSame( '', $list['failed_at'] );

		$this->mail_works = true;
		$this->assertTrue( Notifier::maybe_send() );
		$this->assertCount( 1, $this->mails );
		$this->assertFalse( get_option( Notifier::OPTION ) );
	}

	public function test_the_first_places_post_title_is_named() {
		Settings::update( array( 'email' => true ) );
		$id   = $this->links( 1 )[0];
		$post = self::factory()->post->create( array( 'post_title' => 'Trip & notes' ) );
		( new Links() )->replace_places(
			'post',
			$post,
			array(
				array(
					'link_id'   => $id,
					'field'     => 'post_content',
					'link_text' => 'here',
				),
			)
		);
		$this->turn_broken( $id );

		Notifier::maybe_send();

		$this->assertStringContainsString( 'https://example.com/gone-0 (Trip & notes)', $this->mails[0]['message'] );
	}

	/**
	 * Store this many external links.
	 *
	 * @param int $count How many.
	 * @return int[] Their ids, in order.
	 */
	private function links( int $count ): array {
		$urls = array();
		for ( $n = 0; $n < $count; $n++ ) {
			$urls[] = 'https://example.com/gone-' . $n;
		}
		// Internal links turn broken on one not-found answer, so each test needs one record() only.
		$internal = fn(): string => 'internal';
		add_filter( 'perflinks_link_kind', $internal );
		$ids      = array_values( ( new Links() )->upsert_many( $urls ) );
		remove_filter( 'perflinks_link_kind', $internal );
		return $ids;
	}

	/**
	 * Record a not-found outcome (an internal link is broken at once), or an OK.
	 *
	 * @param int    $id      The link.
	 * @param string $outcome not_found or ok.
	 */
	private function turn_broken( int $id, string $outcome = 'not_found' ): void {
		Rechecks::record(
			$id,
			array(
				'outcome' => $outcome,
				'code'    => 'ok' === $outcome ? 200 : 404,
				'reason'  => '',
			)
		);
	}

	public function tear_down() {
		remove_filter( 'pre_wp_mail', array( $this, 'catch_mail' ), 10 );
		delete_option( Notifier::OPTION );
		delete_option( Settings::OPTION );
		parent::tear_down();
	}
}
