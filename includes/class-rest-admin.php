<?php
/**
 * Admin REST API used by the inbox, form editor and settings apps.
 *
 * @package CrizForms
 */

namespace CrizForms;

defined( 'ABSPATH' ) || exit;

final class Rest_Admin {

	const NS = 'criz-forms/v1';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/**
	 * Read entries: list, open, search, export, download files and PDFs.
	 *
	 * @return bool
	 */
	public static function can_entries() {
		return current_user_can( Installer::CAP_ENTRIES );
	}

	/**
	 * Change entries: star, mark read or unread, archive, spam, notes, delete, resend
	 * notifications, and dismiss the inbox warnings everyone sees. Separate from viewing, so a
	 * role can be given read-only access to the inbox.
	 *
	 * @return bool
	 */
	public static function can_edit() {
		return current_user_can( Installer::CAP_ENTRIES ) && current_user_can( Installer::CAP_EDIT );
	}

	/**
	 * Manage forms and settings.
	 *
	 * @return bool
	 */
	public static function can_manage() {
		return current_user_can( Installer::CAP_MANAGE );
	}

	/**
	 * Register a route.
	 *
	 * @param string          $path     Path.
	 * @param string          $methods  Methods.
	 * @param callable        $callback Callback.
	 * @param callable|string $perm     Permission.
	 */
	private static function route( $path, $methods, $callback, $perm ) {
		register_rest_route(
			self::NS,
			'/admin' . $path,
			array(
				'methods'             => $methods,
				'callback'            => $callback,
				'permission_callback' => array( __CLASS__, $perm ),
			)
		);
	}

	/**
	 * Routes.
	 */
	public static function routes() {
		$id = '/(?P<id>\d+)';
		self::route( '/entries', 'GET', array( __CLASS__, 'entries' ), 'can_entries' );
		self::route( '/entries/check', 'GET', array( __CLASS__, 'entries_check' ), 'can_entries' );
		self::route( '/entries/bulk', 'POST', array( __CLASS__, 'bulk' ), 'can_edit' );
		self::route( '/entries' . $id, 'GET', array( __CLASS__, 'entry' ), 'can_entries' );
		self::route( '/entries' . $id, 'POST, PATCH', array( __CLASS__, 'entry_update' ), 'can_edit' );
		self::route( '/entries' . $id, 'DELETE', array( __CLASS__, 'entry_delete' ), 'can_edit' );
		self::route( '/entries' . $id . '/notes', 'POST', array( __CLASS__, 'note' ), 'can_edit' );
		self::route( '/entries' . $id . '/resend', 'POST', array( __CLASS__, 'resend' ), 'can_edit' );
		self::route( '/mail' . $id . '/retry', 'POST', array( __CLASS__, 'retry' ), 'can_edit' );
		self::route( '/settings/ip-check', 'GET', array( __CLASS__, 'ip_check' ), 'can_manage' );
		self::route( '/spam-alarm/dismiss', 'POST', array( __CLASS__, 'spam_alarm_dismiss' ), 'can_edit' );
		self::route( '/health/dismiss', 'POST', array( __CLASS__, 'health_dismiss' ), 'can_edit' );
		self::route( '/taps', 'GET', array( __CLASS__, 'taps' ), 'can_entries' );

		self::route( '/forms', 'GET', array( __CLASS__, 'forms' ), 'can_manage' );
		self::route( '/forms', 'POST', array( __CLASS__, 'form_create' ), 'can_manage' );
		self::route( '/forms' . $id, 'GET', array( __CLASS__, 'form' ), 'can_manage' );
		self::route( '/forms' . $id, 'POST, PUT', array( __CLASS__, 'form_update' ), 'can_manage' );
		self::route( '/forms' . $id . '/duplicate', 'POST', array( __CLASS__, 'form_duplicate' ), 'can_manage' );
		self::route( '/forms' . $id, 'DELETE', array( __CLASS__, 'form_delete' ), 'can_manage' );
		self::route( '/import', 'GET', array( __CLASS__, 'import_list' ), 'can_manage' );
		self::route( '/import/(?P<source>cf7|wpforms|gravity)/(?P<id>\d+)', 'POST', array( __CLASS__, 'import_form' ), 'can_manage' );
		self::route( '/import/(?P<source>cf7|wpforms|gravity)/(?P<id>\d+)/entries', 'POST', array( __CLASS__, 'import_entries' ), 'can_manage' );
		self::route( '/switch/scan', 'GET', array( __CLASS__, 'switch_scan' ), 'can_manage' );
		self::route( '/switch/on', 'POST', array( __CLASS__, 'switch_on' ), 'can_manage' );
		self::route( '/switch/off', 'POST', array( __CLASS__, 'switch_off' ), 'can_manage' );
		self::route( '/switch/choices', 'POST', array( __CLASS__, 'switch_choices' ), 'can_manage' );
		self::route( '/switch/remove/(?P<id>\d+)', 'POST', array( __CLASS__, 'switch_remove' ), 'can_manage' );
		self::route( '/switch/dismiss', 'POST', array( __CLASS__, 'switch_dismiss' ), 'can_manage' );
		self::route( '/switch/entries-ok', 'POST', array( __CLASS__, 'switch_entries_ok' ), 'can_manage' );
		self::route( '/pages', 'GET', array( __CLASS__, 'pages' ), 'can_manage' );

		self::route( '/settings', 'GET', array( __CLASS__, 'settings' ), 'can_manage' );
		self::route( '/settings', 'POST', array( __CLASS__, 'settings_update' ), 'can_manage' );
		self::route( '/settings/test-email', 'POST', array( __CLASS__, 'test_email' ), 'can_manage' );
		self::route( '/settings/deliverability', 'GET', array( __CLASS__, 'deliverability' ), 'can_manage' );
		self::route( '/settings/uploads-health', 'GET', array( __CLASS__, 'uploads_health' ), 'can_manage' );

		self::route( '/preferences', 'POST', array( __CLASS__, 'preferences' ), 'can_entries' );
	}

