<?php
/**
 * Addresses typed into one box: split a US address into its parts and check it's complete.
 *
 * The entry keeps exactly what the visitor typed; the parts are worked out when they're needed
 * (display, merge tags, exports, CRMs), so older and imported entries work too. The same rules run
 * in the browser (form.js, CrizForms.address) for the inline hint; this is the source of truth.
 *
 * @package CrizForms
 */

namespace CrizForms;

defined( 'ABSPATH' ) || exit;

final class Address {

	/** Longest address accepted. */
	const MAX_LENGTH = 300;

	/** US states, DC, territories and military "states", by USPS code. */
	const STATES = array(
		'AL' => 'Alabama',
		'AK' => 'Alaska',
		'AZ' => 'Arizona',
		'AR' => 'Arkansas',
		'CA' => 'California',
		'CO' => 'Colorado',
		'CT' => 'Connecticut',
		'DE' => 'Delaware',
		'DC' => 'District of Columbia',
		'FL' => 'Florida',
		'GA' => 'Georgia',
		'HI' => 'Hawaii',
		'ID' => 'Idaho',
		'IL' => 'Illinois',
		'IN' => 'Indiana',
		'IA' => 'Iowa',
		'KS' => 'Kansas',
		'KY' => 'Kentucky',
		'LA' => 'Louisiana',
		'ME' => 'Maine',
		'MD' => 'Maryland',
		'MA' => 'Massachusetts',
		'MI' => 'Michigan',
		'MN' => 'Minnesota',
		'MS' => 'Mississippi',
		'MO' => 'Missouri',
		'MT' => 'Montana',
		'NE' => 'Nebraska',
		'NV' => 'Nevada',
		'NH' => 'New Hampshire',
		'NJ' => 'New Jersey',
		'NM' => 'New Mexico',
		'NY' => 'New York',
		'NC' => 'North Carolina',
		'ND' => 'North Dakota',
		'OH' => 'Ohio',
		'OK' => 'Oklahoma',
		'OR' => 'Oregon',
		'PA' => 'Pennsylvania',
		'RI' => 'Rhode Island',
		'SC' => 'South Carolina',
		'SD' => 'South Dakota',
		'TN' => 'Tennessee',
		'TX' => 'Texas',
		'UT' => 'Utah',
		'VT' => 'Vermont',
		'VA' => 'Virginia',
		'WA' => 'Washington',
		'WV' => 'West Virginia',
		'WI' => 'Wisconsin',
		'WY' => 'Wyoming',
		'PR' => 'Puerto Rico',
		'VI' => 'Virgin Islands',
		'GU' => 'Guam',
		'AS' => 'American Samoa',
		'MP' => 'Northern Mariana Islands',
		'AA' => 'Armed Forces Americas',
		'AE' => 'Armed Forces Europe',
		'AP' => 'Armed Forces Pacific',
	);

	/** Street suffixes (USPS abbreviations and the common full words). */
	const SUFFIXES = array(
		'aly', 'alley', 'ave', 'av', 'avenue', 'bnd', 'bend', 'blvd', 'boulevard', 'byp', 'bypass',
		'cir', 'circle', 'ct', 'court', 'cv', 'cove', 'dr', 'drive', 'expy', 'expressway', 'fwy',
		'freeway', 'hwy', 'highway', 'holw', 'hollow', 'hts', 'heights', 'ln', 'lane', 'loop', 'mnr',
		'manor', 'pass', 'path', 'pike', 'pkwy', 'parkway', 'pl', 'place', 'plz', 'plaza', 'pt',
		'point', 'rd', 'road', 'row', 'run', 'sq', 'square', 'st', 'street', 'ter', 'terrace',
		'tpke', 'turnpike', 'trl', 'trail', 'way', 'xing', 'crossing',
	);

