<?php
/**
 * Front-end assets. Form CSS/JS load only on pages that show a form.
 * The ~2 KB attribution script runs site-wide (it must see the landing page).
 *
 * @package CrizForms
 */

namespace CrizForms;

defined( 'ABSPATH' ) || exit;

final class Assets {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register' ), 5 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_early' ), 20 );
	}

	/**
	 * Register everything; enqueue nothing yet.
	 */
	public static function register() {
		wp_register_style( 'crizforms', CRIZFORMS_URL . 'assets/css/form.css', array(), CRIZFORMS_VERSION );
		wp_register_script(
			'crizforms',
			CRIZFORMS_URL . 'assets/js/form.js',
			array(),
			CRIZFORMS_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_localize_script(
			'crizforms',
			'CrizFormsConfig',
			array(
				'rest' => esc_url_raw( rest_url( 'criz-forms/v1/' ) ),
				'i18n' => array(
					'required'      => __( 'This field is required.', 'criz-forms' ),
					'choose'        => __( 'Please choose an option.', 'criz-forms' ),
					'consent'       => __( 'Please tick this box to continue.', 'criz-forms' ),
					'email'         => __( 'Please enter a valid email address.', 'criz-forms' ),
					'url'           => __( 'Please enter a valid web address, starting with https://.', 'criz-forms' ),
					'tel'           => __( 'Please enter a valid phone number.', 'criz-forms' ),
					'number'        => __( 'Please enter a number.', 'criz-forms' ),
					/* translators: %s: the lowest number allowed */
					'min'           => __( 'Please enter %s or more.', 'criz-forms' ),
					/* translators: %s: the highest number allowed */
					'max'           => __( 'Please enter %s or less.', 'criz-forms' ),
					/* translators: %s: the most characters allowed */
					'maxlength'     => __( 'Please keep this under %s characters.', 'criz-forms' ),
					/* translators: %s: list of file types, e.g. PDF, JPG */
					'fileType'      => __( 'Allowed file types: %s.', 'criz-forms' ),
					/* translators: %s: size limit in megabytes */
					'fileSize'      => __( 'Files must be smaller than %s MB.', 'criz-forms' ),
					/* translators: %s: the most files allowed */
					'fileCount'     => __( 'Please attach no more than %s files.', 'criz-forms' ),
					'addressFull'   => __( 'Please enter your full address: street, city, state and ZIP code.', 'criz-forms' ),
					/* translators: %s: the missing parts, e.g. "city and ZIP code" */
					'addressAdd'    => __( 'Add your %s.', 'criz-forms' ),
					'addressStreet' => __( 'street address', 'criz-forms' ),
					'addressNumber' => __( 'street number', 'criz-forms' ),
					'addressCity'   => __( 'city', 'criz-forms' ),
					'addressState'  => __( 'state', 'criz-forms' ),
					'addressZip'    => __( 'ZIP code', 'criz-forms' ),
					/* translators: 1: "city, state", 2: "ZIP code" */
					'listAnd'       => __( '%1$s and %2$s', 'criz-forms' ),
					'listSep'       => __( ', ', 'criz-forms' ),
					'summary'       => __( 'Please fix the highlighted fields.', 'criz-forms' ),
					'sending'       => __( 'Sending…', 'criz-forms' ),
					'verifying'     => __( 'Verifying…', 'criz-forms' ),
					'network'       => __( 'We couldn\'t reach the server. Check your connection and try again. Nothing you typed was lost.', 'criz-forms' ),
					'generic'       => __( 'Something went wrong. Please try again.', 'criz-forms' ),
					'redirecting'   => __( 'Thanks! Taking you to the next page…', 'criz-forms' ),
				),
			)
		);

		wp_register_script(
			'crizforms-attribution',
			CRIZFORMS_URL . 'assets/js/attribution.js',
			array(),
			CRIZFORMS_VERSION,
			array(
				'in_footer' => false,
				'strategy'  => 'defer',
			)
		);
		// Phone taps (site-wide when on). Its settings are added in Taps::enqueue().
		wp_register_script(
			'crizforms-taps',
			CRIZFORMS_URL . 'assets/js/taps.js',
			array(),
			CRIZFORMS_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_add_inline_script(
			'crizforms-attribution',
			'window.CrizFormsAttributionConfig=' . wp_json_encode(
				array(
					'days'    => (int) Settings::get( 'attribution.lifetime_days', 90 ),
					'consent' => Settings::get( 'attribution.consent', 'always' ),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Enqueue in <head> when we can tell a form is on the page (avoids late CSS).
	 */
	public static function enqueue_early() {
		if ( Settings::get( 'attribution.enabled', true ) && Settings::get( 'attribution.sitewide', true ) ) {
			self::enqueue_attribution();
		}
		$post = get_queried_object();
		$has  = Settings::get( 'advanced.load_everywhere', false );
		if ( ! $has && is_singular() && $post instanceof \WP_Post ) {
			$has = has_shortcode( $post->post_content, 'crizforms' ) || has_block( 'criz-forms/form', $post );
		}
		if ( $has ) {
			self::enqueue_form();
		}
	}

	/**
	 * Enqueue form assets (safe to call many times).
	 */
	public static function enqueue_form() {
		if ( wp_script_is( 'crizforms', 'enqueued' ) ) {
			return;
		}
		wp_enqueue_style( 'crizforms' );
		wp_enqueue_script( 'crizforms' );
		if ( Settings::get( 'attribution.enabled', true ) ) {
			self::enqueue_attribution();
		}
		/**
		 * A form is on this page. Add-ons enqueue their front-end scripts here, with 'crizforms' as a dependency.
		 */
		do_action( 'crizforms_enqueue_form' );
	}

	/**
	 * Enqueue the attribution script and let add-ons load theirs after it.
	 */
	public static function enqueue_attribution() {
		if ( wp_script_is( 'crizforms-attribution', 'enqueued' ) ) {
			return;
		}
		wp_enqueue_script( 'crizforms-attribution' );
		/**
		 * The attribution script was enqueued on this page. Add-ons that extend it (Pro's journey)
		 * enqueue their script here, with 'crizforms-attribution' as a dependency.
		 */
		do_action( 'crizforms_enqueue_attribution' );
	}
}
