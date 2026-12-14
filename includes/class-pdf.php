<?php
/**
 * Entry PDFs: download from the inbox, or attach to a notification.
 *
 * A small PDF writer with no dependencies (no Composer, no external
 * service), so it works on any host. Text in English and Western European
 * languages uses the PDF base font (Helvetica), so those files stay tiny.
 * When a document has any other character (Polish, Turkish, Vietnamese,
 * Greek, Cyrillic, Hebrew…), it embeds only the glyphs it uses from a
 * Unicode font (bundled DejaVu Sans, or any TrueType font set with the
 * `crizforms_pdf_font` filter, e.g. one with Chinese, Japanese or Korean).
 * Right-to-left text isn't reordered, and Arabic isn't shaped.
 *
 * @package CrizForms
 */

namespace CrizForms;

defined( 'ABSPATH' ) || exit;

/**
 * Pdf.
 */
class Pdf {

	/** Helvetica widths (1/1000 em), Windows-1252 codes 32–126. */
	const W_REG_ASCII = array( 278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556, 1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556, 333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584 );

	/** Helvetica-Bold widths, codes 32–126. */
	const W_BOLD_ASCII = array( 278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611, 975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556, 333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611, 611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584 );

	/** Helvetica widths, codes 128–255 (bold is close enough at +6%). */
	const W_REG_HIGH = array( 556, 278, 222, 556, 333, 1000, 556, 556, 333, 1000, 667, 333, 1000, 278, 611, 278, 278, 222, 222, 333, 333, 350, 556, 1000, 333, 1000, 500, 333, 944, 278, 500, 667, 278, 333, 556, 556, 556, 556, 260, 556, 333, 737, 370, 556, 584, 333, 737, 333, 400, 584, 333, 333, 333, 556, 537, 278, 333, 333, 365, 556, 834, 834, 834, 611, 667, 667, 667, 667, 667, 667, 1000, 722, 667, 667, 667, 667, 278, 278, 278, 278, 722, 722, 778, 778, 778, 778, 778, 584, 778, 722, 722, 722, 722, 667, 667, 611, 556, 556, 556, 556, 556, 556, 889, 500, 556, 556, 556, 556, 278, 278, 278, 278, 556, 556, 556, 556, 556, 556, 556, 584, 611, 556, 556, 556, 556, 500, 556, 500 );

	/** Unicode → Windows-1252 for the 0x80–0x9F block. */
	const CP1252 = array( 0x20AC => 0x80, 0x201A => 0x82, 0x0192 => 0x83, 0x201E => 0x84, 0x2026 => 0x85, 0x2020 => 0x86, 0x2021 => 0x87, 0x02C6 => 0x88, 0x2030 => 0x89, 0x0160 => 0x8A, 0x2039 => 0x8B, 0x0152 => 0x8C, 0x017D => 0x8E, 0x2018 => 0x91, 0x2019 => 0x92, 0x201C => 0x93, 0x201D => 0x94, 0x2022 => 0x95, 0x2013 => 0x96, 0x2014 => 0x97, 0x02DC => 0x98, 0x2122 => 0x99, 0x0161 => 0x9A, 0x203A => 0x9B, 0x0153 => 0x9C, 0x017E => 0x9E, 0x0178 => 0x9F );

	const C_TEXT   = '1d2327';
	const C_MUTED  = '646970';
	const C_FAINT  = '8c8f94';
	const C_LINE   = 'e2e4e7';
	const C_ACCENT = '2271b1';
	const C_BAD    = 'b32d2e';