	/** Second-line words: "Apt 4B", "Suite 300", "#12". */
	const UNITS = 'apt|apartment|unit|ste|suite|fl|floor|rm|room|bldg|building|lot|spc|space|trlr|trailer|dept|department|ofc|office';

	/** A unit's number or letter: "4B", "300", "12-A", "B4", "A" (not a word like "Park"). */
	const UNIT_VALUE = '(?:[A-Za-z]?\d[A-Za-z0-9\-]*|[A-Za-z])';

	/** Directions after a street suffix ("NW"). */
	const DIRECTIONS = 'n|s|e|w|ne|nw|se|sw|north|south|east|west';

	/**
	 * Split an address into parts. Parts it can't find are ''.
	 *
	 * @param string $text Address as typed.
	 * @return array{street:string,unit:string,city:string,state:string,zip:string,country:string,split:bool}
	 *         split is false when the city couldn't be told apart from the street (no commas and no
	 *         street suffix): then street holds both and city is ''.
	 */
	public static function parse( $text ) {
		$parts = array(
			'street'  => '',
			'unit'    => '',
			'city'    => '',
			'state'   => '',
			'zip'     => '',
			'country' => '',
			'split'   => true,
		);
		$s     = self::tidy( $text );
		if ( '' === $s ) {
			return $parts;
		}

		// Country at the end ("…, USA").
		$s = preg_replace( '/[\s,]+(?:u\.?s\.?a?\.?|united\s+states(?:\s+of\s+america)?)$/i', '', $s );

		// ZIP: 5 digits, or ZIP+4 (with or without the dash), at the end.
		if ( preg_match( '/(?:^|[\s,])(\d{5})(?:-?(\d{4}))?$/', $s, $m, PREG_OFFSET_CAPTURE ) ) {
			$parts['zip'] = $m[1][0] . ( isset( $m[2] ) && '' !== $m[2][0] ? '-' . $m[2][0] : '' );
			$s            = rtrim( substr( $s, 0, $m[0][1] ), " ,\t" );
		}

		// State just before the ZIP: a full name, or a 2-letter code. Lowercase codes only count after a
		// comma or before a ZIP, so "Portland or" isn't Oregon by accident.
		foreach ( self::state_names() as $code => $name ) {
			if ( preg_match( '/(?:^|[\s,])' . preg_quote( $name, '/' ) . '\.?$/i', $s, $m, PREG_OFFSET_CAPTURE ) ) {
				$parts['state'] = $code;
				$s              = rtrim( substr( $s, 0, $m[0][1] ), " ,\t" );
				break;
			}
		}
		if ( '' === $parts['state'] && preg_match( '/(^|[\s,])([A-Za-z]{2})\.?$/', $s, $m, PREG_OFFSET_CAPTURE ) ) {
			$code  = strtoupper( $m[2][0] );
			$comma = false !== strpos( $m[0][0], ',' ) || preg_match( '/,\s*$/', substr( $s, 0, $m[0][1] + strlen( $m[1][0] ) ) );
			if ( isset( self::STATES[ $code ] ) && ( ctype_upper( $m[2][0] ) || '' !== $parts['zip'] || $comma ) ) {
				$parts['state'] = $code;
				$s              = rtrim( substr( $s, 0, $m[0][1] ), " ,\t" );
			}
		}
		if ( '' !== $parts['zip'] || '' !== $parts['state'] ) {
			$parts['country'] = 'US';
		}

		// What's left: street (and maybe a second line), then the city.
		$segments = array_values( array_filter( array_map( 'trim', explode( ',', $s ) ), 'strlen' ) );
		if ( ! $segments ) {
			return $parts;
		}
		if ( count( $segments ) > 1 ) {
			$parts['city'] = array_pop( $segments );
			// If the "city" is really the second line ("123 Main St, Apt 4"), take it back.
			if ( self::is_unit( $parts['city'] ) ) {
				$segments[]    = $parts['city'];
				$parts['city'] = '';
			}
		} elseif ( ! self::has_number( $segments[0] ) && ! self::is_box( $segments[0] ) && 'US' === $parts['country'] ) {
			// "Springfield, IL 62704": no street at all.
			$parts['city'] = $segments[0];
			return $parts;
		} else {
			$one = self::split_city( $segments[0] );
			if ( null === $one ) {
				$parts['split'] = false;
			} else {
				$segments      = array( $one[0] );
				$parts['city'] = $one[1];
			}
		}

		// The street is the segment that starts with a house number or is a PO Box / rural route;
		// any others are the second line.
		$street_i = 0;
		foreach ( $segments as $i => $seg ) {
			if ( self::has_number( $seg ) || self::is_box( $seg ) ) {
				$street_i = $i;
				break;
			}
		}
		$street = $segments[ $street_i ];
		unset( $segments[ $street_i ] );
		$extra = array_values( $segments );

		// A unit at the end of the street line ("123 Main St Apt 4B", "123 Main St #4").
		if ( preg_match( '/^(.*\S)\s+((?:(?:' . self::UNITS . ')\.?\s*#?\s*|#\s*)' . self::UNIT_VALUE . ')$/i', $street, $m ) && ! self::is_box( $street ) ) {
			$street = $m[1];
			array_unshift( $extra, $m[2] );
		}
		$parts['street'] = $street;
		$parts['unit']   = implode( ', ', $extra );
		return $parts;
	}

