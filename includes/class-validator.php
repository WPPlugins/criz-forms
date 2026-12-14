<?php
/**
 * Server-side validation. The browser validates inline for speed; this is the source of truth.
 *
 * @package CrizForms
 */

namespace CrizForms;

defined( 'ABSPATH' ) || exit;

final class Validator {

	/**
	 * Validate and sanitize a submission.
	 *
	 * @param array $config Form config.
	 * @param array $raw    Raw values keyed by field name (already unslashed).
	 * @param array $files  Normalized uploads keyed by field name (see Uploads::collect()).
	 * @return array{values:array,errors:array,visible:array}
	 */
	public static function validate( array $config, array $raw, array $files ) {
		$values = array();
		$errors = array();

		// Sanitize first so conditions evaluate against clean values.
		foreach ( $config['fields'] as $field ) {
			if ( 'file' === $field['type'] || Forms::is_layout( $field ) ) {
				continue;
			}
			$values[ $field['name'] ] = self::sanitize( $field, isset( $raw[ $field['name'] ] ) ? $raw[ $field['name'] ] : null );
		}

		$visible = Conditions::visibility( $config['fields'], $values );

		foreach ( $config['fields'] as $field ) {
			$name = $field['name'];
			if ( Forms::is_layout( $field ) ) {
				continue;
			}
			if ( empty( $visible[ $name ] ) ) {
				unset( $values[ $name ] );
				continue;
			}
			if ( 'file' === $field['type'] ) {
				$list = isset( $files[ $name ] ) ? $files[ $name ] : array();
				if ( $field['required'] && ! $list ) {
					$errors[ $name ] = __( 'Please attach a file.', 'criz-forms' );
				}
				continue;
			}
			$error = self::check( $field, $values[ $name ], $raw );
			if ( $error ) {
				$errors[ $name ] = $error;
			}
		}

		return array(
			'values'  => $values,
			'errors'  => $errors,
			'visible' => $visible,
		);
	}

	/**
	 * Longest value accepted when the form doesn't set its own limit.
	 *
	 * @param string $type Field type.
	 * @return int
	 */
	public static function default_limit( $type ) {
		switch ( $type ) {
			case 'textarea':
				return 20000;
			case 'email':
				return 254;
			case 'url':
				return 2000;
			case 'tel':
			case 'number':
			case 'date':
				return 50;
			case 'address':
				return Address::MAX_LENGTH;
			default:
				return 1000;
		}
	}

	/**
	 * Sanitize one value by type.
	 *
	 * @param array $field Field.
	 * @param mixed $value Raw value.
	 * @return string|array
	 */
	/**
	 * Sanitize one answer the way a submission would (for add-ons, e.g. Pro's unfinished entries).
	 *
	 * @param array $field Field.
	 * @param mixed $value Raw value.
	 * @return string|array
	 */
	public static function sanitize_value( array $field, $value ) {
		return self::sanitize( $field, $value );
	}

	/**
	 * Sanitize one answer.
	 *
	 * @param array $field Field.
	 * @param mixed $value Raw value.
	 * @return string|array
	 */
	private static function sanitize( array $field, $value ) {
		if ( 'checkbox' === $field['type'] ) {
			$value = is_array( $value ) ? $value : ( null === $value || '' === $value ? array() : array( $value ) );
			return array_values( array_map( 'sanitize_text_field', array_map( 'strval', array_filter( $value, 'is_scalar' ) ) ) );
		}
		$value = is_scalar( $value ) ? (string) $value : '';
		switch ( $field['type'] ) {
			case 'email':
				return sanitize_email( trim( $value ) );
			case 'url':
				if ( '' === trim( $value ) ) {
					return '';
				}
				$clean = esc_url_raw( trim( $value ) );
				return '' === $clean ? 'invalid:' : $clean; // e.g. javascript: links: show an error instead of silently dropping.
			case 'textarea':
				return sanitize_textarea_field( $value );
			case 'number':
				return is_numeric( trim( $value ) ) ? trim( $value ) : ( '' === trim( $value ) ? '' : 'NaN' );
			case 'consent':
				return '' !== $value ? '1' : '';
			case 'address':
				// One line; line breaks become commas.
				return Address::tidy( sanitize_text_field( preg_replace( '/\s*[\r\n]+\s*/', ', ', $value ) ) );
			default:
				return sanitize_text_field( $value );
		}
	}

