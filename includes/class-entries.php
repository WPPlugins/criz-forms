<?php
/**
 * Entry storage and queries (custom, indexed tables).
 *
 * @package CrizForms
 */

namespace CrizForms;

defined( 'ABSPATH' ) || exit;

final class Entries {

	const STATUSES = array( 'new', 'read', 'archived', 'spam' );

	/**
	 * Insert an entry. Returns the new ID or 0. created_at is now (UTC) unless the row brings its own
	 * (imported entries keep their original date).
	 *
	 * @param array $row Column => value.
	 * @return int
	 */
	public static function insert( array $row ) {
		global $wpdb;
		$now               = current_time( 'mysql', true );
		$row['created_at'] = isset( $row['created_at'] ) && preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $row['created_at'] ) ? $row['created_at'] : $now;
		$row['updated_at'] = $now;
		$ok                = $wpdb->insert( Installer::tables()['entries'], $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Raw row.
	 *
	 * @param int $id ID.
	 * @return array|null
	 */
	public static function get_raw( $id ) {
		global $wpdb;
		$table = Installer::tables()['entries'];
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d", $table, (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $row ? $row : null;
	}

	/**
	 * Decoded field values (encrypted values decrypted).
	 *
	 * @param array $row Raw row.
	 * @return array
	 */
	public static function values( array $row ) {
		$values = json_decode( (string) $row['fields'], true );
		$values = is_array( $values ) ? $values : array();
		foreach ( $values as $k => $v ) {
			if ( Crypto::is_encrypted( $v ) ) {
				$values[ $k ] = Crypto::decrypt( $v );
			}
		}
		return $values;
	}

	/**
	 * Full entry for the admin detail pane.
	 *
	 * @param int $id ID.
	 * @return array|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$row = self::get_raw( $id );
		if ( ! $row ) {
			return null;
		}
		$form   = Forms::get( $row['form_id'] );
		$values = self::values( $row );
		$fields = array();
		$known  = array();
		if ( $form ) {
			foreach ( $form['config']['fields'] as $field ) {
				if ( 'file' === $field['type'] || Forms::is_layout( $field ) || ! array_key_exists( $field['name'], $values ) ) {
					continue;
				}
				$known[ $field['name'] ] = true;
				$item                    = array(
					'name'      => $field['name'],
					'label'     => $field['label'],
					'type'      => $field['type'],
					'value'     => self::display_value( $field, $values[ $field['name'] ] ),
					'encrypted' => ! empty( $field['encrypt'] ),
				);
				if ( 'address' === $field['type'] && '' !== $item['value'] ) {
					$item['lines'] = Address::lines( $item['value'] );
					$item['map']   = Address::map_url( $item['value'] );
				}
				$fields[] = $item;
			}
		}
		foreach ( $values as $name => $value ) {
			if ( ! isset( $known[ $name ] ) ) {
				$fields[] = array(
					'name'      => $name,
					'label'     => $name,
					'type'      => 'text',
					'value'     => is_array( $value ) ? implode( ', ', $value ) : (string) $value,
					'encrypted' => false,
				);
			}
		}

		$files = array();
		foreach ( (array) json_decode( (string) $row['files'], true ) as $name => $list ) {
			foreach ( (array) $list as $file ) {
				$files[] = array(
					'field'    => $name,
					'original' => $file['original'],
					'size'     => (int) $file['size'],
					'url'      => Uploads::download_url( $row['id'], $file['key'] ),
				);
			}
		}

		$mail  = Installer::tables()['mail'];
		$notes = Installer::tables()['notes'];
		$log   = $wpdb->get_results( $wpdb->prepare( "SELECT id, notification_id, recipient, subject, status, attempts, error, created_at, last_attempt_at FROM %i WHERE entry_id = %d ORDER BY id DESC", $mail, $row['id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$note_rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, user_id, note, created_at FROM %i WHERE entry_id = %d ORDER BY id ASC", $notes, $row['id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$data = array_merge(
			self::summary( $row, $form ? $form['title'] : '' ),
			array(
				'fields'          => $fields,
				'files'           => $files,
				'attribution'     => json_decode( (string) $row['attribution'], true ),
				'landing_page'    => $row['landing_page'],
				'referrer'        => $row['referrer'],
				'conversion_page' => $row['conversion_page'],
				'confirmation'    => $row['confirmation'],
				'spam_reasons'    => json_decode( (string) $row['spam_reasons'], true ),
				'verification'    => $row['verification'],
				'consent'         => json_decode( (string) $row['consent'], true ),
				'ip'              => $row['ip'],
				'user_agent'      => $row['user_agent'],
				'pdf_url'         => Pdf::url( (int) $row['id'] ),
				'history'         => self::history( $row ),
				'mail_log'        => array_map(
					function ( $l ) {
						$l['created_at']      = self::iso( $l['created_at'] );
						$l['last_attempt_at'] = $l['last_attempt_at'] ? self::iso( $l['last_attempt_at'] ) : null;
						return $l;
					},
					(array) $log
				),
				'notes'           => array_map(
					function ( $n ) {
						$user = get_userdata( (int) $n['user_id'] );
						return array(
							'id'         => (int) $n['id'],
							'author'     => $user ? $user->display_name : __( 'Someone', 'criz-forms' ),
							'note'       => $n['note'],
							'created_at' => self::iso( $n['created_at'] ),
						);
					},
					(array) $note_rows
				),
			)
		);

		/**
		 * An entry as the admin screens see it. Add-ons add their own data (Pro: the CRM log).
		 *
		 * @param array $data Entry.
		 * @param array $row  Raw row.
		 */
		$extra = apply_filters( 'crizforms_entry_admin', $data, $row );
		return is_array( $extra ) ? array_merge( $extra, $data ) : $data;
	}

