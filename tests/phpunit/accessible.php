<?php
/**
 * Reaching private members from tests on every supported PHP.
 *
 * @package Performant\BrokenLinkChecker
 */

/**
 * Makes a private method or property reachable.
 *
 * PHP 8.0, our floor, needs setAccessible(); since 8.1 it does nothing, and 8.5 deprecates it.
 *
 * @param ReflectionMethod|ReflectionProperty $member The member.
 * @return ReflectionMethod|ReflectionProperty The same member.
 */
function perflinks_accessible( $member ) {
	if ( PHP_VERSION_ID < 80100 ) {
		$member->setAccessible( true );
	}
	return $member;
}
