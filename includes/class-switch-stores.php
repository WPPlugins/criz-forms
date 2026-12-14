<?php
/**
 * Readers for the plugins that keep Contact Form 7's past entries: Flamingo, CFDB7 and Advanced CF7 DB
 * (now published as "Vsourz Form Entries for Contact Form 7").
 *
 * Every reader is read-only: it never writes to the other plugin's posts, meta or tables, and it works
 * whether or not that plugin is active (the data is read straight from the database). Rows come back
 * in source-ID order so an import can page with "after this ID" and resume safely while new
 * submissions keep arriving.
 *
 * Row shape (keyed by Contact Form 7 tag name):
 *   id       Source row ID (Flamingo post ID, CFDB7 form_id, Advanced CF7 DB data_id).
 *   created  UTC, "Y-m-d H:i:s".
 *   values   tag => string (lists joined with "\n").
 *   files    tag => list of { path (absolute, '' if not on disk), url, name }.
 *   not_kept Tags whose file the store didn't keep (Flamingo keeps only a hash).
 *   other    name => string: answers to fields the form no longer has (kept in a note on import).
 *   other_files URLs of uploads to fields the form no longer has (linked in the note).
 *   unreadable Whether the stored entry couldn't be read at all (nothing to import).
 *   page     Page the visitor was on, if the store recorded it.
 *   ip, ua   Visitor IP and user agent, if recorded.
 *
 * What each store looks like (confirmed on real installs; fixtures in dev/tests/fixtures/cf7-switch):
 * - Flamingo 2.6: `flamingo_inbound` posts, a `flamingo_inbound_channel` term per form (child of
 *   "contact-form-7"), one meta per answer `_field_<sanitize_key(tag)>`, lists serialized, files as a
 *   SHA-256 hash only, backslashes already stripped, `_meta` (url, remote_ip, user_agent).
 * - CFDB7 1.4: table `{prefix}db7_forms`, one serialized array per entry with `" ' / \` stored as
 *   `&quot; &#039; &#047; &#092;`, `cfdb7_status`, files as `<tag>cfdb7_file` in uploads/cfdb7_uploads,
 *   `form_date` in site time.
 * - Advanced CF7 DB 2.1: `{prefix}cf7_vdata` (id, created in UTC) + `{prefix}cf7_vdata_entry`
 *   (cf7_id, data_id, name, value), lists joined with "\n", `submit_time` (site time) and `submit_ip`
 *   rows, files as full URLs in uploads/advanced-cf7-upload.
 *
 * @package CrizForms
 */

namespace CrizForms;

defined( 'ABSPATH' ) || exit;

/**
 * Entry readers.
 */
final class Switch_Stores {

	/** Store keys, in the order they're offered. */
	const STORES = array( 'flamingo', 'cfdb7', 'acf7db' );

	/** Longest answer kept (same cap as the rest of the importer). */
	const MAX_VALUE = 100000;

