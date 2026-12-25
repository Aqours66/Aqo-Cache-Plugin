<?php
defined( 'ABSPATH' ) || exit;

/**
 * Part of SLC_Cache: writing, compressing and deleting the saved files, and clearing them.
 * Moved out of class-slc-cache.php in 1.46.0 without any change to the code.
 */
trait SLC_Cache_Files {

	/* ------------------------------------------------------------------
	 * File operation failures
	 *
	 * Deleting, renaming and writing cache files used to fail silently (@unlink, @rename). A failure
	 * is now written to the debug log (while debug logging is on) and remembered in the option
	 * slc_file_errors, which the hourly health check turns into a warning on the Overview. Usually
	 * it is a permission problem: the web server user may not change files in wp-content/cache/speedlane.
	 * The option is written at most once a minute, so a broken folder cannot flood the database.
	 * ------------------------------------------------------------------ */


	/** Delete a file. True when it is gone afterwards (also when it was already gone); a real failure is recorded. */
	public static function fs_unlink( $path ) {
		if ( ! file_exists( $path ) && ! is_link( $path ) ) {
			return true;
		}
		if ( @unlink( $path ) ) {
			return true;
		}
		$err = error_get_last();
		clearstatcache( true, $path );
		if ( ! file_exists( $path ) && ! is_link( $path ) ) {
			return true; // Another request removed it first.
		}
		self::fs_fail( 'delete', $path, $err );
		return false;
	}

	/** Rename a file. A failure is recorded. */
	public static function fs_rename( $from, $to ) {
		if ( @rename( $from, $to ) ) {
			return true;
		}
		self::fs_fail( 'rename', $from . ' -> ' . $to, error_get_last() );
		return false;
	}

	/** Record that a file operation failed. Never throws. $op is a short verb: delete, rename, write, create folder. */
	public static function fs_fail( $op, $path, $err = null ) {
		try {
			if ( null === $err ) {
				$err = error_get_last();
			}
			$why   = ( is_array( $err ) && ! empty( $err['message'] ) ) ? trim( (string) preg_replace( '/^.*\):\s*/', '', (string) $err['message'] ) ) : '';
			$short = ltrim( str_replace( wp_normalize_path( WP_CONTENT_DIR ), '', wp_normalize_path( (string) $path ) ), '/' );
			$short = substr( $short, 0, 200 );
			$why   = substr( $why, 0, 80 );
			SLC_Debug::log( 'file', 'Could not ' . $op . ' ' . $short . ( '' !== $why ? ' (' . $why . ')' : '' ) );
			$now = time();
			$old = get_option( self::FILE_ERRORS );
			if ( is_array( $old ) && ! empty( $old['t'] ) && $now - (int) $old['t'] < 60 ) {
				return; // Already recorded a moment ago.
			}
			update_option(
				self::FILE_ERRORS,
				array(
					't'    => $now,
					'op'   => (string) $op,
					'path' => $short,
					'why'  => $why,
				),
				false
			);
		} catch ( \Throwable $e ) {
			return;
		}
	}

	/** The most recent recent failure (array t, op, path, why), or null when none happened lately. */
	public static function fs_errors() {
		$rec = get_option( self::FILE_ERRORS );
		if ( ! is_array( $rec ) || empty( $rec['t'] ) || time() - (int) $rec['t'] > self::FILE_ERRORS_DAYS * DAY_IN_SECONDS ) {
			return null;
		}
		return array_merge( array( 'op' => '', 'path' => '', 'why' => '' ), $rec );
	}