	/**
	 * Entries that count toward a form's limit: not spam, not imported, since a time (UTC) if given.
	 *
	 * @param int    $form_id Form.
	 * @param string $since   UTC "Y-m-d H:i:s", or ''.
	 * @return int
	 */
	public static function count_real( $form_id, $since = '' ) {
		global $wpdb;
		$t = Installer::tables()['entries'];
		if ( '' !== $since ) {
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE form_id = %d AND status <> 'spam' AND channel <> 'Imported' AND created_at >= %s", $t, (int) $form_id, $since ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE form_id = %d AND status <> 'spam' AND channel <> 'Imported'", $t, (int) $form_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Other entries from the same email address, across all forms (spam left out), newest first.
	 *
	 * @param array $row   Raw entry.
	 * @param int   $limit Most to return.
	 * @return array{total:int, items:array[]}
	 */
	public static function history( array $row, $limit = 10 ) {
		global $wpdb;
		$email = trim( (string) $row['email'] );
		$out   = array(
			'total' => 0,
			'items' => array(),
		);
		if ( '' === $email ) {
			return $out;
		}
		$t     = Installer::tables()['entries'];
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE email = %s AND id <> %d AND status <> 'spam'", $t, $email, (int) $row['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $total ) {
			return $out;
		}
		$rows   = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE email = %s AND id <> %d AND status <> 'spam' ORDER BY created_at DESC, id DESC LIMIT %d", $t, $email, (int) $row['id'], max( 1, (int) $limit ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$titles = array();
		$items  = array();
		foreach ( $rows as $r ) {
			$fid = (int) $r['form_id'];
			if ( ! isset( $titles[ $fid ] ) ) {
				$f              = Forms::get( $fid );
				$titles[ $fid ] = $f ? $f['title'] : __( '(deleted form)', 'criz-forms' );
			}
			$items[] = self::summary( $r, $titles[ $fid ] );
		}
		/** This filter is documented in Entries::query(). */
		$out['items'] = (array) apply_filters( 'crizforms_entries_list', $items );
		$out['total'] = $total;
		return $out;
	}

	/**
	 * One list row.
	 *
	 * @param array  $row        Raw row.
	 * @param string $form_title Form title.
	 * @return array
	 */
	public static function summary( array $row, $form_title ) {
		$values = self::values( $row );
		$name   = '';
		foreach ( array( 'name', 'full_name', 'your_name' ) as $key ) {
			if ( ! empty( $values[ $key ] ) && is_string( $values[ $key ] ) ) {
				$name = $values[ $key ];
				break;
			}
		}
		if ( ! $name && ( ! empty( $values['first_name'] ) || ! empty( $values['last_name'] ) ) ) {
			$name = trim( ( isset( $values['first_name'] ) ? $values['first_name'] : '' ) . ' ' . ( isset( $values['last_name'] ) ? $values['last_name'] : '' ) );
		}
		$snippet = '';
		foreach ( array( 'message', 'comments', 'details', 'enquiry', 'inquiry' ) as $key ) {
			if ( ! empty( $values[ $key ] ) && is_string( $values[ $key ] ) ) {
				$snippet = $values[ $key ];
				break;
			}
		}
		if ( ! $snippet ) {
			foreach ( $values as $key => $v ) {
				if ( is_string( $v ) && mb_strlen( $v ) > 20 && strtolower( $v ) !== strtolower( (string) $row['email'] ) && ! is_email( $v ) ) {
					$snippet = $v;
					break;
				}
			}
		}
		return array(
			'id'           => (int) $row['id'],
			'form_id'      => (int) $row['form_id'],
			'form_title'   => $form_title,
			'status'       => $row['status'],
			'starred'      => (bool) $row['starred'],
			'name'         => $name,
			'email'        => self::shown_email( $row, $values ),
			'snippet'      => mb_substr( preg_replace( '/\s+/', ' ', (string) $snippet ), 0, 140 ),
			'channel'      => $row['channel'],
			'source'       => $row['last_source'],
			'medium'       => $row['last_medium'],
			'campaign'     => $row['last_campaign'],
			'first_source' => $row['first_source'],
			'first_medium' => $row['first_medium'],
			'spam_score'   => (int) $row['spam_score'],
			// Spam that only failed technical checks: probably a real person (see SpamWatch).
			'suspect'      => 'spam' === $row['status'] && isset( $row['spam_reasons'] ) && SpamWatch::is_suspect( (string) $row['spam_reasons'] ),
			'created_at'   => self::iso( $row['created_at'] ),
		);
	}

	/**
	 * Admin list query.
	 *
	 * @param array $args { view, form_id, channel, search, page, per_page }.
	 * @return array{items:array,total:int,counts:array}
	 */
	public static function query( array $args ) {
		global $wpdb;
		$table = Installer::tables()['entries'];
		list( $where, $params ) = self::where( $args );

		$per_page = max( 1, min( 200, isset( $args['per_page'] ) ? (int) $args['per_page'] : 50 ) );
		$page     = max( 1, isset( $args['page'] ) ? (int) $args['page'] : 1 );
		$offset   = ( $page - 1 ) * $per_page;

		// where() returns only fixed SQL with placeholders; every value is in $params.
		$sql_where = $where ? 'WHERE ' . implode( ' AND ', $where ) : '';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i {$sql_where}", array_merge( array( $table ), $params ) ) );
		$rows  = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM %i {$sql_where} ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d", array_merge( array( $table ), $params, array( $per_page, $offset ) ) ),
			ARRAY_A
		);
		// phpcs:enable

		$titles = array();
		foreach ( Forms::all() as $f ) {
			$titles[ $f['id'] ] = $f['title'];
		}
		$items = array();
		foreach ( (array) $rows as $row ) {
			$items[] = self::summary( $row, isset( $titles[ $row['form_id'] ] ) ? $titles[ $row['form_id'] ] : __( '(deleted form)', 'criz-forms' ) );
		}
		/**
		 * Add data to the inbox list's items in one go (e.g. Pro's pipeline stage).
		 *
		 * @param array[] $items Summaries.
		 */
		$items = (array) apply_filters( 'crizforms_entries_list', $items );
		return array(
			'items'  => $items,
			'total'  => $total,
			'counts' => self::counts( isset( $args['form_id'] ) ? (int) $args['form_id'] : 0 ),
		);
	}