	/**
	 * Display names.
	 *
	 * @return array<string, string>
	 */
	public static function labels() {
		return array(
			'flamingo' => 'Flamingo',
			'cfdb7'    => 'CFDB7',
			'acf7db'   => 'Advanced CF7 DB',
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
	 * Whether a store has data on this site (its plugin may be inactive or deleted; the data counts).
	 *
	 * @param string $store Store key.
	 * @return bool
	 */
	public static function present( $store ) {
		global $wpdb;
		switch ( $store ) {
			case 'flamingo':
				return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT ID FROM %i WHERE post_type = %s LIMIT 1', $wpdb->posts, 'flamingo_inbound' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			case 'cfdb7':
				return self::table_exists( $wpdb->prefix . 'db7_forms' );
			case 'acf7db':
				return self::table_exists( $wpdb->prefix . 'cf7_vdata' ) && self::table_exists( $wpdb->prefix . 'cf7_vdata_entry' );
		}
		return false;
	}

	/* ------------------------------------------------------------ Flamingo channels */

	/**
	 * Flamingo's channels for Contact Form 7 (children of the "contact-form-7" term), with message counts.
	 *
	 * @return array[] term_id, name, slug, count (inbox messages only).
	 */
	public static function flamingo_channels() {
		global $wpdb;
		$parent = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT t.term_id FROM %i t INNER JOIN %i tt ON tt.term_id = t.term_id WHERE tt.taxonomy = %s AND t.slug = %s LIMIT 1', $wpdb->terms, $wpdb->term_taxonomy, 'flamingo_inbound_channel', 'contact-form-7' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( ! $parent ) {
			return array();
		}
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT t.term_id, t.name, t.slug FROM %i t INNER JOIN %i tt ON tt.term_id = t.term_id WHERE tt.taxonomy = %s AND tt.parent = %d ORDER BY t.term_id ASC LIMIT 500', $wpdb->terms, $wpdb->term_taxonomy, 'flamingo_inbound_channel', $parent ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$out  = array();
		foreach ( $rows as $r ) {
			$out[] = array(
				'term_id' => (int) $r['term_id'],
				'name'    => (string) $r['name'],
				'slug'    => (string) $r['slug'],
				'count'   => self::flamingo_count( (int) $r['term_id'] ),
			);
		}
		return $out;
	}

	/**
	 * The Flamingo channel holding a Contact Form 7 form's messages: the term ID the form recorded in
	 * its own `_flamingo` meta, else the channel whose slug is the form's slug, else whose name is its title.
	 *
	 * @param int $cf7_id Contact Form 7 form ID.
	 * @return int Term ID, or 0.
	 */
	public static function flamingo_channel( $cf7_id ) {
		$post = get_post( (int) $cf7_id );
		if ( ! $post || 'wpcf7_contact_form' !== $post->post_type ) {
			return 0;
		}
		$channels = self::flamingo_channels();
		$ids      = array_column( $channels, 'term_id' );
		$meta     = get_post_meta( (int) $cf7_id, '_flamingo', true );
		if ( is_array( $meta ) && ! empty( $meta['channel'] ) && in_array( (int) $meta['channel'], $ids, true ) ) {
			return (int) $meta['channel'];
		}
		foreach ( $channels as $c ) {
			if ( '' !== (string) $post->post_name && $c['slug'] === (string) $post->post_name ) {
				return $c['term_id'];
			}
		}
		foreach ( $channels as $c ) {
			if ( '' !== (string) $post->post_title && $c['name'] === (string) $post->post_title ) {
				return $c['term_id'];
			}
		}
		return 0;
	}

	/**
	 * Inbox messages in a Flamingo channel (spam and trash left out).
	 *
	 * @param int $term_id Channel.
	 * @return int
	 */
	private static function flamingo_count( $term_id ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i p INNER JOIN %i tr ON tr.object_id = p.ID INNER JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE p.post_type = %s AND p.post_status = %s AND tt.taxonomy = %s AND tt.term_id = %d', $wpdb->posts, $wpdb->term_relationships, $wpdb->term_taxonomy, 'flamingo_inbound', 'publish', 'flamingo_inbound_channel', (int) $term_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Whether a Contact Form 7 form exists: its post is there, is a Contact Form 7 form, and isn't in
	 * the trash. (Decided by the form itself, never by whether a list of forms happens to include it.)
	 *
	 * @param int $id Form ID.
	 * @return bool
	 */
	public static function form_exists( $id ) {
		$post = (int) $id > 0 ? get_post( (int) $id ) : null;
		return $post && 'wpcf7_contact_form' === $post->post_type && 'trash' !== $post->post_status;
	}

	/**
	 * The existing Contact Form 7 form whose messages a Flamingo channel holds (the way
	 * flamingo_channel() pairs them), or 0 when no existing form claims it.
	 *
	 * @param int $term_id Channel.
	 * @return int Form ID, or 0.
	 */
	public static function channel_owner( $term_id ) {
		global $wpdb;
		$term_id = (int) $term_id;
		$channel = null;
		foreach ( self::flamingo_channels() as $c ) {
			if ( $term_id === $c['term_id'] ) {
				$channel = $c;
				break;
			}
		}
		if ( ! $channel ) {
			return 0;
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery
		$ids = array_merge(
			(array) $wpdb->get_col( $wpdb->prepare( 'SELECT ID FROM %i WHERE post_type = %s AND post_status <> %s AND ( post_name = %s OR post_title = %s ) ORDER BY ID ASC LIMIT 50', $wpdb->posts, 'wpcf7_contact_form', 'trash', $channel['slug'], $channel['name'] ) ),
			(array) $wpdb->get_col( $wpdb->prepare( 'SELECT post_id FROM %i WHERE meta_key = %s AND meta_value LIKE %s ORDER BY post_id ASC LIMIT 50', $wpdb->postmeta, '_flamingo', '%' . $wpdb->esc_like( '"channel";i:' . $term_id . ';' ) . '%' ) )
		);
		// phpcs:enable
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			if ( self::form_exists( $id ) && self::flamingo_channel( $id ) === $term_id ) {
				return $id;
			}
		}
		return 0;
	}

	/**
	 * How many rows a store holds for a form (or Flamingo channel) after a source ID: entries that
	 * arrived after an import read up to that ID.
	 *
	 * @param string $store  Store key.
	 * @param int    $source Contact Form 7 form ID (CFDB7, Advanced CF7 DB) or Flamingo channel.
	 * @param int    $after  Last source ID the import read.
	 * @return int
	 */
	public static function count_after( $store, $source, $after ) {
		global $wpdb;
		if ( ! self::present( $store ) || (int) $source <= 0 ) {
			return 0;
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		switch ( $store ) {
			case 'flamingo':
				return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i p INNER JOIN %i tr ON tr.object_id = p.ID INNER JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE p.post_type = %s AND p.post_status = %s AND tt.taxonomy = %s AND tt.term_id = %d AND p.ID > %d', $wpdb->posts, $wpdb->term_relationships, $wpdb->term_taxonomy, 'flamingo_inbound', 'publish', 'flamingo_inbound_channel', (int) $source, (int) $after ) );
			case 'cfdb7':
				return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE form_post_id = %d AND form_id > %d', $wpdb->prefix . 'db7_forms', (int) $source, (int) $after ) );
			case 'acf7db':
				return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT data_id) FROM %i WHERE cf7_id = %d AND data_id > %d', $wpdb->prefix . 'cf7_vdata_entry', (int) $source, (int) $after ) );
		}
		// phpcs:enable
		return 0;
	}

	/**
	 * Entries CFDB7 and Advanced CF7 DB keep for Contact Form 7 forms that no longer exist (deleted, or
	 * in the trash), like Flamingo's channels of deleted forms: they can be brought into an imported
	 * form. "No longer exists" is asked of each form itself, so a site with more forms than the
	 * import lists never sees a live form here.
	 *
	 * @return array[] store, source (the deleted form's ID), name, count.
	 */
	public static function orphans() {
		global $wpdb;
		$found = array();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		if ( self::present( 'cfdb7' ) ) {
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT form_post_id AS id, COUNT(*) AS n FROM %i GROUP BY form_post_id ORDER BY form_post_id ASC LIMIT 500', $wpdb->prefix . 'db7_forms' ), ARRAY_A ) as $r ) {
				$found[] = array( 'cfdb7', (int) $r['id'], (int) $r['n'] );
			}
		}
		if ( self::present( 'acf7db' ) ) {
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT cf7_id AS id, COUNT(DISTINCT data_id) AS n FROM %i GROUP BY cf7_id ORDER BY cf7_id ASC LIMIT 500', $wpdb->prefix . 'cf7_vdata_entry' ), ARRAY_A ) as $r ) {
				$found[] = array( 'acf7db', (int) $r['id'], (int) $r['n'] );
			}
		}
		// phpcs:enable
		$out = array();
		foreach ( $found as $f ) {
			list( $store, $id, $n ) = $f;
			if ( $id <= 0 || $n <= 0 || self::form_exists( $id ) ) {
				continue;
			}
			$post  = get_post( $id );
			$title = $post && 'wpcf7_contact_form' === $post->post_type ? (string) $post->post_title : '';
			$out[] = array(
				'store'  => $store,
				'source' => $id,
				/* translators: %d: the deleted form's ID */
				'name'   => '' !== $title ? $title : sprintf( __( 'Form #%d', 'criz-forms' ), $id ),
				'count'  => $n,
			);
		}
		return $out;
	}