	/**
	 * Write a file in one step (temporary file, then rename), so a reader never sees half of it.
	 *
	 * A write that fails half way (full disk, quota) leaves the real file untouched and the unfinished
	 * temporary file is deleted again (before 1.76.0 it was left behind). The size is checked once more as
	 * a backstop. No lock is taken on the temporary file: its name is unique to this call, and some network
	 * drives cannot lock at all (a failed lock looked like a failed write).
	 * Public since 1.76.0 so the files the optimizer makes can be written the same way.
	 */
	public static function put_file( $file, $data ) {
		$data = (string) $data;
		$len  = strlen( $data );
		$tmp  = $file . '.' . wp_generate_password( 8, false ) . '.tmp';
		$done = @file_put_contents( $tmp, $data );
		if ( $len !== $done ) {
			$err = false === $done ? error_get_last() : array( 'message' => 'wrote ' . (int) $done . ' of ' . $len . ' bytes, the disk may be full' );
			self::fs_fail( 'write', $tmp, $err );
			self::fs_unlink( $tmp );
			return false;
		}
		clearstatcache( true, $tmp );
		if ( $len !== filesize( $tmp ) ) {
			self::fs_fail( 'write', $tmp, array( 'message' => 'the saved size is not the size written' ) );
			self::fs_unlink( $tmp );
			return false;
		}
		@chmod( $tmp, defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644 );
		if ( ! self::fs_rename( $tmp, $file ) ) {
			self::fs_unlink( $tmp );
			return false;
		}
		return true;
	}

	/** Does $file hold exactly $html right now? (A newer request may have replaced the page while a copy was being made.) */
	private static function page_matches( $file, $html ) {
		clearstatcache( true, $file );
		return is_file( $file ) && filesize( $file ) === strlen( $html ) && md5_file( $file ) === md5( $html );
	}

	/* ------------------------------------------------------------------
	 * Pre-compressed copies
	 *
	 * Next to every cached page (index.html) Speedlane can keep index.html.gz and, when PHP has the
	 * Brotli extension, index.html.br. Apache (see SLC_Htaccess) and the PHP fallback send those
	 * bytes unchanged with a Content-Encoding header, so no visitor request pays for compression.
	 * A copy is only valid next to the exact page it was made from: everything that replaces or
	 * deletes a page removes its copies first.
	 * ------------------------------------------------------------------ */

	/** Encoding name => file extension, best first. */
	public static function encoding_extensions() {
		return array(
			'br'   => '.br',
			'gzip' => '.gz',
		);
	}

	/** Encodings this server can produce: gzip needs zlib, Brotli needs the PHP "brotli" extension. */
	public static function available_encodings() {
		$out = array();
		if ( function_exists( 'brotli_compress' ) ) {
			$out[] = 'br';
		}
		if ( function_exists( 'gzencode' ) ) {
			$out[] = 'gzip';
		}
		$out = apply_filters( 'slc_precompress_encodings', $out );
		return array_values( array_intersect( array_keys( self::encoding_extensions() ), (array) $out ) );
	}

	public static function precompress_enabled() {
		return (bool) SLC_Settings::get( 'precompress' ) && (bool) self::available_encodings();
	}

	/** Compressed bytes, or false when compressing fails or does not make the page smaller. */
	private static function compress( $html, $encoding ) {
		$out = false;
		if ( 'br' === $encoding && function_exists( 'brotli_compress' ) ) {
			// Quality 9: close to the best ratio, but about 10x quicker than 11 (this runs while a visitor waits for a cold page).
			$out = @brotli_compress( $html, max( 0, min( 11, (int) apply_filters( 'slc_brotli_quality', 9 ) ) ) );
		} elseif ( 'gzip' === $encoding && function_exists( 'gzencode' ) ) {
			$out = @gzencode( $html, max( 1, min( 9, (int) apply_filters( 'slc_gzip_level', 9 ) ) ) );
		}
		return is_string( $out ) && '' !== $out && strlen( $out ) < strlen( $html ) ? $out : false;
	}

	/**
	 * Save the copies for a page that was just written. Returns the encodings that were saved.
	 * A copy is only kept while the page still holds the text it was made from: when two requests
	 * build the same page at once, the slower one must not leave a copy of its older page next to
	 * the newer page (the copy would look newer than the page and be sent to visitors).
	 */
	private static function write_companions( $file, $html ) {
		$made = array();
		foreach ( self::encoding_extensions() as $encoding => $suffix ) {
			if ( ! in_array( $encoding, self::available_encodings(), true ) ) {
				continue;
			}
			$data = self::compress( $html, $encoding );
			if ( false === $data || ! self::page_matches( $file, $html ) ) {
				continue;
			}
			if ( self::put_file( $file . $suffix, $data ) ) {
				$made[] = $encoding;
			}
		}
		if ( $made && ! self::page_matches( $file, $html ) ) {
			self::remove_companions( $file ); // Replaced while the copies were being saved: plain page only until the next build.
			return array();
		}
		return $made;
	}