	/**
	 * GET /taps — a month of phone, text and WhatsApp tap counts.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return array
	 */
	public static function taps( $r ) {
		return Taps::report( preg_replace( '/\D/', '', (string) $r['month'] ) );
	}

	/**
	 * GET /entries.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return array
	 */
	public static function entries( $r ) {
		list( $from, $to ) = Export::utc_range( (string) $r['from'], (string) $r['to'] );
		// Read before the list, so an entry saved in between counts as new at the next check
		// rather than being missed.
		$pulse = Entries::pulse();
		$out   = Entries::query(
			array(
				'view'     => sanitize_key( (string) $r['view'] ),
				'form_id'  => absint( $r['form'] ),
				'channel'  => sanitize_text_field( (string) $r['channel'] ),
				'search'   => sanitize_text_field( (string) $r['search'] ),
				'from'     => $from,
				'to'       => $to,
				'page'     => absint( $r['page'] ),
				'per_page' => absint( $r['per_page'] ),
			)
		);
		// The newest entry ID when the list was read (the inbox asks what's arrived since) and
		// the site-wide unread count (admin menu and tab title).
		$out['latest']     = $pulse['latest'];
		$out['unread_all'] = $pulse['unread'];
		return $out;
	}

	/**
	 * GET /entries/check — what's arrived since the inbox list was loaded, without loading it
	 * again. The open inbox asks about once a minute while it's on screen.
	 *
	 * @param \WP_REST_Request $r Request: since (the list's `latest`), view, form, channel, search.
	 * @return array{new:int,latest:int,unread_all:int,counts:array}
	 */
	public static function entries_check( $r ) {
		$pulse = Entries::pulse();
		$since = absint( $r['since'] );
		$form  = absint( $r['form'] );
		$new   = 0;
		// since=0 is a list loaded before the first entry: everything that matches is new.
		if ( null !== $r['since'] && '' !== $r['since'] && $pulse['latest'] > $since ) {
			$new = Entries::count(
				array(
					'view'    => sanitize_key( (string) $r['view'] ),
					'form_id' => $form,
					'channel' => sanitize_text_field( (string) $r['channel'] ),
					'search'  => sanitize_text_field( (string) $r['search'] ),
					'after'   => $since,
				)
			);
		}
		return array(
			'new'        => $new,
			'latest'     => $pulse['latest'],
			'unread_all' => $pulse['unread'],
			'counts'     => Entries::counts( $form ),
		);
	}