	/**
	 * What's missing for a complete US address: any of 'number', 'street', 'city', 'state', 'zip'.
	 * 'street' means there's no street line at all (then 'number' isn't listed).
	 *
	 * @param string $text Address as typed.
	 * @return string[]
	 */
	public static function missing( $text ) {
		$p    = self::parse( $text );
		$miss = array();
		if ( '' === trim( $p['street'] ) ) {
			$miss[] = 'street';
		} elseif ( ! self::has_number( $p['street'] ) && ! self::is_box( $p['street'] ) ) {
			$miss[] = 'number';
		}
		// No commas and no street suffix: the city can't be split off, but there's probably one if
		// there are words after the house number and street name ("123 Broadway New York NY 10001").
		if ( '' === $p['city'] && ( $p['split'] || ! self::likely_has_city( $p['street'] ) ) ) {
			$miss[] = 'city';
		}
		if ( '' === $p['state'] ) {
			$miss[] = 'state';
		}
		if ( '' === $p['zip'] ) {
			$miss[] = 'zip';
		}
		return $miss;
	}

	/**
	 * The message for a not-yet-complete address, or '' when it's complete.
	 *
	 * @param string $text Address as typed.
	 * @return string
	 */
	public static function message( $text ) {
		$miss = self::missing( $text );
		if ( ! $miss ) {
			return '';
		}
		if ( ( in_array( 'street', $miss, true ) || in_array( 'number', $miss, true ) ) && in_array( 'state', $miss, true ) && in_array( 'zip', $miss, true ) ) {
			return __( 'Please enter your full address: street, city, state and ZIP code.', 'criz-forms' );
		}
		$names = array(
			'street' => __( 'street address', 'criz-forms' ),
			'number' => __( 'street number', 'criz-forms' ),
			'city'   => __( 'city', 'criz-forms' ),
			'state'  => __( 'state', 'criz-forms' ),
			'zip'    => __( 'ZIP code', 'criz-forms' ),
		);
		$list  = array();
		foreach ( $miss as $key ) {
			$list[] = $names[ $key ];
		}
		$last = array_pop( $list );
		/* translators: 1: "city, state", 2: "ZIP code" */
		$joined = $list ? sprintf( __( '%1$s and %2$s', 'criz-forms' ), implode( __( ', ', 'criz-forms' ), $list ), $last ) : $last;
		/* translators: %s: the missing parts, e.g. "city and ZIP code" */
		return sprintf( __( 'Add your %s.', 'criz-forms' ), $joined );
	}

