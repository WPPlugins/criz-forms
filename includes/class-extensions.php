<?php
/**
 * Add-on extension points (the full list is on the Extensions class below).
 *
 * @package CrizForms
 */

namespace CrizForms;

defined( 'ABSPATH' ) || exit;

/**
 * The connection points between Criz Forms and add-ons such as Criz Forms Pro.
 *
 * Nothing here is locked: the free plugin is complete on its own. Add-ons bring their own
 * code and plug it in through these hooks.
 *
 * PHP hooks:
 * - `crizforms_loaded` (action, $version, $api): fired once every module is ready. Add-ons boot here.
 * - `crizforms_addons` (filter): list of active add-ons, [ slug => [ 'name' => …, 'version' => … ] ].
 * - `crizforms_feature` (filter, $on, $key): whether an add-on provides a feature, e.g. 'journey'.
 * - `crizforms_admin_boot` (filter, $boot, $app): data handed to the admin screens.
 * - `crizforms_admin_enqueue` (action, $app): enqueue add-on admin scripts after the core ones.
 * - `crizforms_settings_defaults` / `crizforms_settings_secrets` / `crizforms_settings_sanitize`:
 *   add settings (stored in the same option; kept when the add-on is off).
 * - `crizforms_sanitize_form_config` / `crizforms_sanitize_notification` (filters): add form and
 *   notification options (kept when the add-on is off).
 * - `crizforms_attribution` (filter, $attr, $raw): add data to an entry's attribution JSON.
 * - `crizforms_enqueue_attribution` (action): the attribution script is on this page.
 * - `crizforms_entry_saved` (action, $entry_id, $form, $values, $spam), `crizforms_entry_released`
 *   (action, $entry_id, $form, $values), `crizforms_entry_deleted` (action, $entry_id).
 * - `crizforms_entry_admin` (filter, $data, $row): add data to an entry in the admin screens.
 * - `crizforms_entries_list` (filter, $items): add data to the inbox list's items in one query.
 * - `crizforms_mail_message` (filter) and `crizforms_mail_temp_attachments` (filter): notification extras.
 * - `crizforms_email_attribution` (filter, $pairs, $entry), `crizforms_pdf_sections` (filter),
 *   `crizforms_export_columns` (filter): add to emails, PDFs and exports.
 * - `crizforms_retry_mail` (action, every 15 minutes): the shared retry queue tick.
 * - `crizforms_field_types` / `crizforms_layout_types` (filters): add field types; layout types hold
 *   no answer (like an HTML block). `crizforms_sanitize_field` (filter, $field, $raw) adds options to
 *   an add-on type, and `crizforms_render_field` (filter, $html, $field, $context) draws it. Fields
 *   of a type nobody registers are skipped everywhere and kept in place when the form is saved.
 * - `crizforms_form_js` (filter, $extra, $form): extra settings for a form's script.
 * - `crizforms_brand` (filter, $brand): the name, menu icon, header logo and email footer people
 *   see (0.5.2; see Brand::get()). The admin gets it as CZ.boot.brand.
 * - `crizforms_admin_pages` (filter): add-on screens under the Criz Forms menu,
 *   slug => [ title, menu, cap (entries|manage), app, icon ]; the add-on's script provides CZ.apps[app].
 * - Helpers: Forms::is_layout(), Validator::sanitize_value(), Entries::ids(), Pdf::for_entry(),
 *   Uploads::temp_dir() (a folder for a file attached to one email).
 *
 * JavaScript hooks (window.CrizFormsAdmin.hooks, in the admin):
 * - `settings.sections` (filter, sections, ctx): add or change settings sections.
 * - `settings.custom` (filter, renderers, api): add custom settings rows.
 * - `editor.tabs` (filter, tabs, api) and `editor.notification` (filter, controls, n, api): form editor.
 * - `inbox.afterSource` / `inbox.afterMail` (actions, body, entry, api): entry detail sections.
 * - `inbox.beforeSubmission` (action, body, entry, api): the top of an entry, above its answers.
 * - `inbox.rowBadges` (filter, nodes, item): small labels in an inbox row, before the snippet.
 * - `editor.fieldTypes` (filter, types): field types for the palette, [ label, icon, def ].
 * - `editor.formPanel` (action, body, api): settings at the end of the Form tab.
 * - `inbox.bulkActions` (filter, actions, ctx): { icon, label, run( ids, api ) } for selected entries.
 * - `inbox.exportFormats` (filter, formats): { id, label, help, url( params ) } in the Export dialog.
 *
 * Front end: `CrizFormsAttribution.extend( fn )` adds data to what forms send, and the
 * `crizforms:send` event (detail.field( name, value )) adds hidden `_cz_*` values to a submission.
 * `CrizForms.onReady( fn )` runs fn for every form on the page (now and later); a listener on
 * `crizforms:beforesubmit` can call preventDefault() to take over the submit (multi-step forms).

 *
 * This class is the add-on registry and feature check.
 */
final class Extensions {

	/**
	 * Version of the add-on contract. Raised only for breaking changes, so add-ons can refuse to run
	 * against a core they don't understand instead of crashing.
	 */
	const API = 1;

	/**
	 * Tell add-ons that Criz Forms is ready.
	 */
	public static function init() {
		do_action( 'crizforms_loaded', CRIZFORMS_VERSION, self::API );
		// Add-ons may have added settings (defaults, secrets) while booting: read them fresh from now on.
		Settings::flush();
	}

	/**
	 * Whether an add-on provides a feature.
	 *
	 * @param string $key Feature key, e.g. 'journey' or 'crm'.
	 * @return bool
	 */
	public static function feature( $key ) {
		return (bool) apply_filters( 'crizforms_feature', false, (string) $key );
	}

	/**
	 * Active add-ons, cleaned up for display.
	 *
	 * @return array<string, array{name: string, version: string}>
	 */
	public static function addons() {
		$list = apply_filters( 'crizforms_addons', array() );
		$out  = array();
		if ( ! is_array( $list ) ) {
			return $out;
		}
		foreach ( $list as $slug => $info ) {
			$slug = sanitize_key( (string) $slug );
			if ( '' === $slug || ! is_array( $info ) ) {
				continue;
			}
			$out[ $slug ] = array(
				'name'    => isset( $info['name'] ) ? sanitize_text_field( (string) $info['name'] ) : $slug,
				'version' => isset( $info['version'] ) ? sanitize_text_field( (string) $info['version'] ) : '',
			);
		}
		return $out;
	}
}