	/**
	 * GET /entries/{id}. Opening an entry marks it read (for people who can change entries).
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return array|\WP_Error
	 */
	public static function entry( $r ) {
		$raw = Entries::get_raw( (int) $r['id'] );
		if ( ! $raw ) {
			return new \WP_Error( 'not_found', __( 'Entry not found.', 'criz-forms' ), array( 'status' => 404 ) );
		}
		if ( 'new' === $raw['status'] && '0' !== (string) $r['mark_read'] && self::can_edit() ) {
			Entries::update( $raw['id'], array( 'status' => 'read' ) );
		}
		return Entries::get( (int) $r['id'] );
	}

	/**
	 * Update status/starred.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return array|\WP_Error
	 */
	public static function entry_update( $r ) {
		$id  = (int) $r['id'];
		$raw = Entries::get_raw( $id );
		if ( ! $raw ) {
			return new \WP_Error( 'not_found', __( 'Entry not found.', 'criz-forms' ), array( 'status' => 404 ) );
		}
		$data = array_intersect_key( (array) $r->get_json_params(), array_flip( array( 'status', 'starred' ) ) );
		Entries::update( $id, $data );
		if ( 'spam' === $raw['status'] && isset( $data['status'] ) && 'spam' !== $data['status'] ) {
			self::release_from_spam( $raw );
		}
		return Entries::get( $id );
	}

	/**
	 * Marking a quarantined entry as not spam sends the notifications it skipped.
	 *
	 * @param array $raw Raw entry.
	 */
	private static function release_from_spam( array $raw ) {
		$form = Forms::get( $raw['form_id'] );
		if ( $form ) {
			$values = Entries::values( $raw );
			Mailer::send_for_entry( (int) $raw['id'], $form, $values );
			/**
			 * An entry was released from Spam and its notifications were sent. Add-ons send it on too.
			 *
			 * @param int   $entry_id Entry.
			 * @param array $form     Form.
			 * @param array $values   Values.
			 */
			do_action( 'crizforms_entry_released', (int) $raw['id'], $form, $values );
		}
	}

	/**
	 * DELETE /entries/{id}.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return array
	 */
	public static function entry_delete( $r ) {
		return array( 'deleted' => Entries::delete( (int) $r['id'] ) );
	}

	/**
	 * POST /entries/bulk.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return array
	 */
	public static function bulk( $r ) {
		$p      = (array) $r->get_json_params();
		$ids    = array_slice( array_map( 'absint', (array) ( isset( $p['ids'] ) ? $p['ids'] : array() ) ), 0, 500 );
		$action = isset( $p['action'] ) ? sanitize_key( $p['action'] ) : '';
		$map    = array(
			'read'     => array( 'status' => 'read' ),
			'unread'   => array( 'status' => 'new' ),
			'archive'  => array( 'status' => 'archived' ),
			'inbox'    => array( 'status' => 'read' ),
			'spam'     => array( 'status' => 'spam' ),
			'not_spam' => array( 'status' => 'new' ),
			'star'     => array( 'starred' => true ),
			'unstar'   => array( 'starred' => false ),
		);
		$done = 0;
		foreach ( $ids as $id ) {
			if ( 'delete' === $action ) {
				$done += Entries::delete( $id ) ? 1 : 0;
				continue;
			}
			if ( ! isset( $map[ $action ] ) ) {
				continue;
			}
			$raw = Entries::get_raw( $id );
			if ( ! $raw ) {
				continue;
			}
			Entries::update( $id, $map[ $action ] );
			if ( 'not_spam' === $action && 'spam' === $raw['status'] ) {
				self::release_from_spam( $raw );
			}
			$done++;
		}
		return array( 'done' => $done );
	}

	/**
	 * POST /entries/{id}/notes.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return array|\WP_Error
	 */
	public static function note( $r ) {
		$note = trim( (string) ( $r->get_json_params()['note'] ?? '' ) );
		if ( '' === $note || ! Entries::get_raw( (int) $r['id'] ) ) {
			return new \WP_Error( 'invalid', __( 'Write a note first.', 'criz-forms' ), array( 'status' => 400 ) );
		}
		Entries::add_note( (int) $r['id'], $note );
		return Entries::get( (int) $r['id'] );
	}

	/**
	 * POST /entries/{id}/resend.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return array|\WP_Error
	 */
	public static function resend( $r ) {
		$raw  = Entries::get_raw( (int) $r['id'] );
		$form = $raw ? Forms::get( $raw['form_id'] ) : null;
		if ( ! $raw || ! $form ) {
			return new \WP_Error( 'not_found', __( 'Entry or form not found.', 'criz-forms' ), array( 'status' => 404 ) );
		}
		Mailer::send_for_entry( (int) $raw['id'], $form, Entries::values( $raw ) );
		return Entries::get( (int) $r['id'] );
	}

