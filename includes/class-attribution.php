<?php
/**
 * Source / medium attribution: sanitize the browser payload and classify the channel.
 *
 * The browser (assets/js/attribution.js) records a first touch and a last touch.
 * A "touch" is a visit that arrived with campaign tags, a click ID or an external referrer.
 *
 * @package CrizForms
 */

namespace CrizForms;

defined( 'ABSPATH' ) || exit;

final class Attribution {

	const CLICK_IDS = array(
		'gclid'     => 'google_ads',
		'gbraid'    => 'google_ads',
		'wbraid'    => 'google_ads',
		'msclkid'   => 'microsoft_ads',
		'fbclid'    => 'meta',
		'ttclid'    => 'tiktok',
		'li_fat_id' => 'linkedin',
		'twclid'    => 'x',
	);

	const TOUCH_KEYS = array( 'source', 'medium', 'campaign', 'term', 'content', 'id', 'click_id_type', 'click_id', 'referrer', 'landing_page', 'ts' );

	/**
	 * Hosts, checked in order (AI before search, because gemini.google.com is not search).
	 *
	 * @var array<string,string[]>
	 */
	const HOSTS = array(
		'AI Assistants'  => array( 'chatgpt.com', 'chat.openai.com', 'perplexity.ai', 'gemini.google.com', 'copilot.microsoft.com', 'claude.ai', 'you.com', 'phind.com', 'meta.ai', 'chat.deepseek.com', 'grok.com', 'chat.mistral.ai' ),
		'Organic Search' => array( 'google.', 'bing.com', 'search.yahoo.', 'duckduckgo.com', 'baidu.com', 'yandex.', 'ecosia.org', 'search.brave.com', 'startpage.com', 'naver.com', 'qwant.com' ),
		'Organic Social' => array( 'facebook.com', 'fb.com', 'instagram.com', 'linkedin.com', 'lnkd.in', 't.co', 'twitter.com', 'x.com', 'pinterest.', 'reddit.com', 'youtube.com', 'tiktok.com', 'threads.net', 'bsky.app', 'whatsapp.com', 'quora.com', 'nextdoor.com' ),
	);

	/**
	 * Turn the JSON the browser sent into clean, bounded data.
	 *
	 * @param string $json Raw JSON from the hidden field.
	 * @return array{first:array,last:array,landing_page:string,referrer:string,conversion_page:string,page_title:string}
	 */
	public static function from_request( $json ) {
		$json = (string) $json;
		// Leaves room for add-on data (e.g. Pro's 50-page journey); anything bigger is junk.
		$data = strlen( $json ) <= 65536 ? json_decode( $json, true, 8 ) : null;
		$data = is_array( $data ) ? $data : array();

		list( $first, $last ) = array_values( self::touches( $data ) );

		$attr = array(
			'first'           => $first,
			'last'            => $last,
			'landing_page'    => self::url( $first['landing_page'] ),
			'referrer'        => self::url( $first['referrer'] ),
			'conversion_page' => self::url( isset( $data['conversion_page'] ) ? $data['conversion_page'] : '' ),
			'page_title'      => self::str( isset( $data['page_title'] ) ? $data['page_title'] : '', 190 ),
		);

		/**
		 * Add-ons add their own (sanitized) data, e.g. Criz Forms Pro's visitor journey.
		 * Extra keys are stored in the entry's attribution JSON. Core keys can't be replaced.
		 *
		 * @param array $attr Clean attribution.
		 * @param array $data Raw data the browser sent (untrusted).
		 */
		$extra = apply_filters( 'crizforms_attribution', $attr, $data );
		if ( is_array( $extra ) ) {
			foreach ( $extra as $key => $value ) {
				if ( is_string( $key ) && ! array_key_exists( $key, $attr ) && preg_match( '/^[a-z0-9_]{1,40}$/', $key ) ) {
					$attr[ $key ] = $value;
				}
			}
		}
		return $attr;
	}

