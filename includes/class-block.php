<?php
/**
 * Block editor support: a "Criz Forms" block with a form picker and live preview.
 *
 * @package CrizForms
 */

namespace CrizForms;

defined( 'ABSPATH' ) || exit;

final class Block {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ) );
	}

	/**
	 * Register the block (server-rendered; no build step needed).
	 */
	public static function register() {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}
		wp_register_style( 'crizforms', CRIZFORMS_URL . 'assets/css/form.css', array(), CRIZFORMS_VERSION );
		wp_register_script(
			'crizforms-block',
			CRIZFORMS_URL . 'assets/js/block.js',
			array( 'wp-blocks', 'wp-element', 'wp-components', 'wp-block-editor', 'wp-server-side-render', 'wp-i18n' ),
			CRIZFORMS_VERSION,
			true
		);
		register_block_type(
			'criz-forms/form',
			array(
				'api_version'     => 3,
				'title'           => Brand::name(),
				'category'        => 'widgets',
				'icon'            => 'feedback',
				'editor_script'   => 'crizforms-block',
				'editor_style'    => 'crizforms',
				'attributes'      => array(
					'formId' => array(
						'type'    => 'number',
						'default' => 0,
					),
				),
				'render_callback' => function ( $attributes ) {
					$id  = isset( $attributes['formId'] ) ? (int) $attributes['formId'] : 0;
					$cf7 = Switcher::switched_from( $id );
					// A form switched from Contact Form 7 keeps its wrapper, class names and events.
					return $cf7 ? Switcher::answer(
						array(
							'form' => $id,
							'cf7'  => $cf7,
						),
						array()
					) : Renderer::render( $id );
				},
			)
		);
		add_action(
			'enqueue_block_editor_assets',
			function () {
				$forms = array();
				foreach ( Forms::all() as $f ) {
					$forms[] = array(
						'value' => $f['id'],
						'label' => $f['title'],
					);
				}
				wp_add_inline_script( 'crizforms-block', 'window.CrizFormsBlockForms=' . wp_json_encode( $forms ) . ';window.CrizFormsBlockName=' . wp_json_encode( Brand::name() ) . ';', 'before' );
			}
		);
	}
}