	/* ------------------------------------------------------------ Counting and reading */

	/**
	 * How many entries a store holds for a form.
	 *
	 * @param string $store   Store key.
	 * @param int    $cf7_id  Contact Form 7 form ID.
	 * @param int    $channel What to read instead of the form's own entries (0 = the form's): a
	 *                        Flamingo channel, or for CFDB7 and Advanced CF7 DB the ID of a deleted form.
	 * @return int|null Null when the store isn't on this site (or has no channel for the form).
	 */
	public static function count( $store, $cf7_id, $channel = 0 ) {
		global $wpdb;
		if ( ! self::present( $store ) ) {
			return null;
		}
		switch ( $store ) {
			case 'flamingo':
				$term = $channel ? (int) $channel : self::flamingo_channel( $cf7_id );
				return $term ? self::flamingo_count( $term ) : null;
			case 'cfdb7':
				return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE form_post_id = %d', $wpdb->prefix . 'db7_forms', $channel ? (int) $channel : (int) $cf7_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			case 'acf7db':
				return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT data_id) FROM %i WHERE cf7_id = %d', $wpdb->prefix . 'cf7_vdata_entry', $channel ? (int) $channel : (int) $cf7_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		return null;
	}

	/**
	 * How many of a form's stored entries are older than a moment (for the retention warning).
	 *
	 * @param string $store  Store key.
	 * @param int    $cf7_id Contact Form 7 form ID.
	 * @param string $utc    UTC cutoff.
	 * @return int
	 */
	public static function count_before( $store, $cf7_id, $utc ) {
		global $wpdb;
		if ( ! self::present( $store ) ) {
			return 0;
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		switch ( $store ) {
			case 'flamingo':
				$term = self::flamingo_channel( $cf7_id );
				return $term ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i p INNER JOIN %i tr ON tr.object_id = p.ID INNER JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE p.post_type = %s AND p.post_status = %s AND tt.taxonomy = %s AND tt.term_id = %d AND p.post_date_gmt < %s', $wpdb->posts, $wpdb->term_relationships, $wpdb->term_taxonomy, 'flamingo_inbound', 'publish', 'flamingo_inbound_channel', $term, $utc ) ) : 0;
			case 'cfdb7':
				$local = ( new \DateTimeImmutable( $utc, new \DateTimeZone( 'UTC' ) ) )->setTimezone( wp_timezone() )->format( 'Y-m-d H:i:s' );
				return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE form_post_id = %d AND form_date < %s', $wpdb->prefix . 'db7_forms', (int) $cf7_id, $local ) );
			case 'acf7db':
				return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT e.data_id) FROM %i e INNER JOIN %i d ON d.id = e.data_id WHERE e.cf7_id = %d AND d.created < %s', $wpdb->prefix . 'cf7_vdata_entry', $wpdb->prefix . 'cf7_vdata', (int) $cf7_id, $utc ) );
		}
		// phpcs:enable
		return 0;
	}

