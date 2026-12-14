<?php
/**
 * Submission pipeline: validate → spam layers → store files → SAVE ENTRY → notify → confirm.
 *
 * @package CrizForms
 */

namespace CrizForms;

defined( 'ABSPATH' ) || exit;

final class Submission {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'admin_post_nopriv_crizforms_submit', array( __CLASS__, 'nojs' ) );
		add_action( 'admin_post_crizforms_submit', array( __CLASS__, 'nojs' ) );
	}

	/**
	 * Public REST routes.
	 */
	public static function routes() {
		register_rest_route(
			'criz-forms/v1',
			'/token',
			array(
				// POST from 0.5.1 (hosts can't cache it); GET stays for pages cached with an older script.
				'methods'             => 'GET, POST',
				'permission_callback' => '__return_true',
				'args'                => array( 'form' => array( 'required' => true, 'sanitize_callback' => 'absint' ) ),
				'callback'            => array( __CLASS__, 'rest_token' ),
			)
		);
		register_rest_route(
			'criz-forms/v1',
			'/submit',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => array( __CLASS__, 'rest_submit' ),
			)
		);
	}

	/**
	 * GET /token — fresh time-trap token + proof-of-work challenge. Never cached.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function rest_token( $request ) {
		$form = Forms::get( (int) $request['form'] );
		if ( ! $form || 'publish' !== $form['status'] ) {
			return new \WP_REST_Response( array( 'error' => 'not_found' ), 404 );
		}
		// The form's current availability, so a cached page catches up (opens, closes or fills up).
		$avail    = Forms::availability( $form );
		$response = new \WP_REST_Response(
			array(
				'token'   => Spam::issue_token( $form['id'] ),
				'pow'     => Settings::get( 'spam.pow', true ) ? Pow::challenge() : null,
				'state'   => $avail['state'],
				'message' => $avail['message'],
			)
		);
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
		return $response;
	}

	/**
	 * POST /submit.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function rest_submit( $request ) {
		$result = self::process( (array) $request->get_body_params(), $request->get_header( 'referer' ) );
		$status = $result['status'];
		unset( $result['status'], $result['spam'] );
		$response = new \WP_REST_Response( $result, $status );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * The pipeline. Input is unslashed POST data; files come from $_FILES.
	 *
	 * @param array  $post    POST data.
	 * @param string $referer Referer header.
	 * @param array  $opts    content_only + verification: for submissions made from PHP rather than
	 *                        a Criz form in the browser, so only the checks that don't need one apply.
	 *                        Passed to Spam::check().
	 * @return array
	 */
	public static function process( array $post, $referer = '', array $opts = array() ) {
		$form_id = isset( $post['_cz_form'] ) ? absint( $post['_cz_form'] ) : 0;
		$form    = Forms::get( $form_id );
		if ( ! $form || 'publish' !== $form['status'] ) {
			return array(
				'status'  => 404,
				'ok'      => false,
				'message' => __( 'This form is no longer available.', 'criz-forms' ),
			);
		}
		$avail = Forms::availability( $form );
		if ( 'open' !== $avail['state'] ) {
			return array(
				'status'  => 403,
				'ok'      => false,
				'closed'  => true,
				'message' => $avail['message'],
			);
		}
		$config = $form['config'];
		$raw    = isset( $post['cz'] ) && is_array( $post['cz'] ) ? $post['cz'] : array();

		// 1. Validate (twice: the first pass tells us which file fields are visible).
		$first   = Validator::validate( $config, $raw, array() );
		$uploads = Uploads::collect( $config, $first['visible'] );
		$check   = Validator::validate( $config, $raw, $uploads['files'] );
		$errors  = array_merge( $check['errors'], $uploads['errors'] );
		$values  = $check['values'];
		$emails  = Spam::emails( $config, $values );

		if ( ! empty( $config['settings']['one_per_email'] ) && $emails && Entries::email_exists( $form_id, $emails[0] ) ) {
			foreach ( $config['fields'] as $field ) {
				if ( 'email' === $field['type'] ) {
					$errors[ $field['name'] ] = __( 'We already have a submission from this email address.', 'criz-forms' );
					break;
				}
			}
		}

		if ( $errors ) {
			return array(
				'status'  => 422,
				'ok'      => false,
				'errors'  => $errors,
				'message' => __( 'Please fix the highlighted fields.', 'criz-forms' ),
			);
		}

		// 2. Spam layers.
		$ip   = Privacy::client_ip();
		$ua   = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		$spam = Spam::check(
			$form,
			$values,
			array(
				'token'          => isset( $post['_cz_token'] ) ? (string) $post['_cz_token'] : '',
				'pow'            => isset( $post['_cz_pow'] ) ? (string) $post['_cz_pow'] : '',
				'provider_token' => isset( $post['_cz_provider_token'] ) ? (string) $post['_cz_provider_token'] : '',
				'provider_state' => isset( $post['_cz_provider_state'] ) ? (string) $post['_cz_provider_state'] : '',
				'honeypot'       => isset( $post[ Spam::HONEYPOT ] ) ? (string) $post[ Spam::HONEYPOT ] : '',
				'ip'             => $ip,
				'user_agent'     => $ua,
				'referer'        => (string) $referer,
			) + array_intersect_key( $opts, array_flip( array( 'content_only', 'verification' ) ) )
		);

		// 3. Files (never stored for spam, to keep junk and malware off the server).
		$files = $spam['spam'] ? array() : Uploads::store( $uploads['files'] );

		// 4. Attribution.
		$attr = Attribution::from_request( Settings::get( 'attribution.enabled', true ) && isset( $post['_cz_attr'] ) ? (string) $post['_cz_attr'] : '' );

		// 5. Save first. Always.
		$stored = Entries::protect( $config, $values );
		$row    = array_merge(
			Attribution::columns( $attr ),
			array(
				'form_id'      => $form_id,
				'status'       => $spam['spam'] ? 'spam' : 'new',
				'starred'      => 0,
				'email'        => Entries::email_column( $config, $values ),
				'fields'       => wp_json_encode( $stored ),
				'files'        => wp_json_encode( $files ),
				'spam_score'   => $spam['score'],
				'spam_reasons' => wp_json_encode( $spam['reasons'] ),
				'verification' => $spam['verification'],
				'consent'      => wp_json_encode( Privacy::consent_records( $config, $values ) ),
				'ip'           => Privacy::ip_for_storage( $ip ),
				'user_agent'   => mb_substr( $ua, 0, 255 ),
				'user_id'      => get_current_user_id(),
			)
		);
		$confirmation        = self::pick_confirmation( $config, $values );
		$row['confirmation'] = $confirmation['id'];
		$entry_id            = Entries::insert( $row );

		if ( ! $entry_id ) {
			// The database refused the write. Don't lose the lead: email it raw.
			self::emergency_email( $form, $values, $row );
		}

		// 6. Notify (real entries only).
		if ( $entry_id && ! $spam['spam'] ) {
			Mailer::send_for_entry( $entry_id, $form, $values );
		}

		/**
		 * Fires after an entry is saved and its notifications are sent (spam included; check $spam['spam']).
		 * Add-ons send it on from here (Pro queues CRM integrations, which go out after the response).
		 *
		 * @param int   $entry_id Entry ID (0 if the DB write failed).
		 * @param array $form     Form.
		 * @param array $values   Values.
		 * @param array $spam     Spam result.
		 */
		do_action( 'crizforms_entry_saved', $entry_id, $form, $values, $spam );

		// 7. Confirm.
		$entry = $entry_id ? Entries::get_raw( $entry_id ) : array_merge( $row, array( 'id' => 0, 'created_at' => current_time( 'mysql', true ) ) );
		$out   = array(
			'status'       => 200,
			'ok'           => true,
			'entry_id'     => $spam['spam'] ? 0 : $entry_id,
			'confirmation' => self::resolve_confirmation( $confirmation, $form, $entry, $values ),
			// Spam never counts as a conversion. (The response otherwise looks the same, so bots learn nothing.)
			'track'        => $spam['spam'] ? null : Tracking::payload( $form, $entry_id, $values, $attr ),
			// For callers in PHP only; rest_submit() drops it.
			'spam'         => (bool) $spam['spam'],
		);
		// A form switched from Contact Form 7 with its browser events on: say what Contact Form 7 would
		// have (it tells the browser about spam), so form.js fires wpcf7spam, not wpcf7mailsent, and
		// tracking built on wpcf7mailsent counts real leads only. Every other form keeps the same
		// answer for spam and real entries.
		if ( ! empty( $post['_cz_cf7'] ) && Switcher::fires_cf7_events( $form_id ) ) {
			$out['cf7'] = $spam['spam'] ? 'spam' : 'mail_sent';
		}
		return $out;
	}

	/**
	 * First conditional confirmation that matches, else the first unconditional one.
	 *
	 * @param array $config Config.
	 * @param array $values Values.
	 * @return array
	 */
	public static function pick_confirmation( array $config, array $values ) {
		$fallback = null;
		foreach ( $config['confirmations'] as $c ) {
			if ( ! empty( $c['conditions'] ) ) {
				if ( Conditions::matches( $c['conditions'], $values ) ) {
					return $c;
				}
			} elseif ( null === $fallback ) {
				$fallback = $c;
			}
		}
		return $fallback ? $fallback : $config['confirmations'][0];
	}

	/**
	 * Turn a confirmation into what the browser needs.
	 *
	 * @param array $c      Confirmation.
	 * @param array $form   Form.
	 * @param array $entry  Raw entry.
	 * @param array $values Values.
	 * @return array{id:string,type:string,message:string,url:string,delay:int}
	 */
	public static function resolve_confirmation( array $c, array $form, array $entry, array $values ) {
		$ctx = Mailer::context( $form, $entry, $values, false );
		$out = array(
			'id'      => $c['id'],
			'type'    => $c['type'],
			'message' => '',
			'url'     => '',
			'delay'   => (int) $c['delay'],
		);
		if ( 'message' === $c['type'] ) {
			$out['message'] = wp_kses_post( wpautop( Mailer::merge( $c['message'], $ctx, 'html' ) ) );
			return $out;
		}
		$url = 'page' === $c['type'] ? (string) get_permalink( $c['page_id'] ) : Mailer::merge( $c['url'], $ctx, 'url' );
		if ( ! empty( $c['pass_query'] ) && '' !== $c['query'] ) {
			$query = ltrim( Mailer::merge( $c['query'], $ctx, 'url' ), '?&' );
			$url  .= ( false === strpos( $url, '?' ) ? '?' : '&' ) . $query;
		}
		$out['url'] = esc_url_raw( $url );
		// A merge tag must never change where the visitor is sent: the host has to match the configured URL's.
		if ( $out['url'] && 'url' === $c['type'] ) {
			$template = preg_replace( '/\{[^}]*\}/', 'x', (string) $c['url'] );
			$relative = function ( $u ) {
				return 0 === strpos( $u, '/' ) && 0 !== strpos( $u, '//' );
			};
			if ( $relative( $template ) ) {
				$safe = $relative( $out['url'] ); // Same-site path like /thank-you.
			} else {
				$expected = wp_parse_url( $template, PHP_URL_HOST );
				$safe     = $expected && strtolower( (string) $expected ) === strtolower( (string) wp_parse_url( $out['url'], PHP_URL_HOST ) );
			}
			if ( ! $safe ) {
				$out['url'] = '';
			}
		}
		if ( ! $out['url'] ) {
			$out['type']    = 'message';
			$out['message'] = '<p>' . esc_html__( 'Thanks! Your submission was received.', 'criz-forms' ) . '</p>';
		}
		return $out;
	}

	/**
	 * No-JavaScript fallback via admin-post.php.
	 */
	public static function nojs() {
		$post   = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$result = self::process( $post, wp_get_referer() );
		$return = isset( $post['_cz_return'] ) ? wp_validate_redirect( esc_url_raw( (string) $post['_cz_return'] ), home_url( '/' ) ) : home_url( '/' );
		$form   = isset( $post['_cz_form'] ) ? absint( $post['_cz_form'] ) : 0;
		$key    = strtolower( wp_generate_password( 16, false ) );

		if ( 200 === $result['status'] ) {
			$c = $result['confirmation'];
			if ( 'message' !== $c['type'] && $c['url'] ) {
				wp_redirect( $c['url'] ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- admin-configured destination.
				exit;
			}
			set_transient( 'crizforms_nojs_' . $key, array( 'type' => 'done', 'html' => $c['message'] ), 10 * MINUTE_IN_SECONDS );
		} elseif ( 422 === $result['status'] ) {
			set_transient( 'crizforms_nojs_' . $key, array( 'type' => 'errors', 'errors' => array_values( $result['errors'] ) ), 10 * MINUTE_IN_SECONDS );
		} else {
			wp_die( esc_html( $result['message'] ), '', array( 'response' => (int) $result['status'] ) );
		}
		wp_safe_redirect( add_query_arg( array( 'cz_form' => $form, 'cz_key' => $key ), $return ) . '#crizforms-' . $form );
		exit;
	}

	/**
	 * Last resort when the database write fails.
	 *
	 * @param array $form   Form.
	 * @param array $values Values.
	 * @param array $row    Row we tried to save.
	 */
	private static function emergency_email( array $form, array $values, array $row ) {
		$lines = array();
		foreach ( $values as $k => $v ) {
			$lines[] = $k . ': ' . ( is_array( $v ) ? implode( ', ', $v ) : $v );
		}
		$lines[] = '';
		$lines[] = 'Source / medium: ' . $row['last_source'] . ' / ' . $row['last_medium'];
		$lines[] = 'Landing page: ' . $row['landing_page'];
		wp_mail(
			get_option( 'admin_email' ),
			/* translators: 1: plugin name, 2: form title */
			sprintf( __( '[%1$s] Could not save a submission to "%2$s" — here it is', 'criz-forms' ), Brand::name(), $form['title'] ),
			/* translators: %s: plugin name */
			sprintf( __( "Your database refused to store this entry, so %s emailed it instead of losing it.\n\n", 'criz-forms' ), Brand::name() ) . implode( "\n", $lines )
		);
	}
}