	/**
	 * WHERE clauses for a list query.
	 *
	 * @param array $args Args.
	 * @return array{0:string[],1:array}
	 */
	public static function where( array $args ) {
		global $wpdb;
		$where  = array();
		$params = array();
		$view   = isset( $args['view'] ) ? $args['view'] : 'inbox';
		switch ( $view ) {
			case 'unread':
				$where[] = "status = 'new'";
				break;
			case 'starred':
				$where[] = "starred = 1 AND status <> 'spam'";
				break;
			case 'archived':
				$where[] = "status = 'archived'";
				break;
			case 'spam':
				$where[] = "status = 'spam'";
				break;
			case 'all':
				$where[] = "status <> 'spam'";
				break;
			case 'everything':
				break;
			default:
				$where[] = "status IN ('new','read')";
		}
		// Date range (UTC "Y-m-d H:i:s", inclusive).
		foreach ( array( 'from' => '>=', 'to' => '<=' ) as $key => $op ) {
			if ( ! empty( $args[ $key ] ) && preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $args[ $key ] ) ) {
				$where[]  = 'created_at ' . $op . ' %s';
				$params[] = (string) $args[ $key ];
			}
		}
		if ( ! empty( $args['form_id'] ) ) {
			$where[]  = 'form_id = %d';
			$params[] = (int) $args['form_id'];
		}
		if ( ! empty( $args['channel'] ) ) {
			$where[]  = 'channel = %s';
			$params[] = (string) $args['channel'];
		}
		if ( ! empty( $args['search'] ) ) {
			$like     = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
			$where[]  = '(fields LIKE %s OR email LIKE %s OR last_source LIKE %s OR last_campaign LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}
		// Only entries saved after this one (the inbox's "new entries" check).
		if ( ! empty( $args['after'] ) ) {
			$where[]  = 'id > %d';
			$params[] = absint( $args['after'] );
		}
		if ( ! empty( $args['ids'] ) && is_array( $args['ids'] ) ) {
			$ids     = array_map( 'absint', $args['ids'] );
			$where[] = 'id IN (' . implode( ',', $ids ? $ids : array( 0 ) ) . ')';
		}
		// Always at least one placeholder, so every query using these goes through $wpdb->prepare().
		if ( ! $params ) {
			$where[]  = '1 = %d';
			$params[] = 1;
		}
		return array( $where, $params );
	}