	/**
	 * Clean first and last touch from the browser's { first, last, current }, with the
	 * same fallbacks as a form. No add-on filters run, so it's cheap (phone taps use it).
	 *
	 * @param array $data Raw data from CrizFormsAttribution.get() (untrusted).
	 * @return array{first:array,last:array}
	 */
	public static function touches( array $data ) {
		$first = self::touch( isset( $data['first'] ) ? $data['first'] : array() );
		$last  = self::touch( isset( $data['last'] ) ? $data['last'] : array() );
		$now   = self::touch( isset( $data['current'] ) ? $data['current'] : array() );

		// Storage blocked (no consent, private mode): fall back to what this page knows.
		if ( ! $first['source'] && $now['source'] ) {
			$first = $now;
		}
		if ( ! $last['source'] ) {
			$last = $now['source'] ? $now : $first;
		}
		if ( ! $first['source'] ) {
			$first = array_merge( $first, array( 'source' => '(direct)', 'medium' => '(none)' ) );
		}
		if ( ! $last['source'] ) {
			$last = $first;
		}
		return array(
			'first' => $first,
			'last'  => $last,
		);
	}

	/**
	 * Normalize one touch.
	 *
	 * @param mixed $raw Raw touch.
	 * @return array
	 */
	private static function touch( $raw ) {
		$raw = is_array( $raw ) ? $raw : array();
		$out = array();
		foreach ( self::TOUCH_KEYS as $key ) {
			$value = isset( $raw[ $key ] ) ? $raw[ $key ] : '';
			if ( in_array( $key, array( 'referrer', 'landing_page' ), true ) ) {
				$out[ $key ] = self::url( $value );
			} elseif ( 'ts' === $key ) {
				$out[ $key ] = absint( $value );
			} elseif ( 'click_id_type' === $key ) {
				$out[ $key ] = in_array( $value, self::CLICK_IDS, true ) ? (string) $value : '';
			} else {
				$out[ $key ] = self::str( $value, 'click_id' === $key ? 255 : 190 );
			}
		}
		$out['source'] = strtolower( $out['source'] );
		$out['medium'] = strtolower( $out['medium'] );
		return $out;
	}

	/**
	 * Classify a touch into a channel.
	 *
	 * @param array $touch Touch.
	 * @return string
	 */
	public static function channel( array $touch ) {
		$source = isset( $touch['source'] ) ? strtolower( (string) $touch['source'] ) : '';
		$medium = isset( $touch['medium'] ) ? strtolower( (string) $touch['medium'] ) : '';
		$click  = isset( $touch['click_id_type'] ) ? (string) $touch['click_id_type'] : '';
		$host   = self::host( isset( $touch['referrer'] ) ? $touch['referrer'] : '' );
		if ( ! $host && false !== strpos( $source, '.' ) ) {
			$host = $source;
		}

		if ( in_array( $click, array( 'google_ads', 'microsoft_ads' ), true ) ) {
			return 'Paid Search';
		}
		if ( preg_match( '/^(cpc|ppc|paid|paidsearch|paid_search|sem)$/', $medium ) ) {
			return ( self::is_host( $host, 'Organic Social' ) || self::is_source( $source, 'Organic Social' ) ) ? 'Paid Social' : 'Paid Search';
		}
		if ( preg_match( '/^(paid_social|paidsocial|social_paid|paid-social)$/', $medium ) || in_array( $click, array( 'meta', 'tiktok', 'linkedin', 'x' ), true ) && preg_match( '/paid|cpc|ad/', $medium ) ) {
			return 'Paid Social';
		}
		if ( preg_match( '/^(display|banner|cpm|programmatic)$/', $medium ) ) {
			return 'Display';
		}
		if ( preg_match( '/^(e-?mail|newsletter)$/', $medium ) || 'newsletter' === $source ) {
			return 'Email';
		}
		if ( 'affiliate' === $medium ) {
			return 'Affiliate';
		}
		if ( in_array( $medium, array( 'social', 'social-network', 'social_media', 'sm' ), true ) ) {
			return 'Organic Social';
		}
		foreach ( array_keys( self::HOSTS ) as $channel ) {
			if ( self::is_host( $host, $channel ) || self::is_source( $source, $channel ) ) {
				return $channel;
			}
		}
		if ( in_array( $click, array( 'meta', 'tiktok', 'linkedin', 'x' ), true ) ) {
			return 'Organic Social';
		}
		if ( 'organic' === $medium ) {
			return 'Organic Search';
		}
		if ( '(direct)' === $source || ( '' === $source && '' === $host ) ) {
			return 'Direct';
		}
		return 'Referral';
	}