	/**
	 * Two display lines ("123 Main St Apt 4B" / "Springfield, IL 62704"), or the address as one line
	 * when it doesn't look like a US address.
	 *
	 * @param string $text Address as typed.
	 * @return string[]
	 */
	public static function lines( $text ) {
		$text = self::tidy( $text );
		$p    = self::parse( $text );
		if ( '' === $text ) {
			return array();
		}
		if ( '' === $p['state'] && '' === $p['zip'] ) {
			return array( $text );
		}
		$first  = trim( $p['street'] . ( '' !== $p['unit'] ? ' ' . $p['unit'] : '' ) );
		$second = trim( ( '' !== $p['city'] ? $p['city'] . ', ' : '' ) . trim( $p['state'] . ' ' . $p['zip'] ) );
		return array_values( array_filter( array( $first, $second ), 'strlen' ) );
	}

	/**
	 * A Google Maps search link for the address (opened only when someone clicks it).
	 *
	 * @param string $text Address.
	 * @return string
	 */
	public static function map_url( $text ) {
		$text = self::tidy( $text );
		return '' === $text ? '' : 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode( $text );
	}

	/**
	 * Parts for merge tags, exports and integrations, after add-ons had their say. An address that
	 * isn't recognizably American (no state and no ZIP) isn't split: it all goes in 'street'.
	 *
	 * @param string $text  Address.
	 * @param array  $field Field.
	 * @return array{street:string,unit:string,city:string,state:string,zip:string,country:string}
	 */
	public static function parts( $text, array $field = array() ) {
		$p = self::parse( $text );
		unset( $p['split'] );
		if ( '' === $p['country'] ) {
			// Not a US address (no state or ZIP): don't guess. The whole address is the street line.
			$p = array_merge( array_fill_keys( array_keys( $p ), '' ), array( 'street' => self::tidy( $text ) ) );
		}
		/**
		 * Filter the parts of an address answer.
		 *
		 * @param array  $parts street, unit, city, state, zip, country.
		 * @param string $text  The address as stored.
		 * @param array  $field The field.
		 */
		$f   = apply_filters( 'crizforms_address_parts', $p, (string) $text, $field );
		$out = array();
		foreach ( array_keys( $p ) as $k ) {
			$out[ $k ] = is_array( $f ) && isset( $f[ $k ] ) && is_scalar( $f[ $k ] ) ? (string) $f[ $k ] : $p[ $k ];
		}
		return $out;
	}

	/**
	 * Whitespace tidied, line breaks as commas.
	 *
	 * @param mixed $text Text.
	 * @return string
	 */
	public static function tidy( $text ) {
		$s = is_scalar( $text ) ? (string) $text : '';
		$s = preg_replace( '/\s*[\r\n]+\s*/', ', ', $s );
		$s = preg_replace( '/[ \t]+/', ' ', $s );
		$s = preg_replace( '/\s*,[\s,]*/', ', ', $s );
		return trim( $s, " ,\t" );
	}

	/**
	 * Whether a line starts with a house number ("123", "123A", "123-125", "12 1/2", "N123W456").
	 *
	 * @param string $line Line.
	 * @return bool
	 */
	private static function has_number( $line ) {
		return (bool) preg_match( '/^(?:\d+[A-Za-z]?(?:[-\/]\d+[A-Za-z]?)?|[NSEW]\d+\s?[NSEW]\d+)\s+\S/i', trim( $line ) );
	}

	/**
	 * Whether a line is a PO Box or a rural or highway-contract route.
	 *
	 * @param string $line Line.
	 * @return bool
	 */
	private static function is_box( $line ) {
		return (bool) preg_match( '/^(?:p\.?\s*o\.?\s*box|post\s+office\s+box|box|r\.?\s*r\.?|rural\s+route|h\.?\s*c\.?|highway\s+contract)\s*#?\s*\d/i', trim( $line ) );
	}