	/**
	 * Raw rows for export.
	 *
	 * @param array $args Query args.
	 * @return array
	 */
	public static function export_rows( array $args ) {
		global $wpdb;
		$table = Installer::tables()['entries'];
		list( $where, $params ) = self::where( $args );
		$sql = 'SELECT * FROM %i ' . ( $where ? 'WHERE ' . implode( ' AND ', $where ) : '' ) . ' ORDER BY created_at DESC LIMIT 50000'; // where() returns only fixed SQL with placeholders.
		return (array) $wpdb->get_results( $wpdb->prepare( $sql, array_merge( array( $table ), $params ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	/**
	 * Entry IDs matching export filters (one PDF of many entries).
	 *
	 * @param array  $args  Query args (as Export::args() returns them).
	 * @param int    $limit Most IDs to return.
	 * @param string $order ASC (oldest first) | DESC.
	 * @return int[]
	 */
	public static function ids( array $args, $limit = 500, $order = 'ASC' ) {
		global $wpdb;
		$table = Installer::tables()['entries'];
		list( $where, $params ) = self::where( $args );
		$sql = 'SELECT id FROM %i ' . ( $where ? 'WHERE ' . implode( ' AND ', $where ) : '' ) . ' ORDER BY created_at ' . ( 'DESC' === $order ? 'DESC' : 'ASC' ) . ', id ' . ( 'DESC' === $order ? 'DESC' : 'ASC' ) . ' LIMIT ' . max( 1, (int) $limit );
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, array_merge( array( $table ), $params ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	/**
	 * How many entries match a list query (no rows loaded).
	 *
	 * @param array $args Query args, as for query() (plus `after`).
	 * @return int
	 */
	public static function count( array $args ) {
		global $wpdb;
		$table = Installer::tables()['entries'];
		list( $where, $params ) = self::where( $args );
		$sql_where = 'WHERE ' . implode( ' AND ', $where ); // where() returns only fixed SQL with placeholders.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$n = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i {$sql_where}", array_merge( array( $table ), $params ) ) );
		// phpcs:enable
		return $n;
	}

	/**
	 * The newest entry ID and the site-wide unread count, for the inbox's "new entries" check
	 * and the unread number in the admin menu.
	 *
	 * @return array{latest:int,unread:int}
	 */
	public static function pulse() {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT MAX(id) AS latest, SUM(status = 'new') AS unread FROM %i", Installer::tables()['entries'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return array(
			'latest' => $row ? (int) $row['latest'] : 0,
			'unread' => $row ? (int) $row['unread'] : 0,
		);
	}

	/**
	 * Counts per view.
	 *
	 * @param int $form_id Optional form filter.
	 * @return array
	 */
	public static function counts( $form_id = 0 ) {
		global $wpdb;
		$table = Installer::tables()['entries'];
		$row   = $form_id
			? $wpdb->get_row( $wpdb->prepare( "SELECT SUM(status IN ('new','read')) AS inbox, SUM(status = 'new') AS unread, SUM(starred = 1 AND status <> 'spam') AS starred, SUM(status = 'archived') AS archived, SUM(status = 'spam') AS spam FROM %i WHERE form_id = %d", $table, (int) $form_id ), ARRAY_A ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			: $wpdb->get_row( $wpdb->prepare( "SELECT SUM(status IN ('new','read')) AS inbox, SUM(status = 'new') AS unread, SUM(starred = 1 AND status <> 'spam') AS starred, SUM(status = 'archived') AS archived, SUM(status = 'spam') AS spam FROM %i", $table ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return array_map( 'intval', $row ? $row : array( 'inbox' => 0, 'unread' => 0, 'starred' => 0, 'archived' => 0, 'spam' => 0 ) );
	}

	/**
	 * Totals per form (non-spam) and unread.
	 *
	 * @return array form_id => { total, unread }
	 */
	public static function counts_by_form() {
		global $wpdb;
		$table = Installer::tables()['entries'];
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT form_id, SUM(status <> 'spam') AS total, SUM(status = 'new') AS unread FROM %i GROUP BY form_id", $table ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$out   = array();
		foreach ( (array) $rows as $r ) {
			$out[ (int) $r['form_id'] ] = array(
				'total'  => (int) $r['total'],
				'unread' => (int) $r['unread'],
			);
		}
		return $out;
	}

	/**
	 * Update status / starred.
	 *
	 * @param int   $id   ID.
	 * @param array $data { status?, starred? }.
	 * @return bool
	 */
	public static function update( $id, array $data ) {
		global $wpdb;
		$set = array();
		if ( isset( $data['status'] ) && in_array( $data['status'], self::STATUSES, true ) ) {
			$set['status'] = $data['status'];
		}
		if ( isset( $data['starred'] ) ) {
			$set['starred'] = $data['starred'] ? 1 : 0;
		}
		if ( ! $set ) {
			return false;
		}
		$set['updated_at'] = current_time( 'mysql', true );
		return false !== $wpdb->update( Installer::tables()['entries'], $set, array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Permanently delete an entry with its files, notes and mail log.
	 *
	 * @param int $id ID.
	 * @return bool
	 */
	public static function delete( $id ) {
		global $wpdb;
		$row = self::get_raw( $id );
		if ( ! $row ) {
			return false;
		}
		if ( Settings::get( 'privacy.delete_files', true ) ) {
			Uploads::delete( (array) json_decode( (string) $row['files'], true ) );
		}
		$t = Installer::tables();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( $t['notes'], array( 'entry_id' => (int) $id ) );
		$wpdb->delete( $t['mail'], array( 'entry_id' => (int) $id ) );
		$ok = $wpdb->delete( $t['entries'], array( 'id' => (int) $id ) );
		// phpcs:enable
		if ( $ok ) {
			/**
			 * An entry was deleted. Add-ons delete what they stored about it (Pro: the CRM log).
			 *
			 * @param int $entry_id Entry.
			 */
			do_action( 'crizforms_entry_deleted', (int) $id );
		}
		return (bool) $ok;
	}

	/**
	 * Add an internal note.
	 *
	 * @param int    $id   Entry.
	 * @param string $note Text.
	 * @return int Note ID.
	 */
	public static function add_note( $id, $note ) {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Installer::tables()['notes'],
			array(
				'entry_id'   => (int) $id,
				'user_id'    => get_current_user_id(),
				'note'       => mb_substr( sanitize_textarea_field( $note ), 0, 5000 ),
				'created_at' => current_time( 'mysql', true ),
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Has this email already submitted this form (non-spam)?
	 *
	 * @param int    $form_id Form.
	 * @param string $email   Email.
	 * @return bool
	 */
	public static function email_exists( $form_id, $email ) {
		global $wpdb;
		$table = Installer::tables()['entries'];
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE form_id = %d AND email IN (%s, %s) AND status <> 'spam' LIMIT 1", $table, (int) $form_id, strtolower( trim( $email ) ), self::email_key( $email ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Entry IDs for an email address (privacy export/erase).
	 *
	 * @param string $email Email.
	 * @return int[]
	 */
	public static function ids_by_email( $email ) {
		global $wpdb;
		$table = Installer::tables()['entries'];
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE email IN (%s, %s) ORDER BY id ASC", $table, strtolower( trim( $email ) ), self::email_key( $email ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * The entries.email value for an address typed into a field set to "Encrypt in database": a
	 * keyed hash, so the address isn't stored in plain text but the entry can still be found by it
	 * (privacy requests, one entry per email, the person's other entries).
	 *
	 * @param string $email Email.
	 * @return string
	 */
	public static function email_key( $email ) {
		return '#' . Crypto::sign( 'entry-email|' . strtolower( trim( (string) $email ) ) );
	}

	/**
	 * What goes in entries.email: the first email address answered in a field that isn't encrypted,
	 * else a keyed hash of the first encrypted one.
	 *
	 * @param array $config Form config.
	 * @param array $values Plain values.
	 * @return string
	 */
	public static function email_column( array $config, array $values ) {
		$hidden = '';
		foreach ( $config['fields'] as $f ) {
			if ( 'email' !== $f['type'] || empty( $values[ $f['name'] ] ) || ! is_string( $values[ $f['name'] ] ) ) {
				continue;
			}
			$e = strtolower( trim( $values[ $f['name'] ] ) );
			if ( empty( $f['encrypt'] ) ) {
				return mb_substr( $e, 0, 190 );
			}
			if ( '' === $hidden ) {
				$hidden = self::email_key( $e );
			}
		}
		return $hidden;
	}

	/**
	 * Values as stored: answers in fields set to "Encrypt in database" encrypted.
	 *
	 * @param array $config Form config.
	 * @param array $values Plain values.
	 * @return array
	 */
	public static function protect( array $config, array $values ) {
		foreach ( $config['fields'] as $field ) {
			if ( ! isset( $values[ $field['name'] ] ) ) {
				continue;
			}
			$value = $values[ $field['name'] ];
			if ( ! empty( $field['encrypt'] ) ) {
				// Always encrypted, even text that already looks encrypted: decrypting it later gives back
				// exactly what was sent, never what a pasted copy of a stored secret once held.
				$plain                    = is_array( $value ) ? implode( ', ', $value ) : (string) $value;
				$values[ $field['name'] ] = Crypto::encrypt( $plain );
			} elseif ( Crypto::is_encrypted( $value ) ) {
				// An ordinary answer that looks like one of this site's encrypted values (pasted from a
				// leaked copy of the database) is wrapped, so it's shown back as the text it is.
				$values[ $field['name'] ] = Crypto::encrypt( (string) $value );
			}
		}
		return $values;
	}

	/**
	 * The email address to show for an entry (entries.email holds a hash for encrypted fields).
	 *
	 * @param array $row    Raw entry.
	 * @param array $values Decrypted values.
	 * @return string
	 */
	public static function shown_email( array $row, array $values ) {
		$email = (string) $row['email'];
		if ( 0 !== strpos( $email, '#' ) ) {
			return $email;
		}
		foreach ( $values as $v ) {
			if ( is_string( $v ) && is_email( $v ) ) {
				return strtolower( $v );
			}
		}
		return '';
	}

	/**
	 * IDs older than N days, optionally by form and status.
	 *
	 * @param int    $days    Age.
	 * @param int    $form_id Form (0 = any).
	 * @param string $status  Exact status or '' for any non-spam.
	 * @param int    $limit   Batch size.
	 * @return int[]
	 */
	public static function ids_older_than( $days, $form_id = 0, $status = '', $limit = 500 ) {
		global $wpdb;
		$table  = Installer::tables()['entries'];
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - (int) $days * DAY_IN_SECONDS );
		$sql    = 'SELECT id FROM %i WHERE created_at < %s';
		$params = array( $table, $cutoff );
		if ( $form_id ) {
			$sql     .= ' AND form_id = %d';
			$params[] = (int) $form_id;
		}
		if ( $status ) {
			$sql     .= ' AND status = %s';
			$params[] = $status;
		} else {
			$sql     .= ' AND status <> %s';
			$params[] = 'spam';
		}
		$sql     .= ' ORDER BY id ASC LIMIT %d';
		$params[] = (int) $limit;
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, $params ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is fixed text with placeholders; every value is in $params.
	}

	/**
	 * Human display of a value.
	 *
	 * @param array $field Field.
	 * @param mixed $value Value.
	 * @return string
	 */
	public static function display_value( array $field, $value ) {
		if ( 'consent' === $field['type'] ) {
			return '1' === (string) $value ? __( 'Agreed', 'criz-forms' ) : __( 'Not given', 'criz-forms' );
		}
		if ( in_array( $field['type'], array( 'select', 'radio', 'checkbox' ), true ) ) {
			$labels = array();
			foreach ( (array) $value as $v ) {
				$label = $v;
				foreach ( $field['options'] as $opt ) {
					if ( (string) $opt['value'] === (string) $v ) {
						$label = $opt['label'];
						break;
					}
				}
				$labels[] = $label;
			}
			return implode( ', ', $labels );
		}
		if ( 'address' === $field['type'] ) {
			return Address::tidy( $value );
		}
		return is_array( $value ) ? implode( ', ', $value ) : (string) $value;
	}

	/**
	 * MySQL UTC datetime to ISO 8601.
	 *
	 * @param string $mysql Datetime.
	 * @return string
	 */
	public static function iso( $mysql ) {
		return $mysql ? gmdate( 'c', strtotime( $mysql . ' UTC' ) ) : '';
	}
}
