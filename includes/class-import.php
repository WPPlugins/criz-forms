<?php
/**
 * Import forms (and their entries) from Contact Form 7, WPForms and Gravity Forms.
 *
 * - Forms: fields with labels, required, choices and placeholders; the submit button text; the
 *   first notification (who it goes to, the subject, reply-to); and the default confirmation.
 *   Each imported notification uses Criz Forms' own layout ({all_fields}). Anything that can't be
 *   carried over (page breaks, payment fields, ratings…) is listed in the result's notes.
 * - Entries: WPForms (Pro; Lite doesn't keep entries) and Gravity Forms, in batches, keeping their
 *   original dates. Spam and trashed entries are skipped. Imported entries arrive as read, send no
 *   emails and trigger no integrations. Uploaded files stay where they are; their links go in a
 *   note on the entry. Contact Form 7 keeps no entries itself; its past entries come from the plugin
 *   that saved them (Flamingo, CFDB7 or Advanced CF7 DB, see Switch_Stores), paged by source ID,
 *   with files copied into private storage and duplicates across two of those plugins skipped.
 * - Nothing in the other plugin is changed, and an import can be run once per form (the result is
 *   remembered, so entries pick up where they left off if a batch is interrupted).
 *
 * @package CrizForms
 */

namespace CrizForms;

defined( 'ABSPATH' ) || exit;

/**
 * Form importer.
 */
final class Import {

	/** Option: what's been imported ("source:id" => form, entries done, total). */
	const OPTION = 'crizforms_imports';

	/** Entries per batch. */
	const BATCH = 200;

	/**
	 * Display names of the sources.
	 *
	 * @return array<string, string>
	 */
	public static function labels() {
		return array(
			'cf7'     => 'Contact Form 7',
			'wpforms' => 'WPForms',
			'gravity' => 'Gravity Forms',
		);
	}

	/* ------------------------------------------------------------ Detection */

	/**
	 * Whether a database table exists.
	 *
	 * @param string $table Full name.
	 * @return bool
	 */
	private static function table_exists( $table ) {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Forms other plugins have on this site.
	 *
	 * @return array[] source, id, title, fields, entries (null = that plugin keeps none), imported, entries_done.
	 */
	public static function available() {
		global $wpdb;
		$done = get_option( self::OPTION, array() );
		$done = is_array( $done ) ? $done : array();
		$out  = array();
		$add  = function ( $source, $id, $title, $fields, $entries ) use ( &$out, $done ) {
			$key   = $source . ':' . $id;
			$form  = isset( $done[ $key ]['form'] ) ? (int) $done[ $key ]['form'] : 0;
			$out[] = array(
				'source'       => $source,
				'sourceLabel'  => self::labels()[ $source ],
				'id'           => (int) $id,
				'title'        => '' !== (string) $title ? (string) $title : sprintf( /* translators: %d: form ID */ __( 'Form #%d', 'criz-forms' ), $id ),
				'fields'       => (int) $fields,
				'entries'      => null === $entries ? null : (int) $entries,
				'imported'     => $form && Forms::get( $form ) ? $form : 0,
				'entries_done' => isset( $done[ $key ]['entries'] ) ? (int) $done[ $key ]['entries'] : 0,
			);
		};

		foreach ( self::posts( 'wpcf7_contact_form' ) as $p ) {
			$c      = self::cf7_convert( $p );
			$stores = self::cf7_store_counts( $p->ID );
			$found  = array_filter( $stores, 'is_int' );
			$add( 'cf7', $p->ID, $p->post_title, count( $c['config']['fields'] ), $found ? max( $found ) : null );
			$out[ count( $out ) - 1 ]['stores'] = $stores;
		}

		$wpf_entries = self::table_exists( $wpdb->prefix . 'wpforms_entries' );
		foreach ( self::posts( 'wpforms' ) as $p ) {
			$c = self::wpforms_convert( $p );
			$add( 'wpforms', $p->ID, $p->post_title, count( $c['config']['fields'] ), $wpf_entries ? self::wpforms_count( $p->ID ) : null );
		}

		if ( self::table_exists( $wpdb->prefix . 'gf_form' ) ) {
			$t = $wpdb->prefix . 'gf_form';
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, title FROM %i WHERE is_trash = 0 ORDER BY id ASC LIMIT 200', $t ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$c = self::gravity_convert( (int) $row['id'] );
				if ( $c ) {
					$add( 'gravity', $row['id'], $row['title'], count( $c['config']['fields'] ), self::gravity_count( (int) $row['id'] ) );
				}
			}
		}
		return $out;
	}

	/**
	 * Posts of a type (any status except trash).
	 *
	 * @param string $type Post type.
	 * @return \WP_Post[]
	 */
	private static function posts( $type ) {
		return (array) get_posts(
			array(
				'post_type'      => $type,
				'post_status'    => array( 'publish', 'draft', 'private', 'pending' ),
				'posts_per_page' => 200,
				'orderby'        => 'ID',
				'order'          => 'ASC',
			)
		);
	}

	/* ------------------------------------------------------------ Building blocks */

	/**
	 * A field name from a label or name: lowercase letters, digits and underscores, unique.
	 *
	 * @param string $raw  Label or name.
	 * @param array  $used Names used so far (updated).
	 * @param string $type Fallback.
	 * @return string
	 */
	private static function name( $raw, array &$used, $type = 'field' ) {
		$n = trim( preg_replace( '/[^a-z0-9]+/', '_', strtolower( remove_accents( wp_strip_all_tags( (string) $raw ) ) ) ), '_' );
		$n = substr( '' !== $n ? $n : $type, 0, 36 );
		if ( preg_match( '/^\d/', $n ) || in_array( $n, array( 'cz', '_cz' ), true ) ) {
			$n = $type . '_' . $n;
		}
		$base = $n;
		$i    = 2;
		while ( isset( $used[ $n ] ) ) {
			$n = $base . '_' . $i++;
		}
		$used[ $n ] = true;
		return $n;
	}

	/**
	 * A plain label from a name like "your-name".
	 *
	 * @param string $name Name.
	 * @return string
	 */
	private static function humanize( $name ) {
		$t = trim( preg_replace( '/[_\-]+/', ' ', (string) $name ) );
		return '' !== $t ? ucfirst( $t ) : 'Field';
	}

	/**
	 * Options from a list of [label, value].
	 *
	 * @param array $pairs Pairs.
	 * @return array
	 */
	private static function options( array $pairs ) {
		$out = array();
		foreach ( $pairs as $p ) {
			$label = trim( wp_strip_all_tags( (string) $p[0] ) );
			$value = isset( $p[1] ) && '' !== (string) $p[1] ? (string) $p[1] : $label;
			if ( '' !== $label || '' !== $value ) {
				$out[] = array(
					'label' => '' !== $label ? $label : $value,
					'value' => $value,
				);
			}
		}
		return $out;
	}

	/**
	 * Merge tags after conversion: the other plugin's common tags become ours, and any we don't know
	 * are dropped (they would otherwise show up literally in emails).
	 *
	 * @param string $text Text with {field:name} tags already converted.
	 * @return string
	 */
	public static function tidy( $text ) {
		$same  = array( 'admin_email', 'site_name', 'site_url', 'form_title', 'form_id', 'entry_id', 'entry_url', 'all_fields', 'date', 'referrer', 'landing_page', 'conversion_page', 'source', 'medium', 'campaign', 'channel' );
		$alias = array(
			'form_name'  => 'form_title',
			'page_url'   => 'conversion_page',
			'embed_url'  => 'conversion_page',
			'url_referer' => 'referrer',
			'date_mdy'   => 'date',
			'date_dmy'   => 'date',
			'site_title' => 'site_name',
		);
		$text = preg_replace_callback(
			'/\{([^{}]+)\}/',
			function ( $m ) use ( $same, $alias ) {
				$tag = trim( $m[1] );
				if ( preg_match( '/^field:[a-z0-9_\-]+$/', $tag ) ) {
					return '{' . $tag . '}';
				}
				$base = strtolower( preg_replace( '/[\s:].*$/s', '', $tag ) );
				if ( in_array( $base, $same, true ) ) {
					return '{' . $base . '}';
				}
				return isset( $alias[ $base ] ) ? '{' . $alias[ $base ] . '}' : '';
			},
			(string) $text
		);
		return trim( preg_replace( '/[ \t]{2,}/', ' ', $text ) );
	}

	/**
	 * A config with sensible defaults around the imported fields.
	 *
	 * @param array  $fields       Fields.
	 * @param string $submit       Submit text.
	 * @param array  $notification Notification (to, subject, reply_to).
	 * @param array  $confirmation Confirmation (type, message, page_id, url).
	 * @return array
	 */
	private static function config( array $fields, $submit, array $notification, array $confirmation ) {
		$n = array_merge(
			array(
				'id'                  => 'n_admin',
				'name'                => 'Admin notification',
				'enabled'             => true,
				'to'                  => '{admin_email}',
				'reply_to'            => '',
				'subject'             => 'New submission: {form_title}',
				'body'                => '{all_fields}',
				'include_attribution' => true,
			),
			array_filter( $notification, 'strlen' )
		);
		$c = array_merge(
			array(
				'id'      => 'c_default',
				'name'    => 'Default',
				'type'    => 'message',
				'message' => 'Thanks! Your submission was received.',
			),
			array_filter(
				$confirmation,
				function ( $v ) {
					return '' !== $v && 0 !== $v && null !== $v;
				}
			)
		);
		return array(
			'fields'        => $fields,
			'settings'      => array( 'submit_label' => '' !== trim( (string) $submit ) ? $submit : 'Submit' ),
			'notifications' => array( $n ),
			'confirmations' => array( $c ),
		);
	}

	/* ------------------------------------------------------------ Contact Form 7 */