	/**
	 * POST /mail/{id}/retry.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return array
	 */
	public static function retry( $r ) {
		return array( 'sent' => Mailer::attempt( (int) $r['id'] ) );
	}

	/**
	 * POST /spam-alarm/dismiss: hide the "leads going to Spam" banner until new ones arrive.
	 *
	 * @return array
	 */
	public static function spam_alarm_dismiss() {
		return SpamWatch::dismiss();
	}

	/**
	 * POST /health/dismiss: hide the "form has gone quiet" banner until the next quiet spell.
	 *
	 * @return array
	 */
	public static function health_dismiss() {
		return Health::dismiss();
	}

	/**
	 * GET /settings/ip-check: what Criz Forms thinks the admin's own IP is.
	 *
	 * @return array
	 */
	public static function ip_check() {
		return Privacy::detect_ip();
	}

	/**
	 * GET /forms.
	 *
	 * @return array
	 */
	public static function forms() {
		return Forms::all( true );
	}

	/**
	 * POST /forms.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return array|\WP_Error
	 */
	public static function form_create( $r ) {
		$p      = (array) $r->get_json_params();
		$title  = isset( $p['title'] ) && '' !== trim( (string) $p['title'] ) ? (string) $p['title'] : __( 'Untitled form', 'criz-forms' );
		$config = ( isset( $p['template'] ) && 'blank' === $p['template'] ) ? array(
			'fields'        => array(
				array( 'type' => 'email', 'name' => 'email', 'label' => 'Email', 'required' => true ),
			),
			'notifications' => array( Forms::starter_config()['notifications'][0] ),
		) : Forms::starter_config();
		$id = Forms::create( $title, $config );
		return $id ? Forms::get( $id ) : new \WP_Error( 'failed', __( 'Could not create the form.', 'criz-forms' ), array( 'status' => 500 ) );
	}

	/**
	 * GET /forms/{id}.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return array|\WP_Error
	 */
	public static function form( $r ) {
		$form = Forms::get( (int) $r['id'] );
		return $form ? $form : new \WP_Error( 'not_found', __( 'Form not found.', 'criz-forms' ), array( 'status' => 404 ) );
	}

	/**
	 * POST /forms/{id}.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return array|\WP_Error
	 */
	public static function form_update( $r ) {
		$p    = (array) $r->get_json_params();
		$form = Forms::update( (int) $r['id'], isset( $p['title'] ) ? (string) $p['title'] : '', isset( $p['config'] ) && is_array( $p['config'] ) ? $p['config'] : array() );
		return $form ? $form : new \WP_Error( 'not_found', __( 'Form not found.', 'criz-forms' ), array( 'status' => 404 ) );
	}

	/**
	 * POST /forms/{id}/duplicate.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return array
	 */
	public static function form_duplicate( $r ) {
		return array( 'id' => Forms::duplicate( (int) $r['id'] ) );
	}

	/**
	 * DELETE /forms/{id}.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return array
	 */
	public static function form_delete( $r ) {
		if ( ! Forms::get( (int) $r['id'] ) ) {
			return new \WP_Error( 'not_found', __( 'Form not found.', 'criz-forms' ), array( 'status' => 404 ) );
		}
		return array( 'deleted' => Forms::delete( (int) $r['id'] ) );
	}

	/**
	 * GET /import — forms other plugins have on this site.
	 *
	 * @return array
	 */
	public static function import_list() {
		return Import::available();
	}

	/**
	 * POST /import/{source}/{id} — create the Criz Forms copy (once).
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return array|\WP_Error
	 */
	public static function import_form( $r ) {
		return Import::form( (string) $r['source'], (int) $r['id'] );
	}

	/**
	 * POST /import/{source}/{id}/entries — the next batch of entries. Contact Form 7 forms need
	 * `store` (flamingo | cfdb7 | acf7db: the plugin that kept the entries) and may pass `channel`
	 * (a Flamingo channel whose form was deleted, to import into this form).
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return array|\WP_Error
	 */
	public static function import_entries( $r ) {
		return Import::entries(
			(string) $r['source'],
			(int) $r['id'],
			array(
				'store'   => sanitize_key( (string) $r['store'] ),
				'channel' => absint( $r['channel'] ),
			)
		);
	}

