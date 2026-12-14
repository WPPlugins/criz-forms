<?php
/**
 * Switching a site from Contact Form 7 to Criz Forms: the scan of what's there (forms, where their
 * past entries are kept, pages that show them), finding which Contact Form 7 form a shortcode or
 * block means, and swapping those shortcodes and blocks on the site's pages for Criz Forms ones
 * (recorded exactly, so switching back puts them back).
 *
 * Criz Forms never registers Contact Form 7's shortcodes, block or REST routes: it only finds them
 * in content and replaces them with its own. Nothing here writes to Contact Form 7, Flamingo, CFDB7
 * or Advanced CF7 DB, and the scan writes nothing at all. "Contact Form 7" names only what's being
 * switched from (its trademark policy).
 *
 * @package CrizForms
 */

namespace CrizForms;

defined( 'ABSPATH' ) || exit;

/**
 * Switch from Contact Form 7.
 */
final class Switcher {

	/** Post types never scanned for pages (forms and stored messages, not pages). */
	const SKIP_TYPES = array( 'revision', 'nav_menu_item', 'attachment', 'wpcf7_contact_form', 'flamingo_inbound', 'flamingo_outbound', 'flamingo_contact', 'crizforms_form', 'customize_changeset', 'oembed_cache', 'user_request', 'custom_css', 'wp_global_styles', 'wp_font_family', 'wp_font_face' );

	/** Most pages listed by the scan. */
	const MAX_PAGES = 500;

	/** Most theme files read when looking for direct calls into Contact Form 7. */
	const MAX_THEME_FILES = 400;

	/** Option: whether the site has switched, and its two choices (see takeover()). */
	const TAKEOVER = 'crizforms_cf7_takeover';

	/** Option: every swap made on the site's pages, so switching back can put them back. */
	const REWRITES = 'crizforms_cf7_rewrites';

	/** Option: set by an update from a version that answered Contact Form 7's shortcodes itself. */
	const MIGRATE = 'crizforms_cf7_migrate';

	/** Query argument that previews the switch for admins before switching. */
	const PREVIEW_ARG = 'crizforms_cf7_preview';

	/** The Contact Form 7 block's name, as found in page content (never registered here). */
	const BLOCK = 'contact-form-7/contact-form-selector';

	/** User meta: the "Contact Form 7 found" invitation was dismissed. */
	const DISMISSED = 'crizforms_cf7_invite_dismissed';

	/** Rows read per query while swapping. */
	const BATCH = 200;

	/**
	 * Where other page builders keep a page's layout (Beaver Builder, SiteOrigin, Themify, Oxygen,
	 * Bricks, Cornerstone, Thrive Architect, Brizy, Visual Composer, Zion, Breakdance). The switch
	 * doesn't change these; the scan lists pages whose layout shows a Contact Form 7 form.
	 */
	const BUILDER_KEYS = array( '_fl_builder_data', '_fl_builder_draft', 'panels_data', '_themify_builder_settings_json', 'ct_builder_shortcodes', 'ct_builder_json', '_bricks_page_content_2', '_cornerstone_data', 'tve_updated_post', 'brizy', 'vcv-pageContent', '_zionbuilder_page_elements', '_breakdance_data' );

	/** Forms shown on this page so far (Contact Form 7 numbers its "unit tags" per page). */
	private static $units = 0;