	/**
	 * DB columns for an entry.
	 *
	 * @param array $attr Output of from_request().
	 * @return array
	 */
	public static function columns( array $attr ) {
		$first = $attr['first'];
		$last  = $attr['last'];
		$json = array(
			'first'         => $first,
			'last'          => $last,
			'first_channel' => self::channel( $first ),
			'last_channel'  => self::channel( $last ),
			'page_title'    => $attr['page_title'],
		);
		// Add-on data (see the crizforms_attribution filter).
		foreach ( $attr as $key => $value ) {
			if ( ! in_array( $key, array( 'first', 'last', 'landing_page', 'referrer', 'conversion_page', 'page_title' ), true ) && ! isset( $json[ $key ] ) ) {
				$json[ $key ] = $value;
			}
		}
		return array(
			'channel'         => self::channel( $last ),
			'first_source'    => $first['source'],
			'first_medium'    => $first['medium'],
			'first_campaign'  => $first['campaign'],
			'last_source'     => $last['source'],
			'last_medium'     => $last['medium'],
			'last_campaign'   => $last['campaign'],
			'click_id_type'   => $last['click_id_type'] ? $last['click_id_type'] : $first['click_id_type'],
			'landing_page'    => $attr['landing_page'],
			'referrer'        => $attr['referrer'],
			'conversion_page' => $attr['conversion_page'],
			'attribution'     => wp_json_encode( $json ),
		);
	}

	/**
	 * Does a host string belong to a channel's list?
	 *
	 * @param string $host    Host (or source).
	 * @param string $channel Channel.
	 * @return bool
	 */
	private static function is_host( $host, $channel ) {
		$host = strtolower( (string) $host );
		if ( '' === $host ) {
			return false;
		}
		foreach ( self::HOSTS[ $channel ] as $needle ) {
			if ( false !== strpos( $host, $needle ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Does a bare utm_source like "google" or "linkedin" belong to a channel?
	 *
	 * @param string $source  Source.
	 * @param string $channel Channel.
	 * @return bool
	 */
	private static function is_source( $source, $channel ) {
		$source = strtolower( trim( (string) $source ) );
		if ( '' === $source ) {
			return false;
		}
		if ( false !== strpos( $source, '.' ) ) {
			return self::is_host( $source, $channel );
		}
		foreach ( self::HOSTS[ $channel ] as $needle ) {
			$base = strtok( $needle, '.' );
			if ( strlen( $base ) >= 3 && $base === $source ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Host of a URL, without www.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function host( $url ) {
		$host = wp_parse_url( (string) $url, PHP_URL_HOST );
		return $host ? preg_replace( '/^www\./', '', strtolower( $host ) ) : '';
	}

	/**
	 * Bounded plain string.
	 *
	 * @param mixed $value Value.
	 * @param int   $max   Max length.
	 * @return string
	 */
	private static function str( $value, $max ) {
		return mb_substr( sanitize_text_field( is_scalar( $value ) ? (string) $value : '' ), 0, $max );
	}

	/**
	 * Bounded URL.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function url( $value ) {
		$value = is_scalar( $value ) ? (string) $value : '';
		return '' === $value ? '' : mb_substr( esc_url_raw( $value ), 0, 2000 );
	}
}
