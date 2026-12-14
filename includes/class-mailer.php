<?php
/**
 * Notifications: merge tags, HTML template, delivery log, retries, optional SMTP.
 *
 * The entry is always saved before any email is attempted, so a failed email
 * never means a lost lead. Every attempt is logged and failures are retried.
 *
 * @package CrizForms
 */

namespace CrizForms;

defined( 'ABSPATH' ) || exit;

final class Mailer {

	const MAX_ATTEMPTS = 3;

	/**
	 * Last wp_mail error during our send.
	 *
	 * @var string
	 */
	private static $last_error = '';

	/**
	 * True while Criz Forms is sending, so SMTP settings only apply to our mail.
	 *
	 * @var bool
	 */
	private static $sending = false;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'wp_mail_failed', array( __CLASS__, 'capture_error' ) );
		add_action( 'phpmailer_init', array( __CLASS__, 'configure_smtp' ) );
		add_action( 'crizforms_retry_mail', array( __CLASS__, 'retry_due' ) );
		add_action( 'admin_notices', array( __CLASS__, 'failure_notice' ) );
		add_action( 'admin_post_crizforms_dismiss_mail_notice', array( __CLASS__, 'dismiss_notice' ) );
	}

	/**
	 * "Dismiss" on the failed-delivery notice: hide it until the next failure.
	 */
	public static function dismiss_notice() {
		if ( ! Rest_Admin::can_edit() || ! check_admin_referer( 'crizforms_dismiss_mail_notice' ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'criz-forms' ), '', array( 'response' => 403 ) );
		}
		delete_transient( 'crizforms_mail_failed' );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=crizforms' ) );
		exit;
	}

	/**
	 * Default From address: setting, else wordpress@site-domain.
	 *
	 * @return string
	 */
	public static function default_from_email() {
		$from = (string) Settings::get( 'mail.from_email', '' );
		if ( is_email( $from ) ) {
			return $from;
		}
		$host = preg_replace( '/^www\./', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		return 'wordpress@' . $host;
	}

	/**
	 * Default From name.
	 *
	 * @return string
	 */
	public static function default_from_name() {
		$name = (string) Settings::get( 'mail.from_name', '' );
		return '' !== $name ? $name : wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	}

	/**
	 * Send every matching notification for an entry.
	 *
	 * @param int        $entry_id Entry ID.
	 * @param array      $form     Form.
	 * @param array      $values   Values (decrypted).
	 * @param array|null $only     Limit to these notification IDs.
	 * @return array Log IDs.
	 */
	public static function send_for_entry( $entry_id, array $form, array $values, $only = null ) {
		$entry = Entries::get_raw( $entry_id );
		if ( ! $entry ) {
			return array();
		}
		$logs = array();
		foreach ( $form['config']['notifications'] as $n ) {
			if ( empty( $n['enabled'] ) || ( is_array( $only ) && ! in_array( $n['id'], $only, true ) ) ) {
				continue;
			}
			if ( ! Conditions::matches( $n['conditions'], $values ) ) {
				continue;
			}
			$msg     = self::build( $n, $form, $entry, $values );
			$secrets = self::secrets( $form, $values );
			$log_id  = self::log_insert( $entry, $n, $msg, $secrets, $secrets ? self::logged_subject( $n, $form, $entry, $values, $msg ) : null );
			if ( $msg['to'] ) {
				self::attempt( $log_id );
			} else {
				self::log_update( $log_id, 'failed', __( 'No valid recipient address after merge tags.', 'criz-forms' ), self::MAX_ATTEMPTS );
			}
			$logs[] = $log_id;
		}
		return $logs;
	}

	/**
	 * Build a message.
	 *
	 * @param array $n      Notification config.
	 * @param array $form   Form.
	 * @param array $entry  Raw entry.
	 * @param array $values Values.
	 * @return array{to:string[],subject:string,body:string,headers:string[],attachments:array}
	 */
	public static function build( array $n, array $form, array $entry, array $values ) {
		if ( ! empty( $n['private'] ) ) {
			return self::build_private( $n, $form, $entry, $values );
		}
		$ctx = self::context( $form, $entry, $values, ! empty( $n['include_attribution'] ) );

		$to      = self::recipients( $n['to'], $form, $ctx );
		$cc      = self::recipients( isset( $n['cc'] ) ? $n['cc'] : '', $form, $ctx );
		$bcc     = self::recipients( isset( $n['bcc'] ) ? $n['bcc'] : '', $form, $ctx );
		$reply   = self::recipients( isset( $n['reply_to'] ) ? $n['reply_to'] : '', $form, $ctx );
		$fname   = self::merge( isset( $n['from_name'] ) && $n['from_name'] ? $n['from_name'] : self::default_from_name(), $ctx, 'text' );
		$femail  = self::merge( isset( $n['from_email'] ) && $n['from_email'] ? $n['from_email'] : self::default_from_email(), $ctx, 'text' );
		$femail  = is_email( $femail ) ? $femail : self::default_from_email();
		$subject = self::merge( $n['subject'], $ctx, 'text' );

		$inner = self::merge( $n['body'], $ctx, 'html' );
		if ( ! preg_match( '/<(p|table|div|ul|ol|h[1-6]|br)\b/i', $inner ) ) {
			$inner = wpautop( $inner );
		}
		if ( ! empty( $n['include_attribution'] ) && false === strpos( (string) $n['body'], '{attribution}' ) ) {
			$inner .= $ctx['attribution'];
		}
		$body = self::template( $subject, $inner, $ctx['entry_url'], self::to_visitor( $n, $form ) );

		$headers = array(
			'Content-Type: text/html; charset=UTF-8',
			sprintf( 'From: %s <%s>', str_replace( array( '<', '>', '"', "\r", "\n" ), '', $fname ), $femail ),
		);
		foreach ( $reply as $r ) {
			$headers[] = 'Reply-To: ' . $r;
		}
		foreach ( $cc as $r ) {
			$headers[] = 'Cc: ' . $r;
		}
		foreach ( $bcc as $r ) {
			$headers[] = 'Bcc: ' . $r;
		}

		$attachments = array();
		if ( ! empty( $n['attach_files'] ) ) {
			foreach ( (array) json_decode( (string) $entry['files'], true ) as $list ) {
				foreach ( (array) $list as $file ) {
					$attachments[] = array(
						'path' => $file['path'],
						'name' => isset( $file['original'] ) ? $file['original'] : '',
					);
				}
			}
		}

		$msg = compact( 'to', 'subject', 'body', 'headers', 'attachments' );

		/**
		 * The message about to be logged and sent. Add-ons can add instructions they handle at send
		 * time through `crizforms_mail_temp_attachments` (Pro adds a PDF of the entry).
		 *
		 * @param array $msg    { to, subject, body, headers, attachments }.
		 * @param array $n      Notification config.
		 * @param array $form   Form.
		 * @param array $entry  Raw entry.
		 * @param array $values Values.
		 */
		$filtered = apply_filters( 'crizforms_mail_message', $msg, $n, $form, $entry, $values );
		return is_array( $filtered ) ? array_merge( $msg, $filtered ) : $msg;
	}

	/**
	 * A private notification: says a lead arrived and links to it, with none of the answers.
	 *
	 * For firms that can't have client details in email (law, health, finance). The subject keeps
	 * only tags that aren't answers ({field:…}, {all_fields} and {attribution} are removed), there is
	 * no Reply-To (it would be the visitor's address), no attachments, and add-ons can't add any
	 * (the `crizforms_mail_message` filter isn't applied). Recipients still use merge tags.
	 *
	 * @param array $n      Notification config.
	 * @param array $form   Form.
	 * @param array $entry  Raw entry.
	 * @param array $values Values.
	 * @return array{to:string[],subject:string,body:string,headers:string[],attachments:array}
	 */
	public static function build_private( array $n, array $form, array $entry, array $values ) {
		$ctx     = self::context( $form, $entry, $values, false );
		$to      = self::recipients( $n['to'], $form, $ctx );
		$cc      = self::recipients( isset( $n['cc'] ) ? $n['cc'] : '', $form, $ctx );
		$bcc     = self::recipients( isset( $n['bcc'] ) ? $n['bcc'] : '', $form, $ctx );
		$fname   = self::merge( isset( $n['from_name'] ) && $n['from_name'] ? preg_replace( '/\{field:[^}]*\}/', '', $n['from_name'] ) : self::default_from_name(), $ctx, 'text' );
		$femail  = isset( $n['from_email'] ) && is_email( $n['from_email'] ) ? $n['from_email'] : self::default_from_email();
		$subject = self::merge( preg_replace( '/\{(field:[^}]*|all_fields|attribution)\}/', '', (string) $n['subject'] ), $ctx, 'text' );
		$subject = (string) preg_replace( '/^[\s:\-–—]+|[\s:\-–—]+$/u', '', (string) preg_replace( '/\s{2,}/u', ' ', $subject ) );
		// "New enquiry from {field:name}" loses the name: drop the word left hanging ("New enquiry").
		$subject = (string) preg_replace( '/[\s:\-–—,|]+(?:from|by|for|of|re|with|regarding|about)$/iu', '', $subject );
		$subject = (string) preg_replace( '/[\s:\-–—,|]+$/u', '', $subject );
		if ( '' === $subject ) {
			/* translators: %s: form name */
			$subject = sprintf( __( 'New lead from %s', 'criz-forms' ), $form['title'] );
		}
		$p     = '<p style="font-size:14px;color:#1d2327;margin:0 0 12px">';
		$inner = $p . sprintf(
			/* translators: 1: form name, 2: date and time */
			esc_html__( 'New lead from %1$s, %2$s.', 'criz-forms' ),
			'<strong>' . esc_html( $form['title'] ) . '</strong>',
			esc_html( wp_date( get_option( 'date_format', 'F j, Y' ) . ' ' . get_option( 'time_format', 'g:i a' ), strtotime( $entry['created_at'] . ' UTC' ) ) )
		) . '</p>';
		$inner .= $p . esc_html__( 'For privacy, the answers aren\'t in this email. Sign in to WordPress to read them.', 'criz-forms' ) . '</p>';
		$headers = array(
			'Content-Type: text/html; charset=UTF-8',
			sprintf( 'From: %s <%s>', str_replace( array( '<', '>', '"', "\r", "\n" ), '', $fname ), $femail ),
		);
		foreach ( $cc as $r ) {
			$headers[] = 'Cc: ' . $r;
		}
		foreach ( $bcc as $r ) {
			$headers[] = 'Bcc: ' . $r;
		}
		return array(
			'to'          => $to,
			'subject'     => $subject,
			'body'        => self::template( __( 'New lead', 'criz-forms' ), $inner, $ctx['entry_url'], self::to_visitor( $n, $form ) ),
			'headers'     => $headers,
			'attachments' => array(),
		);
	}

	/**
	 * Merge-tag values for an entry.
	 *
	 * @param array $form             Form.
	 * @param array $entry            Raw entry.
	 * @param array $values           Values.
	 * @param bool  $with_attribution Build the attribution block.
	 * @return array
	 */
	public static function context( array $form, array $entry, array $values, $with_attribution = true ) {
		$display = array();
		$raw     = array();
		foreach ( $form['config']['fields'] as $field ) {
			if ( array_key_exists( $field['name'], $values ) ) {
				$value                     = $values[ $field['name'] ];
				$display[ $field['name'] ] = Entries::display_value( $field, $value );
				$raw[ $field['name'] ]     = is_array( $value ) ? implode( ',', array_map( 'strval', $value ) ) : (string) $value;
				if ( 'address' === $field['type'] ) {
					// {field:address.street}, .unit, .city, .state, .zip.
					foreach ( Address::parts( $display[ $field['name'] ], $field ) as $part => $text ) {
						$display[ $field['name'] . '.' . $part ] = $text;
						$raw[ $field['name'] . '.' . $part ]     = $text;
					}
				}
			}
		}
		$entry_url = admin_url( 'admin.php?page=crizforms&entry=' . (int) $entry['id'] );
		return array(
			'fields'          => $display,
			'raw'             => $raw,
			'form_title'      => $form['title'],
			'form_id'         => (string) $form['id'],
			'entry_id'        => (string) $entry['id'],
			'entry_url'       => $entry_url,
			'site_name'       => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'site_url'        => home_url( '/' ),
			'admin_email'     => (string) get_option( 'admin_email' ),
			'date'            => wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $entry['created_at'] . ' UTC' ) ),
			'source'          => (string) $entry['last_source'],
			'medium'          => (string) $entry['last_medium'],
			'campaign'        => (string) $entry['last_campaign'],
			'channel'         => (string) $entry['channel'],
			'first_source'    => (string) $entry['first_source'],
			'first_medium'    => (string) $entry['first_medium'],
			'landing_page'    => (string) $entry['landing_page'],
			'referrer'        => (string) $entry['referrer'],
			'conversion_page' => (string) $entry['conversion_page'],
			'all_fields'      => self::all_fields_html( $form, $display ),
			'attribution'     => $with_attribution ? self::attribution_html( $entry ) : '',
		);
	}

	/**
	 * Replace merge tags.
	 *
	 * @param string $text Text.
	 * @param array  $ctx  Context.
	 * @param string $mode text | plain (keeps line breaks, for CRMs) | html | url.
	 * @return string
	 */
	public static function merge( $text, array $ctx, $mode = 'text' ) {
		return preg_replace_callback(
			'/\{([a-z_]+)(?::([a-z0-9_\-]+(?:\.[a-z]+)?))?\}/i',
			function ( $m ) use ( $ctx, $mode ) {
				$tag = strtolower( $m[1] );
				if ( 'field' === $tag ) {
					// URLs get the stored value (topic=quote), everything else gets the label.
					$pool  = 'url' === $mode && isset( $ctx['raw'] ) ? $ctx['raw'] : $ctx['fields'];
					$value = isset( $m[2], $pool[ $m[2] ] ) ? $pool[ $m[2] ] : '';
				} elseif ( in_array( $tag, array( 'all_fields', 'attribution' ), true ) ) {
					return 'html' === $mode ? $ctx[ $tag ] : '';
				} elseif ( isset( $ctx[ $tag ] ) && is_string( $ctx[ $tag ] ) ) {
					$value = $ctx[ $tag ];
				} else {
					return $m[0];
				}
				if ( 'html' === $mode ) {
					return nl2br( esc_html( $value ) );
				}
				if ( 'url' === $mode ) {
					return rawurlencode( $value );
				}
				if ( 'plain' === $mode ) {
					return preg_replace( '/[\x00-\x09\x0B-\x1F\x7F]+/', ' ', (string) $value );
				}
				// Plain text (subjects, headers): no line breaks or control characters.
				return trim( preg_replace( '/[\x00-\x1F\x7F]+/', ' ', (string) $value ) );
			},
			(string) $text
		);
	}

	/**
	 * Fields as a compact HTML table.
	 *
	 * @param array $form    Form.
	 * @param array $display Display values.
	 * @return string
	 */
	public static function all_fields_html( array $form, array $display ) {
		$rows = '';
		foreach ( $form['config']['fields'] as $field ) {
			if ( ! isset( $display[ $field['name'] ] ) || '' === $display[ $field['name'] ] || 'hidden' === $field['type'] ) {
				continue;
			}
			$text  = 'address' === $field['type'] ? implode( "\n", Address::lines( $display[ $field['name'] ] ) ) : $display[ $field['name'] ];
			$rows .= sprintf(
				'<tr><td style="padding:6px 12px 6px 0;color:#646970;vertical-align:top;white-space:nowrap;font-size:13px">%s</td><td style="padding:6px 0;color:#1d2327;font-size:14px">%s</td></tr>',
				esc_html( $field['label'] ),
				nl2br( esc_html( $text ) )
			);
		}
		return $rows ? '<table role="presentation" cellpadding="0" cellspacing="0" style="border-collapse:collapse;width:100%">' . $rows . '</table>' : '';
	}

	/**
	 * Attribution block.
	 *
	 * @param array $entry Raw entry.
	 * @return string
	 */
	public static function attribution_html( array $entry ) {
		$pairs = array(
			__( 'Channel', 'criz-forms' )         => $entry['channel'],
			__( 'Source / medium', 'criz-forms' ) => trim( $entry['last_source'] . ' / ' . $entry['last_medium'], ' /' ),
			__( 'Campaign', 'criz-forms' )        => $entry['last_campaign'],
			__( 'First touch', 'criz-forms' )     => trim( $entry['first_source'] . ' / ' . $entry['first_medium'], ' /' ),
			__( 'Landing page', 'criz-forms' )    => $entry['landing_page'],
			__( 'Submitted from', 'criz-forms' )  => $entry['conversion_page'],
		);
		/**
		 * Rows in the "Where this lead came from" block of notification emails. Add-ons add their own
		 * (Pro adds the visitor journey).
		 *
		 * @param array $pairs Label => plain-text value.
		 * @param array $entry Raw entry row.
		 */
		$pairs = (array) apply_filters( 'crizforms_email_attribution', $pairs, $entry );
		$rows  = '';
		foreach ( $pairs as $label => $value ) {
			if ( '' === (string) $value ) {
				continue;
			}
			$rows .= sprintf(
				'<tr><td style="padding:3px 12px 3px 0;color:#646970;white-space:nowrap;font-size:12px">%s</td><td style="padding:3px 0;color:#3c434a;font-size:12px;word-break:break-all">%s</td></tr>',
				esc_html( $label ),
				nl2br( esc_html( $value ) )
			);
		}
		return $rows ? '<div style="margin-top:20px;padding-top:12px;border-top:1px solid #e0e0e0"><div style="font-size:11px;letter-spacing:.04em;text-transform:uppercase;color:#8c8f94;margin-bottom:6px">' . esc_html__( 'Where this lead came from', 'criz-forms' ) . '</div><table role="presentation" cellpadding="0" cellspacing="0" style="border-collapse:collapse">' . $rows . '</table></div>' : '';
	}

	/**
	 * Whether a notification goes to a visitor: its To, Cc or Bcc takes an address from the answer to
	 * an email field (an autoresponder, a copy to the sender). Such mail has no admin link and no
	 * "Sent by" line.
	 *
	 * @param array $n    Notification config.
	 * @param array $form Form.
	 * @return bool
	 */
	public static function to_visitor( array $n, array $form ) {
		$emails = array();
		foreach ( isset( $form['config']['fields'] ) ? (array) $form['config']['fields'] : array() as $f ) {
			if ( isset( $f['type'], $f['name'] ) && 'email' === $f['type'] ) {
				$emails[] = (string) $f['name'];
			}
		}
		foreach ( array( 'to', 'cc', 'bcc' ) as $k ) {
			if ( isset( $n[ $k ] ) && preg_match_all( '/\{field:([a-z0-9_\-]+)\}/i', (string) $n[ $k ], $m ) && array_intersect( $m[1], $emails ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Wrap content in a clean, compact email layout.
	 *
	 * @param string $title     Title.
	 * @param string $inner     Inner HTML.
	 * @param string $entry_url Admin link.
	 * @param bool   $visitor   Mail to a visitor: no "Open in" admin button and no footer line.
	 * @return string
	 */
	public static function template( $title, $inner, $entry_url, $visitor = false ) {
		$entry_url = $visitor ? '' : $entry_url;
		$button    = $entry_url ? sprintf(
			'<p style="margin:20px 0 0"><a href="%s" style="display:inline-block;padding:8px 14px;background:#1d2327;color:#ffffff;text-decoration:none;border-radius:4px;font-size:13px">%s</a></p>',
			esc_url( $entry_url ),
			/* translators: %s: plugin name */
			esc_html( sprintf( __( 'Open in %s', 'criz-forms' ), Brand::name() ) )
		) : '';
		$footer = $visitor ? '' : Brand::get()['footer'];
		return '<!doctype html><html><body style="margin:0;padding:24px;background:#f6f7f7;font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,Helvetica,Arial,sans-serif">'
			. '<div style="max-width:600px;margin:0 auto;background:#ffffff;border:1px solid #e0e0e0;border-radius:6px;padding:24px">'
			. '<div style="font-size:16px;font-weight:600;color:#1d2327;margin:0 0 16px">' . esc_html( $title ) . '</div>'
			. $inner . $button
			. '</div>' . ( '' !== $footer ? '<div style="max-width:600px;margin:10px auto 0;font-size:11px;color:#8c8f94;text-align:center">' . esc_html( $footer ) . '</div>' : '' ) . '</body></html>';
	}

	/**
	 * Send (or resend) one logged message.
	 *
	 * @param int $log_id Log ID.
	 * @return bool
	 */
	public static function attempt( $log_id ) {
		global $wpdb;
		$table = Installer::tables()['mail'];
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d", $table, (int) $log_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $row ) {
			return false;
		}
		$p = json_decode( Crypto::decrypt( (string) $row['payload'] ), true );
		if ( ! is_array( $p ) || empty( $p['to'] ) ) {
			self::log_update( $log_id, 'failed', __( 'Message data missing.', 'criz-forms' ), (int) $row['attempts'] + 1 );
			return false;
		}
		$attachments = array();
		$temp_files  = array();
		foreach ( (array) $p['attachments'] as $att ) {
			$rel  = is_array( $att ) ? ( isset( $att['path'] ) ? $att['path'] : '' ) : $att;
			$path = Uploads::path( $rel );
			if ( ! $path ) {
				continue;
			}
			// Attach under the visitor's original file name (stored files have random names).
			$named = is_array( $att ) && ! empty( $att['name'] ) ? Uploads::temp_copy( $path, $att['name'] ) : null;
			if ( $named ) {
				$temp_files[] = $named;
			}
			$attachments[] = $named ? $named : $path;
		}

		/**
		 * Files made just for this send by an add-on. They're attached, then deleted. Each must be a
		 * file in a folder made by Uploads::temp_dir().
		 *
		 * @param string[] $files   Paths.
		 * @param array    $payload Logged message.
		 */
		$tmp_root = wp_normalize_path( Uploads::dir() . '/tmp/' );
		foreach ( (array) apply_filters( 'crizforms_mail_temp_attachments', array(), $p ) as $temp ) {
			// Only files in Criz Forms' private temp folder, so nothing else on disk can be attached.
			if ( is_string( $temp ) && is_file( $temp ) && 0 === strpos( wp_normalize_path( $temp ), $tmp_root ) ) {
				$attachments[] = $temp;
				$temp_files[]  = $temp;
			}
		}

		self::$last_error = '';
		self::$sending    = true;
		$ok               = wp_mail( $p['to'], $p['subject'], $p['body'], $p['headers'], $attachments );
		self::$sending    = false;
		foreach ( $temp_files as $temp ) {
			Pdf::cleanup( $temp );
		}

		$attempts = (int) $row['attempts'] + 1;
		if ( $ok ) {
			self::log_update( $log_id, 'sent', '', $attempts );
			return true;
		}
		$error = self::$last_error ? self::$last_error : __( 'wp_mail() returned false. The server could not hand the message to a mail server.', 'criz-forms' );
		if ( Crypto::is_encrypted( (string) $row['payload'] ) ) {
			// Mail servers name the address they refused; an encrypted email answer stays out of the log.
			$error = (string) preg_replace( '/[^\s<>()\[\],;:"\']+@[^\s<>()\[\],;:"\']+/', '[address]', $error );
		}
		self::log_update( $log_id, 'failed', $error, $attempts );
		if ( $attempts >= self::MAX_ATTEMPTS ) {
			self::alert( $row, $error );
		}
		return false;
	}

	/**
	 * Cron: retry failed messages with backoff (15 min, then 60 min).
	 */
	public static function retry_due() {
		global $wpdb;
		$table = Installer::tables()['mail'];
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, attempts, last_attempt_at FROM %i WHERE status = 'failed' AND attempts < %d ORDER BY id ASC LIMIT 25", $table, self::MAX_ATTEMPTS ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( (array) $rows as $row ) {
			$wait = ( (int) $row['attempts'] <= 1 ? 15 : 60 ) * MINUTE_IN_SECONDS;
			if ( strtotime( $row['last_attempt_at'] . ' UTC' ) + $wait <= time() ) {
				self::attempt( (int) $row['id'] );
			}
		}
	}

	/**
	 * Tell a human when a notification is permanently failing.
	 *
	 * @param array  $row   Log row.
	 * @param string $error Error.
	 */
	private static function alert( array $row, $error ) {
		set_transient(
			'crizforms_mail_failed',
			array(
				'entry' => (int) $row['entry_id'],
				'error' => $error,
				'time'  => time(),
			),
			DAY_IN_SECONDS
		);
		if ( get_transient( 'crizforms_alert_sent' ) ) {
			return;
		}
		set_transient( 'crizforms_alert_sent', 1, 6 * HOUR_IN_SECONDS );
		$to = Settings::get( 'mail.alert_email', '' );
		$to = is_email( $to ) ? $to : get_option( 'admin_email' );
		self::$sending = true;
		wp_mail(
			$to,
			/* translators: %s: site name */
			sprintf( __( '[%s] A form notification could not be delivered', 'criz-forms' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
			sprintf(
				/* translators: 1: entry ID, 2: error, 3: URL, 4: plugin name */
				__( "%4\$s tried 3 times to send a notification for entry #%1\$d and failed.\n\nError: %2\$s\n\nThe entry itself is saved. View it here:\n%3\$s\n\nCheck Settings → Email delivery to fix sending.", 'criz-forms' ),
				(int) $row['entry_id'],
				$error,
				admin_url( 'admin.php?page=crizforms&entry=' . (int) $row['entry_id'] ),
				Brand::name()
			)
		);
		self::$sending = false;
	}

	/**
	 * Admin notice for recent permanent failures, for people who can resend notifications.
	 */
	public static function failure_notice() {
		$fail = get_transient( 'crizforms_mail_failed' );
		if ( ! $fail || ! Rest_Admin::can_edit() ) {
			return;
		}
		printf(
			'<div class="notice notice-error"><p><strong>%s</strong> %s <a href="%s">%s</a> · <a href="%s">%s</a> · <a href="%s">%s</a></p></div>',
			/* translators: %s: plugin name */
			esc_html( sprintf( __( '%s couldn\'t deliver a form notification.', 'criz-forms' ), Brand::name() ) ),
			esc_html__( 'The entry is saved, so nothing was lost.', 'criz-forms' ),
			esc_url( admin_url( 'admin.php?page=crizforms&entry=' . (int) $fail['entry'] ) ),
			esc_html__( 'View entry', 'criz-forms' ),
			esc_url( admin_url( 'admin.php?page=crizforms-settings#mail' ) ),
			esc_html__( 'Fix email delivery', 'criz-forms' ),
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=crizforms_dismiss_mail_notice' ), 'crizforms_dismiss_mail_notice' ) ),
			esc_html__( 'Dismiss', 'criz-forms' )
		);
	}

	/**
	 * Remember the reason wp_mail failed.
	 *
	 * @param \WP_Error $error Error.
	 */
	public static function capture_error( $error ) {
		if ( is_wp_error( $error ) ) {
			self::$last_error = $error->get_error_message();
		}
	}

	/**
	 * Apply SMTP settings, only to Criz Forms' own messages.
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $phpmailer Mailer.
	 */
	public static function configure_smtp( $phpmailer ) {
		if ( ! self::$sending || 'smtp' !== Settings::get( 'mail.mailer', 'default' ) ) {
			return;
		}
		$host = (string) Settings::get( 'mail.smtp_host', '' );
		if ( '' === $host ) {
			return;
		}
		$phpmailer->isSMTP();
		$phpmailer->Host       = $host; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$phpmailer->Port       = (int) Settings::get( 'mail.smtp_port', 587 ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$enc                   = Settings::get( 'mail.smtp_encryption', 'tls' );
		$phpmailer->SMTPSecure = 'none' === $enc ? '' : $enc; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$phpmailer->SMTPAutoTLS = 'none' !== $enc; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$phpmailer->SMTPAuth   = (bool) Settings::get( 'mail.smtp_auth', true ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		if ( $phpmailer->SMTPAuth ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$phpmailer->Username = (string) Settings::get( 'mail.smtp_user', '' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$phpmailer->Password = (string) Settings::get( 'mail.smtp_pass', '' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		}
		$phpmailer->Timeout = 15; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
	}

	/**
	 * Send a test email.
	 *
	 * @param string $to Address.
	 * @return array{ok:bool,error:string}
	 */
	public static function test( $to ) {
		if ( ! is_email( $to ) ) {
			return array(
				'ok'    => false,
				'error' => __( 'Enter a valid address.', 'criz-forms' ),
			);
		}
		self::$last_error = '';
		self::$sending    = true;
		$ok               = wp_mail(
			$to,
			/* translators: %s: plugin name */
			sprintf( __( '%s test email', 'criz-forms' ), Brand::name() ),
			/* translators: %s: plugin name */
			self::template( __( 'Your form emails are working', 'criz-forms' ), '<p style="font-size:14px;color:#1d2327">' . esc_html( sprintf( __( 'If you can read this, %s can deliver notifications from this site.', 'criz-forms' ), Brand::name() ) ) . '</p>', '' ),
			array( 'Content-Type: text/html; charset=UTF-8', sprintf( 'From: %s <%s>', self::default_from_name(), self::default_from_email() ) )
		);
		self::$sending = false;
		return array(
			'ok'    => (bool) $ok,
			'error' => $ok ? '' : ( self::$last_error ? self::$last_error : __( 'wp_mail() returned false.', 'criz-forms' ) ),
		);
	}

	/**
	 * Addresses for a To, Cc, Bcc or Reply-To setting.
	 *
	 * What the owner typed is used as is (addresses and {admin_email}). A visitor's answers can
	 * only add an address through a field tag, and only from fields that can't name just anyone:
	 * an email field gives its first address, and a select, radio or checkbox field gives the
	 * owner's own option values (routing to a department). Tags for any other field (a name, a
	 * message) and other merge tags add nothing, so a visitor can't make a form email people
	 * they choose.
	 *
	 * @param string $template Setting text.
	 * @param array  $form     Form.
	 * @param array  $ctx      Merge context.
	 * @return string[]
	 */
	public static function recipients( $template, array $form, array $ctx ) {
		$types = array();
		foreach ( isset( $form['config']['fields'] ) ? $form['config']['fields'] : array() as $f ) {
			$types[ $f['name'] ] = $f['type'];
		}
		$found = array();
		$rest  = preg_replace_callback(
			'/\{([a-z_]+)(?::([a-z0-9_\-]+)(\.[a-z]+)?)?\}/i',
			function ( $m ) use ( $types, $ctx, &$found ) {
				$tag = strtolower( $m[1] );
				if ( 'admin_email' === $tag && ! isset( $m[2] ) ) {
					return ' ' . $ctx['admin_email'] . ' ';
				}
				if ( 'field' !== $tag || ! isset( $m[2] ) || ! empty( $m[3] ) || ! isset( $types[ $m[2] ] ) ) {
					return ' ';
				}
				$value = isset( $ctx['raw'][ $m[2] ] ) ? (string) $ctx['raw'][ $m[2] ] : '';
				$list  = self::addresses( $value );
				if ( 'email' === $types[ $m[2] ] ) {
					$found = array_merge( $found, array_slice( $list, 0, 1 ) );
				} elseif ( in_array( $types[ $m[2] ], array( 'select', 'radio', 'checkbox' ), true ) ) {
					$found = array_merge( $found, $list );
				}
				return ' ';
			},
			(string) $template
		);
		return array_slice( array_values( array_unique( array_merge( self::addresses( $rest ), $found ) ) ), 0, 20 );
	}

	/**
	 * Valid addresses from a comma/semicolon list.
	 *
	 * @param string $list List.
	 * @return string[]
	 */
	private static function addresses( $list ) {
		$out = array();
		foreach ( preg_split( '/[,;\s]+/', (string) $list ) as $addr ) {
			$addr = sanitize_email( $addr );
			if ( is_email( $addr ) ) {
				$out[] = $addr;
			}
		}
		// A sane ceiling, so a form can never be turned into a bulk mailer.
		return array_slice( array_values( array_unique( $out ) ), 0, 20 );
	}

	/**
	 * Insert a log row (queued).
	 *
	 * @param array $entry Raw entry.
	 * @param array $n     Notification.
	 * @param array $msg   Built message.
	 * @return int
	 */
	private static function log_insert( array $entry, array $n, array $msg, array $secrets = array(), $masked_subject = null ) {
		global $wpdb;
		$payload   = (string) wp_json_encode( $msg );
		$recipient = implode( ', ', $msg['to'] );
		$subject   = (string) $msg['subject'];
		if ( $secrets ) {
			// The entry has answers set to "Encrypt in database": the stored message is encrypted like
			// them, and the log's subject and recipient columns show where they were, not what. The
			// subject is merged again with those answers (and an address's parts) as [encrypted].
			$payload   = Crypto::encrypt( $payload );
			$recipient = self::hide( $recipient, $secrets );
			$subject   = null !== $masked_subject ? (string) $masked_subject : self::hide( $subject, $secrets );
		}
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Installer::tables()['mail'],
			array(
				'entry_id'        => (int) $entry['id'],
				'form_id'         => (int) $entry['form_id'],
				'notification_id' => $n['id'],
				'recipient'       => $recipient,
				'subject'         => $subject,
				'status'          => 'queued',
				'attempts'        => 0,
				'payload'         => $payload,
				'created_at'      => current_time( 'mysql', true ),
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * The subject for the mail log of an entry with encrypted answers: the notification's subject
	 * merged with every encrypted answer, and each part of an encrypted address, as [encrypted].
	 * (Replacing the answers in the sent subject afterwards would miss parts like the ZIP.)
	 *
	 * @param array $n      Notification.
	 * @param array $form   Form.
	 * @param array $entry  Raw entry.
	 * @param array $values Plain values.
	 * @param array $msg    The built message.
	 * @return string
	 */
	private static function logged_subject( array $n, array $form, array $entry, array $values, array $msg ) {
		if ( ! empty( $n['private'] ) ) {
			return (string) $msg['subject']; // A private subject never holds answers.
		}
		$masked = $values;
		$names  = array();
		foreach ( $form['config']['fields'] as $f ) {
			if ( ! empty( $f['encrypt'] ) && array_key_exists( $f['name'], $masked ) ) {
				$masked[ $f['name'] ] = '[encrypted]';
				$names[]              = $f['name'];
			}
		}
		$ctx = self::context( $form, $entry, $masked, false );
		foreach ( $names as $name ) {
			foreach ( array( 'street', 'unit', 'city', 'state', 'zip' ) as $part ) {
				$ctx['fields'][ $name . '.' . $part ] = '[encrypted]';
				$ctx['raw'][ $name . '.' . $part ]    = '[encrypted]';
			}
		}
		return self::merge( (string) $n['subject'], $ctx, 'text' );
	}

	/**
	 * The answers in fields set to "Encrypt in database" (none: the form has no such fields).
	 *
	 * @param array $form   Form.
	 * @param array $values Plain values.
	 * @return string[]
	 */
	private static function secrets( array $form, array $values ) {
		$out = array();
		foreach ( $form['config']['fields'] as $f ) {
			if ( ! empty( $f['encrypt'] ) && isset( $values[ $f['name'] ] ) ) {
				$v = is_array( $values[ $f['name'] ] ) ? implode( ', ', $values[ $f['name'] ] ) : trim( (string) $values[ $f['name'] ] );
				if ( '' !== $v ) {
					$out[] = $v;
				}
			}
		}
		return $out;
	}

	/**
	 * Text with encrypted answers replaced by a marker.
	 *
	 * @param string   $text    Text.
	 * @param string[] $secrets Answers.
	 * @return string
	 */
	private static function hide( $text, array $secrets ) {
		usort(
			$secrets,
			function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);
		foreach ( $secrets as $v ) {
			if ( strlen( $v ) >= 3 ) {
				$text = str_ireplace( $v, '[encrypted]', $text );
			}
		}
		return $text;
	}

	/**
	 * Update a log row.
	 *
	 * @param int    $id       ID.
	 * @param string $status   Status.
	 * @param string $error    Error.
	 * @param int    $attempts Attempts.
	 */
	private static function log_update( $id, $status, $error, $attempts ) {
		global $wpdb;
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Installer::tables()['mail'],
			array(
				'status'          => $status,
				'error'           => $error,
				'attempts'        => (int) $attempts,
				'last_attempt_at' => current_time( 'mysql', true ),
			),
			array( 'id' => (int) $id )
		);
	}
}
