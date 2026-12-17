<?php
/**
 * F9's two switches and the address.
 *
 * @package Performant\BrokenLinkChecker
 */

namespace Performant\BrokenLinkChecker;

/**
 * One option, `perflinks_settings`, not autoloaded (SPEC §6 F9, design-guidance 13): the weekly scan
 * (on by default), the email about new broken links (off) and the address it goes to. An empty address
 * means the site's admin email at send time, so a later change of that address is followed.
 */
final class Settings {

	public const OPTION = 'perflinks_settings';

	private const DEFAULTS = array(
		'weekly'   => true,
		'email'    => false,
		'email_to' => '',
	);

	/**
	 * One setting: its stored value, or its default.
	 *
	 * @param string $key weekly, email or email_to.
	 * @return bool|string
	 */
	public static function get( string $key ) {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		if ( ! array_key_exists( $key, self::DEFAULTS ) ) {
			return false;
		}
		$value = $stored[ $key ] ?? self::DEFAULTS[ $key ];
		return is_bool( self::DEFAULTS[ $key ] ) ? (bool) $value : (string) $value;
	}

	/**
	 * Where the email goes: the stored address, or the site's admin email.
	 */
	public static function email_to(): string {
		$to = (string) self::get( 'email_to' );
		return '' === $to ? (string) get_option( 'admin_email' ) : $to;
	}

	/**
	 * Store the settings given; the others keep their values. The weekly event follows the switch.
	 * The address must already be valid or empty; the admin email is stored as ''.
	 *
	 * @param array<string, mixed> $values Any of weekly, email and email_to.
	 */
	public static function update( array $values ): void {
		$settings = array();
		foreach ( array_keys( self::DEFAULTS ) as $key ) {
			$settings[ $key ] = array_key_exists( $key, $values ) ? $values[ $key ] : self::get( $key );
		}
		$settings['weekly'] = (bool) $settings['weekly'];
		$settings['email']  = (bool) $settings['email'];
		$to                 = trim( (string) $settings['email_to'] );
		// Compared without case: email addresses are matched that way in practice, and WordPress does too.
		$settings['email_to'] = 0 === strcasecmp( $to, (string) get_option( 'admin_email' ) ) ? '' : $to;

		update_option( self::OPTION, $settings, false );
		WeeklyScan::schedule();
	}
}