	/**
	 * The next rows after a source ID.
	 *
	 * @param string $store     Store key.
	 * @param int    $cf7_id    Contact Form 7 form ID.
	 * @param int    $after     Last source ID already read.
	 * @param int    $limit     Rows.
	 * @param array  $tags      Tag names to read.
	 * @param array  $file_tags Tag names that are file fields.
	 * @param int    $channel   Flamingo channel, or a deleted form's ID for CFDB7 and Advanced CF7 DB, to
	 *                          read instead of the form's own entries (0 = the form's own).
	 * @return array[] Rows (see the class comment).
	 */
	public static function batch( $store, $cf7_id, $after, $limit, array $tags, array $file_tags = array(), $channel = 0 ) {
		$limit = max( 1, min( 500, (int) $limit ) );
		switch ( $store ) {
			case 'flamingo':
				$term = $channel ? (int) $channel : self::flamingo_channel( $cf7_id );
				return $term ? self::flamingo_rows( $term, (int) $after, $limit, $tags, $file_tags ) : array();
			case 'cfdb7':
				return self::cfdb7_rows( $channel ? (int) $channel : (int) $cf7_id, (int) $after, $limit, $tags, $file_tags );
			case 'acf7db':
				return self::acf7db_rows( $channel ? (int) $channel : (int) $cf7_id, (int) $after, $limit, $tags, $file_tags );
		}
		return array();
	}

