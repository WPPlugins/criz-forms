<?php
/**
 * A TrueType font for PDFs: reads what a PDF needs (character → glyph, widths, metrics) and writes
 * a subset with only the glyphs a document uses.
 *
 * The subset keeps every glyph ID (unused glyphs are simply emptied), so the PDF can address
 * glyphs directly (Identity-H, CIDToGIDMap /Identity) and a document with a few dozen characters
 * embeds a few kilobytes, not the whole font. Fonts with PostScript (CFF) outlines aren't
 * supported; the caller falls back to the PDF base font.
 *
 * Criz Forms ships a trimmed DejaVu Sans (Latin with Central/Eastern European and Vietnamese,
 * Greek, Cyrillic, Armenian, Georgian, Hebrew and common symbols). Sites that need Chinese,
 * Japanese or Korean can point the `crizforms_pdf_font` filter at a TrueType font that has them.
 *
 * @package CrizForms
 */

namespace CrizForms;

defined( 'ABSPATH' ) || exit;

/**
 * TrueType font reader and subsetter.
 */
final class PdfFont {

	/** @var string PostScript-safe name. */
	public $name = 'Font';
	/** @var int */
	public $upem = 1000;
	/** @var int[] Ascent, descent, cap height (1/1000 em). */
	public $metrics = array( 800, -200, 700 );
	/** @var int[] Bounding box (1/1000 em). */
	public $bbox = array( 0, -200, 1000, 800 );
	/** @var int */
	public $num_glyphs = 0;

	/** @var string */
	private $data;
	/** @var array<string, int[]> tag => [ offset, length ] */
	private $tables = array();
	/** @var array<int, int> code point => glyph */
	private $cmap = array();
	/** @var int[] Advance widths in font units. */
	private $adv = array();
	/** @var int[] */
	private $loca = array();

	/** @var array<string, PdfFont|false> */
	private static $cache = array();

