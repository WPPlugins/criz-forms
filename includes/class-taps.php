<?php
/**
 * Phone taps: counts taps on phone, text and WhatsApp links by channel.
 *
 * Only monthly totals are stored, never anything about the visitor. A tap opens the
 * visitor's phone app; it doesn't prove the call was made. Taps aren't leads (there's
 * no one to follow up), so they never become inbox entries.
 *
 * @package CrizForms
 */

namespace CrizForms;

defined( 'ABSPATH' ) || exit;

final class Taps {

	const TYPES = array( 'call', 'text', 'whatsapp' );

	/** One non-autoloaded option per month: crizforms_taps_YYYYMM (site time zone). */
	const PREFIX = 'crizforms_taps_';

	/** The months that have an option, so old ones can be found and deleted. */
	const INDEX = 'crizforms_taps_index';

	/** Months kept, including the current one (two years plus this month, for year-over-year). */
	const KEEP_MONTHS = 25;

	/** Most distinct keys kept per month; later ones count under "(other)". */
	const CAPS = array(
		'source'   => 50,
		'campaign' => 50,
		'page'     => 50,
		'number'   => 20,
	);

	const OTHER = '(other)';

	/** The same visitor tapping the same number again within this time counts once. */
	const REPEAT_SECONDS = 1800;

	/** Most counted taps per visitor (IP) per hour. */
	const HOURLY_LIMIT = 20;

	/** Most counted taps per hour for the whole site (bounds floods from many addresses, and hosts where the visitor's IP isn't known). */
	const SITE_HOURLY_LIMIT = 300;