	/**
	 * Check one visible value. Returns an error message or ''.
	 *
	 * @param array        $field Field.
	 * @param string|array $value Sanitized value.
	 * @param array        $raw   Raw values (to detect sanitization changes).
	 * @return string
	 */
	private static function check( array $field, $value, array $raw ) {
		$empty = is_array( $value ) ? ! $value : '' === trim( (string) $value );
		if ( $empty ) {
			if ( ! $field['required'] ) {
				return '';
			}
			if ( 'consent' === $field['type'] ) {
				return __( 'Please tick this box to continue.', 'criz-forms' );
			}
			return in_array( $field['type'], array( 'select', 'radio', 'checkbox' ), true )
				? __( 'Please choose an option.', 'criz-forms' )
				: __( 'This field is required.', 'criz-forms' );
		}

		// Hard ceilings even when the form sets no limit, so nobody can stuff megabytes into the database.
		$len   = is_string( $value ) ? mb_strlen( $value ) : 0;
		$limit = ! empty( $field['maxlength'] ) ? (int) $field['maxlength'] : self::default_limit( $field['type'] );
		if ( $len > $limit ) {
			/* translators: %d: max characters */
			return sprintf( __( 'Please keep this under %d characters.', 'criz-forms' ), $limit );
		}
		if ( is_array( $value ) && count( $value ) > 100 ) {
			return __( 'Please choose fewer options.', 'criz-forms' );
		}

		switch ( $field['type'] ) {
			case 'email':
				$original = isset( $raw[ $field['name'] ] ) && is_string( $raw[ $field['name'] ] ) ? trim( $raw[ $field['name'] ] ) : '';
				if ( ! is_email( $value ) || strtolower( $original ) !== strtolower( $value ) ) {
					return __( 'Please enter a valid email address.', 'criz-forms' );
				}
				break;
			case 'url':
				// No DNS lookups here: visitors shouldn't be able to make the server resolve arbitrary hosts.
				if ( ! filter_var( $value, FILTER_VALIDATE_URL ) || ! in_array( strtolower( (string) wp_parse_url( $value, PHP_URL_SCHEME ) ), array( 'http', 'https' ), true ) ) {
					return __( 'Please enter a valid web address, starting with https://.', 'criz-forms' );
				}
				break;
			case 'tel':
				if ( ! preg_match( '/^[0-9+().\-\s\/x]{5,30}$/i', $value ) || preg_match_all( '/\d/', $value ) < 5 ) {
					return __( 'Please enter a valid phone number.', 'criz-forms' );
				}
				break;
			case 'address':
				if ( ! isset( $field['complete'] ) || $field['complete'] ) {
					$message = Address::message( $value );
					if ( '' !== $message ) {
						return $message;
					}
				}
				break;
			case 'number':
				if ( ! is_numeric( $value ) ) {
					return __( 'Please enter a number.', 'criz-forms' );
				}
				if ( '' !== $field['min'] && (float) $value < (float) $field['min'] ) {
					/* translators: %s: minimum */
					return sprintf( __( 'Please enter %s or more.', 'criz-forms' ), $field['min'] );
				}
				if ( '' !== $field['max'] && (float) $value > (float) $field['max'] ) {
					/* translators: %s: maximum */
					return sprintf( __( 'Please enter %s or less.', 'criz-forms' ), $field['max'] );
				}
				break;
			case 'date':
				$d = \DateTime::createFromFormat( 'Y-m-d', $value );
				if ( ! $d || $d->format( 'Y-m-d' ) !== $value ) {
					return __( 'Please enter a valid date.', 'criz-forms' );
				}
				break;
			case 'select':
			case 'radio':
				if ( ! in_array( $value, wp_list_pluck( $field['options'], 'value' ), true ) ) {
					return __( 'Please choose one of the listed options.', 'criz-forms' );
				}
				break;
			case 'checkbox':
				$allowed = wp_list_pluck( $field['options'], 'value' );
				foreach ( $value as $v ) {
					if ( ! in_array( $v, $allowed, true ) ) {
						return __( 'Please choose from the listed options.', 'criz-forms' );
					}
				}
				break;
		}
		return '';
	}
}