	/**
	 * A font from a file, or null when it can't be used.
	 *
	 * @param string $path TrueType file.
	 * @return PdfFont|null
	 */
	public static function load( $path ) {
		$path = (string) $path;
		if ( ! isset( self::$cache[ $path ] ) ) {
			self::$cache[ $path ] = false;
			if ( '' !== $path && is_readable( $path ) && filesize( $path ) < 40 * 1024 * 1024 ) {
				try {
					self::$cache[ $path ] = new self( (string) file_get_contents( $path ), pathinfo( $path, PATHINFO_FILENAME ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				} catch ( \Exception $e ) {
					self::$cache[ $path ] = false;
				}
			}
		}
		return self::$cache[ $path ] ? self::$cache[ $path ] : null;
	}

	/**
	 * Parse.
	 *
	 * @param string $data Font bytes.
	 * @param string $name Name.
	 * @throws \Exception When the font can't be used.
	 */
	public function __construct( $data, $name = 'Font' ) {
		$this->data = $data;
		$this->name = preg_replace( '/[^A-Za-z0-9\-]/', '', (string) $name );
		$this->name = '' !== $this->name ? $this->name : 'Font';
		$sfnt       = substr( $data, 0, 4 );
		if ( "\x00\x01\x00\x00" !== $sfnt && 'true' !== $sfnt ) {
			throw new \Exception( 'Not a TrueType font.' );
		}
		$n = $this->u16( 4 );
		for ( $i = 0; $i < $n; $i++ ) {
			$p                                      = 12 + 16 * $i;
			$this->tables[ substr( $data, $p, 4 ) ] = array( $this->u32( $p + 8 ), $this->u32( $p + 12 ) );
		}
		foreach ( array( 'head', 'hhea', 'maxp', 'hmtx', 'loca', 'glyf', 'cmap' ) as $t ) {
			if ( ! isset( $this->tables[ $t ] ) || $this->tables[ $t ][0] + $this->tables[ $t ][1] > strlen( $data ) ) {
				throw new \Exception( 'Missing table ' . esc_html( $t ) );
			}
		}
		$head             = $this->tables['head'][0];
		$this->upem       = max( 16, $this->u16( $head + 18 ) );
		$scale            = 1000 / $this->upem;
		$this->bbox       = array_map(
			function ( $v ) use ( $scale ) {
				return (int) round( $v * $scale );
			},
			array( $this->s16( $head + 36 ), $this->s16( $head + 38 ), $this->s16( $head + 40 ), $this->s16( $head + 42 ) )
		);
		$long             = 1 === $this->s16( $head + 50 );
		$hhea             = $this->tables['hhea'][0];
		$ascent           = $this->s16( $hhea + 4 );
		$descent          = $this->s16( $hhea + 6 );
		$hmetrics         = $this->u16( $hhea + 34 );
		$this->num_glyphs = $this->u16( $this->tables['maxp'][0] + 4 );
		$cap              = (int) round( $ascent * 0.7 );
		if ( isset( $this->tables['OS/2'] ) && $this->u16( $this->tables['OS/2'][0] ) >= 2 && $this->tables['OS/2'][1] >= 90 ) {
			$cap = $this->s16( $this->tables['OS/2'][0] + 88 );
		}
		$this->metrics = array( (int) round( $ascent * $scale ), (int) round( $descent * $scale ), (int) round( $cap * $scale ) );

		$hmtx = $this->tables['hmtx'][0];
		$last = 0;
		for ( $g = 0; $g < $this->num_glyphs; $g++ ) {
			if ( $g < $hmetrics ) {
				$last = $this->u16( $hmtx + 4 * $g );
			}
			$this->adv[ $g ] = $last;
		}
		$loca = $this->tables['loca'][0];
		for ( $g = 0; $g <= $this->num_glyphs; $g++ ) {
			$this->loca[ $g ] = $long ? $this->u32( $loca + 4 * $g ) : 2 * $this->u16( $loca + 2 * $g );
		}
		$this->read_cmap();
		if ( ! $this->cmap ) {
			throw new \Exception( 'No Unicode cmap.' );
		}
	}

	/** Unicode cmap (format 12 preferred, else format 4). */
	private function read_cmap() {
		$base = $this->tables['cmap'][0];
		$n    = $this->u16( $base + 2 );
		$best = 0;
		$fmt  = 0;
		for ( $i = 0; $i < $n; $i++ ) {
			$p      = $base + 4 + 8 * $i;
			$plat   = $this->u16( $p );
			$enc    = $this->u16( $p + 2 );
			$off    = $base + $this->u32( $p + 4 );
			$format = $this->u16( $off );
			if ( 12 === $format && ( 3 === $plat && 10 === $enc || 0 === $plat ) ) {
				$best = $off;
				$fmt  = 12;
				break;
			}
			if ( 4 === $format && ( 3 === $plat && 1 === $enc || 0 === $plat ) && ! $best ) {
				$best = $off;
				$fmt  = 4;
			}
		}
		if ( 12 === $fmt ) {
			$groups = $this->u32( $best + 12 );
			for ( $i = 0; $i < $groups; $i++ ) {
				$p     = $best + 16 + 12 * $i;
				$start = $this->u32( $p );
				$end   = min( $this->u32( $p + 4 ), $start + 70000 );
				$gid   = $this->u32( $p + 8 );
				for ( $c = $start; $c <= $end; $c++ ) {
					$this->cmap[ $c ] = $gid + $c - $start;
				}
			}
		} elseif ( 4 === $fmt ) {
			$seg   = $this->u16( $best + 6 ) / 2;
			$ends  = $best + 14;
			$start = $ends + 2 * $seg + 2;
			$delta = $start + 2 * $seg;
			$range = $delta + 2 * $seg;
			for ( $i = 0; $i < $seg; $i++ ) {
				$e  = $this->u16( $ends + 2 * $i );
				$s  = $this->u16( $start + 2 * $i );
				$d  = $this->u16( $delta + 2 * $i );
				$ro = $this->u16( $range + 2 * $i );
				for ( $c = $s; $c <= $e && $c < 0xFFFF; $c++ ) {
					if ( 0 === $ro ) {
						$g = ( $c + $d ) & 0xFFFF;
					} else {
						$g = $this->u16( $range + 2 * $i + $ro + 2 * ( $c - $s ) );
						$g = $g ? ( $g + $d ) & 0xFFFF : 0;
					}
					if ( $g ) {
						$this->cmap[ $c ] = $g;
					}
				}
			}
		}
	}

	/**
	 * Glyph for a code point (0 = not in the font).
	 *
	 * @param int $cp Code point.
	 * @return int
	 */
	public function gid( $cp ) {
		return isset( $this->cmap[ $cp ] ) && $this->cmap[ $cp ] < $this->num_glyphs ? $this->cmap[ $cp ] : 0;
	}

	/**
	 * Advance width of a glyph in 1/1000 em.
	 *
	 * @param int $gid Glyph.
	 * @return int
	 */
	public function width( $gid ) {
		return isset( $this->adv[ $gid ] ) ? (int) round( $this->adv[ $gid ] * 1000 / $this->upem ) : 0;
	}

	/**
	 * A font file with only these glyphs (and the parts composite glyphs are built from).
	 * Glyph IDs don't change.
	 *
	 * @param int[] $gids Glyphs used.
	 * @return string TrueType bytes.
	 */
	public function subset( array $gids ) {
		$keep = array( 0 => true );
		$todo = array_values( array_filter( array_map( 'intval', $gids ), array( $this, 'valid' ) ) );
		while ( $todo ) {
			$g = array_pop( $todo );
			if ( isset( $keep[ $g ] ) && 0 !== $g ) {
				continue;
			}
			$keep[ $g ] = true;
			foreach ( $this->components( $g ) as $c ) {
				if ( ! isset( $keep[ $c ] ) && $this->valid( $c ) ) {
					$todo[] = $c;
				}
			}
		}
		$glyf = '';
		$loca = '';
		$base = $this->tables['glyf'][0];
		for ( $g = 0; $g < $this->num_glyphs; $g++ ) {
			$loca .= pack( 'N', strlen( $glyf ) );
			if ( isset( $keep[ $g ] ) ) {
				$len = $this->loca[ $g + 1 ] - $this->loca[ $g ];
				if ( $len > 0 ) {
					$glyf .= substr( $this->data, $base + $this->loca[ $g ], $len );
					$glyf .= str_repeat( "\0", ( 4 - strlen( $glyf ) % 4 ) % 4 );
				}
			}
		}
		$loca .= pack( 'N', strlen( $glyf ) );

		$head = $this->table( 'head' );
		$head = substr_replace( $head, "\0\0\0\0", 8, 4 );    // checkSumAdjustment.
		$head = substr_replace( $head, pack( 'n', 1 ), 50, 2 ); // Long loca offsets.
		$out  = array(
			'head' => $head,
			'hhea' => $this->table( 'hhea' ),
			'maxp' => $this->table( 'maxp' ),
			'hmtx' => $this->table( 'hmtx' ),
			'loca' => $loca,
			'glyf' => $glyf,
		);
		foreach ( array( 'OS/2', 'cvt ', 'fpgm', 'prep' ) as $t ) {
			if ( isset( $this->tables[ $t ] ) ) {
				$out[ $t ] = $this->table( $t );
			}
		}
		return self::build( $out );
	}

	/**
	 * Whether a glyph ID exists.
	 *
	 * @param int $g Glyph.
	 * @return bool
	 */
	private function valid( $g ) {
		return $g >= 0 && $g < $this->num_glyphs;
	}

	/**
	 * Glyphs a composite glyph is built from.
	 *
	 * @param int $g Glyph.
	 * @return int[]
	 */
	private function components( $g ) {
		$start = $this->tables['glyf'][0] + $this->loca[ $g ];
		$len   = $this->loca[ $g + 1 ] - $this->loca[ $g ];
		if ( $len < 10 || $this->s16( $start ) >= 0 ) {
			return array();
		}
		$out = array();
		$p   = $start + 10;
		$end = $start + $len;
		do {
			$flags = $this->u16( $p );
			$out[] = $this->u16( $p + 2 );
			$p    += 4 + ( $flags & 0x0001 ? 4 : 2 );
			if ( $flags & 0x0008 ) {
				$p += 2;
			} elseif ( $flags & 0x0040 ) {
				$p += 4;
			} elseif ( $flags & 0x0080 ) {
				$p += 8;
			}
		} while ( ( $flags & 0x0020 ) && $p < $end && count( $out ) < 64 );
		return $out;
	}

	/**
	 * Raw bytes of a table.
	 *
	 * @param string $tag Tag.
	 * @return string
	 */
	private function table( $tag ) {
		return substr( $this->data, $this->tables[ $tag ][0], $this->tables[ $tag ][1] );
	}

	/**
	 * Assemble a font file from tables.
	 *
	 * @param array<string, string> $tables Tag => bytes.
	 * @return string
	 */
	private static function build( array $tables ) {
		ksort( $tables, SORT_STRING );
		$n      = count( $tables );
		$pow    = (int) pow( 2, floor( log( $n, 2 ) ) );
		$dir    = pack( 'Nnnnn', 0x00010000, $n, $pow * 16, (int) log( $pow, 2 ), $n * 16 - $pow * 16 );
		$offset = 12 + 16 * $n;
		$body   = '';
		foreach ( $tables as $tag => $bytes ) {
			$dir  .= $tag . pack( 'NNN', self::checksum( $bytes ), $offset + strlen( $body ), strlen( $bytes ) );
			$body .= $bytes . str_repeat( "\0", ( 4 - strlen( $bytes ) % 4 ) % 4 );
		}
		return $dir . $body;
	}

	/**
	 * Table checksum (sum of big-endian uint32, mod 2^32).
	 *
	 * @param string $bytes Bytes.
	 * @return int
	 */
	private static function checksum( $bytes ) {
		$bytes .= str_repeat( "\0", ( 4 - strlen( $bytes ) % 4 ) % 4 );
		$sum    = 0;
		foreach ( unpack( 'N*', $bytes ) as $v ) {
			$sum = ( $sum + $v ) & 0xFFFFFFFF;
		}
		return $sum;
	}

	/**
	 * Unsigned 16-bit at an offset.
	 *
	 * @param int $p Offset.
	 * @return int
	 */
	private function u16( $p ) {
		$v = unpack( 'n', substr( $this->data, $p, 2 ) . "\0\0" );
		return $v[1];
	}

	/**
	 * Signed 16-bit.
	 *
	 * @param int $p Offset.
	 * @return int
	 */
	private function s16( $p ) {
		$v = $this->u16( $p );
		return $v >= 0x8000 ? $v - 0x10000 : $v;
	}

	/**
	 * Unsigned 32-bit.
	 *
	 * @param int $p Offset.
	 * @return int
	 */
	private function u32( $p ) {
		$v = unpack( 'N', substr( $this->data, $p, 4 ) . "\0\0\0\0" );
		return $v[1];
	}
}