	/**
	 * Flamingo messages the owner marked as spam or trashed, from a time window (for skipping their
	 * copies in another store).
	 *
	 * @param int    $cf7_id  Contact Form 7 form ID.
	 * @param string $from    UTC start.
	 * @param string $to      UTC end.
	 * @param array  $tags    Tag names.
	 * @param int    $channel Flamingo channel override.
	 * @return array[] Rows.
	 */
	public static function flamingo_flagged( $cf7_id, $from, $to, array $tags, $channel = 0 ) {
		$term = $channel ? (int) $channel : self::flamingo_channel( $cf7_id );
		if ( ! $term || ! self::present( 'flamingo' ) ) {
			return array();
		}
		return self::flamingo_rows( $term, 0, 50, $tags, array(), array( $from, $to ) );
	}

	/**
	 * Read Flamingo messages: the inbox, or (with a time window) the ones the owner flagged.
	 *
	 * @param int          $term      Channel term ID.
	 * @param int          $after     Last post ID read.
	 * @param int          $limit     Rows.
	 * @param array        $tags      Tag names.
	 * @param array        $file_tags File tags.
	 * @param array|null   $window    Null: inbox messages after $after. [from, to] UTC: spam and
	 *                                trashed messages from that window instead.
	 * @return array[]
	 */
	private static function flamingo_rows( $term, $after, $limit, array $tags, array $file_tags, $window = null ) {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		if ( $window ) {
			// Messages the owner flagged (spam or trash), from a time window.
			$posts = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT p.ID, p.post_date, p.post_date_gmt FROM %i p INNER JOIN %i tr ON tr.object_id = p.ID INNER JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE p.post_type = %s AND p.post_status IN (%s, %s) AND tt.taxonomy = %s AND tt.term_id = %d AND p.post_date_gmt BETWEEN %s AND %s ORDER BY p.ID ASC LIMIT %d', $wpdb->posts, $wpdb->term_relationships, $wpdb->term_taxonomy, 'flamingo_inbound', 'flamingo-spam', 'trash', 'flamingo_inbound_channel', (int) $term, (string) $window[0], (string) $window[1], (int) $limit ), ARRAY_A );
		} else {
			$posts = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT p.ID, p.post_date, p.post_date_gmt FROM %i p INNER JOIN %i tr ON tr.object_id = p.ID INNER JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE p.post_type = %s AND p.post_status = %s AND tt.taxonomy = %s AND tt.term_id = %d AND p.ID > %d ORDER BY p.ID ASC LIMIT %d', $wpdb->posts, $wpdb->term_relationships, $wpdb->term_taxonomy, 'flamingo_inbound', 'publish', 'flamingo_inbound_channel', (int) $term, (int) $after, (int) $limit ), ARRAY_A );
		}
		// phpcs:enable
		if ( ! $posts ) {
			return array();
		}
		$ids  = array_map( 'intval', array_column( $posts, 'ID' ) );
		$meta = array();
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT post_id, meta_key, meta_value FROM %i WHERE post_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') AND ( meta_key LIKE %s OR meta_key = %s )', array_merge( array( $wpdb->postmeta ), $ids, array( $wpdb->esc_like( '_field_' ) . '%', '_meta' ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		foreach ( $rows as $m ) {
			$meta[ (int) $m['post_id'] ][ (string) $m['meta_key'] ] = (string) $m['meta_value'];
		}
		$out = array();
		foreach ( $posts as $p ) {
			$id     = (int) $p['ID'];
			$m      = isset( $meta[ $id ] ) ? $meta[ $id ] : array();
			$values = array();
			$kept   = array();
			$used   = array();
			foreach ( $tags as $tag ) {
				$key          = sanitize_key( '_field_' . $tag );
				$used[ $key ] = true;
				if ( ! isset( $m[ $key ] ) ) {
					continue;
				}
				$v = self::plain( self::unserialize( $m[ $key ] ) );
				if ( in_array( $tag, $file_tags, true ) ) {
					if ( '' !== $v ) {
						$kept[] = $tag; // A hash of the file; Flamingo didn't keep the file itself.
					}
					continue;
				}
				$values[ $tag ] = $v;
			}
			$other = array();
			foreach ( $m as $key => $raw ) {
				if ( 0 === strpos( $key, '_field_' ) && ! isset( $used[ $key ] ) ) {
					$v = self::plain( self::unserialize( $raw ) );
					if ( '' !== $v && ! preg_match( '/^[0-9a-f]{64}$/', $v ) ) { // Not an upload's hash (Flamingo keeps no file).
						$other[ substr( $key, 7 ) ] = $v; // A field the form no longer has.
					}
				}
			}
			$info = isset( $m['_meta'] ) ? self::unserialize( $m['_meta'] ) : array();
			$info = is_array( $info ) ? $info : array();
			$gmt  = (string) $p['post_date_gmt'];
			$out[] = array(
				'id'          => $id,
				'created'     => self::valid_date( $gmt ) ? $gmt : self::local_to_utc( (string) $p['post_date'] ),
				'values'      => $values,
				'other'       => $other,
				'other_files' => array(),
				'unreadable'  => false,
				'files'       => array(),
				'not_kept'    => $kept,
				'page'        => isset( $info['url'] ) && is_string( $info['url'] ) ? $info['url'] : '',
				'ip'          => isset( $info['remote_ip'] ) && is_string( $info['remote_ip'] ) ? $info['remote_ip'] : '',
				'ua'          => isset( $info['user_agent'] ) && is_string( $info['user_agent'] ) ? $info['user_agent'] : '',
			);
		}
		return $out;
	}

	/**
	 * Read CFDB7 rows.
	 *
	 * @param int   $cf7_id    Contact Form 7 form ID.
	 * @param int   $after     Last form_id read.
	 * @param int   $limit     Rows.
	 * @param array $tags      Tag names.
	 * @param array $file_tags File tags.
	 * @return array[]
	 */
	private static function cfdb7_rows( $cf7_id, $after, $limit, array $tags, array $file_tags ) {
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT form_id, form_value, form_date FROM %i WHERE form_post_id = %d AND form_id > %d ORDER BY form_id ASC LIMIT %d', $wpdb->prefix . 'db7_forms', $cf7_id, $after, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$up   = self::uploads( 'cfdb7_uploads' );
		$out  = array();
		foreach ( $rows as $r ) {
			$data       = self::unserialize( (string) $r['form_value'] );
			$unreadable = ! is_array( $data ); // Broken serialized data (a search and replace that ignored it, say).
			$data       = is_array( $data ) ? $data : array();
			$values     = array();
			$files      = array();
			$other      = array();
			$links      = array();
			foreach ( $data as $key => $v ) {
				$key = (string) $key;
				if ( 'cfdb7_status' === $key || '' === $key || '_' === $key[0] || in_array( $key, $tags, true ) ) {
					continue;
				}
				if ( 'cfdb7_file' === substr( $key, -10 ) ) {
					$tag = substr( $key, 0, -10 );
					if ( ! in_array( $tag, $tags, true ) && is_string( $v ) && '' !== $v && wp_basename( $v ) === $v && '' !== $up['url'] ) {
						$links[] = $up['url'] . '/' . rawurlencode( $v ); // An upload to a field the form no longer has.
					}
					continue;
				}
				$text = self::cfdb7_decode( self::plain( $v ) );
				if ( '' !== $text ) {
					$other[ $key ] = $text;
				}
			}
			foreach ( $tags as $tag ) {
				if ( in_array( $tag, $file_tags, true ) ) {
					$name = isset( $data[ $tag . 'cfdb7_file' ] ) && is_string( $data[ $tag . 'cfdb7_file' ] ) ? $data[ $tag . 'cfdb7_file' ] : '';
					if ( '' !== $name && wp_basename( $name ) === $name ) {
						$files[ $tag ][] = array(
							'path' => '' !== $up['dir'] ? $up['dir'] . '/' . $name : '',
							'url'  => '' !== $up['url'] ? $up['url'] . '/' . rawurlencode( $name ) : '',
							'name' => preg_replace( '/^\d{10}[0-9a-f]{10}-' . preg_quote( $tag, '/' ) . '-/', '', $name ),
						);
					}
					continue;
				}
				if ( array_key_exists( $tag, $data ) ) {
					$values[ $tag ] = self::cfdb7_decode( self::plain( $data[ $tag ] ) );
				}
			}
			$out[] = array(
				'id'          => (int) $r['form_id'],
				'created'     => self::local_to_utc( (string) $r['form_date'] ),
				'values'      => $values,
				'other'       => $other,
				'other_files' => $links,
				'unreadable'  => $unreadable,
				'files'       => $files,
				'not_kept'    => array(),
				'page'        => '',
				'ip'          => '',
				'ua'          => '',
			);
		}
		return $out;
	}

	/**
	 * Undo CFDB7's encoding of quotes, slashes and backslashes (nothing else was encoded).
	 *
	 * @param string $s Stored text.
	 * @return string
	 */
	public static function cfdb7_decode( $s ) {
		return strtr(
			(string) $s,
			array(
				'&quot;' => '"',
				'&#039;' => "'",
				'&#047;' => '/',
				'&#092;' => '\\',
			)
		);
	}

	/**
	 * Read Advanced CF7 DB entries.
	 *
	 * @param int   $cf7_id    Contact Form 7 form ID.
	 * @param int   $after     Last data_id read.
	 * @param int   $limit     Entries.
	 * @param array $tags      Tag names.
	 * @param array $file_tags File tags.
	 * @return array[]
	 */
	private static function acf7db_rows( $cf7_id, $after, $limit, array $tags, array $file_tags ) {
		global $wpdb;
		$et  = $wpdb->prefix . 'cf7_vdata_entry';
		$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT data_id FROM %i WHERE cf7_id = %d AND data_id > %d ORDER BY data_id ASC LIMIT %d', $et, $cf7_id, $after, $limit ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( ! $ids ) {
			return array();
		}
		$entries = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT data_id, name, value FROM %i WHERE cf7_id = %d AND data_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY id ASC', array_merge( array( $et, $cf7_id ), $ids ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$created = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, created FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $wpdb->prefix . 'cf7_vdata' ), $ids ) ), ARRAY_A ) as $c ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$created[ (int) $c['id'] ] = (string) $c['created'];
		}
		$by = array();
		foreach ( $entries as $e ) {
			// The plugin stores names through htmlspecialchars().
			$by[ (int) $e['data_id'] ][ htmlspecialchars_decode( (string) $e['name'], ENT_QUOTES ) ] = (string) $e['value'];
		}
		$up  = self::uploads( 'advanced-cf7-upload' );
		$out = array();
		foreach ( $ids as $id ) {
			$data   = isset( $by[ $id ] ) ? $by[ $id ] : array();
			$values = array();
			$files  = array();
			$other  = array();
			foreach ( $data as $name => $v ) {
				$name = (string) $name;
				if ( '' === $name || '_' === $name[0] || 0 === strpos( $name, 'submit_' ) || in_array( $name, $tags, true ) || '' === trim( $v ) ) {
					continue;
				}
				$other[ $name ] = mb_substr( $v, 0, self::MAX_VALUE ); // A field the form no longer has.
			}
			foreach ( $tags as $tag ) {
				if ( ! isset( $data[ $tag ] ) ) {
					continue;
				}
				if ( in_array( $tag, $file_tags, true ) ) {
					$url = trim( $data[ $tag ] );
					if ( '' !== $url ) {
						$name = wp_basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
						$path = '';
						if ( '' !== $up['url'] && 0 === strpos( $url, $up['url'] . '/' ) && '' !== $name ) {
							$path = $up['dir'] . '/' . rawurldecode( $name );
						}
						$files[ $tag ][] = array(
							'path' => $path,
							'url'  => $url,
							'name' => rawurldecode( $name ),
						);
					}
					continue;
				}
				$values[ $tag ] = mb_substr( $data[ $tag ], 0, self::MAX_VALUE );
			}
			$utc = isset( $created[ $id ] ) ? $created[ $id ] : '';
			if ( ! self::valid_date( $utc ) ) {
				$utc = isset( $data['submit_time'] ) ? self::local_to_utc( $data['submit_time'] ) : '';
			}
			$out[] = array(
				'id'          => $id,
				'created'     => $utc,
				'values'      => $values,
				'other'       => $other,
				'other_files' => array(),
				'unreadable'  => false,
				'files'       => $files,
				'not_kept'    => array(),
				'page'        => '',
				'ip'          => isset( $data['submit_ip'] ) ? (string) $data['submit_ip'] : '',
				'ua'          => '',
			);
		}
		return $out;
	}

