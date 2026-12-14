<?php
/**
 * Admin screens (dense, keyboard-first apps in vanilla JS) and CSV export.
 *
 * @package CrizForms
 */

namespace CrizForms;

defined( 'ABSPATH' ) || exit;

final class Admin {

	/**
	 * Page hooks we own.
	 *
	 * @var string[]
	 */
	private static $hooks = array();

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( CRIZFORMS_FILE ), array( __CLASS__, 'action_links' ) );
		add_filter( 'admin_body_class', array( __CLASS__, 'body_class' ) );
	}

	/**
	 * Menu.
	 */
	public static function menu() {
		$counts = Entries::counts();
		$badge  = $counts['unread'] ? sprintf( ' <span class="awaiting-mod">%d</span>', (int) $counts['unread'] ) : '';

		self::$hooks[] = add_menu_page( Brand::name(), esc_html( Brand::name() ) . $badge, Installer::CAP_ENTRIES, 'crizforms', array( __CLASS__, 'page' ), Brand::get()['menu_icon'], 26 );
		self::$hooks[] = add_submenu_page( 'crizforms', __( 'Inbox', 'criz-forms' ), __( 'Inbox', 'criz-forms' ), Installer::CAP_ENTRIES, 'crizforms', array( __CLASS__, 'page' ) );
		foreach ( self::addon_pages() as $slug => $p ) {
			self::$hooks[] = add_submenu_page( 'crizforms', $p['title'], $p['menu'], 'manage' === $p['cap'] ? Installer::CAP_MANAGE : Installer::CAP_ENTRIES, $slug, array( __CLASS__, 'page' ) );
		}
		self::$hooks[] = add_submenu_page( 'crizforms', __( 'Forms', 'criz-forms' ), __( 'Forms', 'criz-forms' ), Installer::CAP_MANAGE, 'crizforms-forms', array( __CLASS__, 'page' ) );
		if ( Switcher::visible() ) {
			self::$hooks[] = add_submenu_page( 'crizforms', __( 'Switch from Contact Form 7', 'criz-forms' ), __( 'Switch from Contact Form 7', 'criz-forms' ), Installer::CAP_MANAGE, 'crizforms-switch', array( __CLASS__, 'page' ) );
		}
		self::$hooks[] = add_submenu_page( 'crizforms', __( 'Settings', 'criz-forms' ), __( 'Settings', 'criz-forms' ), Installer::CAP_MANAGE, 'crizforms-settings', array( __CLASS__, 'page' ) );
	}

	/**
	 * Screens added by add-ons (`crizforms_admin_pages`), e.g. Pro's "Unfinished" list. Each one is
	 * slug => { title, menu, cap: entries|manage, app, icon }; the add-on's admin script provides CZ.apps[app].
	 *
	 * @return array
	 */
	public static function addon_pages() {
		$out = array();
		foreach ( (array) apply_filters( 'crizforms_admin_pages', array() ) as $slug => $p ) {
			if ( ! is_string( $slug ) || ! preg_match( '/^crizforms-[a-z0-9-]{2,30}$/', $slug ) || in_array( $slug, array( 'crizforms-forms', 'crizforms-settings', 'crizforms-switch' ), true ) || ! is_array( $p ) ) {
				continue;
			}
			$app = isset( $p['app'] ) ? (string) $p['app'] : '';
			if ( ! preg_match( '/^[a-z][a-z0-9_]{1,30}$/', $app ) || in_array( $app, array( 'inbox', 'forms', 'editor', 'settings', 'switch' ), true ) ) {
				continue;
			}
			$title        = isset( $p['title'] ) ? sanitize_text_field( (string) $p['title'] ) : $app;
			$out[ $slug ] = array(
				'title' => $title,
				'menu'  => isset( $p['menu'] ) ? wp_kses( (string) $p['menu'], array( 'span' => array( 'class' => true ) ) ) : $title,
				'cap'   => isset( $p['cap'] ) && 'manage' === $p['cap'] ? 'manage' : 'entries',
				'app'   => $app,
				'icon'  => isset( $p['icon'] ) ? sanitize_key( (string) $p['icon'] ) : 'inbox',
			);
		}
		return $out;
	}

	/**
	 * Which app this request shows.
	 *
	 * @return string inbox | forms | editor | settings | switch | an add-on's app
	 */
	private static function current_app() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$page  = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$addon = self::addon_pages();
		if ( isset( $addon[ $page ] ) ) {
			return $addon[ $page ]['app'];
		}
		if ( 'crizforms-forms' === $page ) {
			return ! empty( $_GET['form'] ) ? 'editor' : 'forms';
		}
		if ( 'crizforms-switch' === $page ) {
			return 'switch';
		}
		// phpcs:enable
		return 'crizforms-settings' === $page ? 'settings' : 'inbox';
	}

	/**
	 * Body class for density.
	 *
	 * @param string $classes Classes.
	 * @return string
	 */
	public static function body_class( $classes ) {
		$screen = get_current_screen();
		if ( $screen && in_array( $screen->id, self::$hooks, true ) ) {
			$classes .= ' cz-screen';
		}
		return $classes;
	}

	/**
	 * Page shell. The app renders inside #cz-app.
	 */
	public static function page() {
		printf(
			'<div class="wrap cz-wrap"><h1 class="screen-reader-text">%s</h1><div id="cz-app" class="cz-admin cz-density-%s" data-page="%s"><div class="cz-loading">%s</div></div><noscript>%s</noscript></div>',
			esc_html( Brand::name() ),
			esc_attr( self::density() ),
			esc_attr( self::current_app() ),
			esc_html__( 'Loading…', 'criz-forms' ),
			esc_html__( 'CrizForms\'s admin needs JavaScript.', 'criz-forms' )
		);
	}

	/**
	 * Current user's density preference.
	 *
	 * @return string
	 */
	private static function density() {
		return 'comfortable' === get_user_meta( get_current_user_id(), 'crizforms_density', true ) ? 'comfortable' : 'compact';
	}

	/**
	 * Assets for our screens only.
	 *
	 * @param string $hook Hook suffix.
	 */
	public static function enqueue( $hook ) {
		if ( ! in_array( $hook, self::$hooks, true ) ) {
			return;
		}
		$app = self::current_app();
		wp_enqueue_style( 'crizforms-admin', CRIZFORMS_URL . 'assets/css/admin.css', array(), CRIZFORMS_VERSION );
		wp_enqueue_script( 'crizforms-admin-common', CRIZFORMS_URL . 'assets/js/admin-common.js', array(), CRIZFORMS_VERSION, true );

		$scripts = array(
			'inbox'    => 'admin-inbox',
			'forms'    => 'admin-editor',
			'editor'   => 'admin-editor',
			'settings' => 'admin-settings',
			'switch'   => 'admin-switch',
		);
		if ( isset( $scripts[ $app ] ) ) {
			wp_enqueue_script( 'crizforms-admin-app', CRIZFORMS_URL . 'assets/js/' . $scripts[ $app ] . '.js', array( 'crizforms-admin-common' ), CRIZFORMS_VERSION, true );
		}
		$pages = array();
		foreach ( self::addon_pages() as $slug => $p ) {
			if ( 'manage' !== $p['cap'] || current_user_can( Installer::CAP_MANAGE ) ) {
				$pages[] = array(
					'app'   => $p['app'],
					'label' => $p['title'],
					'icon'  => $p['icon'],
					'url'   => admin_url( 'admin.php?page=' . $slug ),
				);
			}
		}

		// Inline JSON rather than wp_localize_script(), which turns every value into a string
		// (so 0 became "0", which JavaScript treats as true).
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$boot = array(
				'rest'       => esc_url_raw( rest_url( 'criz-forms/v1/admin/' ) ),
				'nonce'      => wp_create_nonce( 'wp_rest' ),
				'app'        => $app,
				'formId'     => isset( $_GET['form'] ) ? absint( $_GET['form'] ) : 0,
				'entryId'    => isset( $_GET['entry'] ) ? absint( $_GET['entry'] ) : 0,
				'view'       => isset( $_GET['view'] ) && in_array( $_GET['view'], array( 'inbox', 'unread', 'starred', 'archived', 'spam' ), true ) ? sanitize_key( $_GET['view'] ) : 'inbox',
				'spamAlarm'  => SpamWatch::state(),
				'health'     => Health::state(),
				'density'    => self::density(),
				'canManage'  => (bool) current_user_can( Installer::CAP_MANAGE ),
				'canEdit'    => Rest_Admin::can_edit(),
				'version'    => CRIZFORMS_VERSION,
				'siteName'   => get_bloginfo( 'name' ),
				'brand'      => array(
					'name'       => Brand::name(),
					'logo'       => Brand::get()['logo'],
					'whiteLabel' => Brand::get()['white_label'],
				),
				'pdfBulkMax' => Pdf::BULK_MAX,
				'taps'       => array(
					'enabled' => Taps::counting(),
					'total'   => Taps::total(),
				),
				'today'      => wp_date( 'Y-m-d' ),
				'timezone'   => self::timezone_label(),
				'urls'       => array(
					'inbox'    => admin_url( 'admin.php?page=crizforms' ),
					'forms'    => admin_url( 'admin.php?page=crizforms-forms' ),
					'settings' => admin_url( 'admin.php?page=crizforms-settings' ),
					'export'   => Plugin::signed_url( admin_url( 'admin-post.php?action=crizforms_export' ), 'crizforms_export' ),
					'pdfBulk'  => Pdf::bulk_url(),
					'preview'  => home_url( '/' ),
					'switch'   => admin_url( 'admin.php?page=crizforms-switch' ),
					'plugins'  => admin_url( 'plugins.php' ),
				),
				'cf7Invite'   => 'forms' === $app && Switcher::invite(),
				'fieldTypes'  => Forms::field_types(),
				'layoutTypes' => Forms::layout_types(),
				'addonPages'  => $pages,
		);
		// phpcs:enable
		$boot['addons'] = Extensions::addons();
		$boot           = apply_filters( 'crizforms_admin_boot', $boot, $app );
		wp_add_inline_script( 'crizforms-admin-common', 'window.CrizFormsBoot=' . wp_json_encode( $boot ) . ';', 'before' );

		// Add-ons enqueue their admin scripts here (depending on 'crizforms-admin-common').
		do_action( 'crizforms_admin_enqueue', $app );
	}

	/**
	 * The site's time zone for people: "America/Detroit", or "UTC" / "UTC−05:00" when the site uses a plain offset.
	 *
	 * @return string
	 */
	public static function timezone_label() {
		$tz = wp_timezone_string();
		if ( preg_match( '/^[+-]\d{2}:\d{2}$/', $tz ) ) {
			return in_array( $tz, array( '+00:00', '-00:00' ), true ) ? 'UTC' : 'UTC' . str_replace( '-', '−', $tz );
		}
		return $tz;
	}

	/**
	 * Plugins screen link.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=crizforms-settings' ) ) . '">' . esc_html__( 'Settings', 'criz-forms' ) . '</a>' );
		return $links;
	}

	
	}
