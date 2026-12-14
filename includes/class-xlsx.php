<?php
/**
 * A small .xlsx writer with no dependencies (no Composer, no ZipArchive needed).
 *
 * Writes real Excel workbooks: one or more sheets, a bold frozen header row,
 * an autofilter, sized columns, numbers as numbers and dates as real Excel
 * dates. Every text cell is stored as text (never as a formula), so a value
 * like "=HYPERLINK(...)" typed into a form can't run in Excel.
 *
 * @package CrizForms
 */

namespace CrizForms;

defined( 'ABSPATH' ) || exit;

/**
 * Xlsx.
 */
class Xlsx {

	const MAX_CELL = 32767; // Excel's limit per cell.

	/**
	 * Build a workbook.
	 *
	 * @param array $sheets List of { name, header: string[], rows: array[], types?: string[] }.
	 *                      Types per column: 'text' (default), 'number' or 'date' (Unix timestamp, shown in site time).
	 * @param int   $tz_offset Seconds to add to timestamps for local time.
	 * @return string .xlsx bytes.
	 */
	public static function build( array $sheets, $tz_offset = 0 ) {
		if ( ! $sheets ) {
			$sheets = array(
				array(
					'name'   => 'Entries',
					'header' => array( __( 'No entries match this export.', 'criz-forms' ) ),
					'rows'   => array(),
				),
			);
		}
		$names = array();
		$files = array();
		$rels  = array();
		$list  = array();
		$defs  = array();
		foreach ( array_values( $sheets ) as $i => $sheet ) {
			$n      = $i + 1;
			$name   = self::sheet_name( isset( $sheet['name'] ) ? $sheet['name'] : 'Sheet' . $n, $names );
			$names[] = strtolower( $name );
			$cols   = max( 1, count( $sheet['header'] ) );
			$last   = self::col( $cols ) . ( count( $sheet['rows'] ) + 1 );
			$files[ 'xl/worksheets/sheet' . $n . '.xml' ] = self::sheet( $sheet, $tz_offset );
			$rels[] = '<Relationship Id="rId' . $n . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
			$list[] = '<sheet name="' . self::esc( $name ) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
			$defs[] = '<definedName name="_xlnm._FilterDatabase" localSheetId="' . $i . '" hidden="1">\'' . self::esc( str_replace( "'", "''", $name ) ) . '\'!$A$1:$' . preg_replace( '/(\d+)$/', '\$$1', $last ) . '</definedName>';
		}
		$count = count( $list );
		$rels[] = '<Relationship Id="rId' . ( $count + 1 ) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';

		$overrides = '';
		for ( $n = 1; $n <= $count; $n++ ) {
			$overrides .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
		}
		$head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";

		$files = array(
			'[Content_Types].xml'        => $head . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/><Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>' . $overrides . '</Types>',
			'_rels/.rels'                => $head . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/></Relationships>',
			'docProps/core.xml'          => $head . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"><dc:creator>' . self::esc( Brand::name() ) . '</dc:creator><dcterms:created xsi:type="dcterms:W3CDTF">' . gmdate( 'Y-m-d\TH:i:s\Z' ) . '</dcterms:created></cp:coreProperties>',
			'xl/workbook.xml'            => $head . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><bookViews><workbookView/></bookViews><sheets>' . implode( '', $list ) . '</sheets><definedNames>' . implode( '', $defs ) . '</definedNames></workbook>',
			'xl/_rels/workbook.xml.rels' => $head . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . implode( '', $rels ) . '</Relationships>',
			'xl/styles.xml'              => $head . self::styles(),
		) + $files;

		return self::zip( $files );
	}