	/* ------------------------------------------------------------ Helpers */

	/**
	 * Unserialize a stored string without ever creating objects (CFDB7 strings, Flamingo meta).
	 *
	 * @param string $s Stored value.
	 * @return mixed The string itself when it isn't serialized data.
	 */
	public static function unserialize( $s ) {
		if ( ! is_string( $s ) || ! is_serialized( $s ) ) {
			return $s;
		}
		$v = @unserialize( trim( $s ), array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
		return false === $v && 'b:0;' !== trim( $s ) ? '' : $v;
	}

	/**
	 * A stored answer as plain text: lists joined with new lines, anything else (objects) dropped.
	 *
	 * @param mixed $v Value.
	 * @return string
	 */
	private static function plain( $v ) {
		if ( is_array( $v ) ) {
			$v = implode( "\n", array_filter( array_map( array( __CLASS__, 'plain' ), $v ), 'strlen' ) );
		}
		return is_scalar( $v ) ? mb_substr( (string) $v, 0, self::MAX_VALUE ) : '';
	}

	/**
	 * Whether a MySQL datetime is a real date.
	 *
	 * @param string $d Date.
	 * @return bool
	 */
	private static function valid_date( $d ) {
		return (bool) preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $d ) && 0 !== strpos( (string) $d, '0000' );
	}