	public static function remove_companions( $file ) {
		foreach ( self::encoding_extensions() as $suffix ) {
			if ( is_file( $file . $suffix ) ) {
				self::fs_unlink( $file . $suffix );
			}
		}
	}

	/** Is this path a pre-compressed copy (index.html.gz, index-https.html.br)? */
	public static function is_companion( $path ) {
		return 1 === preg_match( '/\.html\.(?:gz|br)$/', (string) $path );
	}

	/** Accept-Encoding header -> array( name => q ). "x-gzip" counts as gzip; q=0 means "not acceptable". */
	public static function parse_accept_encoding( $header ) {
		$out = array();
		foreach ( explode( ',', strtolower( (string) $header ) ) as $part ) {
			$bits = explode( ';', $part );
			$name = trim( $bits[0] );
			if ( '' === $name ) {
				continue;
			}
			$q = 1.0;
			foreach ( array_slice( $bits, 1 ) as $param ) {
				if ( 1 === preg_match( '/^\s*q\s*=\s*([0-9.]+)\s*$/', $param, $m ) ) {
					$q = (float) $m[1];
				}
			}
			$name         = 'x-gzip' === $name ? 'gzip' : $name;
			$out[ $name ] = $q;
		}
		return $out;
	}

	/** Is PHP (zlib.output_compression, ob_gzhandler...) already compressing this response? Sending compressed bytes then would compress them twice. */
	private static function php_compresses_output() {
		$zlib = strtolower( trim( (string) ini_get( 'zlib.output_compression' ) ) );
		if ( '' !== $zlib && ! in_array( $zlib, array( '0', 'off', 'false', 'no' ), true ) ) {
			return true;
		}
		foreach ( (array) ob_list_handlers() as $handler ) {
			if ( 1 === preg_match( '/gzhandler|zlib|brotli|compress/i', (string) $handler ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The pre-compressed copy of $file this visitor can use, as array( path, encoding ), or false.
	 * A copy older than its page is never used.
	 */
	public static function companion_for_request( $file ) {
		if ( ! self::precompress_enabled() || empty( $_SERVER['HTTP_ACCEPT_ENCODING'] ) || ! is_string( $_SERVER['HTTP_ACCEPT_ENCODING'] ) || self::php_compresses_output() ) {
			return false;
		}
		$accepted = self::parse_accept_encoding( $_SERVER['HTTP_ACCEPT_ENCODING'] );
		$page_at  = is_file( $file ) ? filemtime( $file ) : false;
		if ( false === $page_at ) {
			return false;
		}
		foreach ( self::encoding_extensions() as $encoding => $suffix ) {
			if ( empty( $accepted[ $encoding ] ) ) {
				continue;
			}
			$alt = $file . $suffix;
			if ( is_file( $alt ) && filemtime( $alt ) >= $page_at ) {
				return array( $alt, $encoding );
			}
		}
		return false;
	}

	/* ------------------------------------------------------------------
	 * Deleting
	 * ------------------------------------------------------------------ */

	/**
	 * Delete the cached copies (all variants) of one URL.
	 * $with_pagination also removes /page/N/ copies below it (archives, home).
	 */
	public static function delete_url( $url, $with_pagination = false ) {
		$p = wp_parse_url( $url );
		if ( empty( $p['host'] ) || ! empty( $p['query'] ) ) {
			return;
		}
		$host = strtolower( $p['host'] ) . ( isset( $p['port'] ) ? ':' . $p['port'] : '' );
		$path = rawurldecode( isset( $p['path'] ) ? $p['path'] : '/' );
		if ( '/' !== substr( $path, -1 ) ) {
			$path .= '/';
		}
		if ( ! self::valid_path( $path ) ) {
			return;
		}
		SLC_Debug::log( 'purge', 'delete ' . $url . ( $with_pagination ? ' (+ pagination)' : '' ) );
		do_action( 'slc_url_deleted', $url, $with_pagination );
		$dir = SLC_PAGES_DIR . '/' . $host . rtrim( $path, '/' );
		foreach ( array( '', '.gz', '.br' ) as $suffix ) { // The page, then its pre-compressed copies.
			foreach ( (array) glob( $dir . '/index*.html' . $suffix ) as $f ) {
				self::fs_unlink( $f );
			}
		}
		if ( $with_pagination && is_dir( $dir . '/page' ) ) {
			self::rrmdir( $dir . '/page' );
		}
		delete_transient( 'slc_stats' );
	}

	/**
	 * Delete every cached copy below a path of this site: "/blog/" removes /blog/, /blog/post/,
	 * /blog/page/2/ and so on (all variants). Returns the number of page files deleted, or false when
	 * the path cannot be used ("/" is not accepted: that is clear_pages()).
	 */
	public static function delete_prefix( $prefix ) {
		$path = '/' . trim( rawurldecode( (string) $prefix ), '/' ) . '/';
		if ( '//' === $path || '/' === $path || ! self::valid_path( $path ) ) {
			return false;
		}
		$home = wp_parse_url( home_url( '/' ) );
		if ( empty( $home['host'] ) ) {
			return false;
		}
		$host  = strtolower( $home['host'] ) . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
		$dir   = SLC_PAGES_DIR . '/' . $host . rtrim( $path, '/' );
		$count = 0;
		if ( is_dir( $dir ) ) {
			foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) ) as $f ) {
				if ( $f->isFile() && 1 === preg_match( '/^index.*\.html$/', $f->getFilename() ) ) {
					$count++;
				}
			}
		}
		SLC_Debug::log( 'purge', 'delete prefix ' . $host . $path . ' (' . $count . ' pages)' );
		do_action( 'slc_prefix_deleted', $host . $path );
		self::rrmdir( $dir );
		delete_transient( 'slc_stats' );
		return $count;
	}

	/**
	 * "Last purge: 5 mins ago" (or, with $exact, the date and time in the site's time zone). "never" before the first purge.
	 * The time is recorded whenever all pages are cleared (button, admin bar, settings change, deploy hook).
	 */
	public static function last_purge_text( $exact = false ) {
		$ts = (int) get_option( 'slc_last_purge' );
		if ( $ts <= 0 ) {
			return $exact ? '' : 'Last purge: never';
		}
		if ( $exact ) {
			$format = trim( get_option( 'date_format', 'Y-m-d' ) . ' ' . get_option( 'time_format', 'H:i' ) );
			return function_exists( 'wp_date' ) ? wp_date( $format, $ts ) : gmdate( 'Y-m-d H:i', $ts ) . ' UTC';
		}
		return 'Last purge: ' . human_time_diff( $ts ) . ' ago';
	}

	/** Delete cached pages only. Minified files are kept and reused when the pages are rebuilt. */
	public static function clear_pages() {
		SLC_Debug::log( 'purge', 'clear cached pages (minified files kept)' );
		self::rrmdir( SLC_PAGES_DIR );
		delete_transient( 'slc_stats' );
		update_option( 'slc_last_purge', time(), false );
		do_action( 'slc_pages_cleared' );
	}

	/** Delete minified files. Cached pages link to them, so the pages are cleared as well. */
	public static function clear_min() {
		SLC_Debug::log( 'purge', 'clear minified files and cached pages' );
		self::clear_pages();
		self::rrmdir( SLC_MIN_DIR );
		delete_transient( 'slc_usage' );
	}

	public static function clear_all() {
		self::clear_min();
	}

	public static function rrmdir( $dir, $keep_root = false ) {
		$dir = rtrim( $dir, '/' );
		$norm = wp_normalize_path( $dir );
		$base = wp_normalize_path( SLC_CACHE_DIR );
		if ( ( $norm !== $base && 0 !== strpos( $norm, $base . '/' ) ) || false !== strpos( $norm, '/../' ) || ! is_dir( $dir ) ) {
			return;
		}
		$it = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $it as $f ) {
			if ( $f->isDir() && ! $f->isLink() ) {
				@rmdir( $f->getPathname() );
			} else {
				self::fs_unlink( $f->getPathname() );
			}
		}
		if ( ! $keep_root ) {
			@rmdir( $dir );
		}
	}
}