	/**
	 * Whether a segment is only a second line ("Apt 4B", "#12", "Suite 300").
	 *
	 * @param string $seg Segment.
	 * @return bool
	 */
	private static function is_unit( $seg ) {
		return (bool) preg_match( '/^(?:(?:' . self::UNITS . ')\.?\s*#?\s*|#\s*)' . self::UNIT_VALUE . '$/i', trim( $seg ) );
	}

	/**
	 * No commas: split "123 Main St Apt 4 Springfield" after the last street suffix (and any
	 * direction or unit after it). Null when there's no suffix to split at.
	 *
	 * @param string $s Street and city.
	 * @return array{0:string,1:string}|null
	 */
	private static function split_city( $s ) {
		$words = preg_split( '/\s+/', trim( $s ) );
		if ( self::is_box( $s ) && preg_match( '/^((?:p\.?\s*o\.?\s*box|post\s+office\s+box|box|r\.?\s*r\.?|rural\s+route|h\.?\s*c\.?|highway\s+contract)\s*#?\s*\d+[A-Za-z0-9\-]*(?:\s+box\s+\d+)?)\s+(\S.*)$/i', $s, $m ) ) {
			return array( $m[1], $m[2] );
		}
		$cut = -1;
		$n   = count( $words );
		// The first suffix from the third word on ("123 Court St …": "Court" is the street's name;
		// "123 Main St St. Louis": the city is "St. Louis"), if a word is left for the city.
		for ( $i = 2; $i < $n - 1; $i++ ) {
			if ( preg_match( '/^(?:' . implode( '|', self::SUFFIXES ) . ')\.?$/i', $words[ $i ] ) ) {
				$cut = $i;
				break;
			}
		}
		if ( $cut < 0 ) {
			return null;
		}
		// Keep a direction ("NE") and a unit ("Apt 4B", "#4") with the street.
		$j = $cut + 1;
		if ( $j < $n - 1 && preg_match( '/^(?:' . self::DIRECTIONS . ')\.?$/i', $words[ $j ] ) ) {
			++$j;
		}
		if ( $j < $n - 1 && preg_match( '/^#' . self::UNIT_VALUE . '$/', $words[ $j ] ) ) {
			++$j;
		} elseif ( $j < $n - 2 && preg_match( '/^(?:' . self::UNITS . ')\.?$/i', $words[ $j ] ) && preg_match( '/^#?' . self::UNIT_VALUE . '$/', $words[ $j + 1 ] ) ) {
			$j += 2;
		}
		return array( implode( ' ', array_slice( $words, 0, $j ) ), implode( ' ', array_slice( $words, $j ) ) );
	}

	/**
	 * When the city couldn't be split off (no commas, no street suffix): are there words beyond a
	 * house number and street name? Lenient on purpose, so a real address is never refused:
	 * "123 Broadway New York" yes; "123 Main St", "123 Elm", "123 W Elm" no.
	 *
	 * @param string $street Street line (with the city still in it).
	 * @return bool
	 */
	private static function likely_has_city( $street ) {
		$words = preg_split( '/\s+/', trim( $street ) );
		$n     = count( $words );
		if ( $n < 3 || preg_match( '/^(?:' . implode( '|', self::SUFFIXES ) . '|' . self::DIRECTIONS . ')\.?$/i', $words[ $n - 1 ] ) ) {
			return false;
		}
		return $n > 3 || ! preg_match( '/^(?:' . self::DIRECTIONS . ')\.?$/i', $words[1] );
	}

	/**
	 * State names, longest first ("West Virginia" before "Virginia").
	 *
	 * @return array<string,string>
	 */
	private static function state_names() {
		static $names = null;
		if ( null === $names ) {
			$names = self::STATES;
			uasort(
				$names,
				function ( $a, $b ) {
					return strlen( $b ) - strlen( $a );
				}
			);
		}
		return $names;
	}
}