	/**
	 * Site time → UTC (across daylight-saving changes), '' if not a date.
	 *
	 * @param string $local Local date.
	 * @return string
	 */
	public static function local_to_utc( $local ) {
		if ( ! self::valid_date( $local ) ) {
			return '';
		}
		try {
			$d = new \DateTimeImmutable( $local, wp_timezone() );
		} catch ( \Exception $e ) {
			return '';
		}
		return $d->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Folder and URL of another plugin's uploads subfolder.
	 *
	 * @param string $sub Subfolder name.
	 * @return array{dir:string, url:string}
	 */
	private static function uploads( $sub ) {
		$up = wp_upload_dir( null, false );
		return array(
			'dir' => ! empty( $up['basedir'] ) ? untrailingslashit( $up['basedir'] ) . '/' . $sub : '',
			'url' => ! empty( $up['baseurl'] ) ? untrailingslashit( $up['baseurl'] ) . '/' . $sub : '',
		);
	}

	/**
	 * Where a store keeps uploaded files (copies are only ever taken from inside this folder).
	 *
	 * @param string $store Store key.
	 * @return string Absolute folder, or ''.
	 */
	public static function files_dir( $store ) {
		$sub = array(
			'cfdb7'  => 'cfdb7_uploads',
			'acf7db' => 'advanced-cf7-upload',
		);
		return isset( $sub[ $store ] ) ? self::uploads( $sub[ $store ] )['dir'] : '';
	}
}
