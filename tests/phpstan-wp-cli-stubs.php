<?php
/**
 * The few WP-CLI classes and functions Cli calls, for PHPStan only (WP-CLI is not a dependency).
 *
 * @package Performant\BrokenLinkChecker
 */

// phpcs:disable

namespace {
	class WP_CLI {
		/** @param string $name @param string|callable $callable */
		public static function add_command( $name, $callable ): bool { return true; }
		public static function success( string $message ): void {}
		public static function error( string $message ): void {}
	}
}

namespace cli\progress {
	class Bar {
		public function tick( int $increment = 1 ): void {}
		public function finish(): void {}
	}
}

namespace WP_CLI\Utils {
	function make_progress_bar( string $message, int $count ): \cli\progress\Bar { return new \cli\progress\Bar(); }
	/** @param iterable<mixed> $items @param string[] $fields */
	function format_items( string $format, $items, $fields ): void {}
}