	/**
	 * One worksheet.
	 *
	 * @param array $sheet     Sheet.
	 * @param int   $tz_offset Offset.
	 * @return string
	 */
	private static function sheet( array $sheet, $tz_offset ) {
		$types  = isset( $sheet['types'] ) ? $sheet['types'] : array();
		$header = array_values( $sheet['header'] );
		$widths = array();
		foreach ( $header as $c => $label ) {
			$widths[ $c ] = mb_strlen( (string) $label ) + 4; // Room for the filter arrow.
		}

		$xml = '<row r="1">';
		foreach ( $header as $c => $label ) {
			$xml .= '<c r="' . self::col( $c + 1 ) . '1" t="inlineStr" s="1"><is><t>' . self::esc( self::clean( $label ) ) . '</t></is></c>';
		}
		$xml .= '</row>';

		$r = 1;
		foreach ( $sheet['rows'] as $row ) {
			++$r;
			$xml .= '<row r="' . $r . '">';
			foreach ( array_values( $row ) as $c => $value ) {
				if ( null === $value || '' === $value ) {
					continue;
				}
				$ref  = self::col( $c + 1 ) . $r;
				$type = isset( $types[ $c ] ) ? $types[ $c ] : 'text';
				if ( 'date' === $type && is_numeric( $value ) ) {
					// Excel dates count days from 1899-12-30, in local time.
					// Whole days plus the time of day, precise to the second (so 9:05 never shows as 9:04).
					$local  = (int) $value + (int) $tz_offset;
					$days   = intdiv( $local, 86400 ) - ( $local < 0 && $local % 86400 ? 1 : 0 );
					$serial = ( $days + 25569 ) + ( $local - $days * 86400 ) / 86400;
					$xml   .= '<c r="' . $ref . '" s="2"><v>' . rtrim( rtrim( sprintf( '%.10F', $serial ), '0' ), '.' ) . '</v></c>';
					$widths[ $c ] = max( isset( $widths[ $c ] ) ? $widths[ $c ] : 0, 17 );
				} elseif ( 'number' === $type && is_numeric( $value ) ) {
					$xml         .= '<c r="' . $ref . '"><v>' . ( 0 + $value ) . '</v></c>';
					$widths[ $c ] = max( isset( $widths[ $c ] ) ? $widths[ $c ] : 0, strlen( (string) $value ) + 2 );
				} else {
					$text         = self::clean( is_array( $value ) ? implode( ', ', $value ) : (string) $value );
					$xml         .= '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">' . self::esc( $text ) . '</t></is></c>';
					$longest      = max( array_map( 'mb_strlen', explode( "\n", $text ) ) );
					$widths[ $c ] = max( isset( $widths[ $c ] ) ? $widths[ $c ] : 0, $longest + 2 );
				}
			}
			$xml .= '</row>';
		}

		$cols = '';
		foreach ( $header as $c => $unused ) {
			$cols .= '<col min="' . ( $c + 1 ) . '" max="' . ( $c + 1 ) . '" width="' . min( 60, max( 8, (int) $widths[ $c ] ) ) . '" customWidth="1"/>';
		}
		$last = self::col( max( 1, count( $header ) ) ) . $r;

		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
			. '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
			. '<dimension ref="A1:' . $last . '"/>'
			. '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
			. '<sheetFormatPr defaultRowHeight="15"/>'
			. '<cols>' . $cols . '</cols>'
			. '<sheetData>' . $xml . '</sheetData>'
			. '<autoFilter ref="A1:' . $last . '"/>'
			. '</worksheet>';
	}

	/**
	 * Styles: 0 default, 1 header (bold, light fill, bottom border), 2 date.
	 *
	 * @return string
	 */
	private static function styles() {
		return '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
			. '<numFmts count="1"><numFmt numFmtId="164" formatCode="yyyy-mm-dd hh:mm"/></numFmts>'
			. '<fonts count="2"><font><sz val="11"/><name val="Calibri"/><family val="2"/></font><font><b/><sz val="11"/><name val="Calibri"/><family val="2"/></font></fonts>'
			. '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FFF0F0F1"/><bgColor indexed="64"/></patternFill></fill></fills>'
			. '<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border><border><left/><right/><top/><bottom style="thin"><color rgb="FFC3C4C7"/></bottom><diagonal/></border></borders>'
			. '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
			. '<cellXfs count="3"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"/><xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs>'
			. '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
			. '</styleSheet>';
	}