	/** Largest request body accepted (bytes). */
	const MAX_BODY = 16384;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ), 20 );
	}

	/**
	 * Count taps in Criz Forms?
	 *
	 * @return bool
	 */
	public static function counting() {
		return (bool) Settings::get( 'taps.enabled', true );
	}

	/**
	 * Send tap events to the site's Google tags? (Needs conversion tracking on.)
	 *
	 * @return bool
	 */
	public static function firing() {
		return (bool) Settings::get( 'tracking.enabled', false ) && (bool) Settings::get( 'tracking.taps', true );
	}

	/**
	 * Load the tap script on front-end pages.
	 */
	public static function enqueue() {
		if ( is_admin() || ( ! self::counting() && ! self::firing() ) ) {
			return;
		}
		/**
		 * Load the phone-tap script on this page? Return false to leave it off.
		 *
		 * @param bool $load Load it.
		 */
		if ( ! apply_filters( 'crizforms_taps_load', true ) ) {
			return;
		}
		if ( Settings::get( 'attribution.enabled', true ) && Settings::get( 'attribution.sitewide', true ) ) {
			// With site-wide tracking on, the visit's first and last touch give the channel. With it
			// off, taps.js reads only the current page's campaign tags and referrer, and stores nothing.
			Assets::enqueue_attribution();
		}
		wp_add_inline_script( 'crizforms-taps', 'window.CrizFormsTapsConfig=' . wp_json_encode( self::config() ) . ';', 'before' );
		wp_enqueue_script( 'crizforms-taps' );
	}

	/**
	 * What the browser script needs.
	 *
	 * @return array
	 */
	public static function config() {
		$value   = (float) Settings::get( 'tracking.default_value', 0 );
		$send_to = Tracking::send_to( Settings::get( 'tracking.ads_tap_send_to', '' ) );
		$ads     = null;
		if ( $send_to ) {
			$ads = array( 'send_to' => $send_to );
			if ( $value > 0 ) {
				$ads['value']    = round( $value, 2 );
				$ads['currency'] = (string) Settings::get( 'tracking.currency', 'USD' );
			}
		}
		$out = array(
			'count'     => self::counting(),
			// Attribution on: send this page's source when the site-wide script isn't loaded.
			'attr'      => (bool) Settings::get( 'attribution.enabled', true ),
			'url'       => esc_url_raw( rest_url( 'criz-forms/v1/tap' ) ),
			// Owners testing their own number shouldn't skew the counts (analytics still fire).
			'skip'      => is_user_logged_in() && current_user_can( Installer::CAP_MANAGE ),
			'fire'      => self::firing(),
			'mode'      => (string) Settings::get( 'tracking.mode', 'auto' ),
			'gtm_event' => 'crizforms_tap',
			'ads'       => $ads,
			'debug'     => (bool) Settings::get( 'tracking.debug', false ),
		);
		/**
		 * Filter the phone-tap script settings.
		 *
		 * @param array $out Settings.
		 */
		return apply_filters( 'crizforms_taps_config', $out );
	}

	/**
	 * Public route.
	 */
	public static function routes() {
		register_rest_route(
			'criz-forms/v1',
			'/tap',
			array(
				'methods'             => 'POST',
				// Public on purpose, like /submit: visitors' browsers report taps, and pages are often cached,
				// so there's no nonce. A fake request can only add to the counts: record() limits repeats,
				// each visitor's taps an hour (an IPv6 /64 counts as one) and the whole site's, and a full
				// list keeps every key seen more than once. Every outcome gets the same reply.
				'permission_callback' => '__return_true',
				'callback'            => array( __CLASS__, 'rest_tap' ),
			)
		);
	}

	/**
	 * POST /tap — count one tap. The body is text/plain JSON (sendBeacon needs no preflight then).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function rest_tap( $request ) {
		$status = 200;
		if ( ! self::counting() ) {
			$out    = array( 'counted' => false, 'reason' => 'off' );
			$status = 404;
		} elseif ( ! self::same_site( (string) $request->get_header( 'origin' ) ) ) {
			$out    = array( 'counted' => false, 'reason' => 'origin' );
			$status = 403;
		} else {
			$raw  = (string) $request->get_body();
			$data = strlen( $raw ) <= self::MAX_BODY ? json_decode( $raw, true, 8 ) : null;
			if ( ! is_array( $data ) ) {
				$out    = array( 'counted' => false, 'reason' => 'invalid' );
				$status = 400;
			} else {
				$result = self::record( $data, Privacy::client_ip(), (string) $request->get_header( 'user_agent' ) );
				if ( 'invalid' === $result['reason'] ) {
					$out    = array( 'counted' => false, 'reason' => 'invalid' );
					$status = 400;
				} else {
					// Counted, repeat, limit or bot all get the same reply, so nobody can ask whether
					// someone on the same connection tapped a number recently.
					$out = array( 'ok' => true );
				}
			}
		}
		$response = new \WP_REST_Response( $out, $status );
		$response->header( 'Cache-Control', 'no-store, max-age=0' );
		return $response;
	}

	/**
	 * Browsers send an Origin header with a POST; when there is one, it must be this site.
	 *
	 * @param string $origin Origin header ('' when the browser didn't send one).
	 * @return bool
	 */
	public static function same_site( $origin ) {
		$origin = trim( $origin );
		if ( '' === $origin ) {
			return true;
		}
		$host = strtolower( (string) wp_parse_url( $origin, PHP_URL_HOST ) );
		if ( '' === $host ) {
			return false;
		}
		$strip = function ( $h ) {
			return preg_replace( '/^www\./', '', strtolower( (string) $h ) );
		};
		foreach ( array( home_url( '/' ), site_url( '/' ) ) as $url ) {
			if ( $strip( wp_parse_url( $url, PHP_URL_HOST ) ) === $strip( $host ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Count one tap.
	 *
	 * @param array    $data Decoded body: type, number, page, device, attr (all untrusted).
	 * @param string   $ip   Visitor IP (only used, hashed, for repeat and hourly limits).
	 * @param string   $ua   User agent.
	 * @param int|null $now  Timestamp (tests).
	 * @return array{counted:bool,reason:string,channel?:string}
	 */
	public static function record( array $data, $ip, $ua, $now = null ) {
		$now    = null === $now ? time() : (int) $now;
		$type   = isset( $data['type'] ) && in_array( $data['type'], self::TYPES, true ) ? $data['type'] : '';
		$number = self::number( isset( $data['number'] ) ? $data['number'] : '' );
		if ( '' === $type || '' === $number ) {
			return array( 'counted' => false, 'reason' => 'invalid' );
		}
		if ( self::is_bot( $ua ) ) {
			return array( 'counted' => false, 'reason' => 'bot' );
		}

		$visitor = self::visitor( $ip );
		$keys    = array();
		if ( '' !== $visitor ) {
			$repeat_key = 'crizforms_tap_r_' . substr( Crypto::sign( 'tap|' . $visitor . '|' . $type . '|' . $number ), 0, 32 );
			$last       = get_transient( $repeat_key );
			if ( is_numeric( $last ) && $now - (int) $last < self::REPEAT_SECONDS ) {
				return array( 'counted' => false, 'reason' => 'repeat' );
			}
			$keys['visitor'] = array( 'crizforms_tap_l_' . substr( Crypto::sign( 'tap|' . $visitor ), 0, 32 ), self::HOURLY_LIMIT );
		}
		/**
		 * Most counted taps per hour for the whole site.
		 *
		 * @param int $limit Taps.
		 */
		$keys['site'] = array( 'crizforms_tap_site', max( 1, (int) apply_filters( 'crizforms_taps_site_hourly_limit', self::SITE_HOURLY_LIMIT ) ) );
		$states       = array();
		foreach ( $keys as $which => $key ) {
			$state = get_transient( $key[0] );
			if ( ! is_array( $state ) || ! isset( $state['n'], $state['start'] ) || $now - (int) $state['start'] >= HOUR_IN_SECONDS ) {
				$state = array( 'n' => 0, 'start' => $now );
			}
			if ( $state['n'] >= $key[1] ) {
				return array( 'counted' => false, 'reason' => 'limit' );
			}
			$states[ $which ] = $state;
		}
		foreach ( $keys as $which => $key ) {
			$state = $states[ $which ];
			++$state['n'];
			set_transient( $key[0], $state, max( 60, HOUR_IN_SECONDS - ( $now - (int) $state['start'] ) ) );
		}
		if ( isset( $repeat_key ) ) {
			set_transient( $repeat_key, $now, self::REPEAT_SECONDS );
		}

		// Channel from the last touch, exactly like a form. Attribution off: Unknown.
		$attr    = isset( $data['attr'] ) && is_array( $data['attr'] ) ? $data['attr'] : null;
		$channel = '';
		$source  = '';
		$camp    = '';
		if ( null !== $attr ) {
			$touch   = Attribution::touches( $attr )['last'];
			$channel = Attribution::channel( $touch );
			$source  = self::text( $touch['source'], 80 ) . ' / ' . ( '' !== $touch['medium'] ? self::text( $touch['medium'], 40 ) : '(none)' );
			$camp    = $touch['campaign'];
		}
		$device = isset( $data['device'] ) && in_array( $data['device'], array( 'mobile', 'desktop' ), true ) ? $data['device'] : 'unknown';

		$month = wp_date( 'Ym', $now );
		$m     = self::month( $month );
		++$m['total'];
		++$m['type'][ $type ];
		self::bump_typed( $m['channel'], '' !== $channel ? $channel : 'Unknown', $type, 0 );
		self::bump_typed( $m['number'], $number, $type, self::CAPS['number'] );
		self::bump( $m['source'], $source, self::CAPS['source'] );
		self::bump( $m['campaign'], self::text( $camp, 100 ), self::CAPS['campaign'] );
		self::bump( $m['page'], self::page( isset( $data['page'] ) ? $data['page'] : '' ), self::CAPS['page'] );
		self::bump( $m['device'], $device, 0 );
		self::bump( $m['day'], (string) (int) wp_date( 'j', $now ), 0 );
		self::save( $month, $m, $now );

		/**
		 * A tap was counted.
		 *
		 * @param string $type    call | text | whatsapp.
		 * @param string $number  The number tapped (the business's, not the visitor's).
		 * @param string $channel Marketing channel ('' when attribution is off).
		 */
		do_action( 'crizforms_tap_counted', $type, $number, $channel );

		return array(
			'counted' => true,
			'reason'  => '',
			'channel' => $channel,
		);
	}

	/**
	 * Who the limits apply to: an IPv4 address, or an IPv6 address's /64 (one home or office
	 * network gets a whole /64, so a single address would be too easy to change).
	 *
	 * @param string $ip IP address.
	 * @return string '' when unknown.
	 */
	public static function visitor( $ip ) {
		$ip = trim( (string) $ip );
		if ( '' === $ip ) {
			return '';
		}
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			$packed = inet_pton( $ip );
			return false === $packed ? $ip : bin2hex( substr( $packed, 0, 8 ) ) . '::/64';
		}
		return $ip;
	}

	/**
	 * The tapped number: E.164 when we can tell (+13135550100), else its digits.
	 *
	 * @param mixed $raw Raw.
	 * @return string '' when it isn't a plausible phone number.
	 */
	public static function number( $raw ) {
		$raw    = is_scalar( $raw ) ? trim( (string) $raw ) : '';
		$digits = preg_replace( '/\D+/', '', $raw );
		if ( strlen( $digits ) < 3 || strlen( $digits ) > 15 ) {
			return '';
		}
		$e164 = Tracking::phone_e164( $raw );
		if ( '' !== $e164 ) {
			return $e164;
		}
		return ( 0 === strpos( $raw, '+' ) ? '+' : '' ) . $digits;
	}

	/**
	 * Crawlers, uptime checkers and headless browsers aren't visitors.
	 *
	 * @param string $ua User agent.
	 * @return bool
	 */
	public static function is_bot( $ua ) {
		$ua = trim( (string) $ua );
		return '' === $ua || (bool) preg_match( '/(?<!cu)bot\b|crawl|spider|slurp|headless|lighthouse|pingdom|uptime|facebookexternalhit|python-requests|curl\/|wget/i', $ua );
	}

	/**
	 * A page path: no host, query or fragment.
	 *
	 * @param mixed $raw Raw.
	 * @return string
	 */
	public static function page( $raw ) {
		$raw  = is_scalar( $raw ) ? (string) $raw : '';
		$path = (string) wp_parse_url( $raw, PHP_URL_PATH );
		$path = '/' . ltrim( $path, '/' );
		return self::text( $path, 190 );
	}

	/**
	 * Printable text, cut to a length.
	 *
	 * @param mixed $raw Raw.
	 * @param int   $max Characters.
	 * @return string
	 */
	private static function text( $raw, $max ) {
		$raw = is_scalar( $raw ) ? (string) $raw : '';
		$raw = trim( preg_replace( '/[\x00-\x1F\x7F<>"]+/u', '', $raw ) );
		// An email address in a page path or campaign name (…/search/jane@…, utm_campaign=jane@…)
		// isn't kept.
		$raw = (string) preg_replace( '/[^\s\/?=&@]+(?:@|%40)[^\s\/?=&@]+\.[a-z]{2,}/i', '[email]', $raw );
		return function_exists( 'mb_substr' ) ? mb_substr( $raw, 0, $max ) : substr( $raw, 0, $max );
	}

	/**
	 * Add one to a key, with a cap on distinct keys.
	 *
	 * @param array  $list Counts.
	 * @param string $key  Key ('' is skipped).
	 * @param int    $cap  Most keys (0 = no cap).
	 */
	private static function bump( array &$list, $key, $cap ) {
		$key = (string) $key;
		if ( '' === $key ) {
			return;
		}
		if ( $cap && ! isset( $list[ $key ] ) && count( array_diff_key( $list, array( self::OTHER => 0 ) ) ) >= $cap ) {
			$key = self::make_room( $list, $key, function ( $v ) {
				return (int) $v;
			} );
		}
		$list[ $key ] = ( isset( $list[ $key ] ) ? (int) $list[ $key ] : 0 ) + 1;
	}

	/**
	 * Add one to a key's count for a type.
	 *
	 * @param array  $list Key → { call, text, whatsapp }.
	 * @param string $key  Key.
	 * @param string $type Type.
	 * @param int    $cap  Most keys (0 = no cap).
	 */
	private static function bump_typed( array &$list, $key, $type, $cap ) {
		$key = (string) $key;
		if ( $cap && ! isset( $list[ $key ] ) && count( array_diff_key( $list, array( self::OTHER => 0 ) ) ) >= $cap ) {
			$key = self::make_room( $list, $key, function ( $v ) {
				return is_array( $v ) ? array_sum( array_map( 'intval', $v ) ) : 0;
			} );
		}
		if ( ! isset( $list[ $key ] ) || ! is_array( $list[ $key ] ) ) {
			$list[ $key ] = array_fill_keys( self::TYPES, 0 );
		}
		$list[ $key ][ $type ] = ( isset( $list[ $key ][ $type ] ) ? (int) $list[ $key ][ $type ] : 0 ) + 1;
	}

	/**
	 * A full list gets a new key only by pushing out a key seen just once (its count moves to
	 * "(other)"). Keys seen twice or more keep their row, so a burst of made-up values can't push
	 * a real number, page or campaign out of the report.
	 *
	 * @param array    $list  Counts.
	 * @param string   $key   New key.
	 * @param callable $count Count of a stored value.
	 * @return string The key to add to: $key, or "(other)".
	 */
	private static function make_room( array &$list, $key, $count ) {
		$victim = null;
		foreach ( $list as $k => $v ) {
			if ( self::OTHER !== (string) $k && $count( $v ) <= 1 ) {
				$victim = (string) $k;
				break;
			}
		}
		if ( null === $victim ) {
			return self::OTHER;
		}
		$moved = $list[ $victim ];
		unset( $list[ $victim ] );
		if ( is_array( $moved ) ) {
			if ( ! isset( $list[ self::OTHER ] ) || ! is_array( $list[ self::OTHER ] ) ) {
				$list[ self::OTHER ] = array_fill_keys( self::TYPES, 0 );
			}
			foreach ( self::TYPES as $t ) {
				$list[ self::OTHER ][ $t ] += isset( $moved[ $t ] ) ? (int) $moved[ $t ] : 0;
			}
		} else {
			$list[ self::OTHER ] = ( isset( $list[ self::OTHER ] ) ? (int) $list[ self::OTHER ] : 0 ) + (int) $moved;
		}
		return $key;
	}

	/**
	 * A month's stored counts, with every key present.
	 *
	 * @param string $month YYYYMM.
	 * @return array
	 */
	public static function month( $month ) {
		$empty  = array(
			'v'        => 1,
			'total'    => 0,
			'type'     => array_fill_keys( self::TYPES, 0 ),
			'channel'  => array(),
			'number'   => array(),
			'source'   => array(),
			'campaign' => array(),
			'page'     => array(),
			'device'   => array(),
			'day'      => array(),
		);
		$stored = preg_match( '/^\d{6}$/', (string) $month ) ? get_option( self::PREFIX . $month, array() ) : array();
		if ( ! is_array( $stored ) ) {
			return $empty;
		}
		foreach ( $empty as $key => $default ) {
			if ( isset( $stored[ $key ] ) && gettype( $stored[ $key ] ) === gettype( $default ) ) {
				$empty[ $key ] = is_array( $default ) ? array_replace( $default, $stored[ $key ] ) : $stored[ $key ];
			}
		}
		return $empty;
	}

	/**
	 * Store a month (not autoloaded). A new month joins the index, and months past
	 * KEEP_MONTHS are deleted.
	 *
	 * @param string $month YYYYMM.
	 * @param array  $data  Counts.
	 * @param int    $now   Timestamp.
	 */
	private static function save( $month, array $data, $now ) {
		update_option( self::PREFIX . $month, $data, false );
		$index = self::index();
		if ( in_array( $month, $index, true ) ) {
			return;
		}
		$index[] = $month;
		$oldest  = self::shift( wp_date( 'Ym', $now ), -( self::KEEP_MONTHS - 1 ) );
		$keep    = array();
		foreach ( $index as $m ) {
			if ( $m < $oldest ) {
				delete_option( self::PREFIX . $m );
			} else {
				$keep[] = $m;
			}
		}
		sort( $keep );
		update_option( self::INDEX, $keep, false );
	}

	/**
	 * Months with counts, oldest first.
	 *
	 * @return string[]
	 */
	public static function index() {
		$index = get_option( self::INDEX, array() );
		$index = is_array( $index ) ? $index : array();
		return array_values(
			array_filter(
				array_map( 'strval', $index ),
				function ( $m ) {
					return (bool) preg_match( '/^\d{6}$/', $m );
				}
			)
		);
	}

	/**
	 * YYYYMM plus or minus some months.
	 *
	 * @param string $month YYYYMM.
	 * @param int    $by    Months.
	 * @return string
	 */
	public static function shift( $month, $by ) {
		$n = (int) substr( $month, 0, 4 ) * 12 + ( (int) substr( $month, 4, 2 ) - 1 ) + (int) $by;
		return sprintf( '%04d%02d', intdiv( $n, 12 ), $n % 12 + 1 );
	}

	/**
	 * This month's total (inbox sidebar).
	 *
	 * @return int
	 */
	public static function total() {
		return (int) self::month( wp_date( 'Ym' ) )['total'];
	}

	/**
	 * A month's counts as sorted rows for the inbox.
	 *
	 * @param string $month YYYYMM ('' = this month).
	 * @return array
	 */
	public static function report( $month = '' ) {
		$current = wp_date( 'Ym' );
		$month   = preg_match( '/^\d{6}$/', (string) $month ) ? (string) $month : $current;
		$m       = self::month( $month );
		$months  = self::index();
		$months[] = $current;
		$months   = array_values( array_unique( $months ) );
		rsort( $months );

		$days = array();
		foreach ( $m['day'] as $day => $n ) {
			$days[] = array(
				'day'   => (int) $day,
				'total' => (int) $n,
			);
		}
		usort(
			$days,
			function ( $a, $b ) {
				return $a['day'] - $b['day'];
			}
		);

		return array(
			'enabled'  => self::counting(),
			'month'    => $month,
			'months'   => $months,
			'total'    => (int) $m['total'],
			'type'     => array_map( 'intval', $m['type'] ),
			'channel'  => self::typed_rows( $m['channel'] ),
			'number'   => self::typed_rows( $m['number'] ),
			'source'   => self::rows( $m['source'] ),
			'campaign' => self::rows( $m['campaign'] ),
			'page'     => self::rows( $m['page'] ),
			'device'   => array_map( 'intval', $m['device'] ),
			'day'      => $days,
		);
	}

	/**
	 * { key: n } → [ { name, total } ], largest first ("(other)" last).
	 *
	 * @param array $list Counts.
	 * @return array
	 */
	private static function rows( array $list ) {
		$rows = array();
		foreach ( $list as $name => $n ) {
			$rows[] = array(
				'name'  => (string) $name,
				'total' => (int) $n,
			);
		}
		return self::sort_rows( $rows );
	}

	/**
	 * { key: { call, text, whatsapp } } → [ { name, call, text, whatsapp, total } ].
	 *
	 * @param array $list Counts.
	 * @return array
	 */
	private static function typed_rows( array $list ) {
		$rows = array();
		foreach ( $list as $name => $counts ) {
			$row   = array( 'name' => (string) $name );
			$total = 0;
			foreach ( self::TYPES as $type ) {
				$row[ $type ] = is_array( $counts ) && isset( $counts[ $type ] ) ? (int) $counts[ $type ] : 0;
				$total       += $row[ $type ];
			}
			$row['total'] = $total;
			$rows[]       = $row;
		}
		return self::sort_rows( $rows );
	}

	/**
	 * Largest first, "(other)" last, then by name.
	 *
	 * @param array $rows Rows.
	 * @return array
	 */
	private static function sort_rows( array $rows ) {
		usort(
			$rows,
			function ( $a, $b ) {
				$ao = self::OTHER === $a['name'];
				$bo = self::OTHER === $b['name'];
				if ( $ao !== $bo ) {
					return $ao ? 1 : -1;
				}
				if ( $a['total'] !== $b['total'] ) {
					return $b['total'] - $a['total'];
				}
				return strcmp( $a['name'], $b['name'] );
			}
		);
		return $rows;
	}

	/**
	 * Delete every month (uninstall, tests).
	 */
	public static function delete_all() {
		foreach ( self::index() as $m ) {
			delete_option( self::PREFIX . $m );
		}
		delete_option( self::INDEX );
	}
}
