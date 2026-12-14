<?php
/**
 * The name and look Criz Forms shows: in the admin menu and header, emails, PDFs, exports and
 * the block. One place, so an add-on can rename it (an agency's white label, for example).
 *
 * @package CrizForms
 */

namespace CrizForms;

defined( 'ABSPATH' ) || exit;

/**
 * Branding.
 */
final class Brand {

	const NAME = 'Criz Forms';

	/**
	 * This request's branding.
	 *
	 * @var array|null
	 */
	private static $cache = null;

	/**
	 * The branding in use.
	 *
	 * @return array{name:string, menu_icon:string, logo:string, footer:string, white_label:bool}
	 */
	public static function get() {
		if ( null !== self::$cache ) {
			return self::$cache;
		}
		$default = array(
			'name'        => self::NAME,
			'menu_icon'   => 'dashicons-feedback',
			'logo'        => '',
			/* translators: %s: plugin name */
			'footer'      => sprintf( __( 'Sent by %s', 'criz-forms' ), self::NAME ),
			'white_label' => false,
		);
		/**
		 * Rename Criz Forms where people see it.
		 *
		 * @param array $brand name (plain text, up to 40 characters), menu_icon (a dashicons-* class),
		 *                     logo (https image URL for the admin header, or ''), footer (the line
		 *                     under every email, or '' for none), white_label (true when renamed).
		 */
		$b = apply_filters( 'crizforms_brand', $default );
		$b = is_array( $b ) ? array_merge( $default, $b ) : $default;

		$name   = trim( wp_strip_all_tags( (string) $b['name'] ) );
		$logo   = esc_url_raw( (string) $b['logo'], array( 'https' ) );
		$icon   = (string) $b['menu_icon'];
		$out    = array(
			'name'        => '' !== $name ? mb_substr( $name, 0, 40 ) : self::NAME,
			'menu_icon'   => preg_match( '/^dashicons-[a-z0-9-]+$/', $icon ) ? $icon : 'dashicons-feedback',
			'logo'        => 0 === strpos( $logo, 'https://' ) ? $logo : '',
			'footer'      => mb_substr( trim( wp_strip_all_tags( (string) $b['footer'] ) ), 0, 200 ),
			'white_label' => (bool) $b['white_label'],
		);
		self::$cache = $out;
		return $out;
	}

	/**
	 * The plugin's name as shown ("Criz Forms" unless renamed).
	 *
	 * @return string
	 */
	public static function name() {
		return self::get()['name'];
	}

	/**
	 * Forget the cached branding (after settings change, and in tests).
	 */
	public static function flush() {
		self::$cache = null;
	}
}