	/* ------------------------------------------------------------ Hooks */

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'preview_boot' ), 20 );
		// The one-time swap after an update from 0.6–0.8: from cron or an admin's visit, never a visitor's.
		add_action( self::MIGRATE_HOOK, array( __CLASS__, 'maybe_migrate' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_migrate' ) );
		add_action( 'admin_notices', array( __CLASS__, 'plugins_notice' ) );
		add_action( 'admin_notices', array( __CLASS__, 'migrated_notice' ) );
		add_action( 'admin_post_crizforms_cf7_dismiss', array( __CLASS__, 'dismiss' ) );
		add_action( 'admin_post_crizforms_cf7_migrated_dismiss', array( __CLASS__, 'migrated_dismiss' ) );
		// After switching: say on the Plugins screen what deactivating or deleting Criz Forms would do.
		add_action( 'after_plugin_row_' . plugin_basename( CRIZFORMS_FILE ), array( __CLASS__, 'plugin_row' ), 10, 0 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'plugins_script' ) );
	}

	/**
	 * What deactivating or deleting Criz Forms does to a switched site, for the Plugins screen.
	 *
	 * @return string
	 */
	public static function leaving_text() {
		$text = __( 'Your pages show Criz Forms\' forms in place of Contact Form 7\'s. Deactivating or deleting Criz Forms leaves those pages without a form, so if you\'re going back to Contact Form 7, switch back first.', 'criz-forms' );
		if ( Settings::get( 'advanced.uninstall_delete', false ) ) {
			$text .= ' ' . __( 'Because "Delete all data when the plugin is deleted" is on, deleting Criz Forms puts Contact Form 7\'s shortcodes back on your pages before it removes its data. Places that changed since the switch keep the Criz form, and the list of them is kept, so installing Criz Forms again shows where they are.', 'criz-forms' );
		} else {
			$text .= ' ' . __( 'Deleting Criz Forms keeps its record of the swaps, so you can install it again and switch back.', 'criz-forms' );
		}
		return $text;
	}

	/**
	 * Under Criz Forms on the Plugins screen, while the site is switched: what deactivating or
	 * deleting it does, and a link to switch back first.
	 */
	public static function plugin_row() {
		if ( ! self::takeover()['on'] || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		$table = isset( $GLOBALS['wp_list_table'] ) ? $GLOBALS['wp_list_table'] : null;
		$cols  = is_object( $table ) && method_exists( $table, 'get_column_count' ) ? (int) $table->get_column_count() : 4;
		printf(
			'<tr class="plugin-update-tr active crizforms-switched"><td colspan="%1$d" class="plugin-update colspanchange"><div class="notice inline notice-warning notice-alt"><p>%2$s <a href="%3$s">%4$s</a></p></div></td></tr>',
			(int) $cols,
			esc_html( self::leaving_text() ),
			esc_url( admin_url( 'admin.php?page=crizforms-switch#switch-back' ) ),
			esc_html__( 'Switch back first', 'criz-forms' )
		);
	}

	/**
	 * On the Plugins screen of a switched site: ask before Criz Forms is deactivated, from its own
	 * link or with Bulk actions → Deactivate. (WordPress offers Delete only once it's inactive, so
	 * deactivating is the step to ask about. WP-CLI gets a warning instead: see Installer::deactivate().)
	 *
	 * @param string $hook Admin page.
	 */
	public static function plugins_script( $hook ) {
		if ( 'plugins.php' !== $hook || ! self::takeover()['on'] || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		wp_register_script( 'crizforms-plugins', false, array(), CRIZFORMS_VERSION, true );
		wp_enqueue_script( 'crizforms-plugins' );
		wp_add_inline_script(
			'crizforms-plugins',
			sprintf(
				'(function(){var f=%1$s,msg=%2$s;function ask(e){if(!window.confirm(msg)){e.preventDefault();e.stopImmediatePropagation();}}'
				. 'document.querySelectorAll("tr[data-plugin]").forEach(function(r){if(r.getAttribute("data-plugin")===f){r.querySelectorAll(".deactivate a").forEach(function(a){a.addEventListener("click",ask);});}});'
				. 'var b=document.getElementById("bulk-action-form");if(b){b.addEventListener("submit",function(e){var go=["action","action2"].some(function(n){var s=b.querySelector("[name=\""+n+"\"]");return s&&"deactivate-selected"===s.value;});'
				. 'var mine=Array.prototype.some.call(b.querySelectorAll("input[name=\"checked[]\"]:checked"),function(c){return c.value===f;});if(go&&mine){ask(e);}});}})();',
				wp_json_encode( plugin_basename( CRIZFORMS_FILE ) ),
				wp_json_encode( self::leaving_text() . "\n\n" . __( 'Go ahead anyway?', 'criz-forms' ) )
			)
		);
	}

	/* ------------------------------------------------------------ Admin: where the switch shows */

	/**
	 * Whether this site has Contact Form 7 forms (its plugin may already be off; the forms remain).
	 *
	 * @return bool
	 */
	public static function has_cf7_forms() {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT ID FROM %i WHERE post_type = %s AND post_status <> %s LIMIT 1', $wpdb->posts, 'wpcf7_contact_form', 'trash' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Whether the switch screen is offered (Contact Form 7 forms exist, or a switch was made).
	 *
	 * @return bool
	 */
	public static function visible() {
		return self::takeover()['on'] || self::has_cf7_forms();
	}

	/**
	 * Whether to invite this user to switch: they manage forms, Contact Form 7 forms exist, the site
	 * hasn't switched, and they haven't said "Not now".
	 *
	 * @return bool
	 */
	public static function invite() {
		return current_user_can( Installer::CAP_MANAGE ) && ! self::takeover()['on'] && ! get_user_meta( get_current_user_id(), self::DISMISSED, true ) && self::has_cf7_forms();
	}

	/**
	 * The invitation on the Plugins screen (the Forms screen shows its own).
	 */
	public static function plugins_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'plugins' !== $screen->id || ! self::invite() ) {
			return;
		}
		printf(
			'<div class="notice notice-info"><p><strong>%1$s</strong> %2$s <a class="button button-primary" href="%3$s">%4$s</a> <a href="%5$s">%6$s</a></p></div>',
			esc_html__( 'Contact Form 7 found.', 'criz-forms' ),
			esc_html__( 'Switch in a few minutes and keep your past entries.', 'criz-forms' ),
			esc_url( admin_url( 'admin.php?page=crizforms-switch' ) ),
			esc_html__( 'Start', 'criz-forms' ),
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=crizforms_cf7_dismiss' ), 'crizforms_cf7_dismiss' ) ),
			esc_html__( 'Not now', 'criz-forms' )
		);
	}

	/**
	 * "Not now" on the Plugins screen.
	 */
	public static function dismiss() {
		check_admin_referer( 'crizforms_cf7_dismiss' );
		if ( current_user_can( Installer::CAP_MANAGE ) ) {
			update_user_meta( get_current_user_id(), self::DISMISSED, 1 );
		}
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'plugins.php' ) );
		exit;
	}

	/**
	 * Switch settings (the option keeps its first name, "takeover").
	 *
	 * @return array on (the site has switched: its pages show the Criz forms), styling (add Contact
	 *               Form 7's CSS class names), events (fire its browser events), switched_at (when).
	 */
	public static function takeover() {
		$t = get_option( self::TAKEOVER, array() );
		$t = is_array( $t ) ? $t : array();
		return array(
			'on'          => ! empty( $t['on'] ),
			'styling'     => ! isset( $t['styling'] ) || ! empty( $t['styling'] ),
			'events'      => ! isset( $t['events'] ) || ! empty( $t['events'] ),
			'switched_at' => isset( $t['switched_at'] ) ? (int) $t['switched_at'] : 0,
		);
	}

	/**
	 * Whether a Criz form fires Contact Form 7's browser events: it was switched from a Contact Form 7
	 * form and the owner left "Fire Contact Form 7's browser events" on.
	 *
	 * @param int $form_id Criz form ID.
	 * @return bool
	 */
	public static function fires_cf7_events( $form_id ) {
		return self::takeover()['events'] && in_array( (int) $form_id, array_map( 'intval', Import::cf7_map()['ids'] ), true );
	}

	/**
	 * Whether this request is an admin's preview of the switch.
	 *
	 * @return bool
	 */
	public static function previewing() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display switch, limited to admins.
		return ! empty( $_GET[ self::PREVIEW_ARG ] ) && current_user_can( Installer::CAP_MANAGE );
	}

	/**
	 * An admin's preview before switching: show the Criz forms where Contact Form 7's are, without
	 * changing anything. With Contact Form 7 on, its shortcodes are answered just before it would
	 * answer them; with it already off, the page's content is swapped on the way out (not saved).
	 */
	public static function preview_boot() {
		if ( ! self::previewing() || self::takeover()['on'] ) {
			return;
		}
		add_action( 'template_redirect', array( __CLASS__, 'no_cache' ), 0 );
		if ( defined( 'WPCF7_VERSION' ) ) {
			add_filter( 'pre_do_shortcode_tag', array( __CLASS__, 'preempt' ), 10, 3 );
		} else {
			add_filter( 'the_content', array( __CLASS__, 'preview_content' ), 8 ); // Before blocks and shortcodes run.
		}
	}

	/**
	 * Keep browsers and proxies from storing an admin's preview (page caches skip logged-in visits).
	 */
	public static function no_cache() {
		nocache_headers();
	}

	/**
	 * Preview with Contact Form 7 already off: the content as it would be after switching.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public static function preview_content( $content ) {
		$pairs = array();
		if ( self::too_busy( (string) $content ) ) {
			return (string) $content; // Too big to read safely: the switch leaves it alone, so the preview does too.
		}
		return self::rewrite_text( (string) $content, $pairs ); // Unchanged if it can't be read safely.
	}

	/**
	 * Preview while Contact Form 7 is on: answer its shortcodes before it does.
	 *
	 * @param false|string $out  Short-circuit output.
	 * @param string       $tag  Shortcode.
	 * @param array|string $attr Attributes.
	 * @return false|string
	 */
	public static function preempt( $out, $tag, $attr ) {
		if ( 'contact-form-7' !== $tag && 'contact-form' !== $tag ) {
			return $out;
		}
		if ( 'contact-form' === $tag && ! ( is_array( $attr ) && isset( $attr[0] ) && ctype_digit( (string) $attr[0] ) ) ) {
			return $out; // Not Contact Form 7's legacy form (Jetpack also uses this name).
		}
		return self::shortcode( is_array( $attr ) ? $attr : array(), '', $tag );
	}

	/**
	 * For the preview only (never registered as a shortcode): [contact-form-7 id="…" title="…"
	 * html_id="…" html_class="…" html_name="…" html_title="…"] and legacy [contact-form 3 "Title"],
	 * shown as the imported Criz form.
	 *
	 * @param array|string $atts    Attributes.
	 * @param string       $content Content.
	 * @param string       $tag     Shortcode.
	 * @return string
	 */
	public static function shortcode( $atts, $content = '', $tag = 'contact-form-7' ) {
		$atts = is_array( $atts ) ? $atts : array();
		if ( 'contact-form' === $tag ) {
			$form = self::form_for_legacy( isset( $atts[0] ) ? (int) $atts[0] : 0, isset( $atts[1] ) ? (string) $atts[1] : '' );
		} else {
			$form = self::form_for( isset( $atts['id'] ) ? (string) $atts['id'] : '', isset( $atts['title'] ) ? (string) $atts['title'] : '' );
		}
		return self::answer( $form, $atts );
	}

	/**
	 * The Contact Form 7 form a Criz form was imported from, once the site has switched (so the
	 * [crizforms] shortcode and block show it with Contact Form 7's wrapper, class names and events).
	 *
	 * @param int $form_id Criz form ID.
	 * @return int Contact Form 7 form ID, or 0.
	 */
	public static function switched_from( $form_id ) {
		if ( ! self::takeover()['on'] && ! self::previewing() ) {
			return 0;
		}
		$cf7 = array_search( (int) $form_id, array_map( 'intval', Import::cf7_map()['ids'] ), true );
		return false === $cf7 ? 0 : (int) $cf7;
	}

	/**
	 * Which Criz form stands in for the Contact Form 7 form a shortcode or block means. The Contact
	 * Form 7 form is found first, the way Contact Form 7 finds it (a hash of 7+ hex characters, then
	 * the post ID, then the exact title, only when neither found a form), and then mapped to the form
	 * imported from it. A form that wasn't imported gets nothing (the place is listed by hand), never
	 * another imported form that happens to share its title. When the Contact Form 7 form no longer
	 * exists, the hash and ID the import recorded are used.
	 *
	 * @param string $id    id attribute.
	 * @param string $title title attribute.
	 * @return array{form:int, cf7:int} Criz form ID (0 = none) and Contact Form 7 ID.
	 */
	public static function form_for( $id, $title = '' ) {
		$map = Import::cf7_map();
		$cf7 = self::find_form( $id, $title );
		if ( ! $cf7 ) {
			$cf7 = self::recorded_cf7( $id, $map );
		}
		$fid = $cf7 && isset( $map['ids'][ $cf7 ] ) ? (int) $map['ids'][ $cf7 ] : 0;
		return array(
			'form' => $fid,
			'cf7'  => $fid ? (int) $cf7 : 0,
		);
	}

	/**
	 * The Contact Form 7 form a hash or ID meant, from what the import recorded (for a form deleted
	 * since). Never by title.
	 *
	 * @param string $id  id attribute.
	 * @param array  $map Import::cf7_map().
	 * @return int Contact Form 7 form ID, or 0.
	 */
	private static function recorded_cf7( $id, array $map ) {
		$id = strtolower( trim( (string) $id ) );
		if ( strlen( $id ) >= 7 ) {
			foreach ( $map['hashes'] as $hash => $f ) {
				if ( 0 === strpos( strtolower( (string) $hash ), $id ) ) {
					$cf7 = array_search( (int) $f, array_map( 'intval', $map['ids'] ), true );
					return false === $cf7 ? 0 : (int) $cf7;
				}
			}
		}
		$n = (int) $id; // As Contact Form 7 reads an ID: "47abc" is 47.
		return $n > 0 && isset( $map['ids'][ $n ] ) ? $n : 0;
	}

	/**
	 * Lookup for legacy [contact-form N "Title"]: the form with that pre-3.0 ID, as Contact Form 7
	 * finds it (or as the import recorded it). Contact Form 7 never looks this tag up by its title,
	 * so neither does this: an unknown N gets nothing (the place is listed by hand).
	 *
	 * @param int    $old   Pre-3.0 ID.
	 * @param string $title Title (not used for the lookup).
	 * @return array{form:int, cf7:int}
	 */
	public static function form_for_legacy( $old, $title = '' ) {
		unset( $title );
		$map = Import::cf7_map();
		$cf7 = $old ? self::find_legacy( (int) $old ) : 0;
		if ( ! $cf7 && $old && isset( $map['legacy'][ (int) $old ] ) ) {
			$c   = array_search( (int) $map['legacy'][ (int) $old ], array_map( 'intval', $map['ids'] ), true );
			$cf7 = false === $c ? 0 : (int) $c;
		}
		$fid = $cf7 && isset( $map['ids'][ $cf7 ] ) ? (int) $map['ids'][ $cf7 ] : 0;
		return array(
			'form' => $fid,
			'cf7'  => $fid ? (int) $cf7 : 0,
		);
	}

	/**
	 * The Criz form in place of a Contact Form 7 form, with what pages, themes and tracking expect
	 * of one: the unit-tag wrapper id, Contact Form 7's CSS class names (setting), its shortcode's
	 * html_* attributes, and the data form.js needs to fire Contact Form 7's browser events (setting).
	 * No match, or a Criz form that isn't published: the renderer's "form doesn't exist or is not
	 * published" notice for admins, nothing for visitors, and no Contact Form 7 wrapper (so the page
	 * check doesn't count it as working).
	 * Used by the [crizforms] shortcode and block for switched forms, and by the preview.
	 *
	 * @param array $form form_for() result: form (Criz form ID), cf7 (Contact Form 7 form ID).
	 * @param array $atts html_id, html_class, html_name, html_title.
	 * @return string
	 */
	public static function answer( array $form, array $atts ) {
		if ( ! $form['form'] ) {
			return Renderer::render( 0 );
		}
		$criz = Forms::get( (int) $form['form'] );
		if ( ! $criz || 'publish' !== $criz['status'] ) {
			return Renderer::render( (int) $form['form'] );
		}
		$t       = self::takeover();
		$styling = $t['styling'];
		$post    = in_the_loop() ? (int) get_the_ID() : 0;
		$unit    = sprintf( 'wpcf7-f%d-%so%d', $form['cf7'], $post ? 'p' . $post . '-' : '', ++self::$units );
		$classes = array( 'crizforms-cf7' );
		if ( $styling ) {
			$classes[] = 'wpcf7';
		}
		$extra = array_filter( preg_split( '/\s+/', trim( isset( $atts['html_class'] ) ? (string) $atts['html_class'] : '' ) ) );
		$inner = Renderer::render(
			$form['form'],
			array(
				'id'    => isset( $atts['html_id'] ) ? sanitize_html_class( (string) $atts['html_id'] ) : '',
				'class' => implode( ' ', array_map( 'sanitize_html_class', array_merge( $styling ? array( 'wpcf7-form' ) : array(), $extra ) ) ),
				'name'  => isset( $atts['html_name'] ) ? sanitize_text_field( (string) $atts['html_name'] ) : '',
				'label' => isset( $atts['html_title'] ) ? sanitize_text_field( (string) $atts['html_title'] ) : '',
			)
		);
		$data = '';
		if ( $t['events'] ) {
			$map    = Import::cf7_map();
			$locale = $form['cf7'] ? (string) get_post_meta( $form['cf7'], '_locale', true ) : '';
			$data   = ' data-cf7="' . esc_attr(
				(string) wp_json_encode(
					array(
						'id'     => $form['cf7'],
						'unit'   => $unit,
						'post'   => $post,
						'locale' => '' !== $locale ? $locale : get_locale(),
						'names'  => isset( $map['fields'][ $form['form'] ] ) ? $map['fields'][ $form['form'] ] : array(),
					)
				)
			) . '"';
		}
		$note = '';
		if ( ! $t['on'] && self::previewing() ) {
			$note = '<p class="crizforms-cf7-preview">' . esc_html__( 'Preview: Criz Forms is showing here in place of Contact Form 7. Visitors still see Contact Form 7.', 'criz-forms' ) . '</p>';
		}
		// The Criz form sits one level inside the wrapper, so Contact Form 7's own script (which takes
		// over ".wpcf7 > form" while it's still on, as in a preview) never touches it.
		return sprintf( '<div class="%s" id="%s" data-wpcf7-id="%d"%s>%s%s</div>', esc_attr( implode( ' ', $classes ) ), esc_attr( $unit ), (int) $form['cf7'], $data, $note, $inner );
	}

	/* ------------------------------------------------------------ Switching */

	/**
	 * Switch: swap Contact Form 7's shortcodes and blocks on the site's pages for Criz Forms ones,
	 * turn Contact Form 7 off (never deleted) unless asked not to, and empty page caches so visitors
	 * get the new forms. Running it again swaps anything left (a form imported since). A
	 * network-activated Contact Form 7 on multisite can't be turned off from one site, so nothing is
	 * switched then.
	 *
	 * @param bool $deactivate Turn Contact Form 7 off too (it stays on while an active plugin needs it).
	 * @return array|\WP_Error on, swapped (forms swapped on pages), cf7_off, needed_by (names of the
	 *                        plugins that kept it on), purged (cache names).
	 */
	public static function switch_on( $deactivate = true ) {
		$status = self::cf7_status();
		$needed = '' !== $status['plugin'] && is_plugin_active( $status['plugin'] ) ? $status['needed_by'] : array(); // cf7_status() loaded the plugin API.
		if ( $needed ) {
			$deactivate = false; // WordPress's Plugins screen refuses too: those plugins would run without it.
		}
		if ( $deactivate && $status['network'] ) {
			return new \WP_Error( 'crizforms_cf7_network', __( 'Contact Form 7 is network-activated on this multisite, so it can\'t be turned off from this site. Ask your network admin to turn it off here, then switch again.', 'criz-forms' ), array( 'status' => 409 ) );
		}
		if ( $deactivate && '' !== $status['plugin'] && ! current_user_can( 'activate_plugins' ) ) {
			return new \WP_Error( 'crizforms_cf7_cap', __( 'Turning plugins off needs an administrator.', 'criz-forms' ), array( 'status' => 403 ) );
		}
		$swapped = self::rewrite_all();
		if ( ! is_int( $swapped ) ) {
			return self::not_run( $swapped ); // Nothing else changes: the switch stays as it was, and so does Contact Form 7.
		}
		$was = self::takeover();
		self::save_takeover(
			array(
				'on'          => true,
				'switched_at' => $was['on'] && $was['switched_at'] ? $was['switched_at'] : time(),
			)
		);
		$off = false;
		if ( $deactivate && '' !== $status['plugin'] ) {
			self::load_plugin_api();
			if ( is_plugin_active( $status['plugin'] ) ) {
				deactivate_plugins( $status['plugin'] );
			}
			$off = ! is_plugin_active( $status['plugin'] );
		}
		return array(
			'on'        => true,
			'swapped'   => $swapped,
			'cf7_off'   => $off,
			'needed_by' => $needed,
			'purged'    => self::purge_caches(),
		);
	}

	/**
	 * Switch back: put Contact Form 7's shortcodes and blocks back where they were swapped (each only
	 * where it was made; places changed since keep the Criz form and are listed), turn it back on,
	 * empty page caches.
	 *
	 * @param bool $reactivate Turn Contact Form 7 back on.
	 * @return array|\WP_Error on, restored (forms put back), kept (places left), cf7_on, purged.
	 */
	public static function switch_back( $reactivate = true ) {
		$why = self::no_switch_back();
		if ( '' !== $why ) {
			return new \WP_Error( self::cf7_forms_gone() ? 'crizforms_cf7_forms_gone' : 'crizforms_cf7_missing', $why, array( 'status' => 409 ) );
		}
		$plugin = self::cf7_plugin(); // '' when Contact Form 7 runs without a plugin file (must-use, bundled): nothing to turn on.
		if ( $reactivate && '' !== $plugin && ! current_user_can( 'activate_plugins' ) ) {
			return new \WP_Error( 'crizforms_cf7_cap', __( 'Turning plugins on needs an administrator.', 'criz-forms' ), array( 'status' => 403 ) );
		}
		$restored = self::undo_all();
		if ( ! is_int( $restored ) ) {
			return self::not_run( $restored ); // Nothing else changes: the switch stays on, and Contact Form 7 as it was.
		}
		self::save_takeover(
			array(
				'on'          => false,
				'switched_at' => 0,
			)
		);
		$on = defined( 'WPCF7_VERSION' );
		if ( $reactivate && '' !== $plugin ) {
			self::load_plugin_api();
			if ( ! is_plugin_active( $plugin ) ) {
				$res = activate_plugin( $plugin );
				if ( is_wp_error( $res ) ) {
					return $res;
				}
			}
			$on = $on || is_plugin_active( $plugin );
		}
		return array(
			'on'       => false,
			'restored' => $restored,
			'kept'     => count( self::kept() ),
			'cf7_on'   => $on,
			'purged'   => self::purge_caches(),
		);
	}

	/**
	 * Why a swap or Switch back didn't run, or didn't finish, as an answer for the wizard.
	 *
	 * @param int|false|null $result rewrite_all() or undo_all(): null when another request holds the
	 *                               lock, false when this one lost it part-way.
	 * @return \WP_Error
	 */
	private static function not_run( $result ) {
		if ( false === $result ) {
			return new \WP_Error( 'crizforms_cf7_stopped', __( 'The switch stopped part-way because another request took over. What it finished is recorded, and nothing else was changed. Try again in a minute to finish.', 'criz-forms' ), array( 'status' => 409 ) );
		}
		return new \WP_Error( 'crizforms_cf7_busy', __( 'The switch is already running. Try again in a minute. (If it was interrupted, it can run again after about 10 minutes.)', 'criz-forms' ), array( 'status' => 409 ) );
	}

	/**
	 * Why Switch back can't be offered, or '' when it can.
	 *
	 * - Contact Form 7 was deleted from the Plugins screen: its own uninstall deleted its forms too,
	 *   so putting its shortcodes back would only show "not found". The Criz forms stay.
	 * - Its files are gone but its forms are still there (removed by hand): install it again first.
	 *
	 * @return string
	 */
	public static function no_switch_back() {
		$installed = self::cf7_installed();
		$gone      = self::cf7_forms_gone();
		if ( ! $installed && $gone ) {
			return __( 'Contact Form 7 was deleted, and deleting it also deleted its forms, so switching back isn\'t possible. Your pages keep the Criz forms.', 'criz-forms' );
		}
		if ( $gone ) {
			return __( 'Contact Form 7\'s forms were deleted, so switching back isn\'t possible. Your pages keep the Criz forms.', 'criz-forms' );
		}
		if ( ! $installed ) {
			return __( 'Contact Form 7 isn\'t installed, so switching back would leave its shortcodes on your pages as plain text. Install Contact Form 7 again, then switch back here.', 'criz-forms' );
		}
		return '';
	}

	/**
	 * Whether Contact Form 7 is on this site: as a plugin, or running without a plugin file of its own
	 * (a must-use plugin, bundled in a theme, or installed with Composer).
	 *
	 * @return bool
	 */
	public static function cf7_installed() {
		return defined( 'WPCF7_VERSION' ) || class_exists( 'WPCF7_ContactForm', false ) || '' !== self::cf7_plugin();
	}

	/**
	 * Whether every Contact Form 7 form that was imported is gone (deleted, as Contact Form 7's own
	 * uninstall does), so there's nothing to switch back to.
	 *
	 * @return bool
	 */
	public static function cf7_forms_gone() {
		global $wpdb;
		$ids = array_filter( array_map( 'intval', array_keys( Import::cf7_map()['ids'] ) ) );
		if ( ! $ids ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$left = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE post_type = %s AND ID IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $wpdb->posts, 'wpcf7_contact_form' ), $ids ) ) );
		return 0 === $left;
	}

	/**
	 * Stop warning about past entries on the Done step (the owner knows about them). Each warning is
	 * remembered with what it said, so it comes back if more entries arrive.
	 *
	 * @param array $keys Warning => what it counted ("held:got:newer:unreadable:files left").
	 * @return array All the warnings stopped.
	 */
	public static function entries_ok( array $keys ) {
		$ok = get_option( self::LEFT_OK, array() );
		$ok = is_array( $ok ) ? $ok : array();
		foreach ( $keys as $k => $sig ) {
			if ( is_string( $k ) && preg_match( '/^[a-z0-9:_-]{1,60}$/i', $k ) && is_scalar( $sig ) && preg_match( '/^[0-9:]{1,80}$/', (string) $sig ) ) {
				$ok[ $k ] = (string) $sig;
			}
		}
		$ok = array_slice( $ok, -500, null, true );
		update_option( self::LEFT_OK, $ok, false );
		return $ok;
	}

	/**
	 * Change the takeover's choices (styling hooks, browser events).
	 *
	 * @param array $changes styling, events (booleans).
	 * @return array takeover()
	 */
	public static function set_choices( array $changes ) {
		$keep = array();
		foreach ( array( 'styling', 'events' ) as $k ) {
			if ( array_key_exists( $k, $changes ) ) {
				$keep[ $k ] = (bool) $changes[ $k ];
			}
		}
		self::save_takeover( $keep );
		return self::takeover();
	}

	/**
	 * Merge into the takeover option.
	 *
	 * @param array $changes Keys to change.
	 */
	private static function save_takeover( array $changes ) {
		update_option( self::TAKEOVER, array_merge( self::takeover(), $changes ), true );
	}

	/**
	 * WordPress's plugin functions (loaded on the front end and in REST only when asked).
	 */
	private static function load_plugin_api() {
		if ( ! function_exists( 'deactivate_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
	}

	/**
	 * Empty the page caches we know how to empty, so cached pages stop showing Contact Form 7's form.
	 *
	 * @return string[] Names of the caches emptied.
	 */
	public static function purge_caches() {
		$done = array();
		if ( class_exists( '\WpeCommon' ) ) {
			foreach ( array( 'purge_memcached', 'purge_varnish_cache', 'clear_maxcdn_cache' ) as $m ) {
				if ( method_exists( '\WpeCommon', $m ) ) {
					call_user_func( array( '\WpeCommon', $m ) );
				}
			}
			$done[] = 'WP Engine';
		}
		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
			$done[] = 'WP Rocket';
		}
		if ( function_exists( 'w3tc_flush_all' ) ) {
			w3tc_flush_all();
			$done[] = 'W3 Total Cache';
		}
		if ( defined( 'LSCWP_V' ) || has_action( 'litespeed_purge_all' ) ) {
			do_action( 'litespeed_purge_all' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own hook.
			$done[] = 'LiteSpeed Cache';
		}
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			wp_cache_clear_cache();
			$done[] = 'WP Super Cache';
		}
		if ( function_exists( 'sg_cachepress_purge_everything' ) ) {
			sg_cachepress_purge_everything();
			$done[] = 'SiteGround';
		} elseif ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			sg_cachepress_purge_cache();
			$done[] = 'SiteGround';
		}
		return $done;
	}

	/* ------------------------------------------------------------ Swapping on pages */

	/** Characters of text kept on each side of a swap, to find it again when switching back. */
	const CONTEXT = 32;

	/** Longest shortcode attribute text read (keeps the patterns linear on very long posts). */
	const MAX_ATTS = 2000;

	/**
	 * Elementor widgets whose text a form can sit in (Shortcode, Text, HTML), and the setting holding
	 * it. Only that setting of that widget is swapped (or read as switching by itself).
	 */
	const ELEMENTOR_KEYS = array(
		'shortcode'   => 'shortcode',
		'text-editor' => 'editor',
		'html'        => 'html',
	);

	/** Post statuses the swap changes and the page check reads (trash and revisions are left alone). */
	const STATUSES = array( 'publish', 'private', 'future', 'draft', 'pending' );

	/** Widget settings that hold text, HTML or blocks, by widget option. */
	const WIDGET_KEYS = array(
		'widget_text'        => 'text',
		'widget_custom_html' => 'content',
		'widget_block'       => 'content',
	);

	/** Option: places the swap left alone because their markup couldn't be read safely. */
	const SKIPPED = 'crizforms_cf7_skipped';

	/** Option: swaps Switch back left in place because the page had changed there. */
	const KEPT = 'crizforms_cf7_kept';

	/** Option: set by the one-time migration, for the notice that links to the page check. */
	const MIGRATED = 'crizforms_cf7_migrated';

	/** Option row held while swapping or switching back (inserted with INSERT IGNORE, so only one runs). */
	const LOCK = 'crizforms_cf7_lock';

	/** Seconds after which a lock that hasn't been refreshed belongs to a request that died. */
	const LOCK_STALE = 600;

	/** Option name prefix of the undo record of one place (the place key's md5 follows). */
	const LOG_PREFIX = 'crizforms_cf7_rw_';

	/** Most forms swapped in one place; a busier place is listed to fix by hand instead. */
	const MAX_SWAPS = 20;

	/** Most Contact Form 7 references the page check reads in one piece of content. */
	const MAX_REFS = 100;

	/**
	 * Largest content (bytes) the swap, Switch back and the page check read. Reading text into runs
	 * takes far more memory than the text itself, so a bigger place is listed to fix by hand.
	 */
	const MAX_BYTES = 524288;

	/** Most tags (counted by "<") in content those read; more is listed to fix by hand. */
	const MAX_TAGS = 20000;

	/** Places Switch back deals with between saves of the record index. */
	const INDEX_EVERY = 50;

	/** Option: warnings about past entries the owner chose to stop on the Done step (key => what was seen). */
	const LEFT_OK = 'crizforms_cf7_left_ok';

	/** Cron event that runs the one-time migration after an update. */
	const MIGRATE_HOOK = 'crizforms_cf7_migrate';

	/** Whether the last read of a piece of text gave up (a pattern failed), so nothing was changed. */
	private static $failed = false;

	/** The lock's value while this request holds it ('' when it doesn't). */
	private static $lock = '';

	/** When this request last refreshed the lock. */
	private static $lock_at = 0;

	/** How many times this request took the lock it already holds (released when back to 0). */
	private static $depth = 0;

	/** Whether the lock is released when this request ends, even if it ends in an error. */
	private static $on_shutdown = false;

	/** Whether the last swap or Switch back stopped part-way because another request took the lock. */
	private static $stopped = false;

	/** Changes to the record index not saved yet: place => entry, or null to remove it. */
	private static $index_changes = array();

	/** Places added to the index before swapping them in this batch (dropped again if not swapped). */
	private static $reserved = array();

	/** find_form() and find_legacy() answers for this request. */
	private static $found = array();

	/**
	 * Text split into runs of text and markup, the way WordPress's own shortcode code splits it
	 * (wp_html_split()): even keys are text between tags, odd keys are tags and comments.
	 *
	 * @param string $text Text.
	 * @return string[]|null Null if it couldn't be split exactly.
	 */
	private static function tokens( $text ) {
		$text = (string) $text;
		if ( ! function_exists( 'wp_html_split' ) ) {
			return null;
		}
		$t = wp_html_split( $text );
		return is_array( $t ) && implode( '', $t ) === $text ? $t : null;
	}

	/**
	 * Whether a markup run is one of the Contact Form 7 block's comments.
	 *
	 * @param string $token Markup.
	 * @return array|null kind (open | self | close) and json (its attributes), or null.
	 */
	private static function cf7_block( $token ) {
		if ( 0 !== strpos( $token, '<!--' ) || false === strpos( $token, self::BLOCK ) ) {
			return null;
		}
		$name = preg_quote( self::BLOCK, '/' );
		$r    = preg_match( '/^<!--\s+\/wp:' . $name . '\s+-->$/', $token );
		if ( false === $r ) {
			self::$failed = true;
			return null;
		}
		if ( $r ) {
			return array(
				'kind' => 'close',
				'json' => '',
			);
		}
		$r = preg_match( '/^<!--\s+wp:' . $name . '(?:\s+(\{.*\}))?\s+(\/)?-->$/s', $token, $m );
		if ( false === $r ) {
			self::$failed = true;
			return null;
		}
		return $r ? array(
			'kind' => empty( $m[2] ) ? 'open' : 'self',
			'json' => isset( $m[1] ) ? (string) $m[1] : '',
		) : null;
	}

	/**
	 * Contact Form 7's shortcodes and blocks in a piece of text, swapped for Criz Forms ones where
	 * the form was imported. Only text between tags and whole Contact Form 7 blocks are changed:
	 * nothing inside a tag (an attribute, a block's settings) is ever touched, so a shortcode there is
	 * left for the owner to fix by hand. If the text can't be read safely, it comes back unchanged.
	 *
	 * - The block becomes the Criz Forms block, or a Shortcode block when it set HTML attributes or
	 *   a CSS class (the Criz Forms block has no settings for those).
	 * - [contact-form-7 …] and legacy [contact-form N "Title"] become [crizforms id="…"], keeping
	 *   html_id, html_class, html_name and html_title. [[escaped]] shortcodes are left alone, and so is
	 *   Jetpack's [contact-form] (no number).
	 *
	 * @param string $text  Text.
	 * @param array  $pairs Gets one record per swap: before, after, at (offset in the result), pre and
	 *                      post (the text around it, to find it again), path (where in a structure).
	 * @param array  $path  Where the text sits in a structure (Elementor data, a widget).
	 * @return string
	 */
	public static function rewrite_text( $text, array &$pairs, array $path = array() ) {
		self::$failed = false;
		$text         = (string) $text;
		if ( false === strpos( $text, '[contact-form' ) && false === strpos( $text, self::BLOCK ) ) {
			return $text;
		}
		$tokens = self::tokens( $text );
		if ( null === $tokens ) {
			self::$failed = true;
			return $text;
		}
		$out   = '';
		$found = array();
		$n     = count( $tokens );
		for ( $i = 0; $i < $n; $i++ ) {
			$tok = $tokens[ $i ];
			if ( 0 === $i % 2 ) {
				$swapped = self::swap_shortcodes( $tok, strlen( $out ), $found );
				if ( null === $swapped ) {
					self::$failed = true;
					return $text;
				}
				$out .= $swapped;
				continue;
			}
			// Markup: only a whole Contact Form 7 block is swapped.
			$block = self::cf7_block( $tok );
			if ( self::$failed ) {
				return $text;
			}
			$end = -1;
			if ( $block && 'self' === $block['kind'] ) {
				$end = $i;
			} elseif ( $block && 'open' === $block['kind'] ) {
				// Its closing comment, a few runs on (a block holds a <div> and the shortcode).
				for ( $j = $i + 2; $j < $n && $j <= $i + 20; $j += 2 ) {
					$next = self::cf7_block( $tokens[ $j ] );
					if ( self::$failed ) {
						return $text;
					}
					if ( $next ) {
						$end = 'close' === $next['kind'] ? $j : -1;
						break;
					}
				}
			}
			$after = $end >= 0 ? self::block_after( $block['json'] ) : '';
			if ( '' === $after ) {
				$out .= $tok;
				continue;
			}
			$found[] = array( strlen( $out ), implode( '', array_slice( $tokens, $i, $end - $i + 1 ) ), $after );
			$out    .= $after;
			$i       = $end;
		}
		foreach ( $found as $f ) {
			list( $at, $before, $after ) = $f;
			$pairs[]                     = array(
				'before' => $before,
				'after'  => $after,
				'at'     => $at,
				'pre'    => (string) substr( $out, max( 0, $at - self::CONTEXT ), min( self::CONTEXT, $at ) ),
				'post'   => (string) substr( $out, $at + strlen( $after ), self::CONTEXT ),
				'path'   => $path,
			);
		}
		return $out;
	}

	/**
	 * Swap the shortcodes in one run of text (no tags in it).
	 *
	 * @param string $tok   Text.
	 * @param int    $base  Where the run starts in the result.
	 * @param array  $found Gets [ offset in the result, before, after ] per swap.
	 * @return string|null Null if the pattern failed.
	 */
	private static function swap_shortcodes( $tok, $base, array &$found ) {
		if ( false === strpos( $tok, '[contact-form' ) ) {
			return $tok;
		}
		$max = self::MAX_ATTS;
		$ok  = preg_match_all( '/(?<!\[)\[contact-form-7(\s[^\[\]]{0,' . $max . '})?\](?!\])|(?<!\[)\[contact-form\s+(\d+)(?:\s+"([^"\[\]]{0,' . $max . '})")?[^\[\]]{0,' . $max . '}\](?!\])/', $tok, $ms, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		if ( false === $ok ) {
			return null;
		}
		$out  = '';
		$last = 0;
		foreach ( $ms as $m ) {
			$legacy = isset( $m[2] ) && $m[2][1] >= 0;
			if ( $legacy ) {
				$atts = array();
				$form = self::form_for_legacy( (int) $m[2][0], isset( $m[3] ) && $m[3][1] >= 0 ? (string) $m[3][0] : '' );
			} else {
				$atts = self::atts( isset( $m[1] ) && $m[1][1] >= 0 ? (string) $m[1][0] : '' );
				$form = self::form_for( isset( $atts['id'] ) ? (string) $atts['id'] : '', isset( $atts['title'] ) ? (string) $atts['title'] : '' );
			}
			if ( ! $form['form'] ) {
				continue;
			}
			$after   = self::criz_shortcode( $form['form'], $atts );
			$out    .= substr( $tok, $last, $m[0][1] - $last );
			$found[] = array( $base + strlen( $out ), $m[0][0], $after );
			$out    .= $after;
			$last    = $m[0][1] + strlen( $m[0][0] );
		}
		return $out . substr( $tok, $last );
	}

	/**
	 * What a Contact Form 7 block becomes, from its attributes.
	 *
	 * @param string $json The block's attributes.
	 * @return string '' when its form wasn't imported.
	 */
	private static function block_after( $json ) {
		$a = '' !== $json ? json_decode( $json, true ) : array();
		if ( ! is_array( $a ) ) {
			return '';
		}
		$ident = ! empty( $a['hash'] ) ? (string) $a['hash'] : ( ! empty( $a['id'] ) ? (string) $a['id'] : '' );
		$form  = self::form_for( $ident, isset( $a['title'] ) ? (string) $a['title'] : '' );
		if ( ! $form['form'] ) {
			return '';
		}
		$atts = array(
			'html_id'    => isset( $a['htmlId'] ) ? (string) $a['htmlId'] : '',
			'html_class' => trim( ( isset( $a['htmlClass'] ) ? (string) $a['htmlClass'] : '' ) . ' ' . ( isset( $a['className'] ) ? (string) $a['className'] : '' ) ),
			'html_name'  => isset( $a['htmlName'] ) ? (string) $a['htmlName'] : '',
			'html_title' => isset( $a['htmlTitle'] ) ? (string) $a['htmlTitle'] : '',
		);
		return '' === implode( '', $atts )
			? '<!-- wp:criz-forms/form ' . wp_json_encode( array( 'formId' => (int) $form['form'] ) ) . ' /-->'
			: "<!-- wp:shortcode -->\n" . self::criz_shortcode( $form['form'], $atts ) . "\n<!-- /wp:shortcode -->";
	}

	/**
	 * The [crizforms] shortcode for a form, with the HTML attributes Contact Form 7's had.
	 *
	 * @param int   $form_id Criz form ID.
	 * @param array $atts    html_id, html_class, html_name, html_title.
	 * @return string
	 */
	private static function criz_shortcode( $form_id, array $atts ) {
		$out = '[crizforms id="' . (int) $form_id . '"';
		foreach ( array( 'html_id', 'html_class', 'html_name', 'html_title' ) as $k ) {
			$v = isset( $atts[ $k ] ) ? trim( preg_replace( '/\s+/', ' ', str_replace( array( '"', '[', ']', '<', '>' ), '', (string) $atts[ $k ] ) ) ) : '';
			if ( '' !== $v ) {
				$out .= ' ' . $k . '="' . $v . '"';
			}
		}
		return $out . ']';
	}

	/**
	 * Whether a string in Elementor's data is the text setting of a Shortcode, Text or HTML widget:
	 * it sits at <element>.settings.<key>, and that element's widgetType is the one the key belongs to.
	 *
	 * @param array  $path   Where the string sits.
	 * @param string $widget widgetType of the element it sits in ('' when none).
	 * @return bool
	 */
	private static function elementor_slot( array $path, $widget ) {
		$n = count( $path );
		return $n >= 2 && 'settings' === (string) $path[ $n - 2 ] && array_key_exists( (string) $widget, self::ELEMENTOR_KEYS ) && self::ELEMENTOR_KEYS[ (string) $widget ] === (string) $path[ $n - 1 ];
	}

	/**
	 * The widgetType that applies inside an array of Elementor's data: an element sets its own (or none,
	 * for a section or column); anything else keeps the one around it.
	 *
	 * @param array       $value  The array.
	 * @param string|null $widget widgetType around it (null outside Elementor).
	 * @return string|null
	 */
	private static function widget_in( array $value, $widget ) {
		if ( null === $widget || ! ( isset( $value['elType'] ) || isset( $value['widgetType'] ) ) ) {
			return $widget;
		}
		return isset( $value['widgetType'] ) && is_string( $value['widgetType'] ) ? $value['widgetType'] : '';
	}

	/**
	 * rewrite_text() on the strings of a structure that the swap may change. Other settings are never
	 * changed.
	 * - A widget's settings: the strings under one of the given keys.
	 * - Elementor's data ($widget given): only the text setting of a Shortcode, Text or HTML widget.
	 *
	 * @param mixed       $value  Value.
	 * @param array       $pairs  Swaps, as in rewrite_text().
	 * @param array       $keys   Setting names whose text may be swapped (widgets).
	 * @param bool        $failed Set when a piece couldn't be read safely (that piece is left unchanged).
	 * @param array       $path   Where $value sits.
	 * @param string|null $widget Elementor: the widgetType $value sits in ('' at the top); null otherwise.
	 * @return mixed
	 */
	private static function rewrite_walk( $value, array &$pairs, array $keys, &$failed, array $path = array(), $widget = null ) {
		if ( is_array( $value ) ) {
			$widget = self::widget_in( $value, $widget );
			foreach ( $value as $k => $v ) {
				$value[ $k ] = self::rewrite_walk( $v, $pairs, $keys, $failed, array_merge( $path, array( $k ) ), $widget );
			}
			return $value;
		}
		if ( ! is_string( $value ) || ! $path ) {
			return $value;
		}
		if ( null === $widget ? ! in_array( (string) end( $path ), $keys, true ) : ! self::elementor_slot( $path, $widget ) ) {
			return $value;
		}
		$new = self::rewrite_text( $value, $pairs, $path );
		if ( self::$failed ) {
			$failed = true;
		}
		return $new;
	}

	/**
	 * Swaps put back in one piece of text, each only where it was made: at its recorded offset, or
	 * else where its recorded surroundings appear exactly once. The place must still be outside any
	 * tag (a shortcode inside a run of text; a block as whole markup). Anything else is left as it is.
	 *
	 * @param string $text  Text.
	 * @param array  $pairs Swaps made in this text.
	 * @param array  $left  Gets the swaps that weren't put back.
	 * @return string
	 */
	private static function undo_text( $text, array $pairs, array &$left ) {
		$text   = (string) $text;
		$tokens = self::tokens( $text );
		if ( null === $tokens ) {
			foreach ( $pairs as $p ) {
				$left[] = $p;
			}
			return $text;
		}
		$runs = array();
		$pos  = 0;
		foreach ( $tokens as $i => $t ) {
			$runs[] = array( $pos, $pos + strlen( $t ), 1 === $i % 2 );
			$pos   += strlen( $t );
		}
		$places = array();
		foreach ( $pairs as $p ) {
			if ( ! is_array( $p ) || ! isset( $p['before'], $p['after'], $p['at'], $p['pre'], $p['post'] ) || '' === (string) $p['after'] ) {
				$left[] = $p; // Recorded by 0.9.0 without its place: not safe to put back.
				continue;
			}
			$after = (string) $p['after'];
			$at    = (int) $p['at'];
			if ( $at < 0 || substr( $text, $at, strlen( $after ) ) !== $after ) {
				$near  = (string) $p['pre'] . $after . (string) $p['post'];
				$first = strpos( $text, $near );
				$at    = false !== $first && false === strpos( $text, $near, $first + 1 ) ? $first + strlen( (string) $p['pre'] ) : -1;
			}
			$end = $at + strlen( $after );
			$ok  = $at >= 0 && self::safe_place( $runs, $at, $end, 0 === strpos( $after, '<!--' ) );
			foreach ( $places as $q ) {
				if ( $ok && $at < $q[1] && $q[0] < $end ) {
					$ok = false; // Overlaps another swap's place.
				}
			}
			if ( ! $ok ) {
				$left[] = $p;
				continue;
			}
			$places[] = array( $at, $end, (string) $p['before'] );
		}
		usort(
			$places,
			function ( $a, $b ) {
				return $b[0] - $a[0];
			}
		);
		foreach ( $places as $q ) {
			$text = substr_replace( $text, $q[2], $q[0], $q[1] - $q[0] );
		}
		return $text;
	}

	/**
	 * Whether a place is safe to put a swap back: a shortcode wholly inside one run of text, or a
	 * block that starts and ends exactly on markup boundaries.
	 *
	 * @param array $runs  [ start, end, is markup ] per run.
	 * @param int   $start Place.
	 * @param int   $end   End of the place.
	 * @param bool  $block Whether the swap was a block.
	 * @return bool
	 */
	private static function safe_place( array $runs, $start, $end, $block ) {
		$starts = false;
		$ends   = false;
		foreach ( $runs as $r ) {
			if ( ! $block && ! $r[2] && $r[0] <= $start && $end <= $r[1] ) {
				return true;
			}
			if ( $block && $r[2] && $r[0] === $start ) {
				$starts = true;
			}
			if ( $block && $r[2] && $r[1] === $end ) {
				$ends = true;
			}
		}
		return $block && $starts && $ends;
	}

	/**
	 * Swaps put back in a structure, at the path each was made in.
	 *
	 * @param array $value Structure.
	 * @param array $pairs Swaps made in it.
	 * @param array $left  Gets the swaps that weren't put back.
	 * @return array
	 */
	private static function undo_struct( array $value, array $pairs, array &$left ) {
		$by = array();
		foreach ( $pairs as $p ) {
			if ( ! is_array( $p ) || ! isset( $p['path'] ) || ! is_array( $p['path'] ) || ! $p['path'] ) {
				$left[] = $p;
				continue;
			}
			$by[ wp_json_encode( $p['path'] ) ][] = $p;
		}
		foreach ( $by as $group ) {
			$path = $group[0]['path'];
			$ref  = &$value;
			foreach ( $path as $k ) {
				if ( ! is_array( $ref ) || ! array_key_exists( $k, $ref ) ) {
					unset( $ref );
					$ref = null;
					break;
				}
				$ref = &$ref[ $k ];
			}
			if ( ! is_string( $ref ) ) {
				unset( $ref );
				foreach ( $group as $p ) {
					$left[] = $p;
				}
				continue;
			}
			$ref = self::undo_text( $ref, $group, $left );
			unset( $ref );
		}
		return $value;
	}

	/**
	 * The places swapped so far, without their swaps (cheap: one option).
	 *
	 * @return array Keyed by place: type (post | meta | widget), id, post, option, n, count. A place
	 *               recorded by 0.9.1–0.9.2 also carries its pairs here.
	 */
	public static function rewrite_places() {
		$index = get_option( self::REWRITES, array() );
		$out   = array();
		foreach ( is_array( $index ) ? $index : array() as $key => $rec ) {
			if ( is_array( $rec ) && isset( $rec['type'] ) ) {
				$out[ (string) $key ] = $rec;
			}
		}
		return $out;
	}

	/**
	 * Every swap made so far.
	 *
	 * @return array Keyed by place: type (post | meta | widget), id, post, option, n, pairs.
	 */
	public static function rewrites() {
		$out = array();
		foreach ( self::rewrite_places() as $key => $where ) {
			$rec = self::place_log( $key, $where );
			if ( $rec ) {
				$out[ $key ] = $rec;
			}
		}
		return $out;
	}

	/**
	 * One place's undo record, read afresh: its own option, or (recorded by 0.9.1–0.9.2) the index.
	 *
	 * @param string     $key   Place.
	 * @param array|null $where Its index entry, if already read.
	 * @return array|null type, id, post, option, n, pairs.
	 */
	private static function place_log( $key, $where = null ) {
		$rec = get_option( self::LOG_PREFIX . md5( (string) $key ) );
		if ( is_array( $rec ) && isset( $rec['type'], $rec['pairs'] ) && is_array( $rec['pairs'] ) ) {
			return $rec;
		}
		if ( null === $where ) {
			$places = self::rewrite_places();
			$where  = isset( $places[ $key ] ) ? $places[ $key ] : null;
		}
		return is_array( $where ) && isset( $where['pairs'] ) && is_array( $where['pairs'] ) ? $where : null;
	}

	/**
	 * Record swaps for one place, merged into what's already recorded for it (read afresh), and check
	 * the record was saved: the place is only changed if it was. Swaps recorded by an earlier run are
	 * moved to where they sit now (a new swap before them changes their offset, or their surroundings).
	 *
	 * The place's own record is the source of truth; its entry in the index (where, and how many) was
	 * added before the batch began (see index_reserve()) and gets its count when the batch is saved.
	 *
	 * @param string       $key   Place.
	 * @param array        $where type, id, post, option, n.
	 * @param array        $pairs Swaps.
	 * @param string|array $value The place's text (or structure) after these swaps.
	 * @return bool Whether the record is saved.
	 */
	private static function log_add( $key, array $where, array $pairs, $value = null ) {
		$old  = self::place_log( $key );
		$prev = $old ? $old['pairs'] : array();
		if ( $prev && null !== $value ) {
			$prev = self::shift_pairs( $prev, $pairs, $value );
		}
		$all  = array_merge( $prev, $pairs );
		$name = self::LOG_PREFIX . md5( (string) $key );
		update_option( $name, array_merge( $where, array( 'pairs' => $all ) ), false );
		wp_cache_delete( $name, 'options' );
		$saved = get_option( $name );
		if ( ! is_array( $saved ) || ! isset( $saved['pairs'] ) || ! is_array( $saved['pairs'] ) || count( $saved['pairs'] ) !== count( $all ) ) {
			return false; // Too big for the database, or the write failed: leave the place alone.
		}
		self::$index_changes[ (string) $key ] = array_merge( $where, array( 'count' => count( $all ) ) );
		unset( self::$reserved[ (string) $key ] );
		return true;
	}

	/**
	 * Swaps recorded earlier in a place, moved to where they sit after this run's swaps: each offset
	 * shifts by what this run's swaps before it added or took away, and its surroundings are read
	 * again. A swap that isn't found where it should be (the page was edited in between) stays as it
	 * was recorded, for Switch back to look for by its surroundings.
	 *
	 * @param array        $old   Swaps recorded before.
	 * @param array        $new   This run's swaps (offsets in the new text).
	 * @param string|array $value The place's text (or structure) now.
	 * @return array
	 */
	private static function shift_pairs( array $old, array $new, $value ) {
		// This run's swaps per path, as (offset in the text before this run, length change).
		$spans = array();
		foreach ( $new as $p ) {
			$spans[ wp_json_encode( isset( $p['path'] ) && is_array( $p['path'] ) ? $p['path'] : array() ) ][] = $p;
		}
		foreach ( $spans as $k => $list ) {
			usort(
				$list,
				function ( $a, $b ) {
					return (int) $a['at'] - (int) $b['at'];
				}
			);
			$delta = 0;
			$out   = array();
			foreach ( $list as $p ) {
				$d      = strlen( (string) $p['after'] ) - strlen( (string) $p['before'] );
				$out[]  = array( (int) $p['at'] - $delta, $d );
				$delta += $d;
			}
			$spans[ $k ] = $out;
		}
		foreach ( $old as $i => $o ) {
			if ( ! is_array( $o ) || ! isset( $o['at'], $o['after'] ) || '' === (string) $o['after'] ) {
				continue;
			}
			$path = isset( $o['path'] ) && is_array( $o['path'] ) ? $o['path'] : array();
			$key  = wp_json_encode( $path );
			if ( ! isset( $spans[ $key ] ) ) {
				continue;
			}
			$at = (int) $o['at'];
			$to = $at;
			foreach ( $spans[ $key ] as $s ) {
				if ( $s[0] < $at ) {
					$to += $s[1];
				}
			}
			$text = self::string_at( $value, $path );
			$len  = strlen( (string) $o['after'] );
			if ( null === $text || $to < 0 || substr( $text, $to, $len ) !== (string) $o['after'] ) {
				continue;
			}
			$old[ $i ]['at']   = $to;
			$old[ $i ]['pre']  = (string) substr( $text, max( 0, $to - self::CONTEXT ), min( self::CONTEXT, $to ) );
			$old[ $i ]['post'] = (string) substr( $text, $to + $len, self::CONTEXT );
		}
		return $old;
	}

	/**
	 * The string at a path in a structure (or the text itself, for an empty path).
	 *
	 * @param string|array $value Text or structure.
	 * @param array        $path  Path.
	 * @return string|null
	 */
	private static function string_at( $value, array $path ) {
		foreach ( $path as $k ) {
			if ( ! is_array( $value ) || ! array_key_exists( $k, $value ) ) {
				return null;
			}
			$value = $value[ $k ];
		}
		return is_string( $value ) ? $value : null;
	}

	/**
	 * Forget one place's undo record (after Switch back has dealt with it). Its index entry goes with
	 * the next save of the index (a record recorded by 0.9.1–0.9.2 inside the index goes at once).
	 *
	 * @param string $key Place.
	 */
	private static function log_forget( $key ) {
		delete_option( self::LOG_PREFIX . md5( (string) $key ) );
		$index                                = get_option( self::REWRITES, array() );
		self::$index_changes[ (string) $key ] = null;
		if ( is_array( $index ) && isset( $index[ $key ]['pairs'] ) ) {
			self::index_flush();
		}
	}

	/**
	 * The record index as stored now, read past this request's cache.
	 *
	 * @return array
	 */
	private static function index_stored() {
		wp_cache_delete( self::REWRITES, 'options' );
		$index = get_option( self::REWRITES, array() );
		return is_array( $index ) ? $index : array();
	}

	/**
	 * Save the index changes made so far, merged into the index as stored now, and check they're there.
	 *
	 * @return bool Whether they're saved.
	 */
	private static function index_flush() {
		if ( ! self::$index_changes ) {
			return true;
		}
		$index = self::index_stored();
		foreach ( self::$index_changes as $k => $entry ) {
			if ( null === $entry ) {
				unset( $index[ $k ] );
			} else {
				$index[ $k ] = $entry;
			}
		}
		if ( $index ) {
			update_option( self::REWRITES, $index, false );
		} else {
			delete_option( self::REWRITES );
		}
		$check = self::index_stored();
		foreach ( self::$index_changes as $k => $entry ) {
			if ( null === $entry ? isset( $check[ $k ] ) : ! isset( $check[ $k ] ) ) {
				return false;
			}
		}
		self::$index_changes = array();
		return true;
	}

	/**
	 * Before swapping a batch of places: add the ones not in the index yet (marked pending), and save
	 * that, so a request that stops part-way still has every place it changed in the index. One write
	 * per batch, not per place.
	 *
	 * @param array $places Place => type, id, post, option, n.
	 * @return bool Whether the index holds them all.
	 */
	private static function index_reserve( array $places ) {
		$index = self::index_stored();
		foreach ( $places as $k => $where ) {
			if ( ! isset( $index[ $k ] ) && ! isset( self::$index_changes[ $k ] ) ) {
				self::$index_changes[ $k ] = array_merge(
					$where,
					array(
						'count'   => 0,
						'pending' => 1,
					)
				);
				self::$reserved[ $k ]      = true;
			}
		}
		return self::index_flush();
	}

	/**
	 * After a batch: drop the places added before it that weren't swapped after all, and save the
	 * index with the counts of the ones that were.
	 */
	private static function index_settle() {
		foreach ( array_keys( self::$reserved ) as $k ) {
			self::$index_changes[ $k ] = null;
		}
		self::$reserved = array();
		self::index_flush();
	}

	/**
	 * Take the swap lock, like WordPress's own updater does (WP_Upgrader::create_lock()): one row
	 * inserted with INSERT IGNORE, so only one request gets it. Its value carries a random token, so
	 * only the request holding it can refresh or release it. A lock not refreshed for ten minutes
	 * belongs to a request that died, and is taken over only if nobody took it over first. The lock is
	 * also released when this request ends, even after a fatal error, so a crash doesn't hold it.
	 * A request that already holds it may take it again (the one-time migration wraps a swap).
	 *
	 * @return bool
	 */
	private static function lock() {
		global $wpdb;
		if ( '' !== self::$lock ) {
			++self::$depth;
			return true;
		}
		$value  = time() . ':' . bin2hex( random_bytes( 12 ) );
		$insert = $wpdb->prepare( 'INSERT IGNORE INTO %i ( option_name, option_value, autoload ) VALUES ( %s, %s, %s )', $wpdb->options, self::LOCK, $value, 'no' );
		$got    = (int) $wpdb->query( $insert ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		if ( ! $got ) {
			$held = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::LOCK ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( null === $held ) {
				// Released in between: try once more.
				$got = (int) $wpdb->query( $insert ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			} elseif ( self::lock_stale( (string) $held ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$got = (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s', $wpdb->options, $value, self::LOCK, (string) $held ) );
			}
			if ( ! $got ) {
				return false;
			}
		}
		self::$lock    = $value;
		self::$lock_at = time();
		self::$depth   = 0;
		wp_cache_delete( self::LOCK, 'options' );
		if ( ! self::$on_shutdown ) {
			self::$on_shutdown = true;
			register_shutdown_function(
				function () {
					self::unlock( true );
				}
			);
		}
		return true;
	}

	/**
	 * Whether a lock's value belongs to a request that died: not refreshed for ten minutes, or not a
	 * time this code would write (empty, unreadable, or more than a minute in the future).
	 *
	 * @param string $held Lock value ("time:token"; 0.9.1–0.9.2 wrote the time alone).
	 * @return bool
	 */
	private static function lock_stale( $held ) {
		$t = preg_match( '/^(\d{1,12})(?::|$)/', (string) $held, $m ) ? (int) $m[1] : 0;
		return $t <= 0 || $t > time() + MINUTE_IN_SECONDS || time() - $t > self::LOCK_STALE;
	}

	/**
	 * Delete the lock only if it's stale (for uninstall: a live one belongs to another request).
	 */
	public static function drop_stale_lock() {
		global $wpdb;
		$held = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::LOCK ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( null !== $held && self::lock_stale( (string) $held ) ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value = %s', $wpdb->options, self::LOCK, (string) $held ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

	/**
	 * Keep the lock while a long run works (refreshed at most once a minute, so it never looks
	 * abandoned). False when it was lost: the run stops, leaving every place it finished recorded.
	 *
	 * @return bool
	 */
	private static function keep_lock() {
		global $wpdb;
		if ( '' === self::$lock ) {
			return false;
		}
		if ( time() - self::$lock_at < MINUTE_IN_SECONDS ) {
			return true;
		}
		$value = time() . ':' . substr( self::$lock, strpos( self::$lock, ':' ) + 1 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ok = (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s', $wpdb->options, $value, self::LOCK, self::$lock ) );
		// MySQL counts no row when the value didn't change (refreshed in the same second): look.
		if ( ! $ok && $value !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::LOCK ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::$lock    = '';
			self::$depth   = 0;
			self::$stopped = true;
			return false;
		}
		self::$lock    = $value;
		self::$lock_at = time();
		return true;
	}

	/**
	 * Release the lock, only if this request still holds it (and isn't still inside an outer hold).
	 *
	 * @param bool $all Release it whatever the depth (when the request ends).
	 */
	private static function unlock( $all = false ) {
		global $wpdb;
		if ( '' === self::$lock ) {
			self::$depth = 0;
			return;
		}
		if ( self::$depth > 0 && ! $all ) {
			--self::$depth;
			return;
		}
		if ( is_object( $wpdb ) ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value = %s', $wpdb->options, self::LOCK, self::$lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		self::$lock  = '';
		self::$depth = 0;
		wp_cache_delete( self::LOCK, 'options' );
	}

	/**
	 * Whether a piece of content is too much for the switch to read: very large, very many tags, or
	 * mentioning Contact Form 7 very often. It isn't swapped, put back or read for the page check
	 * (the place is listed to fix by hand), so a huge draft can't bloat the undo record or run the
	 * request out of memory. Cheap: nothing is parsed.
	 *
	 * @param string $text Content.
	 * @return bool
	 */
	private static function too_busy( $text ) {
		$text = (string) $text;
		if ( strlen( $text ) > self::MAX_BYTES || substr_count( $text, '<' ) > self::MAX_TAGS ) {
			return true;
		}
		// The block's comments, also as Elementor's JSON writes them ("\/").
		$blocks = substr_count( $text, 'wp:' . self::BLOCK ) + substr_count( $text, 'wp:' . str_replace( '/', '\\/', self::BLOCK ) );
		return substr_count( $text, '[contact-form' ) + $blocks > 3 * self::MAX_SWAPS;
	}

	/**
	 * A Criz form shown in some text, by its form ID: a [crizforms] shortcode for it (whatever else it
	 * says), or the Criz Forms block set to it. Also found in JSON as Elementor stores it.
	 *
	 * @param string $text Text.
	 * @param int    $id   Criz form ID.
	 * @return bool True when the text couldn't be read (the place stays listed).
	 */
	private static function shows_form( $text, $id ) {
		$id = (int) $id;
		if ( $id <= 0 ) {
			return false;
		}
		$a = preg_match( '/\[crizforms\b[^\]]{0,' . self::MAX_ATTS . '}?\bid\s*=\s*\\\\?["\']?' . $id . '(?!\d)/', (string) $text );
		$b = $a ? 1 : preg_match( '/"formId\\\\?"\s*:\s*' . $id . '(?!\d)/', (string) $text );
		return false === $a || false === $b || $a || $b;
	}

	/**
	 * The Criz form a recorded swap put in place, by its form ID.
	 *
	 * @param string $after What the swap wrote.
	 * @return int 0 when it can't be told.
	 */
	private static function form_of( $after ) {
		if ( preg_match( '/\[crizforms id="(\d+)"/', (string) $after, $m ) || preg_match( '/"formId":(\d+)/', (string) $after, $m ) ) {
			return (int) $m[1];
		}
		return 0;
	}

	/**
	 * Whether a swap's Criz form is still in a place (so the place is still listed if it wasn't put
	 * back): any Criz form for the same form, even if the owner changed its settings since.
	 *
	 * @param array  $p   Recorded swap.
	 * @param string $now The place's text now.
	 * @return bool
	 */
	private static function still_there( $p, $now ) {
		if ( ! is_array( $p ) || ! isset( $p['after'] ) || '' === (string) $p['after'] ) {
			return true; // Recorded without its place (0.9.0): listed, never searched for.
		}
		$id = self::form_of( (string) $p['after'] );
		return $id ? self::shows_form( $now, $id ) : false !== strpos( $now, (string) $p['after'] );
	}

	/**
	 * Note a place the swap left alone, saved straight away.
	 *
	 * @param array  $skipped Places so far, changed in place.
	 * @param string $key     Place.
	 * @param array  $where   type, id, post, option, n.
	 * @param string $why     unreadable (couldn't be read safely) | busy (too many forms) | log (its
	 *                        undo record couldn't be saved).
	 */
	private static function skip( array &$skipped, $key, array $where, $why ) {
		$skipped[ $key ] = array_merge( $where, array( 'why' => $why ) );
		update_option( self::SKIPPED, $skipped, false );
	}

	/**
	 * Swap Contact Form 7's shortcodes and blocks everywhere they can be swapped safely: post content
	 * (pages, posts, drafts, templates, synced patterns), the text of Elementor's Shortcode, Text and
	 * HTML widgets, and text, HTML and block widgets. Theme files, other page builders' data, other
	 * settings and anything inside a tag are never changed, nor is a place with more than MAX_SWAPS
	 * forms or too large to read safely (MAX_BYTES, MAX_TAGS); the scan lists them to fix by hand.
	 * Trash and revisions are left alone.
	 *
	 * Each place's undo record is saved, and checked, before the place is written, and every place of
	 * a batch is in the record index before any of them is written (the index is saved once before and
	 * once after each batch), so a request that stops part-way can still be switched back. Content is
	 * written directly (not through wp_update_post()), so nothing else about the page changes: no save
	 * hooks, no new dates. The places Switch back left earlier stay listed.
	 *
	 * @return int|false|null Forms swapped; false when it stopped part-way because another request took
	 *                        the lock (what it finished is recorded); null when another request is
	 *                        already swapping (nothing was done).
	 */
	public static function rewrite_all() {
		global $wpdb;
		if ( ! self::lock() ) {
			return null;
		}
		self::$stopped       = false;
		self::$index_changes = array();
		self::$reserved      = array();
		try {
			$skipped  = array();
			$count    = 0;
			$skip     = self::SKIP_TYPES;
			$statuses = self::STATUSES;
			update_option( self::SKIPPED, $skipped, false );

			// Post content, in batches by ID. Content over MAX_BYTES isn't even fetched.
			$last = 0;
			do {
				// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
				$rows = (array) $wpdb->get_results(
					$wpdb->prepare(
						'SELECT ID, CASE WHEN LENGTH(post_content) > %d THEN NULL ELSE post_content END AS post_content FROM %i WHERE ID > %d AND post_status IN (' . implode( ',', array_fill( 0, count( self::STATUSES ), '%s' ) ) . ') AND post_type NOT IN (' . implode( ',', array_fill( 0, count( $skip ), '%s' ) ) . ') AND ( post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s ) ORDER BY ID ASC LIMIT %d',
						array_merge(
							array( self::MAX_BYTES, $wpdb->posts, $last ),
							$statuses,
							$skip,
							array( '%' . $wpdb->esc_like( '[contact-form-7' ) . '%', '%' . $wpdb->esc_like( '[contact-form ' ) . '%', '%' . $wpdb->esc_like( 'wp:' . self::BLOCK ) . '%', self::BATCH )
						)
					),
					ARRAY_A
				);
				// phpcs:enable
				$places = array();
				foreach ( $rows as $r ) {
					$places[ 'post:' . (int) $r['ID'] ] = array(
						'type' => 'post',
						'id'   => (int) $r['ID'],
					);
				}
				$indexed = ! $places || self::index_reserve( $places );
				foreach ( $rows as $r ) {
					if ( ! self::keep_lock() ) {
						return false;
					}
					$last  = (int) $r['ID'];
					$key   = 'post:' . $last;
					$where = $places[ $key ];
					if ( null === $r['post_content'] || self::too_busy( $r['post_content'] ) ) {
						self::skip( $skipped, $key, $where, 'busy' );
						continue;
					}
					if ( ! $indexed ) {
						self::skip( $skipped, $key, $where, 'log' );
						continue;
					}
					$pairs = array();
					$after = self::rewrite_text( (string) $r['post_content'], $pairs );
					if ( self::$failed ) {
						self::skip( $skipped, $key, $where, 'unreadable' );
						continue;
					}
					if ( ! $pairs ) {
						continue;
					}
					if ( count( $pairs ) > self::MAX_SWAPS ) {
						self::skip( $skipped, $key, $where, 'busy' );
						continue;
					}
					if ( ! self::log_add( $key, $where, $pairs, $after ) ) {
						self::skip( $skipped, $key, $where, 'log' );
						continue;
					}
					$wpdb->update( $wpdb->posts, array( 'post_content' => $after ), array( 'ID' => $last ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					if ( function_exists( 'clean_post_cache' ) ) {
						clean_post_cache( $last );
					}
					$count += count( $pairs );
				}
				self::index_settle();
			} while ( count( $rows ) === self::BATCH );

			// Elementor's page data (JSON), on the same posts as above.
			$last = 0;
			do {
				// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery, WordPress.DB.PreparedSQL.NotPrepared
				$rows = (array) $wpdb->get_results(
					$wpdb->prepare(
						'SELECT m.meta_id, m.post_id, CASE WHEN LENGTH(m.meta_value) > %d THEN NULL ELSE m.meta_value END AS meta_value FROM %i m INNER JOIN %i p ON p.ID = m.post_id WHERE m.meta_id > %d AND m.meta_key = %s AND p.post_status IN (' . implode( ',', array_fill( 0, count( self::STATUSES ), '%s' ) ) . ') AND p.post_type NOT IN (' . implode( ',', array_fill( 0, count( $skip ), '%s' ) ) . ') AND ( m.meta_value LIKE %s OR m.meta_value LIKE %s ) ORDER BY m.meta_id ASC LIMIT %d',
						array_merge(
							array( self::MAX_BYTES, $wpdb->postmeta, $wpdb->posts, $last, '_elementor_data' ),
							$statuses,
							$skip,
							array( '%' . $wpdb->esc_like( '[contact-form-7' ) . '%', '%' . $wpdb->esc_like( '[contact-form ' ) . '%', self::BATCH )
						)
					),
					ARRAY_A
				);
				// phpcs:enable
				$places = array();
				foreach ( $rows as $r ) {
					$places[ 'meta:' . (int) $r['meta_id'] ] = array(
						'type' => 'meta',
						'id'   => (int) $r['meta_id'],
						'post' => (int) $r['post_id'],
					);
				}
				$indexed = ! $places || self::index_reserve( $places );
				foreach ( $rows as $r ) {
					if ( ! self::keep_lock() ) {
						return false;
					}
					$last  = (int) $r['meta_id'];
					$key   = 'meta:' . $last;
					$where = $places[ $key ];
					if ( null === $r['meta_value'] || self::too_busy( $r['meta_value'] ) ) {
						self::skip( $skipped, $key, $where, 'busy' );
						continue;
					}
					if ( ! $indexed ) {
						self::skip( $skipped, $key, $where, 'log' );
						continue;
					}
					$data = json_decode( (string) $r['meta_value'], true );
					if ( ! is_array( $data ) ) {
						continue;
					}
					$pairs  = array();
					$failed = false;
					$data   = self::rewrite_walk( $data, $pairs, array(), $failed, array(), '' );
					if ( $failed ) {
						self::skip( $skipped, $key, $where, 'unreadable' );
						continue;
					}
					$json = $pairs ? wp_json_encode( $data ) : false;
					if ( ! $json ) {
						continue;
					}
					if ( count( $pairs ) > self::MAX_SWAPS ) {
						self::skip( $skipped, $key, $where, 'busy' );
						continue;
					}
					if ( ! self::log_add( $key, $where, $pairs, $data ) ) {
						self::skip( $skipped, $key, $where, 'log' );
						continue;
					}
					self::save_meta( $last, (int) $r['post_id'], $json );
					$count += count( $pairs );
				}
				self::index_settle();
			} while ( count( $rows ) === self::BATCH );

			// Widgets in the sidebars.
			foreach ( self::WIDGET_KEYS as $opt => $wkey ) {
				$widgets = get_option( $opt, array() );
				if ( ! is_array( $widgets ) ) {
					continue;
				}
				$places = array();
				foreach ( $widgets as $n => $w ) {
					if ( is_array( $w ) && ( false !== strpos( serialize( $w ), '[contact-form' ) || false !== strpos( serialize( $w ), self::BLOCK ) ) ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
						$places[ 'widget:' . $opt . ':' . $n ] = array(
							'type'   => 'widget',
							'option' => $opt,
							'n'      => (string) $n,
						);
					}
				}
				$indexed = ! $places || self::index_reserve( $places );
				foreach ( $widgets as $n => $w ) {
					$key = 'widget:' . $opt . ':' . $n;
					if ( ! isset( $places[ $key ] ) ) {
						continue;
					}
					if ( ! self::keep_lock() ) {
						return false;
					}
					$where = $places[ $key ];
					if ( self::too_busy( serialize( $w ) ) ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
						self::skip( $skipped, $key, $where, 'busy' );
						continue;
					}
					if ( ! $indexed ) {
						self::skip( $skipped, $key, $where, 'log' );
						continue;
					}
					$pairs  = array();
					$failed = false;
					$w      = self::rewrite_walk( $w, $pairs, array( $wkey ), $failed );
					if ( $failed ) {
						self::skip( $skipped, $key, $where, 'unreadable' );
						continue;
					}
					if ( ! $pairs ) {
						continue;
					}
					if ( count( $pairs ) > self::MAX_SWAPS ) {
						self::skip( $skipped, $key, $where, 'busy' );
						continue;
					}
					if ( ! self::log_add( $key, $where, $pairs, $w ) ) {
						self::skip( $skipped, $key, $where, 'log' );
						continue;
					}
					$fresh = get_option( $opt, array() ); // Only this widget changes, in the sidebar as it is now.
					if ( is_array( $fresh ) ) {
						$fresh[ $n ] = $w;
						update_option( $opt, $fresh );
					}
					$count += count( $pairs );
				}
				self::index_settle();
			}

			if ( $count ) {
				self::clear_builder_caches();
			}
			return $count;
		} finally {
			if ( '' !== self::$lock ) {
				self::index_settle(); // Still ours: drop the places it didn't swap, save the counts. (Lost: leave the index to the records.)
			}
			self::unlock();
		}
	}

	/**
	 * Put back the recorded swaps, each only where it was made. A place that changed since (edited,
	 * moved, or now inside a tag) is left showing the Criz form and listed, saved as soon as it's
	 * decided, and so is a place now too large to read safely. Places an earlier Switch back left are
	 * tried again (the page may have been put back), and dropped from the list once the place shows no
	 * Criz form for that form any more (one whose settings the owner changed still counts).
	 *
	 * @return int|false|null Forms put back; false when it stopped part-way because another request
	 *                        took the lock; null when another request is already swapping.
	 */
	public static function undo_all() {
		if ( ! self::lock() ) {
			return null;
		}
		self::$stopped       = false;
		self::$index_changes = array();
		self::$reserved      = array();
		try {
			$count = 0;
			$done  = 0;
			$todo  = array();
			foreach ( self::kept() as $key => $rec ) {
				$todo[ (string) $key ] = true;
			}
			foreach ( self::rewrite_places() as $key => $where ) {
				$todo[ (string) $key ] = true;
			}
			foreach ( array_keys( $todo ) as $key ) {
				if ( ! self::keep_lock() ) {
					return false;
				}
				if ( ++$done % self::INDEX_EVERY === 0 ) {
					self::index_flush();
				}
				$kept  = self::kept();
				$was   = isset( $kept[ $key ] ) && is_array( $kept[ $key ] ) ? $kept[ $key ] : null;
				$log   = self::place_log( $key );
				$rec   = $log ? $log : $was;
				$pairs = array_merge(
					$was && isset( $was['pairs'] ) && is_array( $was['pairs'] ) ? $was['pairs'] : array(),
					$log ? $log['pairs'] : array()
				);
				if ( ! $rec || ! isset( $rec['type'] ) ) {
					self::kept_set( $key, null );
					self::log_forget( $key );
					continue;
				}
				$where = array_diff_key( $rec, array_flip( array( 'pairs', 'count', 'pending', 'why' ) ) );
				$left  = array();
				$now   = self::undo_place( $rec, $pairs, $left );
				if ( null === $now ) {
					// Too large to read safely now: listed by hand with every swap, never read into memory.
					self::kept_set( $key, $pairs ? array_merge( $where, array( 'pairs' => $pairs, 'why' => 'busy' ) ) : null );
					self::log_forget( $key );
					continue;
				}
				$count += count( $pairs ) - count( $left );
				$keep   = array();
				foreach ( $left as $p ) {
					if ( self::still_there( $p, $now ) ) {
						$keep[] = $p; // Its Criz form is still there (maybe with other settings): listed.
					}
				}
				// Listed first, then forgotten: a request that stops in between loses nothing.
				self::kept_set( $key, $keep ? array_merge( $where, array( 'pairs' => $keep ) ) : null );
				self::log_forget( $key );
			}
			if ( $count ) {
				self::clear_builder_caches();
			}
			return $count;
		} finally {
			if ( '' !== self::$lock ) {
				self::index_flush();
				if ( ! self::rewrite_places() ) {
					delete_option( self::REWRITES );
				}
			}
			self::unlock();
		}
	}

	/**
	 * When Criz Forms is deleted with "Delete all data when the plugin is deleted" on: switch back
	 * first (without turning Contact Form 7 on), so the pages don't show [crizforms] as text.
	 *
	 * @return bool Whether the switch's records have to stay: Switch back couldn't finish (another
	 *              request holds the lock, or it stopped), or it left places showing the Criz form.
	 *              Then installing Criz Forms again lists those places (and can finish switching back).
	 */
	public static function uninstall_switch_back() {
		if ( ! self::rewrite_places() && ! self::kept() ) {
			return false;
		}
		return ! is_int( self::undo_all() ) || (bool) self::rewrite_places() || (bool) self::kept();
	}

	/**
	 * Put a place's swaps back where that's safe, and write the place.
	 *
	 * @param array $rec   type (post | meta | widget), id, post, option, n.
	 * @param array $pairs Swaps to put back.
	 * @param array $left  Gets the swaps that weren't put back.
	 * @return string|null The place's text afterwards (a structure's strings), to see what's still
	 *                     there; null when the place is too large to read safely (nothing is changed).
	 */
	private static function undo_place( array $rec, array $pairs, array &$left ) {
		global $wpdb;
		if ( 'post' === $rec['type'] ) {
			$id  = (int) $rec['id'];
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT ID, CASE WHEN LENGTH(post_content) > %d THEN NULL ELSE post_content END AS post_content FROM %i WHERE ID = %d', self::MAX_BYTES, $wpdb->posts, $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( ! $row ) {
				$left = $pairs;
				return '';
			}
			if ( null === $row['post_content'] || self::too_busy( $row['post_content'] ) ) {
				$left = $pairs;
				return null;
			}
			$text = (string) $row['post_content'];
			$new  = self::undo_text( $text, $pairs, $left );
			if ( $new !== $text ) {
				$wpdb->update( $wpdb->posts, array( 'post_content' => $new ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				if ( function_exists( 'clean_post_cache' ) ) {
					clean_post_cache( $id );
				}
			}
			return $new;
		}
		if ( 'meta' === $rec['type'] ) {
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT meta_id, CASE WHEN LENGTH(meta_value) > %d THEN NULL ELSE meta_value END AS meta_value FROM %i WHERE meta_id = %d', self::MAX_BYTES, $wpdb->postmeta, (int) $rec['id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery
			if ( $row && ( null === $row['meta_value'] || self::too_busy( $row['meta_value'] ) ) ) {
				$left = $pairs;
				return null;
			}
			$data = $row ? json_decode( (string) $row['meta_value'], true ) : null;
			if ( ! is_array( $data ) ) {
				$left = $pairs;
				return '';
			}
			$new  = self::undo_struct( $data, $pairs, $left );
			$json = $new !== $data ? wp_json_encode( $new ) : false;
			if ( $json ) {
				self::save_meta( (int) $rec['id'], (int) $rec['post'], $json );
			}
			return implode( "\n", self::leaves( $new ) );
		}
		if ( 'widget' === $rec['type'] ) {
			$widgets = get_option( (string) $rec['option'], array() );
			if ( ! is_array( $widgets ) || ! isset( $widgets[ $rec['n'] ] ) || ! is_array( $widgets[ $rec['n'] ] ) ) {
				$left = $pairs;
				return '';
			}
			if ( self::too_busy( serialize( $widgets[ $rec['n'] ] ) ) ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
				$left = $pairs;
				return null;
			}
			$new = self::undo_struct( $widgets[ $rec['n'] ], $pairs, $left );
			if ( $new !== $widgets[ $rec['n'] ] ) {
				$widgets[ $rec['n'] ] = $new;
				update_option( (string) $rec['option'], $widgets );
			}
			return implode( "\n", self::leaves( $new ) );
		}
		$left = $pairs;
		return '';
	}

	/**
	 * A place's text as it is now (a structure's strings), to see whether a swap is still there.
	 * Content too large to read safely is searched as it's stored (never parsed).
	 *
	 * @param array $rec type (post | meta | widget), id, post, option, n.
	 * @return string
	 */
	private static function place_now( array $rec ) {
		global $wpdb;
		$type = isset( $rec['type'] ) ? $rec['type'] : '';
		if ( 'post' === $type ) {
			return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT post_content FROM %i WHERE ID = %d', $wpdb->posts, (int) $rec['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		if ( 'meta' === $type ) {
			$raw = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT meta_value FROM %i WHERE meta_id = %d', $wpdb->postmeta, (int) $rec['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( self::too_busy( $raw ) ) {
				return $raw;
			}
			$data = json_decode( $raw, true );
			return is_array( $data ) ? implode( "\n", self::leaves( $data ) ) : '';
		}
		if ( 'widget' === $type ) {
			$widgets = get_option( isset( $rec['option'] ) ? (string) $rec['option'] : '', array() );
			$n       = isset( $rec['n'] ) ? $rec['n'] : '';
			return is_array( $widgets ) && isset( $widgets[ $n ] ) && is_array( $widgets[ $n ] ) ? implode( "\n", self::leaves( $widgets[ $n ] ) ) : '';
		}
		return '';
	}

	/**
	 * Every string in a structure.
	 *
	 * @param mixed $value Structure.
	 * @return string[]
	 */
	private static function leaves( $value ) {
		$out = array();
		if ( is_array( $value ) ) {
			array_walk_recursive(
				$value,
				function ( $x ) use ( &$out ) {
					if ( is_string( $x ) ) {
						$out[] = $x;
					}
				}
			);
		}
		return $out;
	}

	/**
	 * List (or stop listing) one place Switch back left showing the Criz form, saved straight away.
	 *
	 * @param string     $key Place.
	 * @param array|null $rec type, id, post, option, n, pairs; null to stop listing it.
	 */
	private static function kept_set( $key, $rec ) {
		$kept = self::kept();
		if ( null === $rec ) {
			if ( ! isset( $kept[ $key ] ) ) {
				return;
			}
			unset( $kept[ $key ] );
		} else {
			$kept[ $key ] = $rec;
		}
		if ( $kept ) {
			update_option( self::KEPT, $kept, false );
		} else {
			delete_option( self::KEPT );
		}
	}

	/**
	 * Write Elementor's page data and drop its cached copy of the page's elements.
	 *
	 * @param int    $meta_id Meta row.
	 * @param int    $post_id Post.
	 * @param string $json    Page data.
	 */
	private static function save_meta( $meta_id, $post_id, $json ) {
		global $wpdb;
		$wpdb->update( $wpdb->postmeta, array( 'meta_value' => $json ), array( 'meta_id' => (int) $meta_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery
		$wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery
			$wpdb->postmeta,
			array(
				'post_id'  => (int) $post_id,
				'meta_key' => '_elementor_element_cache', // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( (int) $post_id, 'post_meta' );
		}
	}

	/**
	 * Elementor keeps generated CSS and element caches; empty them after swapping.
	 */
	private static function clear_builder_caches() {
		if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->files_manager ) && is_object( \Elementor\Plugin::$instance->files_manager ) && method_exists( \Elementor\Plugin::$instance->files_manager, 'clear_cache' ) ) {
			\Elementor\Plugin::$instance->files_manager->clear_cache();
		}
	}

	/* ------------------------------------------------------------ Update from 0.6–0.8 */

	/**
	 * Whether Contact Form 7 is running (or set to run) on this site.
	 *
	 * @return bool
	 */
	public static function cf7_running() {
		if ( defined( 'WPCF7_VERSION' ) ) {
			return true;
		}
		$plugin = self::cf7_plugin();
		if ( '' === $plugin ) {
			return false;
		}
		self::load_plugin_api();
		return is_plugin_active( $plugin );
	}

	/**
	 * After an update from a version that answered Contact Form 7's shortcodes itself (0.6 to 0.8),
	 * a site that had switched gets its pages swapped once, so its forms keep showing. It runs from
	 * cron (scheduled by the update) or an admin's visit, never a visitor's.
	 *
	 * - Contact Form 7 running again: the owner went back to it (0.8 said they could, from the
	 *   Plugins screen), so nothing is swapped and the switch is turned off.
	 * - Otherwise the pages are swapped, and a notice links to the page check, because forms in theme
	 *   files, other page builders or custom fields no longer show until they're changed by hand.
	 */
	public static function maybe_migrate() {
		if ( ! get_option( self::MIGRATE ) ) {
			return;
		}
		if ( ! ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) && ! current_user_can( Installer::CAP_MANAGE ) ) {
			return;
		}
		if ( ! self::lock() ) {
			return; // Another request is swapping; the next visit tries again.
		}
		try {
			// Asked again inside the lock: a request that read the flag before another one finished
			// the migration must not run it a second time (and report "0 forms swapped").
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( self::MIGRATE, 'options' );
			if ( ! get_option( self::MIGRATE ) ) {
				return;
			}
			if ( ! self::takeover()['on'] ) {
				delete_option( self::MIGRATE );
				return;
			}
			if ( self::cf7_running() ) {
				self::save_takeover(
					array(
						'on'          => false,
						'switched_at' => 0,
					)
				);
				delete_option( self::MIGRATE );
				return;
			}
			$swapped = self::rewrite_all();
			if ( ! is_int( $swapped ) ) {
				return; // Stopped part-way: the next visit finishes it.
			}
			delete_option( self::MIGRATE );
			wp_cache_delete( self::MIGRATED, 'options' );
			$was = get_option( self::MIGRATED );
			if ( 0 === $swapped && is_array( $was ) && ! empty( $was['swapped'] ) ) {
				return; // Never overwrite what an earlier run reported with "0 forms swapped".
			}
			update_option(
				self::MIGRATED,
				array(
					'swapped' => (int) $swapped,
					'at'      => time(),
				),
				false
			);
			self::purge_caches();
		} finally {
			self::unlock();
		}
	}

	/**
	 * After the one-time migration: on the Forms and Plugins screens, say what changed and link to the
	 * page check, until dismissed.
	 */
	public static function migrated_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$done   = get_option( self::MIGRATED );
		if ( ! $screen || ! is_array( $done ) || ! current_user_can( Installer::CAP_MANAGE ) ) {
			return;
		}
		if ( 'plugins' !== $screen->id && ! preg_match( '/crizforms-forms$/', (string) $screen->id ) ) {
			return;
		}
		$n = isset( $done['swapped'] ) ? (int) $done['swapped'] : 0;
		printf(
			'<div class="notice notice-warning"><p><strong>%1$s</strong> %2$s</p><p><a class="button button-primary" href="%3$s">%4$s</a> <a href="%5$s">%6$s</a></p></div>',
			esc_html__( 'Criz Forms now puts its own shortcodes on your pages in place of Contact Form 7\'s.', 'criz-forms' ),
			esc_html(
				sprintf(
					/* translators: %d: number of forms swapped */
					_n( 'It swapped %d form on your pages. Forms in theme files, other page builders or custom fields can\'t be swapped, so they don\'t show until you change them by hand.', 'It swapped %d forms on your pages. Forms in theme files, other page builders or custom fields can\'t be swapped, so they don\'t show until you change them by hand.', $n, 'criz-forms' ),
					$n
				)
			),
			esc_url( admin_url( 'admin.php?page=crizforms-switch' ) ),
			esc_html__( 'Check your pages', 'criz-forms' ),
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=crizforms_cf7_migrated_dismiss' ), 'crizforms_cf7_migrated_dismiss' ) ),
			esc_html__( 'Dismiss', 'criz-forms' )
		);
	}

	/**
	 * Dismiss the notice after the one-time migration.
	 */
	public static function migrated_dismiss() {
		check_admin_referer( 'crizforms_cf7_migrated_dismiss' );
		if ( current_user_can( Installer::CAP_MANAGE ) ) {
			delete_option( self::MIGRATED );
		}
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'plugins.php' ) );
		exit;
	}

	/* ------------------------------------------------------------ Scan */

	/**
	 * Everything the switch would bring over and every place a Contact Form 7 form appears.
	 * Read only.
	 *
	 * @return array forms, stores, entries, unmatched, pages {auto, by_hand}, retention, cf7.
	 */
	public static function scan() {
		$imports = get_option( Import::OPTION, array() );
		$imports = is_array( $imports ) ? $imports : array();
		$forms   = array();
		$total   = 0;
		$matched = array();
		foreach ( Import::available() as $row ) {
			if ( 'cf7' !== $row['source'] ) {
				continue;
			}
			$id      = (int) $row['id'];
			$stores  = isset( $row['stores'] ) ? $row['stores'] : Import::cf7_store_counts( $id );
			$found   = array_filter( $stores, 'is_int' );
			$best    = $found ? array_search( max( $found ), $found, true ) : '';
			$total  += $found ? max( $found ) : 0;
			$channel = Switch_Stores::flamingo_channel( $id );
			if ( $channel ) {
				$matched[] = $channel;
			}
			$key      = 'cf7:' . $id;
			$progress = array();
			foreach ( isset( $imports[ $key ]['stores'] ) && is_array( $imports[ $key ]['stores'] ) ? $imports[ $key ]['stores'] : array() as $slot => $p ) {
				if ( is_array( $p ) ) {
					$progress[ $slot ] = self::with_newer( (string) $slot, $id, $p, $channel );
				}
			}
			$forms[] = array(
				'id'       => $id,
				'title'    => $row['title'],
				'hash'     => self::short_hash( $id ),
				'fields'   => $row['fields'],
				'imported' => $row['imported'],
				'stores'   => $stores,
				'best'     => (string) $best,
				'progress' => $progress,
			);
		}
		// What each import read, by the store and source it read (a form's own rows, a Flamingo channel,
		// a deleted form's rows), so the entries of a form deleted since its import still count as in.
		$recorded = array();
		foreach ( $imports as $ikey => $irec ) {
			if ( 0 !== strpos( (string) $ikey, 'cf7:' ) || ! isset( $irec['stores'] ) || ! is_array( $irec['stores'] ) ) {
				continue;
			}
			$cid = (int) substr( (string) $ikey, 4 );
			foreach ( $irec['stores'] as $slot => $p ) {
				$src = is_array( $p ) ? self::slot_source( (string) $slot, $cid, $p, 0 ) : null;
				if ( $src && ( ! isset( $recorded[ $src ] ) || (int) $recorded[ $src ]['last'] < (int) ( isset( $p['last'] ) ? $p['last'] : 0 ) ) ) {
					$recorded[ $src ] = self::with_newer( (string) $slot, $cid, $p, 0 );
				}
			}
		}
		// Entries of Contact Form 7 forms deleted since (or in the trash): Flamingo channels no existing
		// form claims, and CFDB7 and Advanced CF7 DB rows of form IDs that don't exist. They can be
		// brought into a form. Each carries what an import recorded for it, if one did.
		$unmatched = array();
		foreach ( Switch_Stores::flamingo_channels() as $ch ) {
			if ( ! in_array( $ch['term_id'], $matched, true ) && $ch['count'] > 0 && ! Switch_Stores::channel_owner( (int) $ch['term_id'] ) ) {
				$unmatched[] = array_merge(
					$ch,
					array(
						'store'    => 'flamingo',
						'source'   => (int) $ch['term_id'],
						'progress' => isset( $recorded[ 'flamingo:' . (int) $ch['term_id'] ] ) ? $recorded[ 'flamingo:' . (int) $ch['term_id'] ] : null,
					)
				);
			}
		}
		foreach ( Switch_Stores::orphans() as $o ) {
			$o['progress'] = isset( $recorded[ $o['store'] . ':' . (int) $o['source'] ] ) ? $recorded[ $o['store'] . ':' . (int) $o['source'] ] : null;
			$unmatched[]   = $o;
		}
		$present = array();
		foreach ( Switch_Stores::STORES as $store ) {
			$present[ $store ] = Switch_Stores::present( $store );
		}
		return array(
			'forms'      => $forms,
			'stores'     => $present,
			'labels'     => Switch_Stores::labels(),
			'entries'    => $total,
			'unmatched'  => $unmatched,
			'pages'      => self::pages(),
			'retention'  => self::retention( $forms ),
			'cf7'        => self::cf7_status(),
			'takeover'   => self::takeover(),
			'kept'       => self::kept_items(),
			'canPlugins' => current_user_can( 'activate_plugins' ),
			'left_ok'    => (object) get_option( self::LEFT_OK, array() ),
		);
	}

	/**
	 * Which store and source an import's progress slot read: "cfdb7" is the form's own CFDB7 rows,
	 * "cfdb7:777" a deleted form's, "flamingo" the form's channel (recorded since 0.9.4), "flamingo:9"
	 * a channel brought into the form.
	 *
	 * @param string $slot    Progress slot.
	 * @param int    $cf7_id  Contact Form 7 form the import was for.
	 * @param array  $p       Its progress.
	 * @param int    $channel The form's Flamingo channel now (0 if unknown), for an older import.
	 * @return string|null "store:source", or null when it can't be told.
	 */
	private static function slot_source( $slot, $cf7_id, array $p, $channel ) {
		$parts = explode( ':', $slot, 2 );
		if ( ! in_array( $parts[0], Switch_Stores::STORES, true ) ) {
			return null;
		}
		if ( isset( $parts[1] ) ) {
			$src = (int) $parts[1];
		} elseif ( 'flamingo' === $parts[0] ) {
			$src = ! empty( $p['term'] ) ? (int) $p['term'] : (int) $channel;
		} else {
			$src = (int) $cf7_id;
		}
		return $src > 0 ? $parts[0] . ':' . $src : null;
	}

	/**
	 * An import's progress with "newer": how many rows its store now holds above the last one it read
	 * (new entries, even if as many were deleted, so the counts alone would match).
	 *
	 * @param string $slot    Progress slot.
	 * @param int    $cf7_id  Contact Form 7 form.
	 * @param array  $p       Progress.
	 * @param int    $channel The form's Flamingo channel now.
	 * @return array
	 */
	private static function with_newer( $slot, $cf7_id, array $p, $channel ) {
		$src        = self::slot_source( $slot, $cf7_id, $p, $channel );
		$p['newer'] = 0;
		if ( $src && ! empty( $p['last'] ) ) {
			list( $store, $source ) = explode( ':', $src, 2 );
			$p['newer']             = Switch_Stores::count_after( $store, (int) $source, (int) $p['last'] );
		}
		return $p;
	}

	/**
	 * The first 7 characters of a Contact Form 7 form's hash (what its shortcodes carry since 5.8).
	 *
	 * @param int $cf7_id Form ID.
	 * @return string
	 */
	public static function short_hash( $cf7_id ) {
		$h = (string) get_post_meta( (int) $cf7_id, '_hash', true );
		return preg_match( '/^[0-9a-f]{7,}$/', $h ) ? substr( $h, 0, 7 ) : '';
	}

	/**
	 * Whether Contact Form 7 is running, and how it's installed.
	 *
	 * @return array active, version, plugin (basename or ''), installed (as a plugin, or running
	 *               without a plugin file), network (network-activated on multisite), needed_by (names
	 *               of active plugins that require it), no_back (why Switch back can't be offered, or '').
	 */
	public static function cf7_status() {
		$plugin = self::cf7_plugin();
		return array(
			'active'    => defined( 'WPCF7_VERSION' ),
			'version'   => defined( 'WPCF7_VERSION' ) ? (string) WPCF7_VERSION : '',
			'plugin'    => $plugin,
			'installed' => self::cf7_installed(),
			'network'   => '' !== $plugin && is_multisite() && function_exists( 'is_plugin_active_for_network' ) && is_plugin_active_for_network( $plugin ),
			'needed_by' => self::cf7_needed_by( $plugin ),
			'no_back'   => self::no_switch_back(),
		);
	}

	/**
	 * Active plugins that require Contact Form 7 (it's named in their "Requires Plugins" header).
	 * WordPress won't turn Contact Form 7 off from the Plugins screen while any of them is on, and
	 * neither does the switch.
	 *
	 * @param string $plugin Contact Form 7's plugin file.
	 * @return string[] Their names.
	 */
	public static function cf7_needed_by( $plugin ) {
		if ( '' === $plugin ) {
			return array();
		}
		self::load_plugin_api();
		$slugs = array( 'contact-form-7' );
		if ( '.' !== dirname( $plugin ) ) {
			$slugs[] = dirname( $plugin );
		}
		$names = array();
		foreach ( (array) get_plugins() as $file => $data ) {
			if ( $file === $plugin || empty( $data['RequiresPlugins'] ) || ! is_plugin_active( $file ) ) {
				continue;
			}
			$needs = array_map( 'trim', explode( ',', (string) $data['RequiresPlugins'] ) );
			if ( array_intersect( $slugs, $needs ) ) {
				$names[] = isset( $data['Name'] ) && '' !== $data['Name'] ? (string) $data['Name'] : (string) $file;
			}
		}
		return $names;
	}

	/**
	 * Contact Form 7's plugin file: the one it says it runs from (WPCF7_PLUGIN), else its main file,
	 * wp-contact-form-7.php, in any folder (so a renamed folder still counts). Another plugin that only
	 * shares its text domain doesn't count. '' when it isn't installed as a plugin (it may still run
	 * as a must-use or bundled plugin: see cf7_installed()).
	 *
	 * @return string Basename, or ''.
	 */
	public static function cf7_plugin() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins = (array) get_plugins();
		if ( defined( 'WPCF7_PLUGIN' ) && function_exists( 'plugin_basename' ) ) {
			$own = plugin_basename( (string) WPCF7_PLUGIN );
			if ( isset( $plugins[ $own ] ) ) {
				return (string) $own;
			}
		}
		$main = '';
		foreach ( $plugins as $file => $data ) {
			if ( 'wp-contact-form-7.php' !== basename( (string) $file ) ) {
				continue;
			}
			if ( isset( $data['TextDomain'] ) && 'contact-form-7' === $data['TextDomain'] ) {
				return (string) $file;
			}
			$main = '' === $main ? (string) $file : $main;
		}
		return $main;
	}

	/**
	 * Imported entries Criz Forms' retention setting would delete at the next cleanup.
	 *
	 * @param array $forms Scanned forms.
	 * @return array|null days, count; null when nothing would be deleted.
	 */
	private static function retention( array $forms ) {
		$days = (int) Settings::get( 'privacy.retention_days', 0 );
		if ( $days <= 0 ) {
			return null;
		}
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$n      = 0;
		foreach ( $forms as $f ) {
			if ( '' !== $f['best'] ) {
				$n += Switch_Stores::count_before( $f['best'], $f['id'], $cutoff );
			}
		}
		return $n ? array(
			'days'  => $days,
			'count' => $n,
		) : null;
	}

	/* ------------------------------------------------------------ Pages */

	/**
	 * Where Contact Form 7 forms appear: places the switch swaps by itself (shortcodes and the block
	 * in content, Elementor's Shortcode, Text and HTML widgets, text and block widgets) and places to
	 * fix by hand (page-builder widgets made for Contact Form 7, other page builders' own data, theme
	 * code, pasted markup). After switching, "auto" lists the places that were swapped, and anything
	 * still pointing at Contact Form 7 is to fix by hand (or swap again, once its form is imported).
	 *
	 * @return array{auto: array[], by_hand: array[]}
	 */
	public static function pages() {
		self::$found = array(); // Look each form up once per page check.
		try {
			return self::pages_now();
		} finally {
			self::$found = null;
		}
	}

	/**
	 * The page check itself (see pages()).
	 *
	 * @return array{auto: array[], by_hand: array[]}
	 */
	private static function pages_now() {
		global $wpdb;
		$busy     = self::busy_why();
		$listed   = array(); // Busy places already listed by hand.
		$auto     = array();
		$hand     = array();
		$skip     = self::SKIP_TYPES;
		$switched = self::takeover()['on'];
		$map      = Import::cf7_map();
		// Sort a place that still points at Contact Form 7 forms.
		$place = function ( array $item ) use ( &$auto, &$hand, $switched, $map ) {
			$found = array_filter( array_column( $item['forms'], 'cf7_id' ) );
			if ( ! $found ) {
				$item['why'] = __( 'Points to a Contact Form 7 form that no longer exists, so there\'s nothing to show in its place. Remove it, or paste a Criz Forms shortcode.', 'criz-forms' );
				$hand[]      = $item;
			} elseif ( ! $switched ) {
				$auto[] = $item;
			} elseif ( ! array_diff( $found, array_map( 'intval', array_keys( $map['ids'] ) ) ) ) {
				$item['why']  = __( 'Still shows Contact Form 7 (added or restored since the switch). Swap again to show the Criz form here.', 'criz-forms' );
				$item['swap'] = true;
				$hand[]       = $item;
			} else {
				$item['why'] = __( 'Its Contact Form 7 form wasn\'t imported. Import it and swap again, or paste a Criz Forms shortcode.', 'criz-forms' );
				$hand[]      = $item;
			}
		};

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT ID, post_title, post_type, post_status, CASE WHEN LENGTH(post_content) > %d THEN NULL ELSE post_content END AS post_content FROM %i WHERE post_status IN (' . implode( ',', array_fill( 0, count( self::STATUSES ), '%s' ) ) . ') AND post_type NOT IN (' . implode( ',', array_fill( 0, count( $skip ), '%s' ) ) . ') AND ( post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s ) ORDER BY ID ASC LIMIT %d',
				array_merge(
					array( self::MAX_BYTES, $wpdb->posts ),
					self::STATUSES, // The same posts the swap changes.
					$skip,
					array( '%' . $wpdb->esc_like( '[contact-form-7' ) . '%', '%' . $wpdb->esc_like( '[contact-form ' ) . '%', '%' . $wpdb->esc_like( 'wp:contact-form-7/' ) . '%', '%' . $wpdb->esc_like( 'wpcf7' ) . '%', self::MAX_PAGES )
				)
			),
			ARRAY_A
		);
		// phpcs:enable
		foreach ( $rows as $r ) {
			$item = array(
				'id'    => (int) $r['ID'],
				'title' => self::post_title( (int) $r['ID'], (string) $r['post_title'] ),
				'type'  => (string) $r['post_type'],
				'where' => 'content',
				'forms' => array(),
				'view'  => 'publish' === $r['post_status'] ? (string) get_permalink( (int) $r['ID'] ) : '',
				'edit'  => self::edit_link( (int) $r['ID'] ),
			);
			if ( null === $r['post_content'] || self::too_busy( (string) $r['post_content'] ) ) {
				$hand[] = array_merge( $item, array( 'why' => $busy ) ); // Not read: the switch doesn't change it.
				$listed[ $item['where'] . ':' . $item['id'] . ':' . $item['title'] ] = true;
				continue;
			}
			$content       = (string) $r['post_content'];
			$item['forms'] = self::references( self::swappable_text( $content ) );
			if ( count( $item['forms'] ) > self::MAX_SWAPS ) {
				$hand[] = array_merge( $item, array( 'why' => $busy ) );
				$listed[ $item['where'] . ':' . $item['id'] . ':' . $item['title'] ] = true;
				continue;
			}
			if ( $item['forms'] ) {
				$place( $item );
			}
			$in_tag = self::in_tag_refs( $content );
			if ( $in_tag ) {
				$hand[] = array_merge(
					$item,
					array(
						'forms' => $in_tag,
						'why'   => __( 'A Contact Form 7 shortcode sits inside an HTML tag (for example a link title or image alt text), so it isn\'t swapped. Edit the page and remove it, or move the form into the text.', 'criz-forms' ),
					)
				);
			}
			$span = self::span_refs( $content );
			if ( $span ) {
				$hand[] = array_merge(
					$item,
					array(
						'forms' => $span,
						'why'   => self::span_why(),
					)
				);
			}
			if ( ! $item['forms'] && ! $in_tag && ! $span && self::has_cf7_markup( $content ) ) {
				$item['why'] = __( 'Contains Contact Form 7 markup pasted as HTML. Replace it with the Criz Forms shortcode.', 'criz-forms' );
				$hand[]      = $item;
			}
		}

		// Elementor: the text of its Shortcode, Text and HTML widgets is swapped (on the same posts as
		// content); widgets made for Contact Form 7 aren't.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery, WordPress.DB.PreparedSQL.NotPrepared
		$el = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT m.post_id, CASE WHEN LENGTH(m.meta_value) > %d THEN NULL ELSE m.meta_value END AS meta_value, p.post_title, p.post_type, p.post_status FROM %i m INNER JOIN %i p ON p.ID = m.post_id WHERE m.meta_key = %s AND p.post_status IN (' . implode( ',', array_fill( 0, count( self::STATUSES ), '%s' ) ) . ') AND p.post_type NOT IN (' . implode( ',', array_fill( 0, count( $skip ), '%s' ) ) . ') AND ( m.meta_value LIKE %s OR m.meta_value LIKE %s OR m.meta_value LIKE %s ) ORDER BY m.post_id ASC LIMIT %d',
				array_merge(
					array( self::MAX_BYTES, $wpdb->postmeta, $wpdb->posts, '_elementor_data' ),
					self::STATUSES,
					$skip,
					array( '%' . $wpdb->esc_like( 'contact-form' ) . '%', '%' . $wpdb->esc_like( 'cf7' ) . '%', '%' . $wpdb->esc_like( 'wpcf7' ) . '%', self::MAX_PAGES )
				)
			),
			ARRAY_A
		);
		// phpcs:enable
		foreach ( $el as $r ) {
			$item = array(
				'id'    => (int) $r['post_id'],
				'title' => (string) $r['post_title'],
				'type'  => (string) $r['post_type'],
				'where' => 'elementor',
				'forms' => array(),
				'view'  => 'publish' === $r['post_status'] ? (string) get_permalink( (int) $r['post_id'] ) : '',
				'edit'  => self::edit_link( (int) $r['post_id'] ),
			);
			if ( null === $r['meta_value'] || self::too_busy( (string) $r['meta_value'] ) ) {
				$hand[] = array_merge( $item, array( 'why' => $busy ) );
				$listed[ $item['where'] . ':' . $item['id'] . ':' . $item['title'] ] = true;
				continue;
			}
			$data          = (string) $r['meta_value'];
			$split         = self::struct_refs( json_decode( $data, true ), array(), true );
			$item['forms'] = $split['swap'];
			if ( count( $item['forms'] ) > self::MAX_SWAPS ) {
				$hand[] = array_merge( $item, array( 'why' => $busy ) );
				$listed[ $item['where'] . ':' . $item['id'] . ':' . $item['title'] ] = true;
				continue;
			}
			if ( preg_match( '/"widgetType":"([^"]*(?:cf7|contact[-_]form[-_]7|wpcf7)[^"]*)"/i', $data, $w ) ) {
				/* translators: %s: Elementor widget name */
				$item['why'] = sprintf( __( 'Uses the Elementor widget "%s", made for Contact Form 7. Swap it for a Shortcode widget with the Criz Forms shortcode.', 'criz-forms' ), $w[1] );
				$hand[]      = $item;
				continue;
			}
			if ( $item['forms'] ) {
				$place( $item );
			}
			if ( $split['other'] ) {
				$hand[] = array_merge(
					$item,
					array(
						'forms' => $split['other'],
						'why'   => __( 'A Contact Form 7 shortcode sits in an Elementor setting the switch doesn\'t change (or inside an HTML tag). Edit the page and swap it for the Criz Forms shortcode.', 'criz-forms' ),
					)
				);
			}
			if ( $split['span'] ) {
				$hand[] = array_merge(
					$item,
					array(
						'forms' => $split['span'],
						'why'   => self::span_why(),
					)
				);
			}
		}

		// Other page builders keep the layout in their own data, which the switch doesn't change.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery
		$keys  = self::BUILDER_KEYS;
		$other = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT DISTINCT m.post_id, m.meta_key, p.post_title, p.post_type, p.post_status FROM %i m INNER JOIN %i p ON p.ID = m.post_id WHERE m.meta_key IN (' . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ') AND p.post_status IN (%s, %s, %s) AND ( m.meta_value LIKE %s OR m.meta_value LIKE %s ) ORDER BY m.post_id ASC LIMIT %d', array_merge( array( $wpdb->postmeta, $wpdb->posts ), $keys, array( 'publish', 'private', 'future', '%' . $wpdb->esc_like( 'contact-form-7' ) . '%', '%' . $wpdb->esc_like( '[contact-form ' ) . '%', self::MAX_PAGES ) ) ), ARRAY_A );
		// phpcs:enable
		foreach ( $other as $r ) {
			$hand[] = array(
				'id'    => (int) $r['post_id'],
				'title' => self::post_title( (int) $r['post_id'], (string) $r['post_title'] ),
				'type'  => (string) $r['post_type'],
				'where' => 'builder',
				'forms' => array(),
				'view'  => 'publish' === $r['post_status'] ? (string) get_permalink( (int) $r['post_id'] ) : '',
				'edit'  => self::edit_link( (int) $r['post_id'] ),
				/* translators: %s: name of the page builder's data */
				'why'   => sprintf( __( 'A page builder keeps this layout in its own data ("%s"), which the switch doesn\'t change. Edit the page and swap the Contact Form 7 form for the Criz Forms shortcode.', 'criz-forms' ), (string) $r['meta_key'] ),
			);
		}

		// Widgets in the sidebars.
		foreach ( self::WIDGET_KEYS as $opt => $key ) {
			$widgets = get_option( $opt, array() );
			foreach ( is_array( $widgets ) ? $widgets : array() as $n => $w ) {
				if ( ! is_array( $w ) ) {
					continue;
				}
				$item = array(
					'id'    => 0,
					'title' => self::widget_title( $opt, $n ),
					'type'  => 'widget',
					'where' => 'widget',
					'forms' => array(),
					'view'  => '',
					'edit'  => admin_url( 'widgets.php' ),
				);
				if ( self::too_busy( serialize( $w ) ) ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
					$hand[] = array_merge( $item, array( 'why' => $busy ) );
					$listed[ $item['where'] . ':' . $item['id'] . ':' . $item['title'] ] = true;
					continue;
				}
				$split         = self::struct_refs( $w, array( $key ) );
				$item['forms'] = $split['swap'];
				if ( count( $item['forms'] ) > self::MAX_SWAPS ) {
					$hand[] = array_merge( $item, array( 'why' => $busy ) );
					$listed[ $item['where'] . ':' . $item['id'] . ':' . $item['title'] ] = true;
					continue;
				}
				if ( $item['forms'] ) {
					$place( $item );
				}
				if ( $split['other'] ) {
					$hand[] = array_merge(
						$item,
						array(
							'forms' => $split['other'],
							'why'   => __( 'A Contact Form 7 shortcode sits in a widget\'s title or inside an HTML tag, which the switch doesn\'t change. Edit the widget and swap it for the Criz Forms shortcode.', 'criz-forms' ),
						)
					);
				}
				if ( $split['span'] ) {
					$hand[] = array_merge(
						$item,
						array(
							'forms' => $split['span'],
							'why'   => self::span_why(),
						)
					);
				}
			}
		}

		// Places the swap left alone because their markup couldn't be read safely.
		$skipped = get_option( self::SKIPPED, array() );
		foreach ( is_array( $skipped ) ? $skipped : array() as $rec ) {
			$item = self::place_item( $rec );
			if ( ! $item ) {
				continue;
			}
			$why = isset( $rec['why'] ) ? (string) $rec['why'] : 'unreadable';
			if ( 'busy' === $why && isset( $listed[ $item['where'] . ':' . $item['id'] . ':' . $item['title'] ] ) ) {
				continue;
			}
			if ( 'busy' === $why ) {
				$item['why'] = $busy;
			} elseif ( 'log' === $why ) {
				$item['why'] = __( 'Its record for Switch back couldn\'t be saved (it\'s very large), so nothing was changed. Edit it and swap the Contact Form 7 forms for Criz Forms shortcodes.', 'criz-forms' );
			} else {
				$item['why'] = __( 'Its markup couldn\'t be read safely (very long or unusual), so nothing was changed. Edit it and swap the Contact Form 7 form for the Criz Forms shortcode.', 'criz-forms' );
			}
			$hand[] = $item;
		}

		// After switching: the places that were swapped (the wizard checks each page shows its form).
		if ( $switched ) {
			$seen = array();
			foreach ( self::rewrite_places() as $pkey => $rec ) {
				$n = isset( $rec['count'] ) ? (int) $rec['count'] : ( isset( $rec['pairs'] ) && is_array( $rec['pairs'] ) ? count( $rec['pairs'] ) : 0 );
				if ( ! empty( $rec['pending'] ) ) {
					// Added before a swap that stopped part-way: its own record says whether it was swapped.
					$log = self::place_log( $pkey, $rec );
					if ( ! $log ) {
						continue;
					}
					$n = count( $log['pairs'] );
				}
				if ( 'widget' === $rec['type'] ) {
					$auto[] = array(
						'id'      => 0,
						'title'   => self::widget_title( (string) $rec['option'], (string) $rec['n'] ),
						'type'    => 'widget',
						'where'   => 'widget',
						'forms'   => array(),
						'view'    => '',
						'edit'    => admin_url( 'widgets.php' ),
						'swapped' => $n,
					);
					continue;
				}
				$pid  = 'post' === $rec['type'] ? (int) $rec['id'] : (int) $rec['post'];
				$post = $pid ? get_post( $pid ) : null;
				if ( ! $post || isset( $seen[ $pid ] ) || in_array( $post->post_type, $skip, true ) ) {
					continue;
				}
				$seen[ $pid ] = true;
				$auto[]       = array(
					'id'      => $pid,
					'title'   => self::post_title( $pid, (string) $post->post_title ),
					'type'    => (string) $post->post_type,
					'where'   => 'post' === $rec['type'] ? 'content' : 'elementor',
					'forms'   => array(),
					'view'    => 'publish' === $post->post_status ? (string) get_permalink( $pid ) : '',
					'edit'    => self::edit_link( $pid ),
					'swapped' => $n,
				);
			}
		}

		foreach ( self::theme_calls() as $item ) {
			$hand[] = $item;
		}
		return array(
			'auto'    => $auto,
			'by_hand' => $hand,
		);
	}

	/**
	 * Why a place with very many Contact Form 7 forms is listed to fix by hand.
	 *
	 * @return string
	 */
	private static function busy_why() {
		/* translators: %d: most forms the switch changes in one place */
		return sprintf( __( 'Has more than %d Contact Form 7 forms, or is too large to read safely, so the switch leaves it alone. Edit it and swap the forms you want for Criz Forms shortcodes.', 'criz-forms' ), self::MAX_SWAPS );
	}

	/**
	 * Why a Contact Form 7 shortcode with HTML inside it is listed to fix by hand.
	 *
	 * @return string
	 */
	private static function span_why() {
		return __( 'A Contact Form 7 shortcode has HTML inside it (in one of its settings), so it isn\'t swapped. Edit it and take the HTML out of the shortcode, or swap it for the Criz Forms shortcode.', 'criz-forms' );
	}

	/**
	 * The parts of some content the swap can change: the text between tags and Contact Form 7's
	 * block comments (what the scan counts as switching by itself). The parts are joined with a line
	 * holding "[[", which no shortcode pattern reads across (and a shortcode after it still starts a
	 * line), so a shortcode with a tag inside it (which the swap can't change) isn't counted as
	 * switching by itself: span_refs() lists it instead.
	 *
	 * @param string $content Content.
	 * @return string The content itself if it can't be split (the swap then lists it by hand).
	 */
	private static function swappable_text( $content ) {
		$tokens = self::tokens( $content );
		if ( null === $tokens ) {
			return (string) $content;
		}
		$out = array();
		foreach ( $tokens as $i => $t ) {
			if ( 0 === $i % 2 || self::cf7_block( $t ) ) {
				$out[] = $t;
			}
		}
		return implode( "\n[[\n", $out );
	}

	/**
	 * Contact Form 7 shortcodes inside tags (attributes, other blocks' settings), which the swap
	 * leaves alone.
	 *
	 * @param string $content Content.
	 * @return array[] As references().
	 */
	private static function in_tag_refs( $content ) {
		$tokens = self::tokens( $content );
		$lists  = array();
		foreach ( null === $tokens ? array() : $tokens as $i => $t ) {
			if ( 1 === $i % 2 && false !== strpos( $t, '[contact-form' ) && ! self::cf7_block( $t ) ) {
				$lists[] = self::references( $t );
			}
		}
		return $lists ? array_slice( array_merge( ...$lists ), 0, self::MAX_REFS ) : array();
	}

	/**
	 * Contact Form 7 shortcodes with a tag inside them (in an attribute, say): they start in a run of
	 * text and end after it, so the swap never changes them. Listed by hand, with their own reason.
	 *
	 * @param string $content Content.
	 * @return array[] As references().
	 */
	private static function span_refs( $content ) {
		$content = (string) $content;
		if ( false === strpos( $content, '[contact-form' ) ) {
			return array();
		}
		$tokens = self::tokens( $content );
		if ( null === $tokens ) {
			return array();
		}
		$runs = array();
		$pos  = 0;
		foreach ( $tokens as $i => $t ) {
			if ( 0 === $i % 2 ) {
				$runs[] = array( $pos, $pos + strlen( $t ) );
			}
			$pos += strlen( $t );
		}
		$max = self::MAX_ATTS;
		if ( ! preg_match_all( '/(?<!\[)\[contact-form-7(\s[^\[\]]{0,' . $max . '})?\](?!\])|(?<!\[)\[contact-form\s+\d+[^\[\]]{0,' . $max . '}\](?!\])/', $content, $m, PREG_OFFSET_CAPTURE ) ) {
			return array();
		}
		$found = array();
		foreach ( $m[0] as $x ) {
			$start = (int) $x[1];
			$end   = $start + strlen( $x[0] );
			foreach ( $runs as $r ) {
				if ( $r[0] <= $start && $start < $r[1] ) {
					if ( $end > $r[1] ) {
						$found[] = $x[0];
					}
					break;
				}
			}
			if ( count( $found ) >= self::MAX_REFS ) {
				break;
			}
		}
		return $found ? self::references( implode( "\n", $found ) ) : array();
	}

	/**
	 * Contact Form 7 shortcodes in a structure (Elementor data, a widget): the ones the swap changes,
	 * the rest (other settings, inside tags), and the ones with a tag inside them.
	 *
	 * @param mixed $data      Structure.
	 * @param array $keys      Setting names the swap changes (a widget's).
	 * @param bool  $elementor Elementor's data: only the text setting of a Shortcode, Text or HTML widget.
	 * @return array{swap: array[], other: array[], span: array[]}
	 */
	private static function struct_refs( $data, array $keys, $elementor = false ) {
		$out  = array(
			'swap'  => array(),
			'other' => array(),
			'span'  => array(),
		);
		$walk = function ( $v, array $path, $widget ) use ( &$walk, &$out, $keys ) {
			// Lists gathered per string, merged once at the end.
			if ( is_array( $v ) ) {
				$widget = self::widget_in( $v, $widget );
				foreach ( $v as $k => $x ) {
					$walk( $x, array_merge( $path, array( (string) $k ) ), $widget );
				}
				return;
			}
			if ( ! is_string( $v ) || false === strpos( $v, 'contact-form' ) ) {
				return;
			}
			$swappable = null === $widget ? $path && in_array( (string) end( $path ), $keys, true ) : self::elementor_slot( $path, $widget );
			if ( $swappable ) {
				$out['swap'][]  = self::references( self::swappable_text( $v ) );
				$out['other'][] = self::in_tag_refs( $v );
				$out['span'][]  = self::span_refs( $v );
			} else {
				$out['other'][] = self::references( $v );
			}
		};
		if ( is_array( $data ) ) {
			$walk( $data, array(), $elementor ? '' : null );
		}
		foreach ( $out as $k => $lists ) {
			$out[ $k ] = $lists ? array_slice( array_merge( ...$lists ), 0, self::MAX_REFS ) : array();
		}
		return $out;
	}

	/**
	 * A recorded place, as the wizard lists it.
	 *
	 * @param array $rec type (post | meta | widget), id, post, option, n.
	 * @return array|null
	 */
	private static function place_item( $rec ) {
		if ( ! is_array( $rec ) || ! isset( $rec['type'] ) ) {
			return null;
		}
		if ( 'widget' === $rec['type'] ) {
			return array(
				'id'    => 0,
				'title' => self::widget_title( isset( $rec['option'] ) ? (string) $rec['option'] : '', isset( $rec['n'] ) ? (string) $rec['n'] : '' ),
				'type'  => 'widget',
				'where' => 'widget',
				'forms' => array(),
				'view'  => '',
				'edit'  => admin_url( 'widgets.php' ),
			);
		}
		$pid  = 'post' === $rec['type'] ? (int) $rec['id'] : (int) ( isset( $rec['post'] ) ? $rec['post'] : 0 );
		$post = $pid ? get_post( $pid ) : null;
		if ( ! $post ) {
			return null;
		}
		return array(
			'id'    => $pid,
			'title' => self::post_title( $pid, (string) $post->post_title ),
			'type'  => (string) $post->post_type,
			'where' => 'post' === $rec['type'] ? 'content' : 'elementor',
			'forms' => array(),
			'view'  => 'publish' === $post->post_status ? (string) get_permalink( $pid ) : '',
			'edit'  => self::edit_link( $pid ),
		);
	}

	/**
	 * Swaps Switch back left in place (the page had changed there), by place.
	 *
	 * @return array
	 */
	public static function kept() {
		$kept = get_option( self::KEPT, array() );
		return is_array( $kept ) ? $kept : array();
	}

	/**
	 * The places Switch back left showing the Criz form, as the wizard lists them.
	 *
	 * @return array[]
	 */
	private static function kept_items() {
		$out = array();
		foreach ( self::kept() as $rec ) {
			$item = self::place_item( $rec );
			if ( ! $item ) {
				continue;
			}
			// Only the ones still showing a Criz form for the swapped form (its settings may have
			// changed since): a place fixed by hand isn't listed.
			$now   = self::place_now( $rec );
			$pairs = array_filter(
				isset( $rec['pairs'] ) && is_array( $rec['pairs'] ) ? $rec['pairs'] : array(),
				function ( $p ) use ( $now ) {
					return self::still_there( $p, $now );
				}
			);
			if ( ! $pairs ) {
				continue;
			}
			$item['before'] = array_values(
				array_filter(
					array_map(
						function ( $p ) {
							return is_array( $p ) ? (string) ( isset( $p['before'] ) ? $p['before'] : ( isset( $p[0] ) ? $p[0] : '' ) ) : '';
						},
						$pairs
					)
				)
			);
			$item['why']    = isset( $rec['why'] ) && 'busy' === $rec['why']
				? __( 'Too large for Switch back to change safely, so it still shows the Criz form. Edit it if you want Contact Form 7\'s shortcode there again.', 'criz-forms' )
				: __( 'Changed since the switch, so it wasn\'t switched back and still shows the Criz form. Edit it if you want Contact Form 7\'s shortcode there again.', 'criz-forms' );
			$out[]          = $item;
		}
		return $out;
	}

	/**
	 * A post's title, or "(no title) #ID".
	 *
	 * @param int    $id    Post ID.
	 * @param string $title Title.
	 * @return string
	 */
	private static function post_title( $id, $title ) {
		/* translators: %d: post ID */
		return '' !== $title ? $title : sprintf( __( '(no title) #%d', 'criz-forms' ), (int) $id );
	}

	/**
	 * "Widget: text #2".
	 *
	 * @param string     $opt Widget option name.
	 * @param int|string $n   Widget number.
	 * @return string
	 */
	private static function widget_title( $opt, $n ) {
		/* translators: 1: widget type, 2: widget number */
		return sprintf( __( 'Widget: %1$s #%2$s', 'criz-forms' ), str_replace( 'widget_', '', (string) $opt ), $n );
	}

	/**
	 * Whether content holds a Contact Form 7 form pasted as HTML: a <form> with its "wpcf7-form" class,
	 * or its hidden "_wpcf7" field. CSS such as "form.wpcf7-form { … }", or text that only mentions
	 * wpcf7, doesn't count.
	 *
	 * @param string $content Content.
	 * @return bool
	 */
	public static function has_cf7_markup( $content ) {
		return (bool) preg_match( '/<form\b[^>]*\bclass\s*=\s*["\'][^"\']*\bwpcf7-form\b/i', $content )
			|| (bool) preg_match( '/<input\b[^>]*\bname\s*=\s*["\']_wpcf7["\']/i', $content );
	}

	/**
	 * Contact Form 7 forms a piece of content points at, from its shortcodes and blocks.
	 *
	 * @param string $content Content.
	 * @return array[] Each: kind (shortcode | legacy | block), the identifiers used, cf7_id (0 = not found).
	 */
	public static function references( $content ) {
		$out   = array();
		$max   = self::MAX_ATTS;
		$limit = self::MAX_REFS;
		$by    = array(); // cf7_id => positions of its shortcodes in $out (a block drops one).
		$kept  = 0;
		if ( preg_match_all( '/(?<!\[)\[contact-form-7(\s[^\[\]]{0,' . $max . '})?\](?!\])/', $content, $m ) ) { // [[escaped]] shortcodes only print themselves.
			foreach ( $m[1] as $raw ) {
				if ( $kept >= $limit ) {
					break;
				}
				$atts                = self::atts( (string) $raw );
				$found               = self::find_form( isset( $atts['id'] ) ? (string) $atts['id'] : '', isset( $atts['title'] ) ? (string) $atts['title'] : '' );
				$by[ $found ][]      = count( $out );
				$out[ count( $out ) ] = array(
					'kind'   => 'shortcode',
					'id'     => isset( $atts['id'] ) ? (string) $atts['id'] : '',
					'title'  => isset( $atts['title'] ) ? (string) $atts['title'] : '',
					'cf7_id' => $found,
				);
				++$kept;
			}
		}
		if ( preg_match_all( '/(?<!\[)\[contact-form\s+(\d+)(?:\s+"([^"\[\]]{0,' . $max . '})")?[^\[\]]{0,' . $max . '}\](?!\])/', $content, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $one ) {
				if ( $kept >= $limit ) {
					break;
				}
				$out[ count( $out ) ] = array(
					'kind'   => 'legacy',
					'id'     => $one[1],
					'title'  => isset( $one[2] ) ? $one[2] : '',
					'cf7_id' => self::find_legacy( (int) $one[1] ),
				);
				++$kept;
			}
		}
		// Attributes never run past the end of their comment, so a block can't reach into a later one.
		if ( preg_match_all( '/<!--\s+wp:contact-form-7\/contact-form-selector(\s+\{(?:(?!-->).){0,' . $max . '}?\})?\s+\/?-->/s', $content, $m ) ) {
			$n = count( $out );
			foreach ( $m[1] as $json ) {
				$a     = json_decode( trim( (string) $json ), true );
				$a     = is_array( $a ) ? $a : array();
				$ident = ! empty( $a['hash'] ) ? (string) $a['hash'] : ( ! empty( $a['id'] ) ? (string) $a['id'] : '' );
				$found = self::find_form( $ident, isset( $a['title'] ) ? (string) $a['title'] : '' );
				// The block's saved HTML holds the same shortcode; count the block once.
				if ( ! empty( $by[ $found ] ) ) {
					unset( $out[ array_shift( $by[ $found ] ) ] );
					--$kept;
				}
				if ( $kept >= $limit ) {
					break;
				}
				$out[ $n++ ] = array(
					'kind'   => 'block',
					'id'     => $ident,
					'title'  => isset( $a['title'] ) ? (string) $a['title'] : '',
					'cf7_id' => $found,
				);
				++$kept;
			}
		}
		return array_values( $out );
	}

	/**
	 * Shortcode attributes (WordPress's parser when available).
	 *
	 * @param string $raw Text after the tag name.
	 * @return array
	 */
	private static function atts( $raw ) {
		if ( function_exists( 'shortcode_parse_atts' ) ) {
			$a = shortcode_parse_atts( $raw );
			return is_array( $a ) ? $a : array();
		}
		$out = array();
		if ( preg_match_all( '/([\w-]+)\s*=\s*"([^"]*)"|([\w-]+)\s*=\s*\'([^\']*)\'|([\w-]+)\s*=\s*([^\s\'"]+)/', $raw, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $x ) {
				if ( '' !== $x[1] ) {
					$out[ strtolower( $x[1] ) ] = $x[2];
				} elseif ( '' !== $x[3] ) {
					$out[ strtolower( $x[3] ) ] = $x[4];
				} else {
					$out[ strtolower( $x[5] ) ] = $x[6];
				}
			}
		}
		return $out;
	}

	/**
	 * The Contact Form 7 form a shortcode's id/title means, the way Contact Form 7 looks it up: the
	 * start of a form's hash (7 or more characters, any case) first, then the id read as a number
	 * ("47abc" is 47, as get_post() reads it), then an exact title.
	 *
	 * @param string $id    id attribute.
	 * @param string $title title attribute.
	 * @return int Form ID, or 0.
	 */
	public static function find_form( $id, $title = '' ) {
		$memo = 'f:' . trim( (string) $id ) . "\0" . trim( (string) $title );
		if ( is_array( self::$found ) && isset( self::$found[ $memo ] ) ) {
			return self::$found[ $memo ];
		}
		$found = self::find_form_now( $id, $title );
		if ( is_array( self::$found ) ) {
			self::$found[ $memo ] = $found;
		}
		return $found;
	}

	/**
	 * find_form() without the page check's memory.
	 *
	 * @param string $id    id attribute.
	 * @param string $title title attribute.
	 * @return int Form ID, or 0.
	 */
	private static function find_form_now( $id, $title ) {
		global $wpdb;
		$id = trim( (string) $id );
		if ( strlen( $id ) >= 7 ) {
			$found = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT m.post_id FROM %i m INNER JOIN %i p ON p.ID = m.post_id WHERE m.meta_key = %s AND m.meta_value LIKE %s AND p.post_type = %s ORDER BY m.post_id ASC LIMIT 1', $wpdb->postmeta, $wpdb->posts, '_hash', $wpdb->esc_like( strtolower( $id ) ) . '%', 'wpcf7_contact_form' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery
			if ( $found ) {
				return $found;
			}
		}
		if ( (int) $id > 0 ) {
			$post = get_post( (int) $id );
			if ( $post && 'wpcf7_contact_form' === $post->post_type ) {
				return (int) $post->ID;
			}
		}
		$title = trim( (string) $title );
		if ( '' !== $title ) {
			return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT ID FROM %i WHERE post_type = %s AND post_title = %s AND post_status <> %s ORDER BY ID ASC LIMIT 1', $wpdb->posts, 'wpcf7_contact_form', $title, 'trash' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		return 0;
	}

	/**
	 * The form a legacy `[contact-form N]` shortcode means (N is the ID from before Contact Form 7 3.0,
	 * kept in the form's `_old_cf7_unit_id` meta).
	 *
	 * @param int $old Old ID.
	 * @return int Form ID, or 0.
	 */
	public static function find_legacy( $old ) {
		global $wpdb;
		$memo = 'l:' . (int) $old;
		if ( is_array( self::$found ) && isset( self::$found[ $memo ] ) ) {
			return self::$found[ $memo ];
		}
		$found = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT m.post_id FROM %i m INNER JOIN %i p ON p.ID = m.post_id WHERE m.meta_key = %s AND m.meta_value = %s AND p.post_type = %s ORDER BY m.post_id ASC LIMIT 1', $wpdb->postmeta, $wpdb->posts, '_old_cf7_unit_id', (string) (int) $old, 'wpcf7_contact_form' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery
		if ( is_array( self::$found ) ) {
			self::$found[ $memo ] = $found;
		}
		return $found;
	}

	/**
	 * Theme code that calls Contact Form 7 directly, or shows its shortcode (with do_shortcode()), and
	 * a block theme's templates and parts (.html) that show a Contact Form 7 form. The switch never
	 * edits theme files, and these stop working when Contact Form 7 is off. Only files inside the
	 * theme are read (a link to a file elsewhere is skipped).
	 *
	 * @return array[]
	 */
	private static function theme_calls() {
		$dirs = array_unique( array_filter( array( get_stylesheet_directory(), get_template_directory() ) ) );
		$out  = array();
		$seen = 0;
		foreach ( $dirs as $dir ) {
			$root = is_dir( $dir ) ? realpath( $dir ) : false;
			if ( false === $root ) {
				continue;
			}
			$root = trailingslashit( wp_normalize_path( $root ) );
			$it   = new \RecursiveIteratorIterator( new \RecursiveCallbackFilterIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ), array( __CLASS__, 'theme_filter' ) ) );
			foreach ( $it as $file ) {
				if ( ++$seen > self::MAX_THEME_FILES ) {
					break 2;
				}
				$ext  = strtolower( $file->getExtension() );
				$rel  = wp_normalize_path( substr( $file->getPathname(), strlen( $dir ) + 1 ) );
				$html = 'html' === $ext && preg_match( '#^(templates|parts|block-templates|block-template-parts)/#', $rel );
				if ( 'php' !== $ext && ! $html ) {
					continue;
				}
				$real = realpath( $file->getPathname() );
				if ( false === $real || 0 !== strpos( wp_normalize_path( $real ), $root ) || ! is_file( $real ) || filesize( $real ) > 2 * MB_IN_BYTES ) {
					continue; // A link to a file outside the theme isn't the theme's to list.
				}
				$code = (string) file_get_contents( $real ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				if ( $html ) {
					if ( false === strpos( $code, '[contact-form' ) && false === strpos( $code, 'wp:contact-form-7/' ) ) {
						continue;
					}
					$out[] = array(
						'id'    => 0,
						'title' => wp_normalize_path( substr( $file->getPathname(), strlen( dirname( $dir ) ) + 1 ) ),
						'type'  => 'theme',
						'where' => 'theme',
						'forms' => self::references( $code ),
						'view'  => '',
						'edit'  => '',
						'why'   => __( 'A theme template shows a Contact Form 7 form. The switch doesn\'t change theme files: open the template in the Site Editor, swap the form for the Criz Forms shortcode, and save it.', 'criz-forms' ),
					);
					continue;
				}
				if ( preg_match( '/\b(wpcf7_[a-z_]+|WPCF7_[A-Za-z_]+)\s*(\(|::)/', $code, $m ) ) {
					/* translators: %s: PHP function or class name */
					$why = sprintf( __( 'Theme code calls %s directly. It stops working when Contact Form 7 is off; use the Criz Forms shortcode instead.', 'criz-forms' ), $m[1] );
				} elseif ( preg_match( '/\[contact-form-7\b/', $code ) ) {
					$why = __( 'Theme code shows a Contact Form 7 shortcode. It stops working when Contact Form 7 is off; change it to the Criz Forms shortcode.', 'criz-forms' );
				} else {
					continue;
				}
				$out[] = array(
					'id'    => 0,
					'title' => wp_normalize_path( substr( $file->getPathname(), strlen( dirname( $dir ) ) + 1 ) ),
					'type'  => 'theme',
					'where' => 'theme',
					'forms' => self::references( stripslashes( $code ) ),
					'view'  => '',
					'edit'  => '',
					'why'   => $why,
				);
			}
		}
		return $out;
	}

	/**
	 * Theme folders not worth reading.
	 *
	 * @param \SplFileInfo $file File.
	 * @return bool
	 */
	public static function theme_filter( $file ) {
		return ! ( $file->isDir() && in_array( $file->getFilename(), array( 'node_modules', 'vendor', '.git', 'tests' ), true ) );
	}

	/**
	 * Edit link for a post (raw, for JavaScript).
	 *
	 * @param int $id Post ID.
	 * @return string
	 */
	private static function edit_link( $id ) {
		return admin_url( 'post.php?post=' . (int) $id . '&action=edit' );
	}
}