	/**
	 * Convert a Contact Form 7 form.
	 *
	 * @param \WP_Post $post Form post.
	 * @return array{title:string, config:array, map:array, notes:string[]}
	 */
	public static function cf7_convert( $post ) {
		$tpl    = (string) get_post_meta( $post->ID, '_form', true );
		$mail   = get_post_meta( $post->ID, '_mail', true );
		$mail   = is_array( $mail ) ? $mail : array();
		$mail2  = get_post_meta( $post->ID, '_mail_2', true );
		$mail2  = is_array( $mail2 ) ? $mail2 : array();
		$msgs   = get_post_meta( $post->ID, '_messages', true );
		$msgs   = is_array( $msgs ) ? $msgs : array();
		$extra  = self::cf7_settings( (string) get_post_meta( $post->ID, '_additional_settings', true ) );
		$files  = array();
		$used   = array();
		$fields = array();
		$map    = array();
		$notes  = array();
		$submit = '';
		$names  = array();
		$types  = array(
			'text'       => 'text',
			'email'      => 'email',
			'tel'        => 'tel',
			'url'        => 'url',
			'number'     => 'number',
			'range'      => 'number',
			'date'       => 'date',
			'textarea'   => 'textarea',
			'select'     => 'select',
			'radio'      => 'radio',
			'checkbox'   => 'checkbox',
			'file'       => 'file',
			'hidden'     => 'hidden',
			'acceptance' => 'consent',
			// Dynamic Text Extension (a popular add-on): only its "from the URL" source carries over.
			'dynamictext'    => 'text',
			'dynamic_text'   => 'text',
			'dynamichidden'  => 'hidden',
			'dynamic_hidden' => 'hidden',
		);
		$spam_tags = array( 'quiz', 'captchac', 'captchar' );
		if ( ! preg_match_all( '/\[(\w+)(\*?)(?:\s+([^\]]*))?\]/', $tpl, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			$m = array();
		}
		$prev_end = 0;
		foreach ( $m as $tag ) {
			$kind  = strtolower( $tag[1][0] );
			$start = $tag[0][1];
			$end   = $start + strlen( $tag[0][0] );
			$args  = isset( $tag[3] ) ? trim( $tag[3][0] ) : '';
			$before = substr( $tpl, $prev_end, $start - $prev_end );
			$prev_end = $end;
			if ( 'submit' === $kind ) {
				if ( preg_match( '/"([^"]*)"|\'([^\']*)\'/', $args, $q ) ) {
					$submit = '' !== $q[1] ? $q[1] : $q[2];
				}
				continue;
			}
			if ( '/' === substr( $kind, 0, 1 ) || ! isset( $types[ $kind ] ) ) {
				if ( in_array( $kind, $spam_tags, true ) ) {
					/* translators: %s: Contact Form 7 tag type */
					$notes[] = sprintf( __( '[%s] fields were skipped: Criz Forms\' built-in spam checks replace them.', 'criz-forms' ), $kind );
				} elseif ( 'count' === $kind ) {
					$notes[] = __( '[count] character counters were skipped.', 'criz-forms' );
				} elseif ( ! in_array( $kind, array( 'response', 'recaptcha', 'cf7sr-simple-recaptcha' ), true ) && '/' !== substr( $kind, 0, 1 ) ) {
					/* translators: %s: Contact Form 7 tag type */
					$notes[] = sprintf( __( '[%s] fields have no equivalent and were skipped.', 'criz-forms' ), $kind );
				}
				continue;
			}
			$parts = array();
			preg_match_all( '/"[^"]*"|\'[^\']*\'|\S+/', $args, $pm );
			$parts = $pm[0];
			$src   = (string) array_shift( $parts );
			if ( '' === $src ) {
				continue;
			}
			$quoted = array();
			$opts   = array();
			foreach ( $parts as $p ) {
				if ( '"' === $p[0] || "'" === $p[0] ) {
					$quoted[] = substr( $p, 1, -1 );
				} elseif ( false !== strpos( $p, ':' ) ) {
					list( $k, $v ) = explode( ':', $p, 2 );
					$opts[ $k ]    = $v;
				} else {
					$opts[ $p ] = true;
				}
			}
			// The label: the last line of text just before the tag (usually inside <label>).
			$label = '';
			foreach ( array_reverse( preg_split( '/\r?\n|<br\s*\/?>/i', $before ) ) as $line ) {
				$line = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $line ) ) );
				if ( '' !== $line ) {
					$label = $line;
					break;
				}
			}
			$type = $types[ $kind ];
			if ( 'checkbox' === $type && ! empty( $opts['exclusive'] ) ) {
				$type = 'radio'; // Only one box can be ticked.
			}
			$name  = self::name( $src, $used, $type );
			$field = array(
				'id'       => 'f_' . $name,
				'type'     => $type,
				'name'     => $name,
				'label'    => '' !== $label ? $label : self::humanize( $src ),
				'required' => '*' === $tag[2][0] || 'acceptance' === $kind && empty( $opts['optional'] ),
			);
			if ( isset( $opts['placeholder'] ) || isset( $opts['watermark'] ) ) {
				$field['placeholder'] = $quoted ? $quoted[0] : '';
				$quoted               = array();
			}
			$dynamic = 0 === strpos( $kind, 'dynamic' );
			$label_q = $field['label'];
			if ( $dynamic ) {
				// [dynamictext name "CF7_GET key='x'"]: the default comes from the URL.
				$source = $quoted ? (string) array_shift( $quoted ) : '';
				if ( preg_match( '/^\s*CF7_GET\s+key\s*=\s*[\'"]?([A-Za-z0-9_\-.\[\]]+)/i', $source, $dk ) ) {
					$field['default'] = '{query:' . $dk[1] . '}';
				} elseif ( '' !== trim( $source ) ) {
					/* translators: %s: field label */
					$notes[] = sprintf( __( 'The dynamic default of "%s" wasn\'t carried over (only values from the page address are).', 'criz-forms' ), $label_q );
				}
				$quoted = array();
			}
			if ( 'select' === $type && $quoted && ! empty( $opts['first_as_label'] ) ) {
				$field['placeholder'] = (string) array_shift( $quoted );
			} elseif ( 'select' === $type && ! empty( $opts['include_blank'] ) ) {
				$field['placeholder'] = '—';
			}
			if ( in_array( $type, array( 'radio', 'checkbox' ), true ) && ! empty( $opts['free_text'] ) && $quoted ) {
				/* translators: 1: field label, 2: last choice */
				$notes[] = sprintf( __( '"%1$s" had a text box for its "%2$s" choice. The choice was kept; the text box wasn\'t.', 'criz-forms' ), $label_q, end( $quoted ) );
			}
			if ( isset( $opts['default'] ) && preg_match( '/get|post|shortcode_attr/', (string) $opts['default'] ) ) {
				if ( in_array( $type, array( 'radio', 'checkbox' ), true ) ) {
					/* translators: %s: field label */
					$notes[] = sprintf( __( '"%s" took its default from the page address; choice buttons can\'t, so it starts empty.', 'criz-forms' ), $label_q );
				} elseif ( 'file' !== $type && 'consent' !== $type ) {
					$field['default'] = '{query:' . $src . '}';
					$quoted           = array();
				}
			}
			if ( 'date' === $type && ( isset( $opts['min'] ) || isset( $opts['max'] ) ) ) {
				/* translators: %s: field label */
				$notes[] = sprintf( __( 'The earliest and latest dates allowed in "%s" weren\'t carried over.', 'criz-forms' ), $label_q );
			}
			if ( 'file' === $type ) {
				$files[] = $src;
			}
			if ( in_array( $type, array( 'select', 'radio', 'checkbox' ), true ) ) {
				$field['options'] = self::options(
					array_map(
						function ( $q ) {
							return array( $q, $q );
						},
						$quoted
					)
				);
				if ( 'select' === $type && ! empty( $opts['multiple'] ) ) {
					$field['type'] = 'checkbox';
				}
			} elseif ( $quoted && 'consent' !== $type && ! isset( $field['default'] ) ) {
				$field['default'] = $quoted[0];
			}
			if ( isset( $opts['autocomplete'] ) && is_string( $opts['autocomplete'] ) ) {
				$field['autocomplete'] = $opts['autocomplete'];
			}
			if ( isset( $opts['maxlength'] ) ) {
				$field['maxlength'] = absint( $opts['maxlength'] );
			}
			if ( 'number' === $type ) {
				$field['min']  = isset( $opts['min'] ) ? $opts['min'] : '';
				$field['max']  = isset( $opts['max'] ) ? $opts['max'] : '';
				$field['step'] = isset( $opts['step'] ) ? $opts['step'] : '';
			}
			if ( 'file' === $type ) {
				$field['accept'] = isset( $opts['filetypes'] ) ? '.' . implode( ',.', array_filter( explode( '|', strtolower( $opts['filetypes'] ) ) ) ) : '.pdf,.jpg,.jpeg,.png,.doc,.docx';
				if ( isset( $opts['limit'] ) && preg_match( '/^(\d+)(mb|kb)?$/i', $opts['limit'], $lm ) ) {
					$field['max_size_mb'] = max( 1, 'kb' === strtolower( isset( $lm[2] ) ? $lm[2] : '' ) ? 1 : (int) round( (int) $lm[1] / ( empty( $lm[2] ) ? 1048576 : 1 ) ) );
				}
			}
			if ( 'consent' === $type ) {
				// [acceptance name] I agree to … [/acceptance]
				$close = strpos( $tpl, '[/acceptance]', $end );
				$text  = false !== $close ? trim( wp_strip_all_tags( substr( $tpl, $end, $close - $end ) ) ) : '';
				$field['consent_text'] = '' !== $text ? $text : ( '' !== $label ? $label : __( 'I agree.', 'criz-forms' ) );
				$field['label']        = __( 'Consent', 'criz-forms' );
				if ( false !== $close ) {
					$prev_end = $close + strlen( '[/acceptance]' );
				}
			}
			$fields[]      = $field;
			$names[ $src ] = $name;
			$map[]         = array(
				'to'   => $name,
				'from' => array( $src ),
				'type' => $field['type'],
			);
		}

		$tags = function ( $text ) use ( $names ) {
			$text = (string) $text;
			$text = preg_replace_callback(
				'/\[([\w\-]+)\]/',
				function ( $mm ) use ( $names ) {
					$special = array(
						'_site_admin_email' => '{admin_email}',
						'_site_title'       => '{site_name}',
						'_site_url'         => '{site_url}',
						'_date'             => '{date}',
						'_url'              => '{conversion_page}',
						'_post_url'         => '{conversion_page}',
						'_post_title'       => '{form_title}',
					);
					if ( isset( $names[ $mm[1] ] ) ) {
						return '{field:' . $names[ $mm[1] ] . '}';
					}
					return isset( $special[ $mm[1] ] ) ? $special[ $mm[1] ] : '';
				},
				$text
			);
			return trim( $text );
		};
		// A mail's headers and attachments, as notification settings.
		// "[your-name] <[your-email]>" → "[your-email]": only the address part can be a recipient
		// (keeping the name tag would let whatever a visitor types as their name pick the recipients).
		$addr_only = function ( $text ) {
			return (string) preg_replace( '/[^,<>]*<([^<>]+)>/', '$1', (string) $text );
		};
		$mail_bits = function ( array $m ) use ( $tags, $files, $addr_only ) {
			$headers = isset( $m['additional_headers'] ) ? (string) $m['additional_headers'] : '';
			$out     = array();
			foreach ( array( 'reply_to' => 'Reply-To', 'cc' => 'Cc', 'bcc' => 'Bcc' ) as $k => $h ) {
				$out[ $k ] = preg_match( '/^' . $h . ':\s*(.+)$/mi', $headers, $hm ) ? trim( $tags( $addr_only( $hm[1] ) ), ', ' ) : '';
			}
			$out['to']           = isset( $m['recipient'] ) ? $tags( $addr_only( $m['recipient'] ) ) : '';
			$out['subject']      = isset( $m['subject'] ) ? $tags( $m['subject'] ) : '';
			$out['attach_files'] = false;
			foreach ( $files as $f ) {
				if ( isset( $m['attachments'] ) && false !== strpos( (string) $m['attachments'], '[' . $f . ']' ) ) {
					$out['attach_files'] = true;
				}
			}
			return $out;
		};
		$first  = $mail_bits( $mail );
		$attach = $first['attach_files'];
		unset( $first['attach_files'] );
		$config = self::config(
			$fields,
			$submit,
			$first,
			array( 'message' => isset( $msgs['mail_sent_ok'] ) ? wp_strip_all_tags( (string) $msgs['mail_sent_ok'] ) : '' )
		);
		$config['notifications'][0]['attach_files'] = $attach;
		if ( ! empty( $mail2['active'] ) ) {
			$second = $mail_bits( $mail2 );
			$config['notifications'][] = array(
				'id'                  => 'n_auto',
				'name'                => 'Autoresponder',
				'enabled'             => true,
				'to'                  => '' !== $second['to'] ? $second['to'] : '{admin_email}',
				'cc'                  => $second['cc'],
				'bcc'                 => $second['bcc'],
				'reply_to'            => $second['reply_to'],
				'subject'             => '' !== $second['subject'] ? $second['subject'] : 'Thanks for getting in touch',
				// Contact Form 7's own Mail (2) text, not every answer.
				'body'                => isset( $mail2['body'] ) && '' !== trim( (string) $mail2['body'] ) ? $tags( $mail2['body'] ) : '{all_fields}',
				'include_attribution' => false, // It goes to the visitor: no internal lead-source details.
				'attach_files'        => $second['attach_files'],
			);
		}
		if ( ! empty( $extra['skip_mail'] ) ) {
			foreach ( $config['notifications'] as $i => $n ) {
				$config['notifications'][ $i ]['enabled'] = false;
			}
			$notes[] = __( 'Contact Form 7 was set not to send emails (skip_mail), so the notifications were created turned off.', 'criz-forms' );
		}
		if ( ! empty( $extra['demo_mode'] ) ) {
			$notes[] = __( 'The form was in demo mode in Contact Form 7. Criz Forms has no demo mode: test it before switching.', 'criz-forms' );
		}
		if ( ! empty( $extra['subscribers_only'] ) ) {
			$notes[] = __( 'The form was for logged-in users only in Contact Form 7. Criz Forms shows it to everyone.', 'criz-forms' );
		}
		return array(
			'title'  => (string) $post->post_title,
			'config' => $config,
			'map'    => $map,
			'notes'  => array_values( array_unique( $notes ) ),
		);
	}

	/** Option: which Criz form answers each Contact Form 7 form's shortcodes (ids, hashes, titles, legacy). */
	const CF7_MAP = 'crizforms_cf7_map';

	/**
	 * Record which Criz form now stands in for a Contact Form 7 form, under every way its shortcodes
	 * and blocks can name it: post ID, hash, title, and the ID from before Contact Form 7 3.0.
	 *
	 * Also keeps each Criz field's Contact Form 7 tag name, so the browser events Contact Form 7 used to
	 * fire can report answers under their old names.
	 *
	 * @param int    $cf7_id  Contact Form 7 form ID.
	 * @param int    $form_id Criz form ID.
	 * @param string $title   Contact Form 7 form title.
	 * @param array  $fields  Map rows from the conversion (to = Criz name, from = [tag]).
	 */
	public static function cf7_remember( $cf7_id, $form_id, $title, array $fields = array() ) {
		$map = self::cf7_map();
		$map['ids'][ (int) $cf7_id ] = (int) $form_id;
		$names = array();
		foreach ( $fields as $row ) {
			if ( isset( $row['to'], $row['from'][0] ) ) {
				$names[ (string) $row['to'] ] = (string) $row['from'][0];
			}
		}
		$map['fields'][ (int) $form_id ] = $names;
		$hash = (string) get_post_meta( (int) $cf7_id, '_hash', true );
		if ( preg_match( '/^[0-9a-f]{7,}$/', $hash ) ) {
			$map['hashes'][ $hash ] = (int) $form_id;
		}
		if ( '' !== trim( (string) $title ) ) {
			$map['titles'][ (string) $title ] = (int) $form_id;
		}
		$old = get_post_meta( (int) $cf7_id, '_old_cf7_unit_id', true );
		if ( is_numeric( $old ) && (int) $old > 0 ) {
			$map['legacy'][ (int) $old ] = (int) $form_id;
		}
		update_option( self::CF7_MAP, $map, false );
	}

	/**
	 * The Contact Form 7 → Criz form map.
	 *
	 * @return array{ids: array, hashes: array, titles: array, legacy: array, fields: array}
	 */
	public static function cf7_map() {
		$map = get_option( self::CF7_MAP, array() );
		$map = is_array( $map ) ? $map : array();
		foreach ( array( 'ids', 'hashes', 'titles', 'legacy', 'fields' ) as $k ) {
			$map[ $k ] = isset( $map[ $k ] ) && is_array( $map[ $k ] ) ? $map[ $k ] : array();
		}
		return $map;
	}

	/**
	 * Contact Form 7's "Additional settings" box (one "name: value" per line), for the flags that
	 * matter here: skip_mail, demo_mode, subscribers_only.
	 *
	 * @param string $text Settings text.
	 * @return array<string, bool>
	 */
	private static function cf7_settings( $text ) {
		$out = array();
		foreach ( preg_split( '/\r?\n/', $text ) as $line ) {
			if ( preg_match( '/^\s*(skip_mail|demo_mode|subscribers_only)\s*:\s*(on|true|yes|1)\s*$/i', $line, $m ) ) {
				$out[ strtolower( $m[1] ) ] = true;
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------ WPForms */

	/**
	 * WPForms' saved form data.
	 *
	 * @param \WP_Post $post Form post.
	 * @return array
	 */
	private static function wpforms_data( $post ) {
		$d = json_decode( (string) $post->post_content, true );
		return is_array( $d ) ? $d : array();
	}

	/**
	 * Convert a WPForms form.
	 *
	 * @param \WP_Post $post Form post.
	 * @return array{title:string, config:array, map:array, notes:string[]}
	 */
	public static function wpforms_convert( $post ) {
		$d      = self::wpforms_data( $post );
		$used   = array();
		$fields = array();
		$map    = array();
		$notes  = array();
		$byid   = array();
		$types  = array(
			'text'          => 'text',
			'email'         => 'email',
			'textarea'      => 'textarea',
			'select'        => 'select',
			'radio'         => 'radio',
			'checkbox'      => 'checkbox',
			'number'        => 'number',
			'number-slider' => 'number',
			'phone'         => 'tel',
			'url'           => 'url',
			'date-time'     => 'date',
			'hidden'        => 'hidden',
			'html'          => 'html',
			'content'       => 'html',
			'file-upload'   => 'file',
			'gdpr-checkbox' => 'consent',
			'address'       => 'address',
			'name'          => 'text',
		);
		foreach ( isset( $d['fields'] ) && is_array( $d['fields'] ) ? $d['fields'] : array() as $f ) {
			if ( ! is_array( $f ) || empty( $f['type'] ) ) {
				continue;
			}
			$wtype = (string) $f['type'];
			$fid   = (string) ( isset( $f['id'] ) ? $f['id'] : '' );
			$label = isset( $f['label'] ) ? trim( wp_strip_all_tags( (string) $f['label'] ) ) : '';
			if ( ! isset( $types[ $wtype ] ) ) {
				if ( 'pagebreak' === $wtype || 'divider' === $wtype ) {
					$notes[] = __( 'Page breaks and dividers were left out (Criz Forms Pro has step breaks).', 'criz-forms' );
				} else {
					/* translators: %s: WPForms field type */
					$notes[] = sprintf( __( '"%s" fields have no equivalent and were skipped.', 'criz-forms' ), $wtype );
				}
				continue;
			}
			$req = ! empty( $f['required'] );
			if ( 'name' === $wtype && isset( $f['format'] ) && in_array( $f['format'], array( 'first-last', 'first-middle-last' ), true ) ) {
				$fn       = self::name( 'first_name', $used );
				$ln       = self::name( 'last_name', $used );
				$fields[] = array( 'id' => 'f_' . $fn, 'type' => 'text', 'name' => $fn, 'label' => __( 'First name', 'criz-forms' ), 'required' => $req, 'width' => 'half', 'autocomplete' => 'given-name' );
				$fields[] = array( 'id' => 'f_' . $ln, 'type' => 'text', 'name' => $ln, 'label' => __( 'Last name', 'criz-forms' ), 'required' => $req, 'width' => 'half', 'autocomplete' => 'family-name' );
				$map[]    = array( 'to' => $fn, 'from' => array( $fid . '.first' ), 'type' => 'text' );
				$map[]    = array( 'to' => $ln, 'from' => array( $fid . '.last' ), 'type' => 'text' );
				$byid[ $fid ] = $fn;
				continue;
			}
			$type  = $types[ $wtype ];
			$name  = self::name( 'name' === $wtype ? 'name' : ( '' !== $label ? $label : $wtype ), $used, $type );
			$field = array(
				'id'          => 'f_' . $name,
				'type'        => $type,
				'name'        => $name,
				'label'       => '' !== $label ? $label : self::humanize( $wtype ),
				'required'    => $req,
				'placeholder' => isset( $f['placeholder'] ) ? (string) $f['placeholder'] : '',
				'description' => isset( $f['description'] ) ? wp_strip_all_tags( (string) $f['description'] ) : '',
			);
			if ( 'name' === $wtype ) {
				$field['autocomplete'] = 'name';
			}
			if ( 'address' === $type ) {
				// The complete-address check understands US addresses with every part: keep it only
				// for a US address that showed the ZIP, so the switch never starts refusing visitors.
				$field['complete'] = isset( $f['scheme'] ) && 'us' === $f['scheme'] && empty( $f['postal_hide'] );
			}
			if ( in_array( $type, array( 'select', 'radio', 'checkbox' ), true ) ) {
				$pairs = array();
				foreach ( isset( $f['choices'] ) && is_array( $f['choices'] ) ? $f['choices'] : array() as $c ) {
					$pairs[] = array( isset( $c['label'] ) ? $c['label'] : '', ! empty( $f['show_values'] ) && isset( $c['value'] ) ? $c['value'] : '' );
				}
				$field['options'] = self::options( $pairs );
				if ( 'select' === $type && ! empty( $f['multiple'] ) ) {
					$field['type'] = 'checkbox';
				}
			}
			if ( 'consent' === $type ) {
				$texts                 = isset( $f['choices'] ) && is_array( $f['choices'] ) ? wp_list_pluck( $f['choices'], 'label' ) : array();
				$field['consent_text'] = $texts ? wp_strip_all_tags( (string) reset( $texts ) ) : ( '' !== $label ? $label : __( 'I agree.', 'criz-forms' ) );
				$field['required']     = true;
			}
			if ( 'html' === $type ) {
				$field['content'] = isset( $f['code'] ) ? (string) $f['code'] : ( isset( $f['content'] ) ? (string) $f['content'] : '' );
				$field['label']   = '' !== $label ? $label : __( 'HTML block', 'criz-forms' );
			}
			if ( 'hidden' === $type ) {
				$field['default'] = isset( $f['default_value'] ) ? (string) $f['default_value'] : '';
			}
			$fields[]     = $field;
			$byid[ $fid ] = $name;
			if ( 'html' !== $type ) {
				$map[] = array( 'to' => $name, 'from' => array( $fid ), 'type' => $field['type'] );
			}
		}

		$s      = isset( $d['settings'] ) && is_array( $d['settings'] ) ? $d['settings'] : array();
		$tags   = function ( $text ) use ( $byid ) {
			$text = preg_replace_callback(
				'/\{field_id="?(\d+)"?\}/',
				function ( $mm ) use ( $byid ) {
					return isset( $byid[ $mm[1] ] ) ? '{field:' . $byid[ $mm[1] ] . '}' : '';
				},
				(string) $text
			);
			return Import::tidy( $text );
		};
		$notif  = isset( $s['notifications'] ) && is_array( $s['notifications'] ) ? reset( $s['notifications'] ) : array();
		$notif  = is_array( $notif ) ? $notif : array();
		$conf   = isset( $s['confirmations'] ) && is_array( $s['confirmations'] ) ? reset( $s['confirmations'] ) : array();
		$conf   = is_array( $conf ) ? $conf : array();
		$ctype  = isset( $conf['type'] ) ? (string) $conf['type'] : 'message';
		$config = self::config(
			$fields,
			isset( $s['submit_text'] ) ? (string) $s['submit_text'] : '',
			array(
				'to'       => isset( $notif['email'] ) ? $tags( $notif['email'] ) : '',
				'subject'  => isset( $notif['subject'] ) ? $tags( $notif['subject'] ) : '',
				'reply_to' => isset( $notif['replyto'] ) ? $tags( $notif['replyto'] ) : '',
			),
			array(
				'type'    => 'page' === $ctype ? 'page' : ( 'redirect' === $ctype ? 'url' : 'message' ),
				'message' => isset( $conf['message'] ) ? (string) $conf['message'] : '',
				'page_id' => isset( $conf['page'] ) ? absint( $conf['page'] ) : 0,
				'url'     => isset( $conf['redirect'] ) ? (string) $conf['redirect'] : '',
			)
		);
		return array(
			'title'  => (string) $post->post_title,
			'config' => $config,
			'map'    => $map,
			'notes'  => array_values( array_unique( $notes ) ),
		);
	}

	/**
	 * WPForms entries for a form (not spam or trash).
	 *
	 * @param int $form_id WPForms form ID.
	 * @return int
	 */
	private static function wpforms_count( $form_id ) {
		global $wpdb;
		$t = $wpdb->prefix . 'wpforms_entries';
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE form_id = %d AND status NOT IN ('spam','trash')", $t, (int) $form_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * A batch of WPForms entries as [ created_at, values by source key, files ].
	 *
	 * @param int $form_id WPForms form ID.
	 * @param int $offset  Offset.
	 * @return array[]
	 */
	private static function wpforms_entries( $form_id, $offset ) {
		global $wpdb;
		$t    = $wpdb->prefix . 'wpforms_entries';
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT entry_id, fields, date FROM %i WHERE form_id = %d AND status NOT IN ('spam','trash') ORDER BY entry_id ASC LIMIT %d OFFSET %d", $t, (int) $form_id, self::BATCH, (int) $offset ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$out  = array();
		foreach ( $rows as $r ) {
			$vals  = array();
			$files = array();
			foreach ( (array) json_decode( (string) $r['fields'], true ) as $fid => $f ) {
				if ( ! is_array( $f ) ) {
					continue;
				}
				$fid = (string) ( isset( $f['id'] ) ? $f['id'] : $fid );
				$raw = isset( $f['value_raw'] ) && '' !== (string) $f['value_raw'] && ! is_array( $f['value_raw'] ) ? (string) $f['value_raw'] : ( isset( $f['value'] ) ? (string) $f['value'] : '' );
				$vals[ $fid ] = $raw;
				foreach ( array( 'first', 'last' ) as $k ) {
					if ( isset( $f[ $k ] ) ) {
						$vals[ $fid . '.' . $k ] = (string) $f[ $k ];
					}
				}
				if ( isset( $f['type'] ) && 'file-upload' === $f['type'] && '' !== $raw ) {
					$files = array_merge( $files, preg_split( '/\s+/', $raw ) );
				}
			}
			$out[] = array( (string) $r['date'], $vals, array_filter( $files ) );
		}
		return $out;
	}

	/* ------------------------------------------------------------ Gravity Forms */

	/**
	 * Gravity Forms' stored form (display_meta, notifications, confirmations), or null.
	 *
	 * @param int $id Gravity form ID.
	 * @return array|null
	 */
	private static function gravity_meta( $id ) {
		global $wpdb;
		$t   = $wpdb->prefix . 'gf_form_meta';
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT display_meta, notifications, confirmations FROM %i WHERE form_id = %d", $t, (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $row ) {
			return null;
		}
		$out = array();
		foreach ( array( 'display_meta', 'notifications', 'confirmations' ) as $k ) {
			$v         = json_decode( (string) $row[ $k ], true );
			$out[ $k ] = is_array( $v ) ? $v : array();
		}
		return $out;
	}

	/**
	 * Convert a Gravity Forms form.
	 *
	 * @param int $id Gravity form ID.
	 * @return array{title:string, config:array, map:array, notes:string[]}|null
	 */
	public static function gravity_convert( $id ) {
		$meta = self::gravity_meta( $id );
		if ( ! $meta ) {
			return null;
		}
		$dm     = $meta['display_meta'];
		$used   = array();
		$fields = array();
		$map    = array();
		$notes  = array();
		$byid   = array();
		$types  = array(
			'text'        => 'text',
			'textarea'    => 'textarea',
			'select'      => 'select',
			'multiselect' => 'checkbox',
			'number'      => 'number',
			'checkbox'    => 'checkbox',
			'radio'       => 'radio',
			'hidden'      => 'hidden',
			'html'        => 'html',
			'name'        => 'text',
			'date'        => 'date',
			'time'        => 'text',
			'phone'       => 'tel',
			'address'     => 'address',
			'website'     => 'url',
			'email'       => 'email',
			'fileupload'  => 'file',
			'consent'     => 'consent',
		);
		foreach ( isset( $dm['fields'] ) && is_array( $dm['fields'] ) ? $dm['fields'] : array() as $f ) {
			if ( ! is_array( $f ) || empty( $f['type'] ) ) {
				continue;
			}
			$gtype = ! empty( $f['inputType'] ) && isset( $types[ $f['inputType'] ] ) && 'post_custom_field' === $f['type'] ? (string) $f['inputType'] : (string) $f['type'];
			$fid   = (string) ( isset( $f['id'] ) ? $f['id'] : '' );
			$label = isset( $f['label'] ) ? trim( wp_strip_all_tags( (string) $f['label'] ) ) : '';
			if ( ! isset( $types[ $gtype ] ) ) {
				if ( in_array( $gtype, array( 'page', 'section' ), true ) ) {
					$notes[] = __( 'Page breaks and section breaks were left out (Criz Forms Pro has step breaks).', 'criz-forms' );
				} elseif ( ! in_array( $gtype, array( 'captcha' ), true ) ) {
					/* translators: %s: Gravity Forms field type */
					$notes[] = sprintf( __( '"%s" fields have no equivalent and were skipped.', 'criz-forms' ), $gtype );
				}
				continue;
			}
			$type  = $types[ $gtype ];
			$name  = self::name( '' !== $label ? $label : $gtype, $used, $type );
			$field = array(
				'id'          => 'f_' . $name,
				'type'        => $type,
				'name'        => $name,
				'label'       => '' !== $label ? $label : self::humanize( $gtype ),
				'required'    => ! empty( $f['isRequired'] ),
				'placeholder' => isset( $f['placeholder'] ) ? (string) $f['placeholder'] : '',
				'description' => isset( $f['description'] ) ? wp_strip_all_tags( (string) $f['description'] ) : '',
			);
			$from = array( $fid );
			$join = '';
			if ( in_array( $gtype, array( 'name', 'address' ), true ) ) {
				// Several inputs (2.3 first, 2.6 last; address lines) become one answer.
				$from = array();
				foreach ( isset( $f['inputs'] ) && is_array( $f['inputs'] ) ? $f['inputs'] : array() as $in ) {
					if ( isset( $in['id'] ) && empty( $in['isHidden'] ) ) {
						$from[] = (string) $in['id'];
					}
				}
				$from = $from ? $from : array( $fid );
				$join = 'name' === $gtype ? ' ' : ', ';
				if ( 'name' === $gtype ) {
					$field['autocomplete'] = 'name';
				}
			}
			if ( 'address' === $gtype ) {
				// The complete-address check understands US addresses with every part: keep it only
				// for a US address that showed street, city, state and ZIP (inputs .1, .3, .4, .5).
				$shown = array();
				foreach ( isset( $f['inputs'] ) && is_array( $f['inputs'] ) ? $f['inputs'] : array() as $in ) {
					if ( isset( $in['id'] ) && empty( $in['isHidden'] ) ) {
						$shown[ (string) substr( strrchr( '.' . $in['id'], '.' ), 1 ) ] = true;
					}
				}
				$field['complete'] = isset( $f['addressType'] ) && 'us' === $f['addressType'] && isset( $shown['1'], $shown['3'], $shown['4'], $shown['5'] );
			}
			if ( in_array( $type, array( 'select', 'radio', 'checkbox' ), true ) ) {
				$pairs = array();
				foreach ( isset( $f['choices'] ) && is_array( $f['choices'] ) ? $f['choices'] : array() as $c ) {
					$pairs[] = array( isset( $c['text'] ) ? $c['text'] : '', isset( $c['value'] ) ? $c['value'] : '' );
				}
				$field['options'] = self::options( $pairs );
				if ( 'checkbox' === $gtype ) {
					$from = array();
					foreach ( isset( $f['inputs'] ) && is_array( $f['inputs'] ) ? $f['inputs'] : array() as $in ) {
						if ( isset( $in['id'] ) ) {
							$from[] = (string) $in['id'];
						}
					}
					$join = 'list';
				}
				if ( 'multiselect' === $gtype ) {
					$join = 'json';
				}
			}
			if ( 'consent' === $type ) {
				$field['consent_text'] = isset( $f['checkboxLabel'] ) && '' !== trim( (string) $f['checkboxLabel'] ) ? wp_strip_all_tags( (string) $f['checkboxLabel'] ) : ( '' !== $label ? $label : __( 'I agree.', 'criz-forms' ) );
				$from                  = array( $fid . '.1' );
			}
			if ( 'html' === $type ) {
				$field['content'] = isset( $f['content'] ) ? (string) $f['content'] : '';
			}
			if ( 'hidden' === $type ) {
				$field['default'] = isset( $f['defaultValue'] ) ? (string) $f['defaultValue'] : '';
			}
			if ( 'file' === $type ) {
				$field['multiple'] = ! empty( $f['multipleFiles'] );
				if ( ! empty( $f['allowedExtensions'] ) ) {
					$field['accept'] = '.' . implode( ',.', array_filter( array_map( 'trim', explode( ',', strtolower( (string) $f['allowedExtensions'] ) ) ) ) );
				}
			}
			$fields[]     = $field;
			$byid[ $fid ] = $name;
			if ( 'html' !== $type ) {
				$map[] = array(
					'to'   => $name,
					'from' => $from,
					'type' => $field['type'],
					'join' => $join,
				);
			}
		}

		$tags   = function ( $text ) use ( $byid ) {
			$text = preg_replace_callback(
				'/\{[^{}:]*:(\d+)(?:\.\d+)?(?::[^{}]*)?\}/',
				function ( $mm ) use ( $byid ) {
					return isset( $byid[ $mm[1] ] ) ? '{field:' . $byid[ $mm[1] ] . '}' : '';
				},
				(string) $text
			);
			return Import::tidy( $text );
		};
		$notif = array();
		foreach ( $meta['notifications'] as $n ) {
			if ( is_array( $n ) && ( ! isset( $n['isActive'] ) || $n['isActive'] ) ) {
				$notif = $n;
				break;
			}
		}
		$to = '';
		if ( isset( $notif['toType'] ) && 'field' === $notif['toType'] && isset( $notif['toField'], $byid[ (string) $notif['toField'] ] ) ) {
			$to = '{field:' . $byid[ (string) $notif['toField'] ] . '}';
		} elseif ( isset( $notif['to'] ) ) {
			$to = $tags( $notif['to'] );
		}
		if ( isset( $notif['toType'] ) && 'routing' === $notif['toType'] ) {
			$notes[] = __( 'Conditional routing of notifications wasn\'t carried over; the notification goes to the site admin. Set up routing with notification conditions.', 'criz-forms' );
		}
		$conf = array();
		foreach ( $meta['confirmations'] as $c ) {
			if ( is_array( $c ) && ( ! empty( $c['isDefault'] ) || ! $conf ) ) {
				$conf = $c;
			}
		}
		$ctype  = isset( $conf['type'] ) ? (string) $conf['type'] : 'message';
		$config = self::config(
			$fields,
			isset( $dm['button']['text'] ) ? (string) $dm['button']['text'] : '',
			array(
				'to'       => $to,
				'subject'  => isset( $notif['subject'] ) ? $tags( $notif['subject'] ) : '',
				'reply_to' => isset( $notif['replyTo'] ) ? $tags( $notif['replyTo'] ) : '',
			),
			array(
				'type'    => 'page' === $ctype ? 'page' : ( 'redirect' === $ctype ? 'url' : 'message' ),
				'message' => isset( $conf['message'] ) ? $tags( $conf['message'] ) : '',
				'page_id' => isset( $conf['pageId'] ) ? absint( $conf['pageId'] ) : 0,
				'url'     => isset( $conf['url'] ) ? (string) $conf['url'] : '',
			)
		);
		return array(
			'title'  => isset( $dm['title'] ) ? (string) $dm['title'] : '',
			'config' => $config,
			'map'    => $map,
			'notes'  => array_values( array_unique( $notes ) ),
		);
	}

	/**
	 * Gravity Forms entries for a form (active only).
	 *
	 * @param int $form_id Gravity form ID.
	 * @return int
	 */
	private static function gravity_count( $form_id ) {
		global $wpdb;
		$t = $wpdb->prefix . 'gf_entry';
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE form_id = %d AND status = 'active'", $t, (int) $form_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * A batch of Gravity Forms entries as [ created_at, values by input ID, files, page ].
	 *
	 * @param int   $form_id Gravity form ID.
	 * @param int   $offset  Offset.
	 * @param array $file_ids Field IDs of upload fields.
	 * @return array[]
	 */
	private static function gravity_entries( $form_id, $offset, array $file_ids = array() ) {
		global $wpdb;
		$e    = $wpdb->prefix . 'gf_entry';
		$m    = $wpdb->prefix . 'gf_entry_meta';
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, date_created, source_url FROM %i WHERE form_id = %d AND status = 'active' ORDER BY id ASC LIMIT %d OFFSET %d", $e, (int) $form_id, self::BATCH, (int) $offset ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $rows ) {
			return array();
		}
		$ids  = array_map( 'intval', wp_list_pluck( $rows, 'id' ) );
		$in   = implode( ',', $ids );
		$vals = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT entry_id, meta_key, meta_value FROM %i WHERE entry_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $m ), $ids ) ), ARRAY_A ) as $mv ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$vals[ (int) $mv['entry_id'] ][ (string) $mv['meta_key'] ] = (string) $mv['meta_value'];
		}
		$out = array();
		foreach ( $rows as $r ) {
			$v     = isset( $vals[ (int) $r['id'] ] ) ? $vals[ (int) $r['id'] ] : array();
			$files = array();
			foreach ( $file_ids as $fid ) {
				if ( ! empty( $v[ $fid ] ) ) {
					$list  = json_decode( $v[ $fid ], true );
					$files = array_merge( $files, is_array( $list ) ? $list : array( $v[ $fid ] ) );
				}
			}
			$out[] = array( (string) $r['date_created'], $v, array_filter( array_map( 'strval', $files ) ), (string) $r['source_url'] );
		}
		return $out;
	}

	/* ------------------------------------------------------------ Running */

	/**
	 * Convert a source form.
	 *
	 * @param string $source cf7 | wpforms | gravity.
	 * @param int    $id     Source form ID.
	 * @return array|null
	 */
	public static function convert( $source, $id ) {
		if ( 'gravity' === $source ) {
			return self::gravity_convert( (int) $id );
		}
		$post = get_post( (int) $id );
		$type = array(
			'cf7'     => 'wpcf7_contact_form',
			'wpforms' => 'wpforms',
		);
		if ( ! $post || ! isset( $type[ $source ] ) || $type[ $source ] !== $post->post_type ) {
			return null;
		}
		return 'cf7' === $source ? self::cf7_convert( $post ) : self::wpforms_convert( $post );
	}

	/**
	 * Create the Criz Forms form for a source form (once; a second call returns the first result).
	 *
	 * @param string $source Source.
	 * @param int    $id     Source form ID.
	 * @return array|\WP_Error form_id, title, notes, entries (total to import, or null).
	 */
	public static function form( $source, $id ) {
		$c = self::convert( $source, $id );
		if ( ! $c ) {
			return new \WP_Error( 'crizforms_import', __( 'That form wasn\'t found.', 'criz-forms' ), array( 'status' => 404 ) );
		}
		$done = get_option( self::OPTION, array() );
		$done = is_array( $done ) ? $done : array();
		$key  = $source . ':' . (int) $id;
		if ( ! empty( $done[ $key ]['form'] ) && Forms::get( (int) $done[ $key ]['form'] ) ) {
			$form_id = (int) $done[ $key ]['form'];
		} else {
			$form_id = Forms::create( '' !== $c['title'] ? $c['title'] : self::labels()[ $source ] . ' #' . (int) $id, $c['config'] );
			if ( ! $form_id ) {
				return new \WP_Error( 'crizforms_import', __( 'The form couldn\'t be created.', 'criz-forms' ), array( 'status' => 500 ) );
			}
			$done[ $key ] = array(
				'form'    => $form_id,
				'entries' => 0,
				'at'      => time(),
			);
			update_option( self::OPTION, $done, false );
		}
		if ( 'cf7' === $source ) {
			self::cf7_remember( (int) $id, $form_id, $c['title'], $c['map'] );
		}
		$total  = null;
		$stores = null;
		if ( 'wpforms' === $source && self::table_exists( $GLOBALS['wpdb']->prefix . 'wpforms_entries' ) ) {
			$total = self::wpforms_count( (int) $id );
		} elseif ( 'gravity' === $source ) {
			$total = self::gravity_count( (int) $id );
		} elseif ( 'cf7' === $source ) {
			$stores = self::cf7_store_counts( (int) $id );
			$found  = array_filter( $stores, 'is_int' );
			$total  = $found ? max( $found ) : null;
		}
		$out = array(
			'form_id'      => $form_id,
			'title'        => $c['title'],
			'notes'        => $c['notes'],
			'entries'      => $total,
			'entries_done' => (int) $done[ $key ]['entries'],
		);
		if ( null !== $stores ) {
			$out['stores'] = $stores;
		}
		return $out;
	}

	/**
	 * One answer from a source entry's values.
	 *
	 * @param array $m    Map row.
	 * @param array $vals Source values.
	 * @return string|array
	 */
	private static function value( array $m, array $vals ) {
		$join = isset( $m['join'] ) ? $m['join'] : '';
		$got  = array();
		foreach ( $m['from'] as $k ) {
			if ( isset( $vals[ $k ] ) && '' !== trim( (string) $vals[ $k ] ) ) {
				$got[] = trim( (string) $vals[ $k ] );
			}
		}
		if ( 'checkbox' === $m['type'] ) {
			if ( 'json' === $join && $got ) {
				$list = json_decode( $got[0], true );
				return is_array( $list ) ? array_values( array_map( 'strval', $list ) ) : array_map( 'trim', explode( ',', $got[0] ) );
			}
			if ( 'list' === $join ) {
				return $got;
			}
			return $got ? array_values( array_filter( array_map( 'trim', preg_split( '/\r?\n/', $got[0] ) ), 'strlen' ) ) : array();
		}
		if ( 'consent' === $m['type'] ) {
			return $got ? '1' : '';
		}
		if ( 'file' === $m['type'] ) {
			return '';
		}
		return implode( '' !== $join && 'list' !== $join && 'json' !== $join ? $join : ' ', $got );
	}

	/**
	 * Clean an imported answer the way a new submission's answer is cleaned (visitors typed these).
	 *
	 * @param string       $type  Field type.
	 * @param string|array $value Value.
	 * @return string|array
	 */
	private static function clean( $type, $value ) {
		if ( is_array( $value ) ) {
			return array_values( array_filter( array_map( 'sanitize_text_field', array_map( 'strval', $value ) ), 'strlen' ) );
		}
		$value = mb_substr( (string) $value, 0, 100000 );
		switch ( $type ) {
			case 'email':
				return sanitize_email( $value );
			case 'url':
				return esc_url_raw( $value );
			case 'textarea':
				return sanitize_textarea_field( $value );
			case 'address':
				// WPForms keeps the address on several lines; Gravity Forms' parts arrive joined with commas.
				return Address::tidy( sanitize_text_field( preg_replace( '/\s*[\r\n]+\s*/', ', ', $value ) ) );
			default:
				return sanitize_text_field( $value );
		}
	}

	/**
	 * Import the next batch of entries.
	 *
	 * @param string $source Source.
	 * @param int    $id     Source form ID.
	 * @return array|\WP_Error imported (this batch), done (so far), total, finished.
	 */
	public static function entries( $source, $id, array $args = array() ) {
		global $wpdb;
		if ( 'cf7' === $source && ! empty( $args['store'] ) ) {
			return self::cf7_entries( (int) $id, $args );
		}
		$done = get_option( self::OPTION, array() );
		$key  = $source . ':' . (int) $id;
		if ( ! is_array( $done ) || empty( $done[ $key ]['form'] ) || ! Forms::get( (int) $done[ $key ]['form'] ) ) {
			return new \WP_Error( 'crizforms_import', __( 'Import the form first.', 'criz-forms' ), array( 'status' => 400 ) );
		}
		$c = self::convert( $source, $id );
		if ( 'cf7' === $source ) {
			return new \WP_Error( 'crizforms_import', __( 'Choose which plugin\'s saved entries to import: Flamingo, CFDB7 or Advanced CF7 DB.', 'criz-forms' ), array( 'status' => 400 ) );
		}
		if ( ! $c || ! in_array( $source, array( 'wpforms', 'gravity' ), true ) ) {
			return new \WP_Error( 'crizforms_import', __( 'This form has no entries to import.', 'criz-forms' ), array( 'status' => 400 ) );
		}
		$form_id = (int) $done[ $key ]['form'];
		$offset  = (int) $done[ $key ]['entries'];
		if ( 'wpforms' === $source ) {
			$total = self::wpforms_count( (int) $id );
			$batch = self::wpforms_entries( (int) $id, $offset );
		} else {
			$total    = self::gravity_count( (int) $id );
			$file_ids = array();
			foreach ( $c['map'] as $m ) {
				if ( 'file' === $m['type'] ) {
					$file_ids = array_merge( $file_ids, $m['from'] );
				}
			}
			$batch = self::gravity_entries( (int) $id, $offset, $file_ids );
		}
		$tables = Installer::tables();
		$label  = self::labels()[ $source ];
		$n      = 0;
		$target = Forms::get( $form_id );
		$tcfg   = $target ? $target['config'] : array( 'fields' => array() );
		foreach ( $batch as $b ) {
			$values  = self::mapped( $c['map'], $b[1] );
			$created = preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $b[0] ) ? $b[0] : current_time( 'mysql', true );
			$entry   = Entries::insert(
				array(
					'form_id'         => $form_id,
					'status'          => 'read',
					'email'           => Entries::email_column( $tcfg, $values ),
					'fields'          => wp_json_encode( Entries::protect( $tcfg, $values ) ),
					'files'           => '[]',
					'channel'         => 'Imported',
					'conversion_page' => isset( $b[3] ) ? esc_url_raw( (string) $b[3] ) : '',
					'attribution'     => wp_json_encode( array( 'imported' => $source ) ),
					'spam_reasons'    => '[]',
					'verification'    => 'imported',
					'consent'         => '[]',
					'created_at'      => $created,
				)
			);
			if ( $entry ) {
				++$n;
				/* translators: %s: plugin name */
				$note = sprintf( __( 'Imported from %s.', 'criz-forms' ), $label );
				if ( $b[2] ) {
					$note .= ' ' . __( 'Uploaded files (still stored by the other plugin):', 'criz-forms' ) . ' ' . implode( ' ', array_map( 'esc_url_raw', $b[2] ) );
				}
				$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$tables['notes'],
					array(
						'entry_id'   => $entry,
						'user_id'    => get_current_user_id(),
						'note'       => $note,
						'created_at' => current_time( 'mysql', true ),
					)
				);
			}
		}
		$done[ $key ]['entries'] = $offset + count( $batch );
		update_option( self::OPTION, $done, false );
		return array(
			'imported' => $n,
			'done'     => $done[ $key ]['entries'],
			'total'    => $total,
			'finished' => count( $batch ) < self::BATCH || $done[ $key ]['entries'] >= $total,
		);
	}

	/**
	 * A source entry's answers mapped to the Criz form's fields and cleaned (empty answers left out).
	 *
	 * @param array $map  Map rows.
	 * @param array $vals Source values.
	 * @return array
	 */
	private static function mapped( array $map, array $vals ) {
		$values = array();
		foreach ( $map as $m ) {
			$v = self::clean( $m['type'], self::value( $m, $vals ) );
			if ( ( is_array( $v ) && $v ) || ( ! is_array( $v ) && '' !== $v ) ) {
				$values[ $m['to'] ] = $v;
			}
		}
		return $values;
	}

	/* ------------------------------------------------------------ Contact Form 7 entries */

	/** Seconds either side of an entry's time within which another copy counts as the same submission. */
	const SAME_WINDOW = 120;

	/** Entries per batch when the form has uploads to copy. */
	const FILE_BATCH = 50;

	/**
	 * Entries each storage plugin holds for a Contact Form 7 form.
	 *
	 * @param int $cf7_id Contact Form 7 form ID.
	 * @return array<string, int|null> store => count (null = that plugin's data isn't on this site).
	 */
	public static function cf7_store_counts( $cf7_id ) {
		$out = array();
		foreach ( Switch_Stores::STORES as $store ) {
			$out[ $store ] = Switch_Stores::count( $store, (int) $cf7_id );
		}
		return $out;
	}

	/** Longest note an imported entry gets (bytes; the notes column holds 65,535). */
	const NOTE_MAX = 60000;

	/** Longest answer to a removed field kept in that note (characters). */
	const ANSWER_MAX = 2000;

	/**
	 * Import the next batch of a Contact Form 7 form's past entries from one storage plugin.
	 *
	 * Pages by source ID (new submissions arriving mid-import can't shift the pages), holds a
	 * 60-second lock per form and store, skips entries already imported from another store (same
	 * email, or the same answers, within two minutes) and copies of messages the owner marked as spam
	 * or trashed in Flamingo, and copies uploads into private storage (a link in the note when a file
	 * can't be copied).
	 *
	 * @param int   $cf7_id Contact Form 7 form ID.
	 * @param array $args   store (flamingo | cfdb7 | acf7db), channel (entries whose form was deleted,
	 *                      to bring into this form: a Flamingo channel, or the deleted form's ID in
	 *                      CFDB7 or Advanced CF7 DB).
	 * @return array|\WP_Error store, imported (this batch), done, total, duplicates, spam_skipped,
	 *                         files_copied, unreadable, files_left (so far, for this store), finished.
	 */
	private static function cf7_entries( $cf7_id, array $args ) {
		$store   = (string) $args['store'];
		$channel = isset( $args['channel'] ) ? absint( $args['channel'] ) : 0;
		if ( ! in_array( $store, Switch_Stores::STORES, true ) ) {
			return new \WP_Error( 'crizforms_import', __( 'Choose which plugin\'s saved entries to import: Flamingo, CFDB7 or Advanced CF7 DB.', 'criz-forms' ), array( 'status' => 400 ) );
		}
		$done = get_option( self::OPTION, array() );
		$done = is_array( $done ) ? $done : array();
		$key  = 'cf7:' . (int) $cf7_id;
		if ( empty( $done[ $key ]['form'] ) || ! Forms::get( (int) $done[ $key ]['form'] ) ) {
			return new \WP_Error( 'crizforms_import', __( 'Import the form first.', 'criz-forms' ), array( 'status' => 400 ) );
		}
		$c = self::convert( 'cf7', $cf7_id );
		if ( ! $c ) {
			return new \WP_Error( 'crizforms_import', __( 'That form wasn\'t found.', 'criz-forms' ), array( 'status' => 404 ) );
		}
		// Another form's entries come in through a channel only when that form is gone: asked of the
		// form itself (a site may have more forms than the import lists).
		if ( $channel && ( 'flamingo' === $store ? Switch_Stores::channel_owner( $channel ) : Switch_Stores::form_exists( $channel ) ) ) {
			return new \WP_Error( 'crizforms_import', __( 'Those entries belong to a form that still exists. Import that form and its entries instead.', 'criz-forms' ), array( 'status' => 400 ) );
		}
		if ( $channel && 'flamingo' === $store && ! in_array( $channel, array_column( Switch_Stores::flamingo_channels(), 'term_id' ), true ) ) {
			return new \WP_Error( 'crizforms_import', __( 'That Flamingo channel wasn\'t found.', 'criz-forms' ), array( 'status' => 404 ) );
		}
		$total = Switch_Stores::count( $store, $cf7_id, $channel );
		if ( null === $total ) {
			/* translators: %s: plugin name */
			return new \WP_Error( 'crizforms_import', sprintf( __( 'No entries saved by %s were found for this form.', 'criz-forms' ), Switch_Stores::labels()[ $store ] ), array( 'status' => 404 ) );
		}
		$lock = 'crizforms_import_lock_' . md5( $key . '|' . $store . '|' . $channel );
		if ( get_transient( $lock ) ) {
			return new \WP_Error( 'crizforms_import_busy', __( 'This import is already running. Try again in a minute.', 'criz-forms' ), array( 'status' => 409 ) );
		}
		set_transient( $lock, 1, MINUTE_IN_SECONDS );
		try {
			return self::cf7_batch( $cf7_id, $store, $channel, (int) $total, $c, $done, $key );
		} finally {
			delete_transient( $lock );
		}
	}

	/**
	 * One batch of cf7_entries() (runs under its lock).
	 *
	 * @param int    $cf7_id  Contact Form 7 form ID.
	 * @param string $store   Store.
	 * @param int    $channel Flamingo channel override.
	 * @param int    $total   Entries in the store.
	 * @param array  $c       Converted form.
	 * @param array  $done    Import progress option.
	 * @param string $key     "cf7:<id>".
	 * @return array
	 */
	private static function cf7_batch( $cf7_id, $store, $channel, $total, array $c, array $done, $key ) {
		global $wpdb;
		$slot    = $store . ( $channel ? ':' . $channel : '' );
		$stores  = isset( $done[ $key ]['stores'] ) && is_array( $done[ $key ]['stores'] ) ? $done[ $key ]['stores'] : array();
		$prog    = array_merge(
			array(
				'last'       => 0,
				'done'       => 0,
				'total'      => 0,
				'duplicates' => 0,
				'spam'       => 0,
				'files'      => 0,
				'unreadable' => 0,
				'files_left' => 0,
			),
			isset( $stores[ $slot ] ) && is_array( $stores[ $slot ] ) ? $stores[ $slot ] : array()
		);
		if ( 'flamingo' === $store ) {
			// The channel read, so its messages still count as imported once the form is deleted.
			$prog['term'] = $channel ? (int) $channel : Switch_Stores::flamingo_channel( $cf7_id );
		}
		$form_id = (int) $done[ $key ]['form'];
		$target  = Forms::get( $form_id );
		$tcfg    = $target ? $target['config'] : array( 'fields' => array() );
		$tags    = array();
		$files   = array();
		$to      = array();
		foreach ( $c['map'] as $m ) {
			foreach ( $m['from'] as $src ) {
				$tags[]      = $src;
				$to[ $src ] = $m['to'];
				if ( 'file' === $m['type'] ) {
					$files[] = $src;
				}
			}
		}
		$fields = array();
		foreach ( $tcfg['fields'] as $f ) {
			$fields[ $f['name'] ] = $f;
		}

		// Other stores already imported for this form: check each entry against what they brought in.
		$others   = false;
		$flamingo = array();
		foreach ( $stores as $s => $p ) {
			if ( $s !== $slot && is_array( $p ) && ! empty( $p['done'] ) ) {
				$others = true;
			}
			if ( 0 === strpos( (string) $s, 'flamingo' ) && is_array( $p ) && ( ! empty( $p['done'] ) || ! empty( $p['last'] ) ) ) {
				$flamingo[] = false === strpos( (string) $s, ':' ) ? 0 : (int) substr( (string) $s, 9 );
			}
		}
		$check_flagged = 'flamingo' !== $store && $flamingo;

		$limit = $files && 'flamingo' !== $store ? self::FILE_BATCH : self::BATCH;
		$rows  = Switch_Stores::batch( $store, $cf7_id, (int) $prog['last'], $limit, $tags, $files, $channel );
		$label = Switch_Stores::labels()[ $store ];
		$t     = Installer::tables();
		$stats = array(
			'imported'   => 0,
			'duplicates' => 0,
			'spam'       => 0,
			'files'      => 0,
			'unreadable' => 0,
			'files_left' => 0,
		);
		foreach ( $rows as $row ) {
			$prog['last'] = max( (int) $prog['last'], (int) $row['id'] );
			if ( ! empty( $row['unreadable'] ) ) {
				++$stats['unreadable']; // Nothing could be read: counted, not imported as an empty entry.
				continue;
			}
			$values       = self::mapped( $c['map'], $row['values'] );
			$created      = preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $row['created'] ) ? $row['created'] : current_time( 'mysql', true );
			if ( $others && self::cf7_seen( $form_id, $tcfg, $values, $created, $slot ) ) {
				++$stats['duplicates'];
				continue;
			}
			if ( $check_flagged && self::cf7_flagged( $cf7_id, $flamingo, $c['map'], $tags, $tcfg, $values, $created ) ) {
				++$stats['spam'];
				continue;
			}
			// Uploads: copied into private storage; anything that can't be copied is linked in the note.
			$stored = array();
			$links  = array();
			foreach ( $row['files'] as $tag => $list ) {
				$name   = isset( $to[ $tag ] ) ? $to[ $tag ] : '';
				$field  = isset( $fields[ $name ] ) ? $fields[ $name ] : array();
				$accept = ! empty( $field['accept'] ) ? array_filter( array_map( 'trim', explode( ',', str_replace( '.', '', strtolower( (string) $field['accept'] ) ) ) ) ) : array();
				$max    = ( ! empty( $field['max_size_mb'] ) ? (int) $field['max_size_mb'] : 10 ) * MB_IN_BYTES;
				foreach ( $list as $file ) {
					$copy = '' !== $name && '' !== $file['path'] ? Uploads::import_copy( $file['path'], Switch_Stores::files_dir( $store ), $file['name'], $accept, $max ) : null;
					if ( $copy ) {
						$stored[ $name ][] = $copy;
						++$stats['files'];
					} else {
						++$stats['files_left'];
						if ( '' !== $file['url'] ) {
							$links[] = $file['url'];
						}
					}
				}
			}
			foreach ( isset( $row['other_files'] ) ? (array) $row['other_files'] : array() as $url ) {
				++$stats['files_left'];
				$links[] = (string) $url;
			}
			$ip    = filter_var( $row['ip'], FILTER_VALIDATE_IP ) ? Privacy::ip_for_storage( $row['ip'] ) : '';
			$entry = Entries::insert(
				array(
					'form_id'         => $form_id,
					'status'          => 'read',
					'email'           => Entries::email_column( $tcfg, $values ),
					'fields'          => wp_json_encode( Entries::protect( $tcfg, $values ) ),
					'files'           => wp_json_encode( $stored ? $stored : array() ),
					'channel'         => 'Imported',
					'conversion_page' => esc_url_raw( (string) $row['page'] ),
					'attribution'     => wp_json_encode(
						array(
							'imported' => 'cf7',
							'store'    => $slot,
							'id'       => (int) $row['id'],
						)
					),
					'spam_reasons'    => '[]',
					'verification'    => 'imported',
					'consent'         => '[]',
					'ip'              => (string) $ip,
					'user_agent'      => mb_substr( sanitize_text_field( (string) $row['ua'] ), 0, 255 ),
					'created_at'      => $created,
				)
			);
			if ( ! $entry ) {
				continue;
			}
			++$stats['imported'];
			/* translators: 1: plugin name, 2: entry number in that plugin */
			$note = sprintf( __( 'Imported from %1$s #%2$d.', 'criz-forms' ), $label, (int) $row['id'] );
			foreach ( $row['not_kept'] as $tag ) {
				$name  = isset( $to[ $tag ] ) ? $to[ $tag ] : '';
				$title = isset( $fields[ $name ]['label'] ) ? $fields[ $name ]['label'] : $tag;
				/* translators: 1: field label, 2: plugin name */
				$note .= ' ' . sprintf( __( 'A file was attached to "%1$s", but %2$s didn\'t keep it.', 'criz-forms' ), $title, $label );
			}
			if ( $links ) {
				$note .= ' ' . __( 'Uploaded files (still stored by the other plugin):', 'criz-forms' ) . ' ' . implode( ' ', array_map( 'esc_url_raw', $links ) );
			}
			$other = array();
			foreach ( isset( $row['other'] ) ? (array) $row['other'] : array() as $k => $v ) {
				$v = self::clean( 'textarea', $v );
				if ( '' !== $v ) {
					$other[] = sanitize_text_field( (string) $k ) . ': ' . ( mb_strlen( $v ) > self::ANSWER_MAX ? mb_substr( $v, 0, self::ANSWER_MAX ) . '…' : $v );
				}
			}
			$row_note = array(
				'entry_id'   => $entry,
				'user_id'    => get_current_user_id(),
				'note'       => self::import_note( $note, $other ),
				'created_at' => current_time( 'mysql', true ),
			);
			// WordPress refuses a value its column can't hold (and says nothing). If the note is refused,
			// keep at least where the entry came from and its upload links.
			if ( false === $wpdb->insert( $t['notes'], $row_note ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$row_note['note'] = self::import_note( $note, $other ? array( '' ) : array(), 16000 );
				$wpdb->insert( $t['notes'], $row_note ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		}

		$prog['done']       += $stats['imported'];
		$prog['duplicates'] += $stats['duplicates'];
		$prog['spam']       += $stats['spam'];
		$prog['files']      += $stats['files'];
		$prog['unreadable'] += $stats['unreadable'];
		$prog['files_left'] += $stats['files_left'];
		$prog['total']       = $total;
		$stores[ $slot ]     = $prog;
		$done                = get_option( self::OPTION, array() ); // Re-read: another form's import may have saved meanwhile.
		$done                = is_array( $done ) ? $done : array();
		$done[ $key ]['stores']  = $stores;
		$done[ $key ]['entries'] = array_sum( array_map( function ( $p ) { return is_array( $p ) && isset( $p['done'] ) ? (int) $p['done'] : 0; }, $stores ) );
		update_option( self::OPTION, $done, false );
		return array(
			'store'        => $store,
			'imported'     => $stats['imported'],
			'done'         => (int) $prog['done'],
			'total'        => $total,
			'duplicates'   => (int) $prog['duplicates'],
			'spam_skipped' => (int) $prog['spam'],
			'files_copied' => (int) $prog['files'],
			'unreadable'   => (int) $prog['unreadable'],
			'files_left'   => (int) $prog['files_left'],
			'finished'     => count( $rows ) < $limit,
		);
	}

	/**
	 * An imported entry's note, kept within what its column holds: where it came from (and its upload
	 * links), then the answers to fields the form no longer has, one per line, while they fit; the
	 * rest is cut with "(more answers not shown)".
	 *
	 * @param string   $base  "Imported from …" and the links.
	 * @param string[] $other Answers ("name: answer"), already capped. A single '' means "some were
	 *                        left out" (the note's retry, with no room for them).
	 * @param int      $max   Most bytes.
	 * @return string
	 */
	private static function import_note( $base, array $other, $max = self::NOTE_MAX ) {
		$more = "\n" . __( '(more answers not shown)', 'criz-forms' );
		$room = $max - strlen( $more ) - 4;
		$note = strlen( $base ) > $room ? mb_strcut( $base, 0, $room ) . '…' : $base;
		if ( ! $other ) {
			return $note;
		}
		if ( array( '' ) === $other ) {
			return $note . "\n" . $more;
		}
		$note .= "\n\n" . __( 'Other answers (to fields the form no longer has):', 'criz-forms' );
		foreach ( $other as $line ) {
			if ( strlen( $note ) + 1 + strlen( $line ) > $room ) {
				return $note . $more;
			}
			$note .= "\n" . $line;
		}
		return $note;
	}

	/**
	 * Undo an entry import for a Contact Form 7 form: delete the entries it imported (verification
	 * "imported" only, with their copied files and notes) in batches, then reset its progress so it
	 * can be run again. Entries that came in by any other route are untouched.
	 *
	 * @param int $cf7_id Contact Form 7 form ID.
	 * @return array|\WP_Error removed (this batch), finished.
	 */
	public static function cf7_remove( $cf7_id ) {
		global $wpdb;
		$done = get_option( self::OPTION, array() );
		$done = is_array( $done ) ? $done : array();
		$key  = 'cf7:' . (int) $cf7_id;
		if ( empty( $done[ $key ]['form'] ) ) {
			return new \WP_Error( 'crizforms_import', __( 'That form wasn\'t imported.', 'criz-forms' ), array( 'status' => 404 ) );
		}
		$form_id = (int) $done[ $key ]['form'];
		$table   = Installer::tables()['entries'];
		$rows    = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, files FROM %i WHERE form_id = %d AND verification = %s ORDER BY id ASC LIMIT %d', $table, $form_id, 'imported', self::BATCH ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$n       = 0;
		foreach ( $rows as $r ) {
			Uploads::delete( (array) json_decode( (string) $r['files'], true ) ); // Copies we made, whatever the "delete files" setting.
			if ( Entries::delete( (int) $r['id'] ) ) {
				++$n;
			}
		}
		$finished = count( $rows ) < self::BATCH;
		if ( $finished ) {
			$done                    = get_option( self::OPTION, array() );
			$done[ $key ]['stores']  = array();
			$done[ $key ]['entries'] = 0;
			update_option( self::OPTION, $done, false );
		}
		return array(
			'removed'  => $n,
			'finished' => $finished,
		);
	}

	/**
	 * Whether an entry from another store already brought in this submission: the same form, within
	 * two minutes, with the same email address or the same answers.
	 *
	 * @param int    $form_id Criz form.
	 * @param array  $tcfg    Its config.
	 * @param array  $values  This entry's cleaned answers.
	 * @param string $created UTC.
	 * @param string $slot    This store (entries it imported itself aren't compared).
	 * @return bool
	 */
	private static function cf7_seen( $form_id, array $tcfg, array $values, $created, $slot ) {
		global $wpdb;
		$at   = strtotime( $created . ' UTC' );
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, email, fields, attribution FROM %i WHERE form_id = %d AND verification = %s AND created_at BETWEEN %s AND %s LIMIT 50', Installer::tables()['entries'], (int) $form_id, 'imported', gmdate( 'Y-m-d H:i:s', $at - self::SAME_WINDOW ), gmdate( 'Y-m-d H:i:s', $at + self::SAME_WINDOW ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( ! $rows ) {
			return false;
		}
		$email = Entries::email_column( $tcfg, $values );
		$print = self::fingerprint( $tcfg, $values );
		foreach ( $rows as $r ) {
			$a = json_decode( (string) $r['attribution'], true );
			if ( is_array( $a ) && isset( $a['store'] ) && $a['store'] === $slot ) {
				continue;
			}
			if ( ( '' !== $email && $email === (string) $r['email'] ) || $print === self::fingerprint( $tcfg, Entries::values( $r ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a submission is one the owner marked as spam or trashed in Flamingo (its copy in CFDB7
	 * or Advanced CF7 DB carries no such mark).
	 *
	 * @param int    $cf7_id   Contact Form 7 form ID.
	 * @param int[]  $channels Flamingo channels imported for this form (0 = the form's own).
	 * @param array  $map      Map rows.
	 * @param array  $tags     Tag names.
	 * @param array  $tcfg     Criz form config.
	 * @param array  $values   Cleaned answers.
	 * @param string $created  UTC.
	 * @return bool
	 */
	private static function cf7_flagged( $cf7_id, array $channels, array $map, array $tags, array $tcfg, array $values, $created ) {
		$at    = strtotime( $created . ' UTC' );
		$from  = gmdate( 'Y-m-d H:i:s', $at - self::SAME_WINDOW );
		$to    = gmdate( 'Y-m-d H:i:s', $at + self::SAME_WINDOW );
		$email = Entries::email_column( $tcfg, $values );
		$print = self::fingerprint( $tcfg, $values );
		foreach ( array_unique( $channels ) as $ch ) {
			foreach ( Switch_Stores::flamingo_flagged( $cf7_id, $from, $to, $tags, $ch ) as $row ) {
				$v = self::mapped( $map, $row['values'] );
				if ( ( '' !== $email && Entries::email_column( $tcfg, $v ) === $email ) || self::fingerprint( $tcfg, $v ) === $print ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * The answers reduced to what every store keeps the same way (no markup, entities, backslashes,
	 * line-ending or spacing differences; uploads left out), for spotting one submission saved twice.
	 *
	 * @param array $tcfg   Form config.
	 * @param array $values Answers.
	 * @return string
	 */
	private static function fingerprint( array $tcfg, array $values ) {
		$skip = array();
		foreach ( $tcfg['fields'] as $f ) {
			if ( 'file' === $f['type'] ) {
				$skip[ $f['name'] ] = true;
			}
		}
		$out = array();
		foreach ( $values as $k => $v ) {
			if ( isset( $skip[ $k ] ) ) {
				continue;
			}
			$v = is_array( $v ) ? implode( "\n", $v ) : (string) $v;
			$v = wp_strip_all_tags( html_entity_decode( $v, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			$v = mb_strtolower( trim( preg_replace( '/\s+/u', ' ', str_replace( '\\', '', $v ) ) ) );
			if ( '' !== $v ) {
				$out[ $k ] = $v;
			}
		}
		ksort( $out );
		return md5( (string) wp_json_encode( $out ) );
	}
}