	/**
	 * GET /switch/scan — what switching from Contact Form 7 would bring over (read only).
	 *
	 * @return array
	 */
	public static function switch_scan() {
		return Switcher::scan();
	}

	/**
	 * POST /switch/on — swap Contact Form 7's shortcodes and blocks on the site's pages for Criz Forms
	 * ones, turn it off (deactivate: true; needs activate_plugins too), empty page caches.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return array|\WP_Error
	 */
	public static function switch_on( $r ) {
		return Switcher::switch_on( false !== $r['deactivate'] && 'false' !== $r['deactivate'] && '0' !== (string) $r['deactivate'] );
	}

	/**
	 * POST /switch/off — switch back: the swapped shortcodes and blocks are put back, and Contact
	 * Form 7 is turned on again unless reactivate is false.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return array|\WP_Error
	 */
	public static function switch_off( $r ) {
		return Switcher::switch_back( false !== $r['reactivate'] && 'false' !== $r['reactivate'] && '0' !== (string) $r['reactivate'] );
	}

	/**
	 * POST /switch/choices — styling hooks and browser events on or off.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return array
	 */
	public static function switch_choices( $r ) {
		$changes = array();
		foreach ( array( 'styling', 'events' ) as $k ) {
			if ( null !== $r[ $k ] ) {
				$changes[ $k ] = rest_sanitize_boolean( $r[ $k ] );
			}
		}
		return Switcher::set_choices( $changes );
	}

	/**
	 * POST /switch/remove/{id} — remove the entries imported for a Contact Form 7 form (in batches).
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return array|\WP_Error
	 */
	public static function switch_remove( $r ) {
		return Import::cf7_remove( (int) $r['id'] );
	}

	/**
	 * POST /switch/dismiss — hide the "Contact Form 7 found" invitation for this user.
	 *
	 * @return array
	 */
	public static function switch_dismiss() {
		update_user_meta( get_current_user_id(), Switcher::DISMISSED, 1 );
		return array( 'dismissed' => true );
	}

	/**
	 * POST /switch/entries-ok — stop the Done step's warnings about these past entries (keys: warning =>
	 * what it counted). A warning comes back when its counts change.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return array
	 */
	public static function switch_entries_ok( $r ) {
		return array( 'left_ok' => (object) Switcher::entries_ok( is_array( $r['keys'] ) ? $r['keys'] : array() ) );
	}

	/**
	 * GET /pages — for "redirect to page" pickers.
	 *
	 * @return array
	 */
	public static function pages() {
		$out = array();
		foreach ( get_pages( array( 'post_status' => 'publish', 'number' => 500 ) ) as $page ) {
			$out[] = array(
				'id'    => (int) $page->ID,
				'title' => $page->post_title ? $page->post_title : __( '(no title)', 'criz-forms' ),
			);
		}
		return $out;
	}

	/**
	 * GET /settings.
	 *
	 * @return array
	 */
	public static function settings() {
		return array(
			'settings' => Settings::for_admin(),
			'akismet'  => class_exists( '\\Akismet' ) && \Akismet::get_api_key(),
			'defaults' => array(
				'from_email' => Mailer::default_from_email(),
				'from_name'  => Mailer::default_from_name(),
				'admin'      => get_option( 'admin_email' ),
			),
		);
	}

	/**
	 * POST /settings.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return array
	 */
	public static function settings_update( $r ) {
		Settings::update( (array) $r->get_json_params() );
		return self::settings();
	}

	/**
	 * POST /settings/test-email.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return array
	 */
	public static function test_email( $r ) {
		$to = sanitize_email( (string) ( $r->get_json_params()['to'] ?? '' ) );
		return Mailer::test( $to );
	}

	/**
	 * GET /settings/deliverability.
	 *
	 * @return array
	 */
	public static function deliverability() {
		return Deliverability::check( Mailer::default_from_email() );
	}

	/**
	 * GET /settings/uploads-health.
	 *
	 * @return array
	 */
	public static function uploads_health() {
		return Uploads::health();
	}

	/**
	 * POST /preferences { density }.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return array
	 */
	public static function preferences( $r ) {
		$density = ( $r->get_json_params()['density'] ?? '' ) === 'comfortable' ? 'comfortable' : 'compact';
		update_user_meta( get_current_user_id(), 'crizforms_density', $density );
		return array( 'density' => $density );
	}
}