	/** @var float */
	private $pw;
	/** @var float */
	private $ph;
	/** @var float */
	private $m = 54;
	/** @var string[] Finished page streams. */
	private $pages = array();
	/** @var string Current page stream. */
	private $cur = '';
	/** @var float Cursor (PDF y grows upward). */
	private $y = 0;
	/** @var string */
	private $running_head = '';
	/** @var array Where each document starts when one file holds several: [ page index, bookmark title ]. */
	private $starts = array();
	/** @var PdfFont|null The embedded Unicode font, when the documents need one. */
	private $font = null;
	/** @var array<int, int> Glyphs used => code point (for the subset and copy/paste). */
	private $used = array();

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_post_crizforms_pdf', array( __CLASS__, 'download' ) );
		add_action( 'admin_post_' . self::BULK_ACTION, array( __CLASS__, 'download_many' ) );
	}

	/** admin-post action for one PDF of many entries. */
	const BULK_ACTION = 'crizforms_pdf_bulk';

	/** Most entries in one PDF (keeps it inside PHP's time and memory limits on ordinary hosting). */
	const BULK_MAX = 200;

	/**
	 * Signed link for "Download as one PDF" (add ids=1,2,3 or the Export dialog's filters).
	 *
	 * @return string
	 */
	public static function bulk_url() {
		return Plugin::signed_url( admin_url( 'admin-post.php?action=' . self::BULK_ACTION ), self::BULK_ACTION );
	}

	/**
	 * Which entries a bulk request asks for: ids=1,2,3, or the Export dialog's filters.
	 *
	 * @param array $src Request data (unslashed).
	 * @return array{ids:int[],label:string,more:bool}
	 */
	public static function pick( array $src ) {
		if ( isset( $src['ids'] ) && '' !== (string) $src['ids'] ) {
			$ids = array_values( array_unique( array_filter( array_map( 'absint', explode( ',', (string) $src['ids'] ) ) ) ) );
			sort( $ids );
			return array(
				'ids'   => array_slice( $ids, 0, self::BULK_MAX ),
				'label' => 1 === count( $ids ) ? 'entry-' . $ids[0] : count( $ids ) . '-entries',
				'more'  => count( $ids ) > self::BULK_MAX,
			);
		}
		$args = Export::args( $src );
		$ids  = Entries::ids( $args, self::BULK_MAX + 1, 'ASC' );
		return array(
			'ids'   => array_slice( $ids, 0, self::BULK_MAX ),
			'label' => 'entries-' . Export::range_label( $args ),
			'more'  => count( $ids ) > self::BULK_MAX,
		);
	}

	/**
	 * admin-post handler: one PDF of many entries, each on its own pages, as a download.
	 */
	public static function download_many() {
		if ( ! Rest_Admin::can_entries() || ! check_admin_referer( self::BULK_ACTION ) ) {
			wp_die( esc_html__( 'You are not allowed to download these entries.', 'criz-forms' ), '', array( 'response' => 403 ) );
		}
		$pick = self::pick( wp_unslash( $_GET ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- sanitized in pick().
		if ( $pick['more'] ) {
			/* translators: %d: maximum number of entries */
			wp_die( esc_html( sprintf( __( 'That\'s more than %d entries. Pick a shorter date range or one form, and download them in parts.', 'criz-forms' ), self::BULK_MAX ) ), '', array( 'response' => 413 ) );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged
		}
		$mode = isset( $_GET['mode'] ) && 'answers' === sanitize_key( wp_unslash( $_GET['mode'] ) ) ? 'answers' : 'full';
		$pdf  = $pick['ids'] ? self::for_entries( $pick['ids'], $mode ) : null;
		if ( ! $pdf ) {
			wp_die( esc_html__( 'No entries match.', 'criz-forms' ), '', array( 'response' => 404 ) );
		}
		$name = sanitize_file_name( 'criz-forms-' . $pick['label'] . '.pdf' );
		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		header( 'Content-Length: ' . strlen( $pdf['bytes'] ) );
		header( 'X-Content-Type-Options: nosniff' );
		echo $pdf['bytes']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary PDF.
		exit;
	}

	/**
	 * Signed download link for the inbox.
	 *
	 * @param int $entry_id Entry.
	 * @return string
	 */
	public static function url( $entry_id ) {
		return Plugin::signed_url(
			add_query_arg(
				array(
					'action' => 'crizforms_pdf',
					'entry'  => (int) $entry_id,
				),
				admin_url( 'admin-post.php' )
			),
			'crizforms_pdf_' . (int) $entry_id
		);
	}

	/**
	 * admin-post handler: stream the PDF inline.
	 */
	public static function download() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$id    = isset( $_GET['entry'] ) ? absint( $_GET['entry'] ) : 0;
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_key( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		// phpcs:enable
		if ( ! $id || ! Rest_Admin::can_entries() || ! wp_verify_nonce( $nonce, 'crizforms_pdf_' . $id ) ) {
			wp_die( esc_html__( 'You are not allowed to download this entry.', 'criz-forms' ), '', array( 'response' => 403 ) );
		}
		$pdf = self::for_entry( $id, 'full' );
		if ( ! $pdf ) {
			wp_die( esc_html__( 'Entry not found.', 'criz-forms' ), '', array( 'response' => 404 ) );
		}
		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: inline; filename="' . $pdf['filename'] . '"' );
		header( 'Content-Length: ' . strlen( $pdf['bytes'] ) );
		header( 'X-Content-Type-Options: nosniff' );
		echo $pdf['bytes']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary PDF.
		exit;
	}

	/**
	 * Delete a temporary attachment and its folder (see Uploads::temp_dir()).
	 *
	 * @param string $path Path of a file in a folder made by Uploads::temp_dir().
	 */
	public static function cleanup( $path ) {
		if ( $path && is_file( $path ) && false !== strpos( wp_normalize_path( $path ), wp_normalize_path( Uploads::dir() . '/tmp/' ) ) ) {
			wp_delete_file( $path );
			@rmdir( dirname( $path ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
	}

	/**
	 * Build the PDF for an entry.
	 *
	 * @param int    $entry_id Entry.
	 * @param string $mode     answers (answers + consent) | full (also source, add-on sections, spam check).
	 * @return array{bytes:string,filename:string}|null
	 */
	public static function for_entry( $entry_id, $mode = 'full' ) {
		$d = self::document( $entry_id, $mode );
		return $d ? array(
			'bytes'    => self::render( $d['doc'] ),
			'filename' => $d['filename'],
		) : null;
	}

	/**
	 * One PDF with several entries, each starting on a new page, with a bookmark per entry and
	 * page numbers counted per entry. Entries that no longer exist are skipped.
	 *
	 * @param int[]  $ids   Entry IDs, in order.
	 * @param string $mode  answers | full.
	 * @param string $title Title for the file's properties.
	 * @return array{bytes:string,count:int}|null
	 */
	public static function for_entries( array $ids, $mode = 'full', $title = '' ) {
		$docs = array();
		foreach ( $ids as $id ) {
			$d = self::document( (int) $id, $mode );
			if ( $d ) {
				$docs[] = $d['doc'];
			}
		}
		if ( ! $docs ) {
			return null;
		}
		return array(
			'bytes' => self::render_many( $docs, '' !== $title ? $title : __( 'Form entries', 'criz-forms' ) ),
			'count' => count( $docs ),
		);
	}

	/**
	 * The document for an entry (before rendering).
	 *
	 * @param int    $entry_id Entry.
	 * @param string $mode     answers | full.
	 * @return array{doc:array,filename:string}|null
	 */
	public static function document( $entry_id, $mode = 'full' ) {
		$raw   = Entries::get_raw( $entry_id );
		$entry = $raw ? Entries::get( $entry_id ) : null;
		if ( ! $entry ) {
			return null;
		}
		$title = $entry['form_title'] ? $entry['form_title'] : __( 'Form entry', 'criz-forms' );
		$time  = strtotime( $raw['created_at'] . ' UTC' );
		$fmt   = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$doc   = array(
			'site'     => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'title'    => $title,
			'ref'      => sprintf( /* translators: %d: entry ID */ __( 'Entry #%d', 'criz-forms' ), $entry['id'] ),
			/* translators: %s: date and time */
			'meta'     => sprintf( __( 'Submitted %s', 'criz-forms' ), wp_date( $fmt, $time ) ),
			'sections' => array(),
		);
		if ( 'spam' === $entry['status'] ) {
			$doc['meta'] .= ' · ' . __( 'Marked as spam', 'criz-forms' );
		}

		$rows = array();
		foreach ( $entry['fields'] as $f ) {
			if ( '' !== trim( (string) $f['value'] ) ) {
				$rows[] = array( $f['label'], ! empty( $f['lines'] ) ? implode( "\n", $f['lines'] ) : $f['value'] );
			}
		}
		foreach ( $entry['files'] as $file ) {
			$rows[] = array( __( 'File', 'criz-forms' ), $file['original'] . ' (' . size_format( $file['size'] ) . ')' );
		}
		$doc['sections'][] = array( __( 'Answers', 'criz-forms' ), $rows );

		if ( 'full' === $mode ) {
			$a     = is_array( $entry['attribution'] ) ? $entry['attribution'] : array();
			$first = isset( $a['first'] ) ? $a['first'] : array();
			$last  = isset( $a['last'] ) ? $a['last'] : array();
			$touch = function ( $t ) {
				return trim( ( isset( $t['source'] ) ? $t['source'] : '' ) . ' / ' . ( isset( $t['medium'] ) ? $t['medium'] : '' ), ' /' );
			};
			$ads   = array(
				'google_ads'    => 'Google Ads',
				'microsoft_ads' => 'Microsoft Ads',
				'meta'          => 'Meta',
				'tiktok'        => 'TikTok',
				'linkedin'      => 'LinkedIn',
				'x'             => 'X',
			);
			$click = isset( $last['click_id_type'] ) && $last['click_id_type'] ? $last['click_id_type'] : ( isset( $first['click_id_type'] ) ? $first['click_id_type'] : '' );
			$rows  = array(
				array( __( 'Channel', 'criz-forms' ), $entry['channel'] ),
				array( __( 'Last touch', 'criz-forms' ), $touch( $last ) ),
				array( __( 'Campaign', 'criz-forms' ), isset( $last['campaign'] ) ? $last['campaign'] : '' ),
				array( __( 'Keyword', 'criz-forms' ), isset( $last['term'] ) ? $last['term'] : '' ),
				array( __( 'First touch', 'criz-forms' ), $touch( $first ) . ( ! empty( $a['first_channel'] ) ? ' · ' . $a['first_channel'] : '' ) ),
				array( __( 'Ad click', 'criz-forms' ), $click ? ( isset( $ads[ $click ] ) ? $ads[ $click ] : $click ) : '' ),
				array( __( 'Landing page', 'criz-forms' ), $entry['landing_page'] ),
				array( __( 'Referrer', 'criz-forms' ), $entry['referrer'] ),
				array( __( 'Submitted from', 'criz-forms' ), $entry['conversion_page'] ),
			);
			$doc['sections'][] = array(
				__( 'Where they came from', 'criz-forms' ),
				array_values(
					array_filter(
						$rows,
						function ( $r ) {
							return '' !== trim( (string) $r[1] );
						}
					)
				),
			);

			/**
			 * Extra sections after "Where they came from" (Pro: the visitor journey).
			 *
			 * @param array $sections List of [ title, rows ]; each row is [ label, value, 'strong'? ].
			 * @param array $entry    Entry (as the admin screens see it).
			 * @param array $raw      Raw row.
			 */
			foreach ( (array) apply_filters( 'crizforms_pdf_sections', array(), $entry, $raw ) as $section ) {
				if ( is_array( $section ) && isset( $section[0], $section[1] ) && is_string( $section[0] ) && is_array( $section[1] ) ) {
					$doc['sections'][] = array( $section[0], $section[1] );
				}
			}

			if ( (int) $entry['spam_score'] > 0 || 'spam' === $entry['status'] ) {
				$rows = array( array( __( 'Score', 'criz-forms' ), (string) (int) $entry['spam_score'] ) );
				foreach ( (array) $entry['spam_reasons'] as $r ) {
					$rows[] = array( '+' . (int) $r['points'], $r['label'] );
				}
				$doc['sections'][] = array( __( 'Spam check', 'criz-forms' ), $rows );
			}
		}

		$rows = array();
		foreach ( (array) $entry['consent'] as $c ) {
			$rows[] = array(
				! empty( $c['given'] ) ? __( 'Given', 'criz-forms' ) : __( 'Not given', 'criz-forms' ),
				'“' . $c['text'] . '”' . "\n" . wp_date( $fmt, strtotime( $c['at'] ) ) . ' · sha256 ' . substr( (string) $c['hash'], 0, 16 ),
			);
		}
		if ( $rows ) {
			$doc['sections'][] = array( __( 'Consent', 'criz-forms' ), $rows );
		}

		$doc  = apply_filters( 'crizforms_pdf_document', $doc, $entry, $mode );
		$slug = sanitize_title( $title );
		return array(
			'doc'      => $doc,
			'filename' => sanitize_file_name( ( $slug ? $slug : 'entry' ) . '-entry-' . (int) $entry['id'] . '.pdf' ),
		);
	}

	/**
	 * Render a document: { site, title, ref, meta, sections: [ [ title, [ [label, value, style?] ] ] ] }.
	 *
	 * @param array $doc Document.
	 * @return string PDF bytes.
	 */
	public static function render( array $doc ) {
		$paper = apply_filters( 'crizforms_pdf_paper', in_array( get_locale(), array( 'en_US', 'en_CA', 'fr_CA', 'es_MX', 'es_CO', 'es_CL', 'es_VE', 'es_PR', 'en_PH' ), true ) ? 'letter' : 'a4' );
		$pdf   = new self( 'a4' === $paper ? array( 595.28, 841.89 ) : array( 612, 792 ) );
		$pdf->font = self::font_for( array( $doc ) );
		$pdf->body( $doc );
		return $pdf->output( $doc );
	}

	/**
	 * Render several documents into one PDF.
	 *
	 * @param array  $docs  Documents (see render()).
	 * @param string $title File title.
	 * @return string PDF bytes.
	 */
	public static function render_many( array $docs, $title ) {
		$paper = apply_filters( 'crizforms_pdf_paper', in_array( get_locale(), array( 'en_US', 'en_CA', 'fr_CA', 'es_MX', 'es_CO', 'es_CL', 'es_VE', 'es_PR', 'en_PH' ), true ) ? 'letter' : 'a4' );
		$pdf   = new self( 'a4' === $paper ? array( 595.28, 841.89 ) : array( 612, 792 ) );
		$pdf->font = self::font_for( $docs, $title );
		foreach ( array_values( $docs ) as $i => $doc ) {
			if ( $i > 0 ) {
				$pdf->pages[] = $pdf->cur;
				$pdf->cur     = '';
			}
			$pdf->starts[] = array( count( $pdf->pages ), (string) $doc['title'] . ' · ' . (string) $doc['ref'] );
			$pdf->body( $doc );
		}
		return $pdf->output(
			array(
				'title' => $title,
				/* translators: %d: number of entries */
				'ref'   => sprintf( _n( '%d entry', '%d entries', count( $docs ), 'criz-forms' ), count( $docs ) ),
			)
		);
	}

	/**
	 * The Unicode font, when any text (including the translated footer) has a character the
	 * base font can't show; null keeps the small Helvetica file.
	 *
	 * @param array[] $docs  Documents.
	 * @param string  $extra More text (a file title).
	 * @return PdfFont|null
	 */
	public static function font_for( array $docs, $extra = '' ) {
		$texts = array(
			(string) $extra,
			/* translators: 1: plugin name, 2: date */
			sprintf( __( 'Generated by %1$s · %2$s', 'criz-forms' ), Brand::name(), '' ),
			/* translators: 1: page number, 2: page count */
			__( 'Page %1$d of %2$d', 'criz-forms' ),
			wp_date( get_option( 'date_format', 'F j, Y' ) ),
		);
		foreach ( $docs as $doc ) {
			foreach ( array( 'title', 'ref', 'site', 'meta' ) as $k ) {
				$texts[] = isset( $doc[ $k ] ) ? (string) $doc[ $k ] : '';
			}
			foreach ( isset( $doc['sections'] ) ? (array) $doc['sections'] : array() as $sec ) {
				$texts[] = (string) $sec[0];
				foreach ( isset( $sec[1] ) ? (array) $sec[1] : array() as $row ) {
					$texts[] = (string) $row[0] . "\n" . (string) $row[1];
				}
			}
		}
		$need = false;
		foreach ( $texts as $t ) {
			if ( preg_match( '/[^\x00-\x7F]/', $t ) && ! self::latin_only( $t ) ) {
				$need = true;
				break;
			}
		}
		if ( ! $need ) {
			return null;
		}
		/**
		 * TrueType font for PDFs whose text isn't all Western European. Must have TrueType (glyf)
		 * outlines; return '' to keep "?" for those characters.
		 *
		 * @param string $path Font file.
		 */
		return PdfFont::load( (string) apply_filters( 'crizforms_pdf_font', CRIZFORMS_DIR . 'assets/fonts/DejaVuSans.ttf' ) );
	}

	/**
	 * Whether every character of a string has a Windows-1252 form (the base font can show it).
	 *
	 * @param string $s UTF-8.
	 * @return bool
	 */
	public static function latin_only( $s ) {
		return false === strpos( self::enc( $s ), '?' ) || substr_count( self::enc( $s ), '?' ) === substr_count( (string) $s, '?' );
	}

	/**
	 * Text in the form the current font uses: Windows-1252 bytes, or clean UTF-8 for the Unicode font.
	 *
	 * @param string $s UTF-8.
	 * @return string
	 */
	private function t( $s ) {
		if ( ! $this->font ) {
			return self::enc( $s );
		}
		$s = str_replace( "\t", '    ', (string) $s );
		$s = preg_replace( '/[\x00-\x09\x0B-\x1F\x7F]|\x{200B}|\x{200D}|[\x{FE00}-\x{FE0F}]/u', '', $s );
		return null === $s ? self::enc( '' ) : $s;
	}

	/**
	 * Width of text from t() in points.
	 *
	 * @param string $text Text.
	 * @param float  $size Size.
	 * @param bool   $bold Bold.
	 * @return float
	 */
	private function measure( $text, $size, $bold ) {
		if ( ! $this->font ) {
			return self::width( $text, $size, $bold );
		}
		$w = 0;
		foreach ( self::codepoints( $text ) as $cp ) {
			$w += $this->font->width( $this->glyph( $cp ) );
		}
		return $w * $size / 1000;
	}

	/**
	 * Glyph for a character ("?" when the font hasn't got it).
	 *
	 * @param int $cp Code point.
	 * @return int
	 */
	private function glyph( $cp ) {
		$g = $this->font->gid( $cp );
		return $g ? $g : $this->font->gid( 0x3F );
	}

	/**
	 * Characters of text from t().
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	private function chars( $text ) {
		if ( ! $this->font ) {
			return str_split( $text );
		}
		$c = preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY );
		return is_array( $c ) ? $c : str_split( $text );
	}

	/**
	 * Lay out one document from the current page on.
	 *
	 * @param array $doc Document.
	 */
	private function body( array $doc ) {
		$this->running_head = $this->t( $doc['title'] . ' · ' . $doc['ref'] );
		$this->first_page( $doc );
		foreach ( $doc['sections'] as $section ) {
			if ( empty( $section[1] ) ) {
				continue;
			}
			$this->section( $section[0] );
			foreach ( $section[1] as $row ) {
				$this->row( (string) $row[0], (string) $row[1], isset( $row[2] ) ? $row[2] : '' );
			}
		}
	}

	/**
	 * @param float[] $size Width, height in points.
	 */
	private function __construct( array $size ) {
		list( $this->pw, $this->ph ) = $size;
	}

	/* ----------------------------------------------------------- Layout */

	/**
	 * Header block.
	 *
	 * @param array $doc Document.
	 */
	private function first_page( array $doc ) {
		$this->cur = '';
		$this->rect( 0, $this->ph - 4, $this->pw, 4, self::C_ACCENT );
		$top = $this->ph - $this->m + 6;
		$this->text( $this->m, $top, $this->t( $doc['site'] ), 9, true, self::C_MUTED );
		$ref = $this->t( $doc['ref'] );
		$this->text( $this->pw - $this->m - $this->measure( $ref, 9, false ), $top, $ref, 9, false, self::C_FAINT );
		$y     = $top - 30;
		$lines = $this->wrap( $this->t( $doc['title'] ), 20, true, $this->pw - 2 * $this->m );
		foreach ( $lines as $line ) {
			$this->text( $this->m, $y, $line, 20, true, self::C_TEXT );
			$y -= 24;
		}
		$this->text( $this->m, $y + 4, $this->t( $doc['meta'] ), 9.5, false, self::C_MUTED );
		$this->y = $y - 14;
		$this->line( $this->m, $this->y, $this->pw - $this->m, $this->y, 'c3c4c7', 0.75 );
		$this->y -= 6;
	}

	/**
	 * Continuation page.
	 */
	private function new_page() {
		$this->pages[] = $this->cur;
		$this->cur     = '';
		$top           = $this->ph - $this->m + 6;
		$this->text( $this->m, $top, $this->running_head, 8.5, false, self::C_FAINT );
		$this->line( $this->m, $top - 10, $this->pw - $this->m, $top - 10, self::C_LINE, 0.5 );
		$this->y = $top - 16;
	}

	/**
	 * Lowest y content may use (footer sits below).
	 *
	 * @return float
	 */
	private function floor() {
		return $this->m + 8;
	}

	/**
	 * Section heading, kept with its first row.
	 *
	 * @param string $title Title.
	 */
	private function section( $title ) {
		if ( $this->y - 64 < $this->floor() ) {
			$this->new_page();
		}
		$this->y -= 24;
		$this->text( $this->m, $this->y, $this->t( $this->font && function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $title ) : strtoupper( $title ) ), 8, true, self::C_FAINT, 0.8 );
		$this->y -= 6;
	}

	/**
	 * Label / value row; long values flow onto the next page.
	 *
	 * @param string $label Label.
	 * @param string $value Value.
	 * @param string $style '' | strong.
	 */
	private function row( $label, $value, $style = '' ) {
		$lw     = 128;
		$gap    = 16;
		$vx     = $this->m + $lw + $gap;
		$vw     = $this->pw - $this->m - $vx;
		$pad    = 5.5;
		$bold   = 'strong' === $style;
		$llines = $this->wrap( $this->t( $label ), 9, false, $lw );
		$vlines = $this->wrap( $this->t( $value ), 10, $bold, $vw );
		$lh     = 14;

		if ( $this->y - $pad - $lh < $this->floor() ) {
			$this->new_page();
		}
		$top   = $this->y - $pad - 9.5;
		$ly    = $top;
		$vy    = $top;
		$fresh = true;
		foreach ( $vlines as $i => $line ) {
			if ( $vy < $this->floor() ) {
				$this->new_page();
				$vy    = $this->y - $pad - 9.5;
				$ly    = $vy;
				$fresh = false;
			}
			if ( '' !== $line ) {
				$this->text( $vx, $vy, $line, 10, $bold, self::C_TEXT );
			}
			if ( 0 === $i && $fresh ) {
				foreach ( $llines as $l ) {
					$this->text( $this->m, $ly, $l, 9, false, self::C_MUTED );
					$ly -= 12;
				}
			}
			$vy -= $lh;
		}
		$vbottom = $vy + $lh - 3; // Last value baseline, minus descent.
		$lbottom = $fresh ? $ly + 12 - 3 : $vbottom;
		$this->y = min( $vbottom, $lbottom ) - $pad;
		$this->line( $this->m, $this->y, $this->pw - $this->m, $this->y, self::C_LINE, 0.5 );
	}

	/* -------------------------------------------------------- Drawing */

	/**
	 * Text at a baseline.
	 *
	 * @param float  $x     X.
	 * @param float  $y     Baseline.
	 * @param string $bytes Windows-1252 text.
	 * @param float  $size  Size.
	 * @param bool   $bold  Bold.
	 * @param string $color Hex.
	 * @param float  $tc    Letter spacing.
	 */
	private function text( $x, $y, $bytes, $size, $bold, $color, $tc = 0 ) {
		if ( ! $this->font ) {
			$this->cur .= sprintf( "BT /%s %.2F Tf %s rg %.2F Tc %.2F %.2F Td (%s) Tj ET\n", $bold ? 'F2' : 'F1', $size, self::rgb( $color ), $tc, $x, $y, self::escape( $bytes ) );
			return;
		}
		$hex = '';
		foreach ( self::codepoints( $bytes ) as $cp ) {
			$g = $this->glyph( $cp );
			if ( ! isset( $this->used[ $g ] ) ) {
				$this->used[ $g ] = $this->font->gid( $cp ) ? $cp : 0x3F;
			}
			$hex .= sprintf( '%04X', $g );
		}
		// One font for both weights: bold is drawn with a thin outline (render mode 2).
		$weight      = $bold ? sprintf( '%s RG %.2F w 2 Tr ', self::rgb( $color ), $size * 0.035 ) : '0 Tr ';
		$this->cur .= sprintf( "BT /F1 %.2F Tf %s rg %s%.2F Tc %.2F %.2F Td <%s> Tj ET\n", $size, self::rgb( $color ), $weight, $tc, $x, $y, $hex );
	}

	/**
	 * Stroke a line.
	 *
	 * @param float  $x1    X1.
	 * @param float  $y1    Y1.
	 * @param float  $x2    X2.
	 * @param float  $y2    Y2.
	 * @param string $color Hex.
	 * @param float  $w     Width.
	 */
	private function line( $x1, $y1, $x2, $y2, $color, $w ) {
		$this->cur .= sprintf( "%s RG %.2F w %.2F %.2F m %.2F %.2F l S\n", self::rgb( $color ), $w, $x1, $y1, $x2, $y2 );
	}

	/**
	 * Fill a rectangle.
	 *
	 * @param float  $x     X.
	 * @param float  $y     Y.
	 * @param float  $w     W.
	 * @param float  $h     H.
	 * @param string $color Hex.
	 */
	private function rect( $x, $y, $w, $h, $color ) {
		$this->cur .= sprintf( "%s rg %.2F %.2F %.2F %.2F re f\n", self::rgb( $color ), $x, $y, $w, $h );
	}

	/**
	 * Word-wrap Windows-1252 text; overlong words (URLs) break anywhere.
	 *
	 * @param string $bytes Text.
	 * @param float  $size  Size.
	 * @param bool   $bold  Bold.
	 * @param float  $width Max width.
	 * @return string[]
	 */
	private function wrap( $bytes, $size, $bold, $width ) {
		$lines = array();
		foreach ( explode( "\n", str_replace( "\r", '', $bytes ) ) as $para ) {
			$para = rtrim( $para );
			if ( '' === $para ) {
				$lines[] = '';
				continue;
			}
			$line = '';
			foreach ( explode( ' ', $para ) as $word ) {
				$try = '' === $line ? $word : $line . ' ' . $word;
				if ( $this->measure( $try, $size, $bold ) <= $width ) {
					$line = $try;
					continue;
				}
				if ( '' !== $line ) {
					$lines[] = $line;
				}
				$chars = $this->chars( $word );
				while ( count( $chars ) > 1 && $this->measure( $word, $size, $bold ) > $width ) {
					$n = 1;
					while ( $n < count( $chars ) - 1 && $this->measure( implode( '', array_slice( $chars, 0, $n + 1 ) ), $size, $bold ) <= $width ) {
						++$n;
					}
					$lines[] = implode( '', array_slice( $chars, 0, $n ) );
					$chars   = array_slice( $chars, $n );
					$word    = implode( '', $chars );
				}
				$line = $word;
			}
			$lines[] = $line;
		}
		while ( count( $lines ) > 1 && '' === end( $lines ) ) {
			array_pop( $lines );
		}
		return $lines ? $lines : array( '' );
	}

	/**
	 * Text width in points.
	 *
	 * @param string $bytes Windows-1252 text.
	 * @param float  $size  Size.
	 * @param bool   $bold  Bold.
	 * @return float
	 */
	public static function width( $bytes, $size, $bold ) {
		$w     = 0;
		$ascii = $bold ? self::W_BOLD_ASCII : self::W_REG_ASCII;
		$len   = strlen( $bytes );
		for ( $i = 0; $i < $len; $i++ ) {
			$c = ord( $bytes[ $i ] );
			if ( $c >= 32 && $c <= 126 ) {
				$w += $ascii[ $c - 32 ];
			} elseif ( $c >= 128 ) {
				$w += self::W_REG_HIGH[ $c - 128 ] * ( $bold ? 1.06 : 1 );
			} else {
				$w += 556;
			}
		}
		return $w * $size / 1000;
	}

	/* ---------------------------------------------------------- Output */

	/**
	 * Assemble objects, xref and trailer.
	 *
	 * @param array $doc Document.
	 * @return string
	 */
	private function output( array $doc ) {
		$this->pages[] = $this->cur;
		$this->cur     = '';
		$total         = count( $this->pages );
		$stamp         = $this->t(
			/* translators: 1: plugin name, 2: date */
			sprintf( __( 'Generated by %1$s · %2$s', 'criz-forms' ), Brand::name(), wp_date( get_option( 'date_format' ) ) )
		);

		$objects = array(
			1 => '<< /Type /Catalog /Pages 2 0 R >>',
			2 => '',
			3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
			4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
			5 => sprintf( '<< /Title %s /Producer %s /CreationDate (D:%sZ) >>', self::utf16( $doc['title'] . ' · ' . $doc['ref'] ), self::utf16( Brand::get()['white_label'] ? Brand::name() : 'Criz Forms ' . CRIZFORMS_VERSION ), gmdate( 'YmdHis' ) ),
		);
		if ( $this->font ) {
			// Filled in after the pages, once every glyph used is known: 3 Type0 font, 4 CID font,
			// 6 descriptor, 7 font file (subset), 8 ToUnicode map (copy and search work).
			$objects[3] = '';
			$objects[4] = '';
			$objects[6] = '';
			$objects[7] = '';
			$objects[8] = '';
		}
		$fonts = $this->font ? '/F1 3 0 R /F2 3 0 R' : '/F1 3 0 R /F2 4 0 R';
		$kids    = array();
		$starts  = $this->starts ? $this->starts : array( array( 0, '' ) );
		foreach ( $this->pages as $i => $stream ) {
			// Page numbers count within each document, so a printed stack of entries reads naturally.
			$first = 0;
			$next  = $total;
			foreach ( $starts as $k => $st ) {
				if ( $st[0] <= $i ) {
					$first = $st[0];
					$next  = isset( $starts[ $k + 1 ] ) ? $starts[ $k + 1 ][0] : $total;
				}
			}
			$this->cur = '';
			$this->text( $this->m, $this->m - 22, $stamp, 8, false, self::C_FAINT );
			/* translators: 1: page, 2: total */
			$num = $this->t( sprintf( __( 'Page %1$d of %2$d', 'criz-forms' ), $i - $first + 1, $next - $first ) );
			$this->text( $this->pw - $this->m - $this->measure( $num, 8, false ), $this->m - 22, $num, 8, false, self::C_FAINT );
			$stream .= $this->cur;

			$filter = '';
			if ( function_exists( 'gzcompress' ) ) {
				$stream = gzcompress( $stream, 6 );
				$filter = ' /Filter /FlateDecode';
			}
			$content             = count( $objects ) + 1;
			$objects[ $content ] = '<< /Length ' . strlen( $stream ) . $filter . " >>\nstream\n" . $stream . "\nendstream";
			$page                = count( $objects ) + 1;
			$objects[ $page ]    = sprintf( '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << %s >> >> /Contents %d 0 R >>', $this->pw, $this->ph, $fonts, $content );
			$kids[]              = $page . ' 0 R';
		}
		$objects[2] = '<< /Type /Pages /Kids [' . implode( ' ', $kids ) . '] /Count ' . $total . ' >>';
		if ( $this->font ) {
			$this->font_objects( $objects );
		}

		// Bookmarks, one per document, when the file holds several.
		if ( count( $this->starts ) > 1 ) {
			$root  = count( $objects ) + 1;
			$first = $root + 1;
			$n     = count( $this->starts );
			foreach ( $this->starts as $k => $st ) {
				$id             = $first + $k;
				$objects[ $id ] = sprintf(
					'<< /Title %s /Parent %d 0 R%s%s /Dest [%s /XYZ null null null] >>',
					self::utf16( $st[1] ),
					$root,
					$k > 0 ? ' /Prev ' . ( $id - 1 ) . ' 0 R' : '',
					$k < $n - 1 ? ' /Next ' . ( $id + 1 ) . ' 0 R' : '',
					$kids[ $st[0] ]
				);
			}
			$objects[ $root ] = sprintf( '<< /Type /Outlines /First %d 0 R /Last %d 0 R /Count %d >>', $first, $first + $n - 1, $n );
			ksort( $objects );
			$objects[1] = sprintf( '<< /Type /Catalog /Pages 2 0 R /Outlines %d 0 R /PageMode /UseOutlines >>', $root );
		}

		$out     = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
		$offsets = array();
		foreach ( $objects as $n => $body ) {
			$offsets[ $n ] = strlen( $out );
			$out          .= $n . " 0 obj\n" . $body . "\nendobj\n";
		}
		$xref = strlen( $out );
		$out .= 'xref' . "\n0 " . ( count( $objects ) + 1 ) . "\n0000000000 65535 f \n";
		foreach ( $offsets as $offset ) {
			$out .= sprintf( "%010d 00000 n \n", $offset );
		}
		$out .= 'trailer' . "\n<< /Size " . ( count( $objects ) + 1 ) . " /Root 1 0 R /Info 5 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
		return $out;
	}

	/**
	 * The embedded font's objects (3, 4, 6, 7, 8).
	 *
	 * @param array $objects Objects (changed).
	 */
	private function font_objects( array &$objects ) {
		$f    = $this->font;
		$gids = array_keys( $this->used );
		sort( $gids );
		// Subset fonts are named with six capital letters and a plus.
		$tag  = strtoupper( strtr( substr( md5( implode( ',', $gids ) ), 0, 6 ), '0123456789abcdef', 'ABCDEFGHIJKLMNOP' ) );
		$name = $tag . '+' . $f->name;
		$w    = '';
		foreach ( $gids as $g ) {
			$w .= $g . ' [' . $f->width( $g ) . '] ';
		}
		$file   = $f->subset( $gids );
		$len1   = strlen( $file );
		$filter = '';
		if ( function_exists( 'gzcompress' ) ) {
			$file   = gzcompress( $file, 6 );
			$filter = ' /Filter /FlateDecode';
		}
		$bf = array();
		foreach ( $this->used as $g => $cp ) {
			$u = $cp > 0xFFFF ? sprintf( '%04X%04X', 0xD800 | ( ( $cp - 0x10000 ) >> 10 ), 0xDC00 | ( ( $cp - 0x10000 ) & 0x3FF ) ) : sprintf( '%04X', $cp );
			$bf[] = sprintf( '<%04X> <%s>', $g, $u );
		}
		$cmap = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n/CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def\n/CMapName /Adobe-Identity-UCS def\n/CMapType 2 def\n1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n";
		foreach ( array_chunk( $bf, 100 ) as $chunk ) {
			$cmap .= count( $chunk ) . " beginbfchar\n" . implode( "\n", $chunk ) . "\nendbfchar\n";
		}
		$cmap .= "endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend";
		list( $asc, $desc, $cap ) = $f->metrics;
		$objects[3] = sprintf( '<< /Type /Font /Subtype /Type0 /BaseFont /%s /Encoding /Identity-H /DescendantFonts [4 0 R] /ToUnicode 8 0 R >>', $name );
		$objects[4] = sprintf( '<< /Type /Font /Subtype /CIDFontType2 /BaseFont /%s /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> /FontDescriptor 6 0 R /DW 1000 /W [%s] /CIDToGIDMap /Identity >>', $name, trim( $w ) );
		$objects[6] = sprintf( '<< /Type /FontDescriptor /FontName /%s /Flags 32 /FontBBox [%s] /ItalicAngle 0 /Ascent %d /Descent %d /CapHeight %d /StemV 80 /FontFile2 7 0 R >>', $name, implode( ' ', $f->bbox ), $asc, $desc, $cap );
		$objects[7] = '<< /Length ' . strlen( $file ) . ' /Length1 ' . $len1 . $filter . " >>\nstream\n" . $file . "\nendstream";
		$objects[8] = '<< /Length ' . strlen( $cmap ) . " >>\nstream\n" . $cmap . "\nendstream";
	}

	/* --------------------------------------------------------- Encoding */

	/**
	 * UTF-8 → Windows-1252 (no mbstring/iconv needed). Unsupported characters become "?".
	 *
	 * @param string $s UTF-8.
	 * @return string
	 */
	public static function enc( $s ) {
		$out = '';
		foreach ( self::codepoints( (string) $s ) as $cp ) {
			if ( 9 === $cp ) {
				$out .= '    ';
			} elseif ( 10 === $cp ) {
				$out .= "\n";
			} elseif ( $cp < 32 || ( $cp >= 127 && $cp < 160 ) ) {
				continue;
			} elseif ( $cp < 256 ) {
				$out .= chr( $cp );
			} elseif ( isset( self::CP1252[ $cp ] ) ) {
				$out .= chr( self::CP1252[ $cp ] );
			} elseif ( $cp >= 0x2000 && $cp <= 0x200A ) {
				$out .= ' ';
			} elseif ( 0x2192 === $cp ) {
				$out .= '>';
			} elseif ( 0x2212 === $cp || 0x2010 === $cp || 0x2011 === $cp ) {
				$out .= '-';
			} elseif ( ( $cp >= 0xFE00 && $cp <= 0xFE0F ) || 0x200B === $cp || 0x200D === $cp ) {
				continue;
			} else {
				$out .= '?';
			}
		}
		return $out;
	}

	/**
	 * Code points of a UTF-8 string.
	 *
	 * @param string $s String.
	 * @return int[]
	 */
	private static function codepoints( $s ) {
		if ( '' === $s ) {
			return array();
		}
		if ( ! preg_match_all( '/./su', $s, $m ) ) {
			// Not valid UTF-8: keep printable ASCII.
			return array_map( 'ord', str_split( preg_replace( '/[^\x0A\x20-\x7E]/', '?', $s ) ) );
		}
		$out = array();
		foreach ( $m[0] as $ch ) {
			$b = array_values( unpack( 'C*', $ch ) );
			switch ( count( $b ) ) {
				case 1:
					$out[] = $b[0];
					break;
				case 2:
					$out[] = ( ( $b[0] & 0x1F ) << 6 ) | ( $b[1] & 0x3F );
					break;
				case 3:
					$out[] = ( ( $b[0] & 0x0F ) << 12 ) | ( ( $b[1] & 0x3F ) << 6 ) | ( $b[2] & 0x3F );
					break;
				default:
					$out[] = ( ( $b[0] & 0x07 ) << 18 ) | ( ( $b[1] & 0x3F ) << 12 ) | ( ( $b[2] & 0x3F ) << 6 ) | ( $b[3] & 0x3F );
			}
		}
		return $out;
	}

	/**
	 * Escape a PDF literal string.
	 *
	 * @param string $bytes Bytes.
	 * @return string
	 */
	private static function escape( $bytes ) {
		return str_replace( array( '\\', '(', ')', "\r", "\n" ), array( '\\\\', '\\(', '\\)', '', '' ), $bytes );
	}

	/**
	 * Hex string in UTF-16BE (for document info, any language).
	 *
	 * @param string $s UTF-8.
	 * @return string
	 */
	private static function utf16( $s ) {
		$hex = 'FEFF';
		foreach ( self::codepoints( $s ) as $cp ) {
			if ( $cp > 0xFFFF ) {
				$cp  -= 0x10000;
				$hex .= sprintf( '%04X%04X', 0xD800 | ( $cp >> 10 ), 0xDC00 | ( $cp & 0x3FF ) );
			} else {
				$hex .= sprintf( '%04X', $cp );
			}
		}
		return '<' . $hex . '>';
	}

	/**
	 * Hex color → "r g b".
	 *
	 * @param string $hex Hex.
	 * @return string
	 */
	private static function rgb( $hex ) {
		return sprintf( '%.3F %.3F %.3F', hexdec( substr( $hex, 0, 2 ) ) / 255, hexdec( substr( $hex, 2, 2 ) ) / 255, hexdec( substr( $hex, 4, 2 ) ) / 255 );
	}
}
