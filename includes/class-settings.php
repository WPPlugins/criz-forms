<?php
/**
 * Global settings: one option, deep-merged with defaults.
 *
 * @package CrizForms
 */

namespace CrizForms;

defined( 'ABSPATH' ) || exit;

final class Settings {

	const OPTION = 'crizforms_settings';

	/**
	 * Keys whose values are stored encrypted and never sent back to the browser.
	 * Add-ons add theirs with the `crizforms_settings_secrets` filter.
	 *
	 * @var string[]
	 */
	const SECRETS = array(
		'spam.turnstile_secret',
		'spam.recaptcha_secret',
		'spam.hcaptcha_secret',
		'mail.smtp_pass',
	);

	/**
	 * Request-level cache.
	 *
	 * @var array|null
	 */
	private static $cache = null;

	/**
	 * Secret keys, including those registered by add-ons.
	 *
	 * @return string[]
	 */
	public static function secrets() {
		$list = apply_filters( 'crizforms_settings_secrets', self::SECRETS );
		$out  = array();
		foreach ( is_array( $list ) ? $list : self::SECRETS as $path ) {
			if ( is_string( $path ) && preg_match( '/^[a-z0-9_]+\.[a-z0-9_]+$/', $path ) ) {
				$out[] = $path;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Defaults. Every key the plugin reads must exist here. Add-ons add their own sections and keys
	 * with the `crizforms_settings_defaults` filter; they're stored in the same option.
	 *
	 * @return array
	 */
	public static function defaults() {
		$defaults = self::core_defaults();
		$extended = apply_filters( 'crizforms_settings_defaults', $defaults );
		return is_array( $extended ) ? self::merge_new( $defaults, $extended ) : $defaults;
	}

	/**
	 * Add-on defaults can add sections and keys, never change the core ones.
	 *
	 * @param array $core     Core defaults.
	 * @param array $extended Filtered defaults.
	 * @return array
	 */
	private static function merge_new( array $core, array $extended ) {
		foreach ( $extended as $section => $keys ) {
			if ( ! is_string( $section ) || ! is_array( $keys ) ) {
				continue;
			}
			foreach ( $keys as $key => $value ) {
				if ( is_string( $key ) && ( ! isset( $core[ $section ] ) || ! array_key_exists( $key, $core[ $section ] ) ) && ! is_array( $value ) ) {
					$core[ $section ][ $key ] = $value;
				}
			}
		}
		return $core;
	}

	/**
	 * The free plugin's own defaults.
	 *
	 * @return array
	 */
	private static function core_defaults() {
		return array(
			'spam'        => array(
				'provider'            => 'none', // turnstile | recaptcha | hcaptcha | none.
				'turnstile_site_key'  => '',
				'turnstile_secret'    => '',
				'recaptcha_site_key'  => '',
				'recaptcha_secret'    => '',
				'recaptcha_threshold' => 0.5,
				'hcaptcha_site_key'   => '',
				'hcaptcha_secret'     => '',
				'fallback_mode'       => 'lenient', // lenient | strict.
				'pow'                 => true,
				'pow_difficulty'      => 'medium', // low | medium | high.
				'min_seconds'         => 3,
				'rate_limit'          => 5, // Submissions per 10 minutes per visitor per form. 0 = off.
				'threshold'           => 60,
				'block_disposable'    => true,
				'content_rules'       => true,
				'blocklist'           => '',
				'akismet'             => false, // Opt-in: sends entries to Akismet (Automattic).
				'spam_retention_days' => 30,
				'alarm'               => true,
			),
			'mail'        => array(
				'mailer'          => 'default', // default | smtp.
				'smtp_host'       => '',
				'smtp_port'       => 587,
				'smtp_encryption' => 'tls', // none | ssl | tls.
				'smtp_auth'       => true,
				'smtp_user'       => '',
				'smtp_pass'       => '',
				'from_email'      => '',
				'from_name'       => '',
				'dkim_selector'   => '',
				'alert_email'     => '',
			),
			'health'      => array(
				'quiet_alert' => true,
			),
			'attribution' => array(
				'enabled'       => true,
				'sitewide'      => true,
				'lifetime_days' => 90,
				'consent'       => 'always', // always | consent_api.
			),
			'taps'        => array(
				'enabled' => true, // Count taps on phone, text and WhatsApp links (monthly totals only).
			),
			'privacy'     => array(
				'ip'             => 'anonymize', // anonymize | full | none.
				'retention_days' => 0, // 0 = keep forever.
				'delete_files'   => true,
			),
			'tracking'    => array(
				'enabled'         => false, // Opt-in: adds events to the site's own Google tags.
				'mode'            => 'auto', // auto | gtm | gtag | both.
				'ga4_event'       => 'generate_lead',
				'gtm_event'       => 'crizforms_submit',
				'ads_send_to'     => '',
				'taps'            => true, // Also send taps on phone, text and WhatsApp links (when tracking is on).
				'ads_tap_send_to' => '',
				'enhanced'        => false,
				'default_value'   => 0.0,
				'currency'        => 'USD',
				'debug'           => false,
			),
			'appearance'  => array(
				'form_style' => 'inherit', // inherit | compact | comfortable.
			),
			'advanced'    => array(
				'load_everywhere'  => false,
				'uninstall_delete' => false,
				'ip_source'        => 'auto', // auto | remote_addr.
			),
		);
	}

	/**
	 * All settings, decrypted.
	 *
	 * @return array
	 */
	public static function all() {
		if ( null === self::$cache ) {
			$stored = get_option( self::OPTION, array() );
			$stored = is_array( $stored ) ? $stored : array();
			$merged = self::merge( self::defaults(), $stored );
			foreach ( self::secrets() as $path ) {
				$value = self::dig( $merged, $path );
				self::put( $merged, $path, Crypto::decrypt( (string) $value ) );
			}
			self::$cache = $merged;
		}
		return self::$cache;
	}

	/**
	 * Read one value by dotted path, e.g. 'spam.provider'.
	 *
	 * @param string $path    Dotted path.
	 * @param mixed  $default Fallback.
	 * @return mixed
	 */
	public static function get( $path, $default = null ) {
		$value = self::dig( self::all(), $path );
		return null === $value ? $default : $value;
	}

	/**
	 * Settings safe to send to the admin UI: secrets are replaced with a "set" flag.
	 *
	 * @return array
	 */
	public static function for_admin() {
		$all = self::all();
		foreach ( self::secrets() as $path ) {
			$has = '' !== (string) self::dig( $all, $path );
			self::put( $all, $path, '' );
			self::put( $all, $path . '_set', $has );
		}
		return $all;
	}

	/**
	 * Update from admin input. Secrets left as null keep their stored value.
	 *
	 * @param array $input Partial settings.
	 * @return array Saved settings for admin.
	 */
	public static function update( array $input ) {
		$current  = self::all();
		$defaults = self::defaults();
		$secrets  = self::secrets();
		$next     = $current;

		foreach ( $defaults as $section => $keys ) {
			if ( empty( $input[ $section ] ) || ! is_array( $input[ $section ] ) ) {
				continue;
			}
			foreach ( $keys as $key => $default ) {
				if ( ! array_key_exists( $key, $input[ $section ] ) ) {
					continue;
				}
				$raw = $input[ $section ][ $key ];
				if ( null === $raw && in_array( $section . '.' . $key, $secrets, true ) ) {
					continue;
				}
				$next[ $section ][ $key ] = self::sanitize_value( $section . '.' . $key, $raw, $default );
			}
		}

		$to_store = $next;
		foreach ( $secrets as $path ) {
			self::put( $to_store, $path, Crypto::encrypt( (string) self::dig( $next, $path ) ) );
		}
		// Keep values of add-ons that aren't active right now (e.g. Pro while it's switched off),
		// so saving the free settings never wipes them. They're stored as they were (still encrypted).
		$stored = get_option( self::OPTION, array() );
		if ( is_array( $stored ) ) {
			$to_store = array_replace_recursive( $stored, $to_store );
		}
		update_option( self::OPTION, $to_store, false );
		self::$cache = null;
		return self::for_admin();
	}

	/**
	 * Sanitize one value according to the type of its default.
	 *
	 * @param string $path    Dotted path.
	 * @param mixed  $raw     Raw value.
	 * @param mixed  $default Default (type reference).
	 * @return mixed
	 */
	private static function sanitize_value( $path, $raw, $default ) {
		$enums = array(
			'spam.provider'        => array( 'turnstile', 'recaptcha', 'hcaptcha', 'none' ),
			'spam.fallback_mode'   => array( 'lenient', 'strict' ),
			'spam.pow_difficulty'  => array( 'low', 'medium', 'high' ),
			'mail.mailer'          => array( 'default', 'smtp' ),
			'mail.smtp_encryption' => array( 'none', 'ssl', 'tls' ),
			'attribution.consent'  => array( 'always', 'consent_api' ),
			'privacy.ip'           => array( 'anonymize', 'full', 'none' ),
			'appearance.form_style' => array( 'inherit', 'compact', 'comfortable' ),
			'tracking.mode'        => Tracking::MODES,
			'advanced.ip_source'   => array( 'auto', 'remote_addr' ),
		);
		/**
		 * Add-ons sanitize their own keys. Return null to fall back to the type-based rules below.
		 *
		 * @param mixed  $value   null.
		 * @param string $path    Dotted path.
		 * @param mixed  $raw     Raw value.
		 * @param mixed  $default Default.
		 */
		$custom = apply_filters( 'crizforms_settings_sanitize', null, $path, $raw, $default );
		if ( null !== $custom ) {
			return $custom;
		}
		switch ( $path ) {
			case 'tracking.ga4_event':
				return Tracking::event_name( $raw, 'generate_lead' );
			case 'tracking.gtm_event':
				return Tracking::event_name( $raw, 'crizforms_submit' );
			case 'tracking.ads_send_to':
			case 'tracking.ads_tap_send_to':
				return Tracking::send_to( $raw );
			case 'tracking.currency':
				$raw = strtoupper( trim( (string) $raw ) );
				return preg_match( '/^[A-Z]{3}$/', $raw ) ? $raw : 'USD';
			case 'tracking.default_value':
				return max( 0.0, round( (float) $raw, 2 ) );
		}
		if ( isset( $enums[ $path ] ) ) {
			return in_array( $raw, $enums[ $path ], true ) ? $raw : $default;
		}
		if ( is_bool( $default ) ) {
			return (bool) $raw;
		}
		if ( is_int( $default ) ) {
			return max( 0, (int) $raw );
		}
		if ( is_float( $default ) ) {
			return min( 1.0, max( 0.0, (float) $raw ) );
		}
		if ( in_array( $path, array( 'mail.from_email', 'mail.alert_email' ), true ) ) {
			return sanitize_email( (string) $raw );
		}
		if ( 'spam.blocklist' === $path ) {
			return sanitize_textarea_field( (string) $raw );
		}
		return sanitize_text_field( (string) $raw );
	}

	/**
	 * Recursive merge where stored values override defaults, but only for known keys.
	 *
	 * @param array $defaults Defaults.
	 * @param array $stored   Stored.
	 * @return array
	 */
	private static function merge( array $defaults, array $stored ) {
		foreach ( $defaults as $key => $value ) {
			if ( ! array_key_exists( $key, $stored ) ) {
				continue;
			}
			$defaults[ $key ] = ( is_array( $value ) && is_array( $stored[ $key ] ) )
				? self::merge( $value, $stored[ $key ] )
				: $stored[ $key ];
		}
		return $defaults;
	}

	/**
	 * Read a dotted path from an array.
	 *
	 * @param array  $data Data.
	 * @param string $path Path.
	 * @return mixed|null
	 */
	private static function dig( array $data, $path ) {
		foreach ( explode( '.', $path ) as $part ) {
			if ( ! is_array( $data ) || ! array_key_exists( $part, $data ) ) {
				return null;
			}
			$data = $data[ $part ];
		}
		return $data;
	}

	/**
	 * Write a dotted path (two levels) into an array.
	 *
	 * @param array  $data  Data (by reference).
	 * @param string $path  Path.
	 * @param mixed  $value Value.
	 */
	private static function put( array &$data, $path, $value ) {
		list( $section, $key ) = explode( '.', $path, 2 );
		$data[ $section ][ $key ] = $value;
	}

	/**
	 * Clear the request cache (used by tests and after updates).
	 */
	public static function flush() {
		self::$cache = null;
	}
}
