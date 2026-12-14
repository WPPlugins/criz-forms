<?php
/**
 * Forms: stored as a private post type with a JSON config in post meta.
 *
 * @package CrizForms
 */

namespace CrizForms;

defined( 'ABSPATH' ) || exit;

final class Forms {

	const POST_TYPE = 'crizforms_form';
	const META      = '_crizforms_config';

	const FIELD_TYPES = array( 'text', 'email', 'tel', 'url', 'number', 'textarea', 'select', 'radio', 'checkbox', 'consent', 'date', 'file', 'hidden', 'html', 'address' );

	/**
	 * Field types, including those added by add-ons (`crizforms_field_types`, e.g. Pro's 'page' step break).
	 *
	 * @return string[]
	 */
	public static function field_types() {
		$types = apply_filters( 'crizforms_field_types', self::FIELD_TYPES );
		$out   = self::FIELD_TYPES;
		foreach ( is_array( $types ) ? $types : array() as $t ) {
			if ( is_string( $t ) && preg_match( '/^[a-z][a-z0-9_]{1,30}$/', $t ) && ! in_array( $t, $out, true ) ) {
				$out[] = $t;
			}
		}
		return $out;
	}

	/**
	 * Types that only lay out the form and never hold a value ('html', and add-on types such as 'page').
	 *
	 * @return string[]
	 */
	public static function layout_types() {
		$types = apply_filters( 'crizforms_layout_types', array( 'html' ) );
		return array_values( array_unique( array_merge( array( 'html' ), is_array( $types ) ? array_filter( $types, 'is_string' ) : array() ) ) );
	}

