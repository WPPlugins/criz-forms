<?php
/**
 * Conversion tracking for Google Analytics 4, Google Tag Manager and Google Ads.
 *
 * The server decides what to send, so spam never counts as a conversion and
 * nothing is sent when tracking is off. The browser (form.js) fires it and
 * waits for the tags before redirecting, so redirects don't lose conversions.
 *
 * @package CrizForms
 */

namespace CrizForms;

defined( 'ABSPATH' ) || exit;

/**
 * Tracking.
 */
class Tracking {

	const MODES = array( 'auto', 'gtm', 'gtag', 'both' );

	/**
	 * What the browser should fire for a saved, non-spam entry.
	 *
	 * @param array $form     Form (id, title, config).
	 * @param int   $entry_id Entry ID (0 if the DB write failed; still a real lead).
	 * @param array $values   Sanitized values.
	 * @param array $attr     Attribution from Attribution::from_request().
	 * @return array|null
	 */
	public static function payload( array $form, $entry_id, array $values, array $attr = array() ) {
		$s = isset( $form['config']['settings'] ) ? $form['config']['settings'] : array();
		if ( ! Settings::get( 'tracking.enabled', false ) || ( isset( $s['track'] ) && false === $s['track'] ) ) {
			return null;
		}

		$value    = isset( $s['lead_value'] ) && null !== $s['lead_value'] && '' !== $s['lead_value'] ? (float) $s['lead_value'] : (float) Settings::get( 'tracking.default_value', 0 );
		$currency = (string) Settings::get( 'tracking.currency', 'USD' );
		$lead_id  = $entry_id ? 'cz-' . (int) $entry_id : '';

		// Safe reporting parameters only: no names, emails or answers go to Analytics.
		$params = array(
			'form_id'     => (string) $form['id'],
			'form_name'   => (string) $form['title'],
			'lead_source' => (string) $form['title'],
		);
		if ( $lead_id ) {
			$params['lead_id'] = $lead_id;
		}
		if ( $value > 0 ) {
			$params['value']    = round( $value, 2 );
			$params['currency'] = $currency;
		}

		$send_to = isset( $s['ads_send_to'] ) && '' !== (string) $s['ads_send_to'] ? self::send_to( $s['ads_send_to'] ) : self::send_to( Settings::get( 'tracking.ads_send_to', '' ) );
		$ads     = $send_to ? array_filter(
			array(
				'send_to'        => $send_to,
				'value'          => $value > 0 ? round( $value, 2 ) : null,
				'currency'       => $value > 0 ? $currency : null,
				'transaction_id' => $lead_id ? $lead_id : null, // Google Ads drops duplicates with the same ID.
			),
			function ( $v ) {
				return null !== $v;
			}
		) : null;

		$out = array(
			'mode'      => Settings::get( 'tracking.mode', 'auto' ),
			'ga4_event' => (string) Settings::get( 'tracking.ga4_event', 'generate_lead' ),
			'gtm_event' => (string) Settings::get( 'tracking.gtm_event', 'crizforms_submit' ),
			'params'    => $params,
			'channel'   => isset( $attr['last'] ) ? Attribution::channel( $attr['last'] ) : '',
			'ads'       => $ads,
			'user_data' => Settings::get( 'tracking.enhanced', false ) ? self::user_data( $form['config'], $values ) : null,
			'timeout'   => 1500,
			'debug'     => (bool) Settings::get( 'tracking.debug', false ),
		);

		/**
		 * Filter the conversion payload sent to the browser.
		 *
		 * @param array $out      Payload.
		 * @param array $form     Form.
		 * @param int   $entry_id Entry ID.
		 * @param array $values   Values.
		 */
		return apply_filters( 'crizforms_tracking_payload', $out, $form, $entry_id, $values );
	}

	/**
	 * Email and phone for Google Ads enhanced conversions (only when the site owner turns it on).
	 *
	 * @param array $config Form config.
	 * @param array $values Values.
	 * @return array|null
	 */
	public static function user_data( array $config, array $values ) {
		$email = '';
		$phone = '';
		foreach ( $config['fields'] as $f ) {
			if ( ! isset( $values[ $f['name'] ] ) || ! empty( $f['encrypt'] ) ) {
				continue; // Encrypted fields are sensitive by definition: never send them.
			}
			if ( 'email' === $f['type'] && '' === $email && is_email( $values[ $f['name'] ] ) ) {
				$email = strtolower( trim( $values[ $f['name'] ] ) );
			}
			if ( 'tel' === $f['type'] && '' === $phone ) {
				$phone = self::phone_e164( $values[ $f['name'] ] );
			}
		}
		$data = array_filter(
			array(
				'email'        => $email,
				'phone_number' => $phone,
			)
		);
		return $data ? $data : null;
	}

	/**
	 * Normalize a phone number to E.164 (+15555550100), or '' if we can't be sure.
	 *
	 * @param string $raw Phone as typed.
	 * @return string
	 */
	public static function phone_e164( $raw ) {
		$raw    = trim( (string) $raw );
		$digits = preg_replace( '/\D+/', '', $raw );
		if ( '' === $digits ) {
			return '';
		}
		if ( 0 === strpos( $raw, '+' ) || 0 === strpos( $raw, '00' ) ) {
			$digits = 0 === strpos( $raw, '00' ) ? substr( $digits, 2 ) : $digits;
			return strlen( $digits ) >= 8 && strlen( $digits ) <= 15 ? '+' . $digits : '';
		}
		// No country code typed: only assume +1 for North American sites.
		if ( in_array( get_locale(), array( 'en_US', 'en_CA', 'fr_CA', 'es_US' ), true ) ) {
			if ( 10 === strlen( $digits ) ) {
				return '+1' . $digits;
			}
			if ( 11 === strlen( $digits ) && '1' === $digits[0] ) {
				return '+' . $digits;
			}
		}
		return '';
	}

	/**
	 * Valid GA4 / dataLayer event name, or the default.
	 *
	 * @param mixed  $raw     Raw.
	 * @param string $default Default.
	 * @return string
	 */
	public static function event_name( $raw, $default ) {
		$raw = trim( (string) $raw );
		return preg_match( '/^[A-Za-z][A-Za-z0-9_]{0,39}$/', $raw ) ? $raw : $default;
	}

	/**
	 * Google Ads "send_to" (AW-123456789/AbC-D_efG), or ''.
	 *
	 * @param mixed $raw Raw.
	 * @return string
	 */
	public static function send_to( $raw ) {
		$raw = trim( (string) $raw );
		return preg_match( '#^AW-\d{6,15}/[A-Za-z0-9_\-]{4,64}$#', $raw ) ? $raw : '';
	}
}
