<?php
/**
 * Bootstrap.
 *
 * @package CrizForms
 */

namespace CrizForms;

defined( 'ABSPATH' ) || exit;

foreach ( array(
	'class-crypto',
	'class-settings',
	'class-brand',
	'class-installer',
	'class-conditions',
	'class-forms',
	'class-address',
	'class-attribution',
	'class-pow',
	'class-spam',
	'class-spam-watch',
	'class-health',
	'class-validator',
	'class-uploads',
	'class-entries',
	'class-deliverability',
	'class-mailer',
	'class-pdf-font',
	'class-pdf',
	'class-tracking',
	'class-taps',
	'class-xlsx',
	'class-export',
	'class-extensions',
	'class-privacy',
	'class-assets',
	'class-renderer',
	'class-submission',
	'class-switch-stores',
	'class-import',
	'class-switcher',
	'class-block',
	'class-rest-admin',
	'class-admin',
) as $crizforms_file ) {
	require_once CRIZFORMS_DIR . 'includes/' . $crizforms_file . '.php';
}
unset( $crizforms_file );

/**
 * Wires every module together.
 */
final class Plugin {

	/**
	 * Error captured during boot, shown to admins instead of a fatal.
	 *
	 * @var string
	 */
	private static $boot_error = '';

	/**
	 * A URL with a nonce, for use in JavaScript and redirects.
	 *
	 * wp_nonce_url() returns an HTML-escaped URL ("&amp;_wpnonce="), which is right inside
	 * an HTML attribute but breaks the nonce when the URL is set from JavaScript.
	 *
	 * @param string $url    URL.
	 * @param string $action Nonce action.
	 * @return string
	 */
	public static function signed_url( $url, $action ) {
		return add_query_arg( array( '_wpnonce' => wp_create_nonce( $action ) ), $url );
	}

	/**
	 * Boot all modules. A failure here becomes an admin notice, never a white screen.
	 */
	public static function boot() {
		try {
			Installer::maybe_upgrade();
			Forms::init();
			Assets::init();
			Renderer::init();
			Switcher::init();
			Block::init();
			Submission::init();
			Taps::init();
			SpamWatch::init();
			Health::init();
			Uploads::init();
			Mailer::init();
			Pdf::init();
			Export::init();
			Privacy::init();
			Rest_Admin::init();
			if ( is_admin() ) {
				Admin::init();
			}
			Extensions::init();
		} catch ( \Throwable $e ) {
			self::$boot_error = $e->getMessage();
			add_action( 'admin_notices', array( __CLASS__, 'boot_error_notice' ) );
		}
	}

	/**
	 * Notice shown when boot failed.
	 */
	public static function boot_error_notice() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		printf(
			'<div class="notice notice-error"><p><strong>Criz Forms hit a problem and switched itself off to protect your site.</strong> %s</p></div>',
			esc_html( self::$boot_error )
		);
	}
}