	/**
	 * Whether a field holds a value.
	 *
	 * @param array $field Field.
	 * @return bool
	 */
	public static function is_layout( array $field ) {
		if ( ! isset( $field['type'] ) || ! is_string( $field['type'] ) ) {
			return true;
		}
		// A type nobody registered (its add-on is off) is inert, like a layout block.
		return in_array( $field['type'], self::layout_types(), true ) || ! in_array( $field['type'], self::field_types(), true );
	}

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_post_type' ) );
	}

	/**
	 * Private post type. No front-end URLs, no default admin UI (we ship our own).
	 */
	public static function register_post_type() {
		register_post_type(
			self::POST_TYPE,
			array(
				'label'           => __( 'Forms', 'criz-forms' ),
				'public'          => false,
				'show_ui'         => false,
				'show_in_rest'    => false,
				'rewrite'         => false,
				'query_var'       => false,
				'supports'        => array( 'title' ),
				'capability_type' => 'post',
			)
		);
	}

	/**
	 * Load a form.
	 *
	 * @param int $id Form ID.
	 * @return array|null { id, title, status, config, updated }
	 */
	public static function get( $id ) {
		$post = get_post( (int) $id );
		if ( ! $post || self::POST_TYPE !== $post->post_type || 'trash' === $post->post_status ) {
			return null;
		}
		$raw    = get_post_meta( $post->ID, self::META, true );
		$config = is_string( $raw ) ? json_decode( $raw, true ) : null;
		return array(
			'id'      => (int) $post->ID,
			'title'   => $post->post_title,
			'status'  => $post->post_status,
			'config'  => self::sanitize_config( is_array( $config ) ? $config : array() ),
			'updated' => get_post_modified_time( 'c', true, $post ),
		);
	}

	/**
	 * List forms (light: no config).
	 *
	 * @return array
	 */
	public static function all( $with_state = false ) {
		$posts = get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => array( 'publish', 'draft' ),
				'posts_per_page' => 500,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);
		$counts = Entries::counts_by_form();
		$out    = array();
		foreach ( $posts as $post ) {
			$id    = (int) $post->ID;
			$out[] = array(
				'id'        => $id,
				'title'     => $post->post_title,
				'status'    => $post->post_status,
				'updated'   => get_post_modified_time( 'c', true, $post ),
				'shortcode' => sprintf( '[crizforms id="%d"]', $id ),
				'entries'   => isset( $counts[ $id ] ) ? $counts[ $id ]['total'] : 0,
				'unread'    => isset( $counts[ $id ] ) ? $counts[ $id ]['unread'] : 0,
				'quiet'     => 'publish' === $post->post_status ? Health::quiet_days( $id ) : 0,
			);
			if ( $with_state && 'publish' === $post->post_status ) {
				$form = self::get( $id );
				$av   = $form ? self::availability( $form ) : array( 'state' => 'open' );
				$last = count( $out ) - 1;

				$out[ $last ]['availability'] = $av['state'];
				$out[ $last ]['scheduled']    = $form && ( $form['config']['settings']['opens_at'] || $form['config']['settings']['closes_at'] || $form['config']['settings']['max_entries'] );
			}
		}
		return $out;
	}

	/**
	 * Create a form.
	 *
	 * @param string $title  Title.
	 * @param array  $config Config.
	 * @return int Form ID.
	 */
	public static function create( $title, array $config ) {
		$id = wp_insert_post(
			array(
				'post_type'   => self::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => sanitize_text_field( $title ),
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			return 0;
		}
		update_post_meta( $id, self::META, wp_slash( wp_json_encode( self::sanitize_config( $config ) ) ) );
		return (int) $id;
	}

	/**
	 * Save a form.
	 *
	 * @param int    $id     ID.
	 * @param string $title  Title.
	 * @param array  $config Config.
	 * @return array|null Saved form.
	 */
	public static function update( $id, $title, array $config ) {
		if ( ! self::get( $id ) ) {
			return null;
		}
		wp_update_post(
			array(
				'ID'         => (int) $id,
				'post_title' => sanitize_text_field( $title ),
			)
		);
		$stored = json_decode( (string) get_post_meta( $id, self::META, true ), true );
		update_post_meta( $id, self::META, wp_slash( wp_json_encode( self::keep_addon_data( self::sanitize_config( $config ), $stored ) ) ) );
		return self::get( $id );
	}

	/**
	 * Duplicate a form.
	 *
	 * @param int $id ID.
	 * @return int New ID or 0.
	 */
	public static function duplicate( $id ) {
		$form = self::get( $id );
		if ( ! $form ) {
			return 0;
		}
		/* translators: %s: form title */
		$copy = self::create( sprintf( __( '%s (copy)', 'criz-forms' ), $form['title'] ), $form['config'] );
		if ( $copy ) {
			// Keep add-on data from the original (options of an add-on that's off right now).
			$stored = json_decode( (string) get_post_meta( $id, self::META, true ), true );
			$config = json_decode( (string) get_post_meta( $copy, self::META, true ), true );
			if ( is_array( $config ) ) {
				update_post_meta( $copy, self::META, wp_slash( wp_json_encode( self::keep_addon_data( $config, $stored ) ) ) );
			}
		}
		return $copy;
	}

	/**
	 * A file field's allowed extensions, cleaned: ".pdf,.jpg". Types that are always blocked
	 * (scripts, web files, archives, macro-enabled Office files) are dropped.
	 *
	 * @param string $raw Comma-separated extensions.
	 * @return string
	 */
	public static function accept_list( $raw ) {
		$out = array();
		foreach ( explode( ',', preg_replace( '/[^a-z0-9.,]/', '', strtolower( $raw ) ) ) as $ext ) {
			$ext = ltrim( $ext, '.' );
			if ( '' !== $ext && ! in_array( $ext, Uploads::BLOCKED_EXT, true ) && ! in_array( '.' . $ext, $out, true ) ) {
				$out[] = '.' . $ext;
			}
		}
		// A list of nothing but blocked types falls back to the usual documents and images, rather
		// than to "anything".
		if ( ! $out && '' !== trim( $raw ) ) {
			return '.pdf,.jpg,.jpeg,.png,.doc,.docx';
		}
		return implode( ',', $out );
	}

	/**
	 * Trash a form. Entries are kept.
	 *
	 * @param int $id ID.
	 * @return bool
	 */
	public static function delete( $id ) {
		// Only Criz Forms' own forms, and only for people who may manage them.
		if ( ! self::get( $id ) || ! current_user_can( Installer::CAP_MANAGE ) ) {
			return false;
		}
		return (bool) wp_trash_post( (int) $id );
	}

	/**
	 * A site-time "Y-m-d H:i" (also accepts the "Y-m-d\TH:i" of a datetime-local input), or ''.
	 *
	 * @param mixed $v Value.
	 * @return string
	 */
	public static function local_time( $v ) {
		$v = str_replace( 'T', ' ', trim( (string) $v ) );
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2})/', $v, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) || (int) $m[4] > 23 || (int) $m[5] > 59 ) {
			return '';
		}
		return sprintf( '%s-%s-%s %s:%s', $m[1], $m[2], $m[3], $m[4], $m[5] );
	}

	/**
	 * Unix time of a site-time "Y-m-d H:i".
	 *
	 * @param string $local Local time.
	 * @return int 0 when empty.
	 */
	public static function local_ts( $local ) {
		if ( '' === (string) $local ) {
			return 0;
		}
		try {
			return ( new \DateTimeImmutable( $local, wp_timezone() ) )->getTimestamp();
		} catch ( \Exception $e ) {
			return 0;
		}
	}

	/**
	 * Whether a form takes entries right now.
	 *
	 * @param array    $form Form.
	 * @param int|null $now  Unix time (tests).
	 * @return array{state:string, message:string, opens:int, closes:int, count:int, max:int} state: open | not_yet | closed | full.
	 */
	public static function availability( array $form, $now = null ) {
		$now    = null === $now ? time() : (int) $now;
		$s      = isset( $form['config']['settings'] ) ? $form['config']['settings'] : array();
		$opens  = self::local_ts( isset( $s['opens_at'] ) ? $s['opens_at'] : '' );
		$closes = self::local_ts( isset( $s['closes_at'] ) ? $s['closes_at'] : '' );
		$max    = isset( $s['max_entries'] ) ? (int) $s['max_entries'] : 0;
		$custom = isset( $s['closed_message'] ) ? trim( (string) $s['closed_message'] ) : '';
		$out    = array(
			'state'   => 'open',
			'message' => '',
			'opens'   => $opens,
			'closes'  => $closes,
			'count'   => 0,
			'max'     => $max,
		);
		if ( $opens && $now < $opens ) {
			$out['state']   = 'not_yet';
			$out['message'] = sprintf(
				/* translators: %s: date and time */
				__( 'This form opens on %s.', 'criz-forms' ),
				wp_date( get_option( 'date_format', 'F j, Y' ) . ' ' . get_option( 'time_format', 'g:i a' ), $opens )
			);
			return $out;
		}
		if ( $closes && $now >= $closes ) {
			$out['state']   = 'closed';
			$out['message'] = '' !== $custom ? $custom : __( 'This form is closed.', 'criz-forms' );
			return $out;
		}
		if ( $max > 0 ) {
			$out['count'] = Entries::count_real( (int) $form['id'], $opens ? gmdate( 'Y-m-d H:i:s', $opens ) : '' );
			if ( $out['count'] >= $max ) {
				$out['state']   = 'full';
				$out['message'] = '' !== $custom ? $custom : __( 'This form isn\'t taking any more entries.', 'criz-forms' );
			}
		}
		return $out;
	}

	/**
	 * A good default contact form.
	 *
	 * @return array
	 */
	public static function starter_config() {
		return array(
			'fields'        => array(
				array( 'id' => 'f_name', 'type' => 'text', 'name' => 'name', 'label' => 'Name', 'required' => true, 'width' => 'half', 'autocomplete' => 'name' ),
				array( 'id' => 'f_email', 'type' => 'email', 'name' => 'email', 'label' => 'Email', 'required' => true, 'width' => 'half', 'autocomplete' => 'email' ),
				array( 'id' => 'f_phone', 'type' => 'tel', 'name' => 'phone', 'label' => 'Phone', 'required' => false, 'width' => 'half', 'autocomplete' => 'tel' ),
				array(
					'id'      => 'f_topic',
					'type'    => 'select',
					'name'    => 'topic',
					'label'   => 'What can we help with?',
					'width'   => 'half',
					'options' => array(
						array( 'label' => 'General question', 'value' => 'general' ),
						array( 'label' => 'Request a quote', 'value' => 'quote' ),
						array( 'label' => 'Support', 'value' => 'support' ),
					),
				),
				array(
					'id'         => 'f_budget',
					'type'       => 'select',
					'name'       => 'budget',
					'label'      => 'Budget',
					'width'      => 'full',
					'options'    => array(
						array( 'label' => 'Under $5,000', 'value' => 'under-5k' ),
						array( 'label' => '$5,000 – $20,000', 'value' => '5k-20k' ),
						array( 'label' => 'Over $20,000', 'value' => 'over-20k' ),
					),
					'conditions' => array(
						'action' => 'show',
						'logic'  => 'all',
						'rules'  => array( array( 'field' => 'topic', 'op' => 'is', 'value' => 'quote' ) ),
					),
				),
				array( 'id' => 'f_message', 'type' => 'textarea', 'name' => 'message', 'label' => 'Message', 'required' => true, 'width' => 'full', 'maxlength' => 5000 ),
				array( 'id' => 'f_consent', 'type' => 'consent', 'name' => 'consent', 'label' => 'Consent', 'required' => true, 'width' => 'full', 'consent_text' => 'I agree to be contacted about my enquiry.' ),
			),
			'settings'      => array(
				'submit_label' => 'Send message',
			),
			'notifications' => array(
				array(
					'id'                  => 'n_admin',
					'name'                => 'Admin notification',
					'enabled'             => true,
					'to'                  => '{admin_email}',
					'reply_to'            => '{field:email}',
					'subject'             => 'New enquiry from {field:name}',
					'body'                => '{all_fields}',
					'include_attribution' => true,
				),
			),
			'confirmations' => array(
				array(
					'id'      => 'c_default',
					'name'    => 'Default',
					'type'    => 'message',
					'message' => 'Thanks, {field:name}. We got your message and will reply soon.',
				),
			),
		);
	}

	/**
	 * Normalize a form config. Everything that reaches the DB passes through here.
	 *
	 * @param array $config Raw config.
	 * @return array
	 */
	public static function sanitize_config( array $config ) {
		$fields = array();
		$names  = array();
		foreach ( (array) ( isset( $config['fields'] ) ? $config['fields'] : array() ) as $i => $raw ) {
			if ( ! is_array( $raw ) ) {
				continue;
			}
			$field = self::sanitize_field( $raw, $i );
			if ( ! $field ) {
				continue;
			}
			$base = $field['name'];
			$n    = 2;
			while ( isset( $names[ $field['name'] ] ) ) {
				$field['name'] = $base . '_' . $n++;
			}
			$names[ $field['name'] ] = true;
			$fields[]                = $field;
		}

		$s        = isset( $config['settings'] ) && is_array( $config['settings'] ) ? $config['settings'] : array();
		$settings = array(
			'submit_label'   => isset( $s['submit_label'] ) && '' !== trim( (string) $s['submit_label'] ) ? sanitize_text_field( $s['submit_label'] ) : 'Submit',
			'style'          => isset( $s['style'] ) && in_array( $s['style'], array( 'global', 'inherit', 'compact', 'comfortable' ), true ) ? $s['style'] : 'global',
			'provider'       => isset( $s['provider'] ) && in_array( $s['provider'], array( 'global', 'turnstile', 'recaptcha', 'hcaptcha', 'none' ), true ) ? $s['provider'] : 'global',
			'retention_days' => isset( $s['retention_days'] ) && '' !== $s['retention_days'] && null !== $s['retention_days'] ? max( 0, (int) $s['retention_days'] ) : null,
			'one_per_email'  => ! empty( $s['one_per_email'] ),
			'track'          => ! isset( $s['track'] ) || ! empty( $s['track'] ),
			'lead_value'     => isset( $s['lead_value'] ) && '' !== $s['lead_value'] && null !== $s['lead_value'] ? max( 0, round( (float) $s['lead_value'], 2 ) ) : null,
			'ads_send_to'    => isset( $s['ads_send_to'] ) ? Tracking::send_to( $s['ads_send_to'] ) : '',
			// Availability: open and close times (site time zone, "Y-m-d H:i"), an entry limit, a message.
			'opens_at'       => self::local_time( isset( $s['opens_at'] ) ? $s['opens_at'] : '' ),
			'closes_at'      => self::local_time( isset( $s['closes_at'] ) ? $s['closes_at'] : '' ),
			'max_entries'    => isset( $s['max_entries'] ) && '' !== $s['max_entries'] && null !== $s['max_entries'] ? min( 1000000, max( 0, (int) $s['max_entries'] ) ) : 0,
			'closed_message' => isset( $s['closed_message'] ) ? mb_substr( sanitize_text_field( (string) $s['closed_message'] ), 0, 300 ) : '',
		);

		$notifications = array();
		foreach ( (array) ( isset( $config['notifications'] ) ? $config['notifications'] : array() ) as $raw ) {
			if ( ! is_array( $raw ) ) {
				continue;
			}
			$notifications[] = array(
				'id'                  => self::id( $raw, 'n_' ),
				'name'                => self::text( $raw, 'name', 'Notification' ),
				'enabled'             => ! isset( $raw['enabled'] ) || ! empty( $raw['enabled'] ),
				'to'                  => self::text( $raw, 'to', '{admin_email}' ),
				'cc'                  => self::text( $raw, 'cc' ),
				'bcc'                 => self::text( $raw, 'bcc' ),
				'from_name'           => self::text( $raw, 'from_name' ),
				'from_email'          => self::text( $raw, 'from_email' ),
				'reply_to'            => self::text( $raw, 'reply_to' ),
				'subject'             => self::text( $raw, 'subject', 'New submission: {form_title}' ),
				'body'                => isset( $raw['body'] ) ? wp_kses_post( (string) $raw['body'] ) : '{all_fields}',
				'include_attribution' => ! empty( $raw['include_attribution'] ),
				'attach_files'        => ! empty( $raw['attach_files'] ),
				'private'             => ! empty( $raw['private'] ),
				'conditions'          => Conditions::sanitize( isset( $raw['conditions'] ) ? $raw['conditions'] : null, false ),
			);
			/**
			 * Add-ons keep their own notification options (Pro: attach_pdf). Core keys can't be replaced.
			 *
			 * @param array $clean Sanitized notification.
			 * @param array $raw   Raw notification.
			 */
			$last  = count( $notifications ) - 1;
			$extra = apply_filters( 'crizforms_sanitize_notification', $notifications[ $last ], $raw );
			if ( is_array( $extra ) ) {
				$notifications[ $last ] = self::add_new_keys( $notifications[ $last ], $extra );
			}
		}

		$confirmations = array();
		foreach ( (array) ( isset( $config['confirmations'] ) ? $config['confirmations'] : array() ) as $raw ) {
			if ( ! is_array( $raw ) ) {
				continue;
			}
			$type            = isset( $raw['type'] ) && in_array( $raw['type'], array( 'message', 'page', 'url' ), true ) ? $raw['type'] : 'message';
			$confirmations[] = array(
				'id'         => self::id( $raw, 'c_' ),
				'name'       => self::text( $raw, 'name', 'Confirmation' ),
				'type'       => $type,
				'message'    => isset( $raw['message'] ) ? wp_kses_post( (string) $raw['message'] ) : '',
				'page_id'    => isset( $raw['page_id'] ) ? absint( $raw['page_id'] ) : 0,
				'url'        => isset( $raw['url'] ) ? esc_url_raw( (string) $raw['url'] ) : '',
				'pass_query' => ! empty( $raw['pass_query'] ),
				'query'      => self::text( $raw, 'query' ),
				'delay'      => isset( $raw['delay'] ) ? min( 30, absint( $raw['delay'] ) ) : 0,
				'conditions' => Conditions::sanitize( isset( $raw['conditions'] ) ? $raw['conditions'] : null, false ),
			);
		}
		if ( ! $confirmations ) {
			$confirmations[] = array(
				'id'         => 'c_default',
				'name'       => 'Default',
				'type'       => 'message',
				'message'    => 'Thanks! Your submission was received.',
				'page_id'    => 0,
				'url'        => '',
				'pass_query' => false,
				'query'      => '',
				'delay'      => 0,
				'conditions' => null,
			);
		}

		$clean = array(
			'version'       => 1,
			'fields'        => $fields,
			'settings'      => $settings,
			'notifications' => $notifications,
			'confirmations' => $confirmations,
		);

		/**
		 * Add-ons add their own top-level form settings (Pro: integrations). Core keys can't be replaced.
		 *
		 * @param array $clean  Sanitized config.
		 * @param array $config Raw config.
		 */
		$extra = apply_filters( 'crizforms_sanitize_form_config', $clean, $config );
		return is_array( $extra ) ? self::add_new_keys( $clean, $extra ) : $clean;
	}

	/**
	 * Keys from $extra that $clean doesn't have (add-on data), with safe key names.
	 *
	 * @param array $clean Sanitized data.
	 * @param array $extra Filtered data.
	 * @return array
	 */
	private static function add_new_keys( array $clean, array $extra ) {
		foreach ( $extra as $key => $value ) {
			if ( is_string( $key ) && ! array_key_exists( $key, $clean ) && preg_match( '/^[a-z0-9_]{1,40}$/', $key ) ) {
				$clean[ $key ] = $value;
			}
		}
		return $clean;
	}

	/**
	 * Keep add-on settings that the current request couldn't see, so saving a form while an add-on
	 * is switched off never wipes them. Only data that was stored before
	 * (so sanitized when it was saved) is carried over: top-level keys and per-notification keys.
	 *
	 * @param array $clean  Config about to be saved.
	 * @param mixed $stored Config currently stored.
	 * @return array
	 */
	private static function keep_addon_data( array $clean, $stored ) {
		if ( ! is_array( $stored ) ) {
			return $clean;
		}
		foreach ( $stored as $key => $value ) {
			if ( is_string( $key ) && ! array_key_exists( $key, $clean ) && preg_match( '/^[a-z0-9_]{1,40}$/', $key ) ) {
				$clean[ $key ] = $value;
			}
		}
		// Fields of types nobody recognizes right now (an add-on's, e.g. Pro's step breaks) go back
		// where they were: right after the nearest field before them that is still in the form.
		$known  = self::field_types();
		$fields = isset( $clean['fields'] ) && is_array( $clean['fields'] ) ? $clean['fields'] : array();
		$anchor = '';
		foreach ( isset( $stored['fields'] ) && is_array( $stored['fields'] ) ? $stored['fields'] : array() as $f ) {
			if ( ! is_array( $f ) || ! isset( $f['type'], $f['id'] ) || ! is_string( $f['type'] ) ) {
				continue;
			}
			$ids = array_map(
				function ( $cf ) {
					return isset( $cf['id'] ) ? (string) $cf['id'] : '';
				},
				$fields
			);
			if ( ! in_array( $f['type'], $known, true ) && ! in_array( (string) $f['id'], $ids, true ) ) {
				$pos = '' === $anchor ? false : array_search( $anchor, $ids, true );
				array_splice( $fields, false === $pos ? 0 : $pos + 1, 0, array( $f ) );
				$anchor = (string) $f['id'];
			} elseif ( in_array( (string) $f['id'], $ids, true ) ) {
				$anchor = (string) $f['id'];
			}
		}
		// Add-on options on fields of core types (Pro's address "suggest") stay too, so saving while
		// the add-on is off doesn't quietly reset them.
		$old_fields = array();
		foreach ( isset( $stored['fields'] ) && is_array( $stored['fields'] ) ? $stored['fields'] : array() as $f ) {
			if ( is_array( $f ) && isset( $f['id'] ) && is_string( $f['id'] ) ) {
				$old_fields[ $f['id'] ] = $f;
			}
		}
		foreach ( $fields as $i => $f ) {
			if ( ! is_array( $f ) || ! isset( $f['id'], $old_fields[ (string) $f['id'] ] ) || ! in_array( $f['type'], $known, true ) ) {
				continue;
			}
			$before = $old_fields[ (string) $f['id'] ];
			if ( ! isset( $before['type'] ) || $before['type'] !== $f['type'] ) {
				continue;
			}
			foreach ( $before as $key => $value ) {
				if ( is_string( $key ) && ! array_key_exists( $key, $f ) && preg_match( '/^[a-z0-9_]{1,40}$/', $key ) ) {
					$fields[ $i ][ $key ] = $value;
				}
			}
		}
		$clean['fields'] = $fields;

		$old = array();
		foreach ( isset( $stored['notifications'] ) && is_array( $stored['notifications'] ) ? $stored['notifications'] : array() as $n ) {
			if ( is_array( $n ) && isset( $n['id'] ) && is_string( $n['id'] ) ) {
				$old[ $n['id'] ] = $n;
			}
		}
		foreach ( $clean['notifications'] as $i => $n ) {
			if ( isset( $old[ $n['id'] ] ) ) {
				foreach ( $old[ $n['id'] ] as $key => $value ) {
					if ( is_string( $key ) && ! array_key_exists( $key, $n ) && preg_match( '/^[a-z0-9_]{1,40}$/', $key ) ) {
						$clean['notifications'][ $i ][ $key ] = $value;
					}
				}
			}
		}
		return $clean;
	}

	/**
	 * Sanitize one field.
	 *
	 * @param array $raw   Raw field.
	 * @param int   $index Position.
	 * @return array|null
	 */
	private static function sanitize_field( array $raw, $index ) {
		$type = isset( $raw['type'] ) && in_array( $raw['type'], self::field_types(), true ) ? $raw['type'] : null;
		if ( ! $type ) {
			return null;
		}
		$label = isset( $raw['label'] ) ? sanitize_text_field( $raw['label'] ) : ucfirst( $type );
		$name  = isset( $raw['name'] ) && '' !== $raw['name'] ? sanitize_key( $raw['name'] ) : sanitize_key( str_replace( ' ', '_', $label ) );
		if ( '' === $name || in_array( $name, array( '_cz', 'cz' ), true ) ) {
			$name = $type . '_' . ( $index + 1 );
		}

		$field = array(
			'id'           => self::id( $raw, 'f_' ),
			'type'         => $type,
			'name'         => $name,
			'label'        => $label,
			'description'  => isset( $raw['description'] ) ? sanitize_text_field( $raw['description'] ) : '',
			'placeholder'  => isset( $raw['placeholder'] ) ? sanitize_text_field( $raw['placeholder'] ) : '',
			'default'      => isset( $raw['default'] ) ? sanitize_text_field( $raw['default'] ) : '',
			'required'     => ! empty( $raw['required'] ),
			'width'        => isset( $raw['width'] ) && in_array( $raw['width'], array( 'full', 'half', 'third' ), true ) ? $raw['width'] : 'full',
			'autocomplete' => isset( $raw['autocomplete'] ) ? sanitize_text_field( $raw['autocomplete'] ) : '',
			'encrypt'      => ! empty( $raw['encrypt'] ),
			'conditions'   => Conditions::sanitize( isset( $raw['conditions'] ) ? $raw['conditions'] : null, true ),
		);

		if ( in_array( $type, array( 'text', 'textarea', 'email', 'url', 'tel' ), true ) ) {
			$field['maxlength'] = isset( $raw['maxlength'] ) ? min( 100000, absint( $raw['maxlength'] ) ) : 0;
		}
		if ( 'number' === $type ) {
			$field['min']  = isset( $raw['min'] ) && is_numeric( $raw['min'] ) ? (string) $raw['min'] : '';
			$field['max']  = isset( $raw['max'] ) && is_numeric( $raw['max'] ) ? (string) $raw['max'] : '';
			$field['step'] = isset( $raw['step'] ) && is_numeric( $raw['step'] ) ? (string) $raw['step'] : '';
		}
		if ( in_array( $type, array( 'select', 'radio', 'checkbox' ), true ) ) {
			$options = array();
			foreach ( (array) ( isset( $raw['options'] ) ? $raw['options'] : array() ) as $opt ) {
				if ( is_string( $opt ) ) {
					$opt = array( 'label' => $opt, 'value' => $opt );
				}
				if ( ! is_array( $opt ) ) {
					continue;
				}
				$label_opt = isset( $opt['label'] ) ? sanitize_text_field( $opt['label'] ) : '';
				$value_opt = isset( $opt['value'] ) && '' !== $opt['value'] ? sanitize_text_field( $opt['value'] ) : $label_opt;
				if ( '' === $label_opt && '' === $value_opt ) {
					continue;
				}
				$options[] = array( 'label' => '' !== $label_opt ? $label_opt : $value_opt, 'value' => $value_opt );
			}
			$field['options'] = $options;
			$field['layout']  = isset( $raw['layout'] ) && 'inline' === $raw['layout'] ? 'inline' : 'stacked';
		}
		if ( 'consent' === $type ) {
			$field['consent_text'] = isset( $raw['consent_text'] ) ? wp_kses( (string) $raw['consent_text'], array( 'a' => array( 'href' => true, 'target' => true, 'rel' => true ), 'strong' => array(), 'em' => array() ) ) : 'I agree.';
		}
		if ( 'file' === $type ) {
			$field['accept']      = isset( $raw['accept'] ) ? self::accept_list( (string) $raw['accept'] ) : '.pdf,.jpg,.jpeg,.png,.doc,.docx';
			$field['max_size_mb'] = isset( $raw['max_size_mb'] ) ? max( 1, min( 512, absint( $raw['max_size_mb'] ) ) ) : 10;
			$field['multiple']    = ! empty( $raw['multiple'] );
			$field['max_files']   = isset( $raw['max_files'] ) ? max( 1, min( 20, absint( $raw['max_files'] ) ) ) : 5;
		}
		if ( 'html' === $type ) {
			$field['content'] = isset( $raw['content'] ) ? wp_kses_post( (string) $raw['content'] ) : '';
		}
		if ( 'address' === $type ) {
			// "Ask for a complete address": on unless turned off.
			$field['complete'] = ! array_key_exists( 'complete', $raw ) || ! empty( $raw['complete'] );
		}
		if ( in_array( $type, self::layout_types(), true ) ) {
			$field['required'] = false;
			$field['encrypt']  = false;
		}
		if ( 'file' === $type ) {
			// Uploaded files are stored as sent (in the private folder), not encrypted, so the
			// field can't claim to be.
			$field['encrypt'] = false;
		}
		/**
		 * Add-ons add their own options to a field: their own field types, or extras on a core type
		 * (Pro: address suggestions). Core keys can't be replaced.
		 *
		 * @param array $field Sanitized field.
		 * @param array $raw   Raw field.
		 */
		$extra = apply_filters( 'crizforms_sanitize_field', $field, $raw );
		if ( is_array( $extra ) ) {
			$field = self::add_new_keys( $field, $extra );
		}
		return $field;
	}

	/**
	 * Stable ID for list items.
	 *
	 * @param array  $raw    Raw.
	 * @param string $prefix Prefix.
	 * @return string
	 */
	private static function id( array $raw, $prefix ) {
		$id = isset( $raw['id'] ) ? preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $raw['id'] ) : '';
		return '' !== $id ? substr( $id, 0, 40 ) : $prefix . strtolower( wp_generate_password( 8, false ) );
	}

	/**
	 * Sanitized single-line text from an array key.
	 *
	 * @param array  $raw     Raw.
	 * @param string $key     Key.
	 * @param string $default Default.
	 * @return string
	 */
	private static function text( array $raw, $key, $default = '' ) {
		return isset( $raw[ $key ] ) ? sanitize_text_field( (string) $raw[ $key ] ) : $default;
	}

	/**
	 * Resolve the effective spam provider for a form.
	 *
	 * @param array $config Form config.
	 * @return string
	 */
	public static function provider( array $config ) {
		$p = isset( $config['settings']['provider'] ) ? $config['settings']['provider'] : 'global';
		return 'global' === $p ? Settings::get( 'spam.provider', 'none' ) : $p;
	}

	/**
	 * Resolve the effective front-end style for a form.
	 *
	 * @param array $config Form config.
	 * @return string
	 */
	public static function style( array $config ) {
		$s = isset( $config['settings']['style'] ) ? $config['settings']['style'] : 'global';
		return 'global' === $s ? Settings::get( 'appearance.form_style', 'inherit' ) : $s;
	}
}
