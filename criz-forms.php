<?php
/**
 * Plugin Name:       Criz Forms
 * Plugin URI:        https://crizlabs.com/forms
 * Description:       Forms that never lose a lead. Saved entries, source/medium attribution, layered spam protection (Turnstile, reCAPTCHA, hCaptcha or invisible built-in checks), reliable email, PDF of any entry, Excel/CSV export, GA4 / Tag Manager conversions, and smart redirects.
 * Version:           0.9.4
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Criz Labs
 * Author URI:        https://crizlabs.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       criz-forms
 *
 * @package CrizForms
 */

defined( 'ABSPATH' ) || exit;

define( 'CRIZFORMS_VERSION', '0.9.4' );
define( 'CRIZFORMS_DB_VERSION', '4' );
define( 'CRIZFORMS_FILE', __FILE__ );
define( 'CRIZFORMS_DIR', plugin_dir_path( __FILE__ ) );
define( 'CRIZFORMS_URL', plugin_dir_url( __FILE__ ) );
define( 'CRIZFORMS_MIN_PHP', '7.4' );
define( 'CRIZFORMS_MIN_WP', '6.2' );

/**
 * Fail-safe requirement check.
 *
 * If the server can't run Criz Forms, we show a notice and load nothing.
 * We never fatal and never take the site down.
 *
 * @return bool
 */
function crizforms_requirements_met() {
	global $wp_version;
	return version_compare( PHP_VERSION, CRIZFORMS_MIN_PHP, '>=' )
		&& version_compare( $wp_version, CRIZFORMS_MIN_WP, '>=' );
}

if ( ! crizforms_requirements_met() ) {
	add_action(
		'admin_notices',
		function () {
			global $wp_version;
			printf(
				'<div class="notice notice-warning"><p><strong>Criz Forms is paused.</strong> It needs PHP %1$s+ and WordPress %2$s+. This site runs PHP %3$s and WordPress %4$s. Your site is unaffected; forms will resume once the server is updated.</p></div>',
				esc_html( CRIZFORMS_MIN_PHP ),
				esc_html( CRIZFORMS_MIN_WP ),
				esc_html( PHP_VERSION ),
				esc_html( $wp_version )
			);
		}
	);
	return;
}

require_once CRIZFORMS_DIR . 'includes/class-plugin.php';

register_activation_hook( __FILE__, array( 'CrizForms\\Installer', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'CrizForms\\Installer', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'CrizForms\\Plugin', 'boot' ) );