	/**
	 * Valid, unique sheet name (31 chars, no []:*?/\).
	 *
	 * @param string   $name  Wanted name.
	 * @param string[] $taken Lowercased names already used.
	 * @return string
	 */
	public static function sheet_name( $name, array $taken ) {
		$name = trim( preg_replace( '/[\[\]:*?\/\\\\]+/', ' ', self::clean( (string) $name ) ), " '" );
		$name = '' === $name ? 'Sheet' : $name;
		$base = mb_substr( $name, 0, 31 );
		$try  = $base;
		for ( $n = 2; in_array( strtolower( $try ), $taken, true ); $n++ ) {
			$suffix = ' (' . $n . ')';
			$try    = mb_substr( $base, 0, 31 - strlen( $suffix ) ) . $suffix;
		}
		return $try;
	}

	/**
	 * Column letters: 1 → A, 27 → AA.
	 *
	 * @param int $n 1-based column.
	 * @return string
	 */
	public static function col( $n ) {
		$s = '';
		while ( $n > 0 ) {
			$m = ( $n - 1 ) % 26;
			$s = chr( 65 + $m ) . $s;
			$n = intdiv( $n - 1, 26 );
		}
		return $s;
	}

	/**
	 * Text Excel accepts: valid UTF-8, no control characters, within the cell limit.
	 *
	 * @param string $s Text.
	 * @return string
	 */
	private static function clean( $s ) {
		$s = (string) $s;
		if ( ! preg_match( '//u', $s ) ) {
			$s = function_exists( 'mb_convert_encoding' ) ? mb_convert_encoding( $s, 'UTF-8', 'UTF-8' ) : preg_replace( '/[\x80-\xFF]/', '?', $s );
		}
		$s = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', str_replace( "\r\n", "\n", $s ) );
		return mb_substr( $s, 0, self::MAX_CELL );
	}

	/**
	 * XML escape.
	 *
	 * @param string $s Text.
	 * @return string
	 */
	private static function esc( $s ) {
		return htmlspecialchars( (string) $s, ENT_QUOTES | ENT_XML1, 'UTF-8' );
	}

	/**
	 * Minimal ZIP writer (deflate when zlib is available, otherwise stored).
	 *
	 * @param array $files Path => contents.
	 * @return string
	 */
	public static function zip( array $files ) {
		$t       = getdate();
		$time    = ( $t['hours'] << 11 ) | ( $t['minutes'] << 5 ) | intdiv( $t['seconds'], 2 );
		$date    = ( ( $t['year'] - 1980 ) << 9 ) | ( $t['mon'] << 5 ) | $t['mday'];
		$out     = '';
		$central = '';
		foreach ( $files as $name => $data ) {
			$crc    = crc32( $data );
			$packed = function_exists( 'gzdeflate' ) ? gzdeflate( $data, 6 ) : false;
			$method = false === $packed ? 0 : 8;
			$body   = false === $packed ? $data : $packed;
			$offset = strlen( $out );
			$out   .= pack( 'VvvvvvVVVvv', 0x04034b50, 20, 0x0800, $method, $time, $date, $crc, strlen( $body ), strlen( $data ), strlen( $name ), 0 ) . $name . $body;
			$central .= pack( 'VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, $method, $time, $date, $crc, strlen( $body ), strlen( $data ), strlen( $name ), 0, 0, 0, 0, 0, $offset ) . $name;
		}
		return $out . $central . pack( 'VvvvvVVv', 0x06054b50, 0, 0, count( $files ), count( $files ), strlen( $central ), strlen( $out ), 0 );
	}
}
