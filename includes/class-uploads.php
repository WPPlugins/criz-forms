<?php
/**
 * Private file uploads.
 *
 * Files are stored with random names in uploads/crizforms-private (found with
 * wp_upload_dir() at run time), a folder that denies web access. They are only
 * served through an authenticated download handler.
 *
 * @package CrizForms
 */

namespace CrizForms;

defined( 'ABSPATH' ) || exit;

final class Uploads {

	const BLOCKED_EXT = array( 'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phps', 'phpt', 'phtml', 'phar', 'pht', 'inc', 'cgi', 'pl', 'py', 'rb', 'sh', 'bash', 'exe', 'dll', 'bat', 'cmd', 'com', 'scr', 'msi', 'pif', 'cpl', 'reg', 'lnk', 'jar', 'vbs', 'vbe', 'wsf', 'ps1', 'hta', 'htc', 'js', 'mjs', 'jse', 'html', 'htm', 'shtml', 'shtm', 'xhtml', 'xht', 'svg', 'svgz', 'xml', 'swf', 'htaccess', 'htpasswd', 'ini', 'user.ini', 'asp', 'aspx', 'jsp', 'apk', 'dmg',
		// Archives and macro-enabled Office files can carry code, so they're never accepted.
		'zip', 'zipx', 'rar', '7z', 'tar', 'gz', 'tgz', 'gzip', 'bz2', 'tbz', 'tbz2', 'xz', 'txz', 'z', 'lz', 'lzma', 'zst', 'cab', 'iso', 'img', 'arj', 'ace', 'sit', 'sitx', 'cpio', 'rpm', 'deb', 'pkg', 'appx', 'msix', 'xpi', 'crx', 'war', 'ear',
		'docm', 'dotm', 'xlsm', 'xltm', 'xlam', 'xlsb', 'pptm', 'potm', 'ppsm', 'ppam', 'sldm' );

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_post_crizforms_file', array( __CLASS__, 'download' ) );
	}

	/**
	 * Absolute private directory (no trailing slash).
	 *
	 * @return string
	 */
	public static function dir() {
		$up = wp_upload_dir( null, false );
		return untrailingslashit( $up['basedir'] ) . '/crizforms-private';
	}

	/**
	 * Create the folder and its deny-all guards.
	 *
	 * @return bool
	 */
	public static function ensure_private_dir() {
		$dir = self::dir();
		if ( ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		$guards = array(
			'.htaccess'  => "# Criz Forms private uploads\n<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n",
			'index.php'  => "<?php\n// Silence is golden.\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
		);
		foreach ( $guards as $file => $content ) {
			if ( ! file_exists( $dir . '/' . $file ) ) {
				file_put_contents( $dir . '/' . $file, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
		}
		return true;
	}

	/**
	 * An empty index.php in a subfolder, so a server that ignores .htaccess (Nginx) can't list it.
	 *
	 * @param string $dir Folder.
	 */
	private static function silence( $dir ) {
		if ( is_dir( $dir ) && ! file_exists( $dir . '/index.php' ) ) {
			file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
	}

	/**
	 * Gather and validate uploads for a form from $_FILES.
	 *
	 * Inputs are named cz_file_{field}[] so they never collide with WordPress query vars.
	 *
	 * @param array $config Form config.
	 * @param array $visible Field visibility map.
	 * @return array{files:array,errors:array}
	 */
	public static function collect( array $config, array $visible = array() ) {
		$files  = array();
		$errors = array();
		foreach ( $config['fields'] as $field ) {
			if ( 'file' !== $field['type'] ) {
				continue;
			}
			$name = $field['name'];
			if ( isset( $visible[ $name ] ) && ! $visible[ $name ] ) {
				continue;
			}
			$key = 'cz_file_' . $name;
			if ( empty( $_FILES[ $key ] ) || ! is_array( $_FILES[ $key ]['name'] ?? null ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				// Single (non-array) input.
				if ( ! empty( $_FILES[ $key ]['name'] ) && is_string( $_FILES[ $key ]['name'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
					$list = array( $_FILES[ $key ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput
				} else {
					continue;
				}
			} else {
				$list = array();
				$raw  = $_FILES[ $key ]; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput
				foreach ( $raw['name'] as $i => $original ) {
					if ( '' === $original ) {
						continue;
					}
					$list[] = array(
						'name'     => $original,
						'type'     => $raw['type'][ $i ],
						'tmp_name' => $raw['tmp_name'][ $i ],
						'error'    => $raw['error'][ $i ],
						'size'     => $raw['size'][ $i ],
					);
				}
			}
			if ( ! $list ) {
				continue;
			}

			$max_files = ! empty( $field['multiple'] ) ? (int) $field['max_files'] : 1;
			if ( count( $list ) > $max_files ) {
				/* translators: %d: number of files */
				$errors[ $name ] = sprintf( _n( 'Please attach no more than %d file.', 'Please attach no more than %d files.', $max_files, 'criz-forms' ), $max_files );
				continue;
			}

			$accept = array_filter( array_map( 'trim', explode( ',', str_replace( '.', '', (string) $field['accept'] ) ) ) );
			$max    = (int) $field['max_size_mb'] * MB_IN_BYTES;
			foreach ( $list as $file ) {
				$error = self::validate_one( $file, $accept, $max, (int) $field['max_size_mb'] );
				if ( $error ) {
					$errors[ $name ] = $error;
					break;
				}
			}
			if ( ! isset( $errors[ $name ] ) ) {
				$files[ $name ] = $list;
			}
		}
		return array(
			'files'  => $files,
			'errors' => $errors,
		);
	}

	/**
	 * Validate one uploaded file.
	 *
	 * @param array $file   File.
	 * @param array $accept Allowed extensions.
	 * @param int   $max    Max bytes.
	 * @param int   $max_mb Max MB (for message).
	 * @return string Error or ''.
	 */
	private static function validate_one( array $file, array $accept, $max, $max_mb ) {
		if ( UPLOAD_ERR_OK !== (int) $file['error'] || ! is_uploaded_file( $file['tmp_name'] ) ) {
			return UPLOAD_ERR_INI_SIZE === (int) $file['error'] || UPLOAD_ERR_FORM_SIZE === (int) $file['error']
				/* translators: %d: megabytes */
				? sprintf( __( 'Files must be smaller than %d MB.', 'criz-forms' ), $max_mb )
				: __( 'The upload did not finish. Please try again.', 'criz-forms' );
		}
		if ( (int) $file['size'] > $max ) {
			/* translators: %d: megabytes */
			return sprintf( __( 'Files must be smaller than %d MB.', 'criz-forms' ), $max_mb );
		}
		$ext = strtolower( pathinfo( (string) $file['name'], PATHINFO_EXTENSION ) );
		if ( '' === $ext || in_array( $ext, self::BLOCKED_EXT, true ) || ( $accept && ! in_array( $ext, $accept, true ) ) ) {
			/* translators: %s: allowed types */
			return sprintf( __( 'Allowed file types: %s.', 'criz-forms' ), $accept ? implode( ', ', $accept ) : __( 'common documents and images', 'criz-forms' ) );
		}
		$check = wp_check_filetype_and_ext( $file['tmp_name'], $file['name'] );
		if ( empty( $check['ext'] ) || empty( $check['type'] ) ) {
			return __( 'That file type is not allowed on this site.', 'criz-forms' );
		}
		return '';
	}

	/**
	 * Move validated uploads into private storage.
	 *
	 * @param array $files Output of collect()['files'].
	 * @return array name => list of { key, original, size, mime, path }
	 */
	public static function store( array $files ) {
		self::ensure_private_dir();
		$base   = self::dir();
		$sub    = gmdate( 'Y/m' );
		$stored = array();
		wp_mkdir_p( $base . '/' . $sub );
		self::silence( $base . '/' . gmdate( 'Y' ) );
		self::silence( $base . '/' . $sub );
		foreach ( $files as $name => $list ) {
			foreach ( $list as $file ) {
				$ext  = strtolower( pathinfo( (string) $file['name'], PATHINFO_EXTENSION ) );
				$key  = bin2hex( random_bytes( 16 ) );
				$rel  = $sub . '/' . $key . '.' . $ext;
				$dest = self::move_upload( $file, $base, $sub, $key . '.' . $ext );
				if ( ! $dest ) {
					continue;
				}
				@chmod( $dest, 0640 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod
				$check            = wp_check_filetype( $file['name'] );
				$stored[ $name ][] = array(
					'key'      => $key,
					'original' => sanitize_file_name( wp_basename( (string) $file['name'] ) ),
					'size'     => (int) $file['size'],
					'mime'     => $check['type'] ? $check['type'] : 'application/octet-stream',
					'path'     => $rel,
				);
			}
		}
		return $stored;
	}

	/**
	 * Move one uploaded file into private storage with WordPress's own upload handler, pointed at
	 * the private folder for this one call. The file type was already checked in validate_one().
	 *
	 * @param array  $file File from $_FILES.
	 * @param string $base Private folder.
	 * @param string $sub  Year/month subfolder.
	 * @param string $name Stored file name.
	 * @return string|null Absolute path, or null on failure.
	 */
	private static function move_upload( array $file, $base, $sub, $name ) {
		if ( ! function_exists( 'wp_handle_upload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$dirs = function ( $d ) use ( $base, $sub ) {
			$d['basedir'] = $base;
			$d['path']    = $base . '/' . $sub;
			$d['subdir']  = '/' . $sub;
			$d['baseurl'] = '';
			$d['url']     = '';
			$d['error']   = false;
			return $d;
		};
		add_filter( 'upload_dir', $dirs, 999 );
		$moved = wp_handle_upload(
			$file,
			array(
				'test_form'                => false,
				'test_type'                => false,
				'unique_filename_callback' => function () use ( $name ) {
					return $name;
				},
			)
		);
		remove_filter( 'upload_dir', $dirs, 999 );
		if ( ! is_array( $moved ) || ! empty( $moved['error'] ) || empty( $moved['file'] ) ) {
			return null;
		}
		$path = wp_normalize_path( $moved['file'] );
		// Only accept the file where we put it (another plugin's upload filter mustn't move it elsewhere).
		if ( 0 !== strpos( $path, wp_normalize_path( $base ) . '/' ) ) {
			return null;
		}
		return $path;
	}

	/**
	 * Copy a file another plugin kept (an imported entry's upload) into private storage. The original
	 * is never moved or changed. Only files really inside $from_dir are taken, with the same type rules
	 * as new uploads.
	 *
	 * @param string $source   Absolute path.
	 * @param string $from_dir The other plugin's upload folder.
	 * @param string $name     Original file name (shown when downloading).
	 * @param array  $accept   Allowed extensions for the field ([] = any not blocked).
	 * @param int    $max      Max bytes.
	 * @return array|null { key, original, size, mime, path } or null when it can't be copied.
	 */
	public static function import_copy( $source, $from_dir, $name, array $accept, $max ) {
		$real = '' !== (string) $source ? realpath( $source ) : false;
		$dir  = '' !== (string) $from_dir ? realpath( $from_dir ) : false;
		if ( ! $real || ! $dir || ! is_file( $real ) || 0 !== strpos( wp_normalize_path( $real ), trailingslashit( wp_normalize_path( $dir ) ) ) ) {
			return null;
		}
		$size = (int) filesize( $real );
		if ( $size <= 0 || $size > (int) $max ) {
			return null;
		}
		$name = sanitize_file_name( wp_basename( '' !== (string) $name ? (string) $name : $real ) );
		$ext  = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		if ( '' === $ext || in_array( $ext, self::BLOCKED_EXT, true ) || ( $accept && ! in_array( $ext, $accept, true ) ) ) {
			return null;
		}
		$check = wp_check_filetype_and_ext( $real, $name );
		if ( empty( $check['ext'] ) || empty( $check['type'] ) ) {
			return null;
		}
		if ( ! self::ensure_private_dir() ) {
			return null;
		}
		$base = self::dir();
		$sub  = gmdate( 'Y/m' );
		if ( ! wp_mkdir_p( $base . '/' . $sub ) ) {
			return null;
		}
		self::silence( $base . '/' . gmdate( 'Y' ) );
		self::silence( $base . '/' . $sub );
		$key  = bin2hex( random_bytes( 16 ) );
		$rel  = $sub . '/' . $key . '.' . $ext;
		$dest = $base . '/' . $rel;
		if ( ! copy( $real, $dest ) ) {
			return null;
		}
		@chmod( $dest, 0640 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		return array(
			'key'      => $key,
			'original' => $name,
			'size'     => $size,
			'mime'     => (string) $check['type'],
			'path'     => $rel,
		);
	}

	/**
	 * Copy a stored file into a private temp folder under its original name (for email attachments).
	 * Remove it with Pdf::cleanup().
	 *
	 * @param string $source Absolute path of the stored file.
	 * @param string $name   Original file name.
	 * @return string|null
	 */
	public static function temp_copy( $source, $name ) {
		$name = sanitize_file_name( wp_basename( (string) $name ) );
		if ( '' === $name || ! is_file( $source ) ) {
			return null;
		}
		$dir = self::temp_dir();
		if ( ! $dir ) {
			return null;
		}
		$dest = $dir . '/' . $name;
		return copy( $source, $dest ) ? $dest : null;
	}

	/**
	 * A new, randomly named folder inside the private folder's tmp/, for a file that's attached
	 * to an email and deleted right after sending (Pdf::cleanup()). The random name keeps the file
	 * name readable for the recipient but unguessable on disk. Folders left behind by a crash
	 * mid-send are removed after an hour.
	 *
	 * @return string|null Folder path, or null if it couldn't be made.
	 */
	public static function temp_dir() {
		if ( ! self::ensure_private_dir() ) {
			return null;
		}
		$root = self::dir() . '/tmp';
		self::sweep( $root );
		$dir = $root . '/' . bin2hex( random_bytes( 8 ) );
		if ( ! wp_mkdir_p( $dir ) ) {
			return null;
		}
		self::silence( $root );
		return $dir;
	}

	/**
	 * Remove temp folders older than an hour.
	 *
	 * @param string $root Temp root.
	 */
	private static function sweep( $root ) {
		foreach ( (array) glob( $root . '/*', GLOB_ONLYDIR ) as $dir ) {
			if ( $dir && filemtime( $dir ) < time() - HOUR_IN_SECONDS ) {
				foreach ( (array) glob( $dir . '/*' ) as $file ) {
					if ( $file ) {
						wp_delete_file( $file );
					}
				}
				@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			}
		}
	}

	/**
	 * Absolute path of a stored file, or null.
	 *
	 * @param string $rel Path relative to the private folder.
	 * @return string|null
	 */
	public static function path( $rel ) {
		$rel = ltrim( str_replace( '\\', '/', (string) $rel ), '/' );
		if ( '' === $rel || false !== strpos( $rel, '..' ) ) {
			return null;
		}
		$path = self::dir() . '/' . $rel;
		return is_file( $path ) ? $path : null;
	}

	/**
	 * Delete stored files for an entry.
	 *
	 * @param array $files Stored file map.
	 */
	public static function delete( array $files ) {
		foreach ( $files as $list ) {
			foreach ( (array) $list as $file ) {
				$path = isset( $file['path'] ) ? self::path( $file['path'] ) : null;
				if ( $path ) {
					wp_delete_file( $path );
				}
			}
		}
	}

	/**
	 * Admin download URL.
	 *
	 * @param int    $entry_id Entry.
	 * @param string $key      File key.
	 * @return string
	 */
	public static function download_url( $entry_id, $key ) {
		return Plugin::signed_url(
			add_query_arg(
				array(
					'action' => 'crizforms_file',
					'entry'  => (int) $entry_id,
					'key'    => $key,
				),
				admin_url( 'admin-post.php' )
			),
			'crizforms_file_' . (int) $entry_id
		);
	}

	/**
	 * Authenticated download handler.
	 */
	public static function download() {
		$entry_id = isset( $_GET['entry'] ) ? absint( $_GET['entry'] ) : 0;
		$key      = isset( $_GET['key'] ) ? sanitize_key( wp_unslash( $_GET['key'] ) ) : '';
		if ( ! current_user_can( Installer::CAP_ENTRIES ) || ! check_admin_referer( 'crizforms_file_' . $entry_id ) ) {
			wp_die( esc_html__( 'You are not allowed to download this file.', 'criz-forms' ), 403 );
		}
		$entry = Entries::get_raw( $entry_id );
		$files = $entry ? json_decode( (string) $entry['files'], true ) : array();
		foreach ( (array) $files as $list ) {
			foreach ( (array) $list as $file ) {
				if ( isset( $file['key'] ) && hash_equals( $file['key'], $key ) ) {
					$path = self::path( $file['path'] );
					if ( ! $path ) {
						break 2;
					}
					nocache_headers();
					header( 'Content-Type: ' . $file['mime'] );
					header( 'Content-Length: ' . filesize( $path ) );
					header( 'Content-Disposition: attachment; filename="' . str_replace( '"', '', $file['original'] ) . '"' );
					header( 'X-Content-Type-Options: nosniff' );
					readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
					exit;
				}
			}
		}
		wp_die( esc_html__( 'File not found.', 'criz-forms' ), 404 );
	}

	/**
	 * Check that the private folder can't be fetched from the web.
	 *
	 * @return array{status:string,message:string}
	 */
	public static function health() {
		self::ensure_private_dir();
		$up   = wp_upload_dir( null, false );
		$name = 'crizforms-probe-' . wp_generate_password( 10, false ) . '.txt';
		$path = self::dir() . '/' . $name;
		file_put_contents( $path, 'probe' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$response = wp_remote_get( trailingslashit( $up['baseurl'] ) . 'crizforms-private/' . $name, array( 'timeout' => 5 ) );
		wp_delete_file( $path );
		if ( is_wp_error( $response ) ) {
			return array(
				'status'  => 'unknown',
				'message' => __( 'Could not test the upload folder from this server. Check manually that files in uploads/crizforms-private are not reachable in a browser.', 'criz-forms' ),
			);
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 === $code && 'probe' === trim( wp_remote_retrieve_body( $response ) ) ) {
			return array(
				'status'  => 'bad',
				'message' => __( 'Uploaded files can be opened by anyone who knows the address. Your server ignores .htaccess (common on Nginx). Ask your host to add a rule that denies web access to /wp-content/uploads/crizforms-private/.', 'criz-forms' ),
			);
		}
		return array(
			'status'  => 'good',
			'message' => __( 'Uploaded files are blocked from public access.', 'criz-forms' ),
		);
	}
}
