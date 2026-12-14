<?php
/**
 * Symmetric encryption for secrets and sensitive fields.
 *
 * Uses libsodium (bundled with PHP 7.2+, polyfilled by WordPress core).
 * The key is derived from the site's AUTH salt, so rotating salts makes
 * previously encrypted values unreadable. That is documented in the README.
 *
 * @package CrizForms
 */

namespace CrizForms;

defined( 'ABSPATH' ) || exit;

final class Crypto {

	const PREFIX = 'enc:v1:';

	/**
	 * Derive the 32-byte key.
	 *
	 * @return string
	 */
	private static function key() {
		$material = ( defined( 'CRIZFORMS_ENCRYPTION_KEY' ) ? CRIZFORMS_ENCRYPTION_KEY : wp_salt( 'auth' ) ) . '|crizforms';
		return sodium_crypto_generichash( $material, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}

	/**
	 * Encrypt a string.
	 *
	 * @param string $plain Plain text.
	 * @return string
	 */
	public static function encrypt( $plain ) {
		$plain = (string) $plain;
		if ( '' === $plain || ! function_exists( 'sodium_crypto_secretbox' ) ) {
			return $plain;
		}
		$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$cipher = sodium_crypto_secretbox( $plain, $nonce, self::key() );
		return self::PREFIX . base64_encode( $nonce . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Decrypt a string produced by encrypt(). Non-encrypted input is returned unchanged.
	 *
	 * @param string $value Stored value.
	 * @return string
	 */
	public static function decrypt( $value ) {
		$value = (string) $value;
		if ( 0 !== strpos( $value, self::PREFIX ) || ! function_exists( 'sodium_crypto_secretbox_open' ) ) {
			return $value;
		}
		$raw = base64_decode( substr( $value, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}
		$nonce  = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$cipher = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$plain  = sodium_crypto_secretbox_open( $cipher, $nonce, self::key() );
		return false === $plain ? '' : $plain;
	}

	/**
	 * Is this value encrypted?
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	public static function is_encrypted( $value ) {
		return is_string( $value ) && 0 === strpos( $value, self::PREFIX );
	}

	/**
	 * Keyed hash used for tokens, rate-limit keys and challenge signatures.
	 *
	 * @param string $data Data.
	 * @return string
	 */
	public static function sign( $data ) {
		return hash_hmac( 'sha256', (string) $data, wp_salt( 'nonce' ) . '|crizforms' );
	}
}
