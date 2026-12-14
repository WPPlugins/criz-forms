<?php
/**
 * Self-hosted proof-of-work challenge (ALTCHA-style). No third party, no cookies.
 *
 * The server picks a secret number N and publishes sha256(salt . N). The browser
 * counts up until it finds N. That costs a real visitor ~0.5–2s in the background
 * and makes bulk bot submissions expensive.
 *
 * @package CrizForms
 */

namespace CrizForms;

defined( 'ABSPATH' ) || exit;

final class Pow {

	const TTL = HOUR_IN_SECONDS;

	/**
	 * Max number by difficulty.
	 *
	 * @return int
	 */
	private static function max_number() {
		$map = array(
			'low'    => 10000,
			'medium' => 50000,
			'high'   => 200000,
		);
		$level = Settings::get( 'spam.pow_difficulty', 'medium' );
		return isset( $map[ $level ] ) ? $map[ $level ] : $map['medium'];
	}

	/**
	 * Create a challenge.
	 *
	 * @return array
	 */
	public static function challenge() {
		$max       = self::max_number();
		$salt      = bin2hex( random_bytes( 12 ) ) . '?expires=' . ( time() + self::TTL );
		$number    = random_int( 0, $max );
		$challenge = hash( 'sha256', $salt . $number );
		return array(
			'algorithm' => 'SHA-256',
			'challenge' => $challenge,
			'maxnumber' => $max,
			'salt'      => $salt,
			'signature' => Crypto::sign( $challenge ),
		);
	}

	/**
	 * Verify a solution from the browser.
	 *
	 * @param string $json JSON payload { algorithm, challenge, number, salt, signature }.
	 * @return bool
	 */
	public static function verify( $json ) {
		$p = json_decode( (string) $json, true );
		if ( ! is_array( $p ) || ! isset( $p['challenge'], $p['number'], $p['salt'], $p['signature'] ) ) {
			return false;
		}
		$challenge = (string) $p['challenge'];
		if ( ! hash_equals( Crypto::sign( $challenge ), (string) $p['signature'] ) ) {
			return false;
		}
		if ( ! preg_match( '/\?expires=(\d+)$/', (string) $p['salt'], $m ) || (int) $m[1] < time() ) {
			return false;
		}
		if ( ! hash_equals( $challenge, hash( 'sha256', $p['salt'] . (int) $p['number'] ) ) ) {
			return false;
		}
		// One solution, one submission.
		$key = 'crizforms_pow_' . substr( $challenge, 0, 40 );
		if ( get_transient( $key ) ) {
			return false;
		}
		set_transient( $key, 1, self::TTL );
		return true;
	}
}
