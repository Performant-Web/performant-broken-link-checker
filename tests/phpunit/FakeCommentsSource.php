<?php
/**
 * A fake `comments` source for SourcesTest.
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker\Tests;

/**
 * Sixty comment-like objects, each with one link.
 */
class FakeCommentsSource {

	/**
	 * The arguments of each batch call.
	 *
	 * @var array<int, array{0: int|string, 1: int}>
	 */
	public static array $calls = array();

	/**
	 * The seen list of each prune call.
	 *
	 * @var array<int, array<int, string>>
	 */
	public static array $pruned = array();

	/**
	 * One batch.
	 *
	 * @param int|string $after The last id.
	 * @param int        $limit Objects at most.
	 * @return array<string, mixed>
	 */
	public static function batch( $after, int $limit ): array {
		self::$calls[] = array( $after, $limit );
		$objects       = array();
		$last_id       = min( 60, (int) $after + $limit );
		for ( $id = (int) $after + 1; $id <= $last_id; $id++ ) {
			$objects[] = array(
				'object_type' => 'comment',
				'object_id'   => $id,
				'field'       => 'comment_content',
				'html'        => '<a href="https://93.184.215.14/c' . $id . '">c</a>',
				'base_url'    => home_url( '/' ),
			);
		}
		$last = $objects ? end( $objects )['object_id'] : (int) $after;
		return array(
			'objects' => $objects,
			'after'   => $last,
			'done'    => $last >= 60,
		);
	}

	/**
	 * Records the call.
	 *
	 * @param array<int, string> $seen What was read.
	 */
	public static function prune( array $seen ): void {
		self::$pruned[] = $seen;
	}
}
