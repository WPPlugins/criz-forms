<?php
/**
 * Export entries to CSV or Excel, filtered by date range, form, view, channel and search.
 *
 * Dates are chosen and shown in the site's time zone (Settings → General).
 *
 * @package CrizForms
 */

namespace CrizForms;

defined( 'ABSPATH' ) || exit;

/**
 * Export.
 */
class Export {

	const VIEWS   = array( 'inbox', 'all', 'unread', 'starred', 'archived', 'spam', 'everything' );
	const MAX_ROWS = 50000;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_post_crizforms_export', array( __CLASS__, 'download' ) );
	}

	/**
	 * Site-local dates (Y-m-d) → inclusive UTC range for the database.
	 *
	 * @param string $from From date, or ''.
	 * @param string $to   To date, or ''.
	 * @return array{0:string,1:string} UTC "Y-m-d H:i:s" or ''.
	 */
	public static function utc_range( $from, $to ) {
		$tz  = wp_timezone();
		$utc = new \DateTimeZone( 'UTC' );
		$out = array( '', '' );
		foreach ( array( $from, $to ) as $i => $day ) {
			$day = trim( (string) $day );
			if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $day ) ) {
				continue;
			}
			$dt = \DateTimeImmutable::createFromFormat( '!Y-m-d', $day, $tz );
			if ( ! $dt || $dt->format( 'Y-m-d' ) !== $day ) {
				continue; // Not a real date (e.g. 2026-02-30).
			}
			$dt        = 0 === $i ? $dt : $dt->setTime( 23, 59, 59 );
			$out[ $i ] = $dt->setTimezone( $utc )->format( 'Y-m-d H:i:s' );
		}
		return $out;
	}

	/**
	 * Filters from the request.
	 *
	 * @param array $src Request data.
	 * @return array
	 */
	public static function args( array $src ) {
		$view               = isset( $src['view'] ) ? sanitize_key( (string) $src['view'] ) : 'all';
		list( $from, $to ) = self::utc_range( isset( $src['from'] ) ? (string) $src['from'] : '', isset( $src['to'] ) ? (string) $src['to'] : '' );
		return array(
			'view'      => in_array( $view, self::VIEWS, true ) ? $view : 'all',
			'form_id'   => isset( $src['form'] ) ? absint( $src['form'] ) : 0,
			'channel'   => isset( $src['channel'] ) ? sanitize_text_field( (string) $src['channel'] ) : '',
			'search'    => isset( $src['search'] ) ? sanitize_text_field( (string) $src['search'] ) : '',
			'from'      => $from,
			'to'        => $to,
			'from_day'  => isset( $src['from'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $src['from'] ) ? (string) $src['from'] : '',
			'to_day'    => isset( $src['to'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $src['to'] ) ? (string) $src['to'] : '',
			'format'    => isset( $src['format'] ) && 'xlsx' === $src['format'] ? 'xlsx' : 'csv',
		);
	}

	/**
	 * admin-post handler.
	 */
	public static function download() {
		if ( ! current_user_can( Installer::CAP_ENTRIES ) || ! check_admin_referer( 'crizforms_export' ) ) {
			wp_die( esc_html__( 'You are not allowed to export entries.', 'criz-forms' ), '', array( 'response' => 403 ) );
		}
		$args = self::args( wp_unslash( $_GET ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- sanitized in args().
		$data = self::data( $args );
		$name = 'criz-forms-entries-' . self::range_label( $args ) . ( 'xlsx' === $args['format'] ? '.xlsx' : '.csv' );

		nocache_headers();
		header( 'X-Content-Type-Options: nosniff' );
		if ( 'xlsx' === $args['format'] ) {
			$bytes = Xlsx::build( $data['sheets'], $data['offset'] );
			header( 'Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' );
			header( 'Content-Disposition: attachment; filename="' . $name . '"' );
			header( 'Content-Length: ' . strlen( $bytes ) );
			echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary file.
			exit;
		}
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		echo self::csv( $data ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV file.
		exit;
	}

	/**
	 * "2026-11-01-to-2026-11-30", "since-2026-11-01", "all-time".
	 *
	 * @param array $args Args.
	 * @return string
	 */
	public static function range_label( array $args ) {
		if ( $args['from_day'] && $args['to_day'] ) {
			return $args['from_day'] === $args['to_day'] ? $args['from_day'] : $args['from_day'] . '-to-' . $args['to_day'];
		}
		if ( $args['from_day'] ) {
			return 'since-' . $args['from_day'];
		}
		if ( $args['to_day'] ) {
			return 'until-' . $args['to_day'];
		}
		return 'all-time';
	}

	/**
	 * Rows grouped by form: one sheet per form, each with its own columns.
	 *
	 * @param array $args Args.
	 * @return array{sheets:array,offset:int,count:int}
	 */
	public static function data( array $args ) {
		$rows   = Entries::export_rows( $args );
		$groups = array();
		foreach ( $rows as $row ) {
			$groups[ (int) $row['form_id'] ][] = $row;
		}
		$sheets = array();
		$order  = array_keys( $groups );
		sort( $order );
		foreach ( $order as $fid ) {
			$sheets[] = self::sheet( Forms::get( $fid ), $groups[ $fid ] );
		}
		return array(
			'sheets' => $sheets,
			'offset' => (int) wp_timezone()->getOffset( new \DateTime( 'now' ) ),
			'count'  => count( $rows ),
		);
	}

	/**
	 * One form's columns and rows.
	 *
	 * @param array|null $form Form (null if it was deleted).
	 * @param array      $rows Raw rows.
	 * @return array
	 */
	private static function sheet( $form, array $rows ) {
		$fields = array();
		if ( $form ) {
			foreach ( $form['config']['fields'] as $f ) {
				if ( ! Forms::is_layout( $f ) ) {
					$fields[] = $f;
				}
			}
		} else {
			// The form was deleted: fall back to the stored answers' keys.
			$keys = array();
			foreach ( $rows as $row ) {
				$keys = array_merge( $keys, array_keys( Entries::values( $row ) ) );
			}
			foreach ( array_unique( $keys ) as $key ) {
				$fields[] = array(
					'name'  => $key,
					'label' => $key,
					'type'  => 'text',
				);
			}
		}

		$header = array( __( 'Entry', 'criz-forms' ), __( 'Date', 'criz-forms' ), __( 'Status', 'criz-forms' ), __( 'Starred', 'criz-forms' ) );
		$types  = array( 'number', 'date', 'text', 'text' );
		$part_names = array(
			'street' => __( 'Street', 'criz-forms' ),
			'city'   => __( 'City', 'criz-forms' ),
			'state'  => __( 'State', 'criz-forms' ),
			'zip'    => __( 'ZIP', 'criz-forms' ),
		);
		foreach ( $fields as $f ) {
			$header[] = $f['label'] ? $f['label'] : $f['name'];
			$types[]  = 'number' === $f['type'] ? 'number' : 'text';
			if ( 'address' === $f['type'] ) {
				// The parts in their own columns, for mail merges and sorting by ZIP. Street includes the unit.
				foreach ( $part_names as $part_label ) {
					/* translators: 1: field label, 2: part, e.g. "Address: ZIP" */
					$header[] = sprintf( __( '%1$s: %2$s', 'criz-forms' ), $f['label'] ? $f['label'] : $f['name'], $part_label );
					$types[]  = 'text';
				}
			}
		}
		$attr = array(
			__( 'Channel', 'criz-forms' ),
			__( 'Source', 'criz-forms' ),
			__( 'Medium', 'criz-forms' ),
			__( 'Campaign', 'criz-forms' ),
			__( 'Keyword', 'criz-forms' ),
			__( 'First source', 'criz-forms' ),
			__( 'First medium', 'criz-forms' ),
			__( 'First campaign', 'criz-forms' ),
			__( 'Ad click', 'criz-forms' ),
			__( 'Landing page', 'criz-forms' ),
			__( 'Referrer', 'criz-forms' ),
			__( 'Submitted from', 'criz-forms' ),
		);
		$header = array_merge( $header, $attr );
		$types  = array_merge( $types, array_fill( 0, count( $attr ), 'text' ) );

		/**
		 * Extra columns from add-ons (Pro: pages viewed and visits).
		 *
		 * @param array $columns List of { label: string, type: 'text'|'number', value: callable( array $row ): mixed }.
		 * @param array|null $form Form.
		 */
		$extra = array();
		foreach ( (array) apply_filters( 'crizforms_export_columns', array(), $form ) as $col ) {
			if ( is_array( $col ) && isset( $col['label'], $col['value'] ) && is_callable( $col['value'] ) ) {
				$extra[]  = $col;
				$header[] = (string) $col['label'];
				$types[]  = isset( $col['type'] ) && 'number' === $col['type'] ? 'number' : 'text';
			}
		}

		$status = array(
			'new'      => __( 'Unread', 'criz-forms' ),
			'read'     => __( 'Read', 'criz-forms' ),
			'archived' => __( 'Archived', 'criz-forms' ),
			'spam'     => __( 'Spam', 'criz-forms' ),
		);
		$out = array();
		foreach ( $rows as $row ) {
			$values = Entries::values( $row );
			$files  = array();
			foreach ( (array) json_decode( (string) $row['files'], true ) as $name => $list ) {
				foreach ( (array) $list as $file ) {
					$files[ $name ][] = isset( $file['original'] ) ? $file['original'] : '';
				}
			}
			$a    = json_decode( (string) $row['attribution'], true );
			$last = is_array( $a ) && isset( $a['last'] ) ? $a['last'] : array();

			$line = array( (int) $row['id'], strtotime( $row['created_at'] . ' UTC' ), isset( $status[ $row['status'] ] ) ? $status[ $row['status'] ] : $row['status'], ! empty( $row['starred'] ) ? __( 'Yes', 'criz-forms' ) : '' );
			foreach ( $fields as $f ) {
				if ( 'file' === $f['type'] ) {
					$line[] = isset( $files[ $f['name'] ] ) ? implode( ', ', $files[ $f['name'] ] ) : '';
					continue;
				}
				$value  = isset( $values[ $f['name'] ] ) ? $values[ $f['name'] ] : '';
				$line[] = $form ? Entries::display_value( $f, $value ) : ( is_array( $value ) ? implode( ', ', $value ) : $value );
				if ( 'address' === $f['type'] ) {
					$p      = Address::parts( (string) $value, $f );
					$line[] = trim( $p['street'] . ( '' !== $p['unit'] ? ' ' . $p['unit'] : '' ) );
					$line[] = $p['city'];
					$line[] = $p['state'];
					$line[] = $p['zip'];
				}
			}
			$line = array_merge(
				$line,
				array(
					$row['channel'],
					$row['last_source'],
					$row['last_medium'],
					$row['last_campaign'],
					isset( $last['term'] ) ? $last['term'] : '',
					$row['first_source'],
					$row['first_medium'],
					$row['first_campaign'],
					$row['click_id_type'],
					$row['landing_page'],
					$row['referrer'],
					$row['conversion_page'],
				)
			);
			foreach ( $extra as $col ) {
				$value  = call_user_func( $col['value'], $row );
				$line[] = is_scalar( $value ) ? $value : '';
			}
			$out[] = $line;
		}
		return array(
			'name'   => $form ? $form['title'] : __( 'Deleted forms', 'criz-forms' ),
			'header' => $header,
			'types'  => $types,
			'rows'   => $out,
			'tail'   => 12 + count( $extra ), // Columns after the answers: attribution, then add-on columns.
		);
	}

	/**
	 * CSV: one table. With several forms, a Form column is added and field columns are merged by label.
	 *
	 * @param array $data From data().
	 * @return string
	 */
	public static function csv( array $data ) {
		$sheets = $data['sheets'];
		$fmt    = 'Y-m-d H:i';
		$out    = fopen( 'php://temp', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- UTF-8 BOM so Excel reads accents correctly.
		// Explicit enclosure/escape: PHP 8.4 deprecates the default escape; '' gives standard CSV.
		$put = function ( array $line ) use ( $out ) {
			fputcsv( $out, array_map( array( __CLASS__, 'csv_safe' ), $line ), ',', '"', '' );
		};

		if ( count( $sheets ) <= 1 ) {
			$sheet = $sheets ? $sheets[0] : array(
				'header' => array( __( 'Entry', 'criz-forms' ), __( 'Date', 'criz-forms' ) ),
				'rows'   => array(),
			);
			$put( $sheet['header'] );
			foreach ( $sheet['rows'] as $row ) {
				$row[1] = wp_date( $fmt, $row[1] );
				$put( $row );
			}
		} else {
			// Merge: shared leading/trailing columns, union of field columns (by label) in between.
			$lead   = 4;
			$tail   = isset( $sheets[0]['tail'] ) ? (int) $sheets[0]['tail'] : 12;
			$labels = array();
			foreach ( $sheets as $sheet ) {
				foreach ( array_slice( $sheet['header'], $lead, count( $sheet['header'] ) - $lead - $tail ) as $label ) {
					if ( ! in_array( $label, $labels, true ) ) {
						$labels[] = $label;
					}
				}
			}
			$first = $sheets[0]['header'];
			$put( array_merge( array_slice( $first, 0, 2 ), array( __( 'Form', 'criz-forms' ) ), array_slice( $first, 2, 2 ), $labels, array_slice( $first, -$tail ) ) );
			$merged = array();
			foreach ( $sheets as $sheet ) {
				$own = array_slice( $sheet['header'], $lead, count( $sheet['header'] ) - $lead - $tail );
				foreach ( $sheet['rows'] as $row ) {
					$fields = array_combine( $own, array_slice( $row, $lead, count( $own ) ) );
					$line   = array( $row[0], $row[1], $sheet['name'], $row[2], $row[3] );
					foreach ( $labels as $label ) {
						$line[] = isset( $fields[ $label ] ) ? $fields[ $label ] : '';
					}
					$merged[] = array_merge( $line, array_slice( $row, -$tail ) );
				}
			}
			usort(
				$merged,
				function ( $a, $b ) {
					return $b[1] - $a[1] ? $b[1] - $a[1] : $b[0] - $a[0];
				}
			);
			foreach ( $merged as $line ) {
				$line[1] = wp_date( $fmt, $line[1] );
				$put( $line );
			}
		}
		rewind( $out );
		$csv = stream_get_contents( $out );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $csv;
	}

	/**
	 * Stop spreadsheet apps treating a value as a formula (CSV injection).
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	public static function csv_safe( $value ) {
		if ( ! is_string( $value ) || '' === $value ) {
			return $value;
		}
		// Spreadsheet apps differ: some skip leading whitespace (spaces, line breaks, non-breaking and
		// full-width spaces), some read a tab or carriage return as the start of a formula, and some
		// read full-width signs as formulas. Neutralize any of those once the leading blanks are gone.
		$risky = preg_match( '/^[ \n\x0B\0\x{00A0}\x{2000}-\x{200B}\x{3000}\x{FEFF}]*[=+\-@\t\r\x{FF1D}\x{FF0B}\x{FF0D}\x{FF20}]/u', $value );
		if ( false === $risky ) {
			// Not valid UTF-8: judge by bytes, after any leading ASCII blanks.
			$risky = preg_match( '/^[ \n\x0B\0]*[=+\-@\t\r]/', $value );
		}
		return $risky ? "'" . $value : $value;
	}
}
