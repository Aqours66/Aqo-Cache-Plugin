<?php
defined( 'ABSPATH' ) || exit;

/**
 * Writes the Speedlane block at the TOP of .htaccess (it must run before WordPress's own rewrite rules).
 */
class SLC_Htaccess {

	const BEGIN = '# BEGIN Speedlane Cache';
	const END   = '# END Speedlane Cache';

	// Same image rules, kept in the uploads folder when a closer .htaccess hides the main block.
	const IMG_BEGIN = '# BEGIN Speedlane WebP/AVIF (uploads folder)';
	const IMG_END   = '# END Speedlane WebP/AVIF (uploads folder)';

	public static function file() {
		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		return trailingslashit( get_home_path() ) . '.htaccess';
	}

	// The web root last seen on a normal web request. WP-CLI, cron and other command-line runs have no DOCUMENT_ROOT.
	const DOCROOT_OPTION = 'slc_docroot';

	/**
	 * The web server's document root. On a web request that is DOCUMENT_ROOT, and it is remembered. When
	 * DOCUMENT_ROOT is empty (WP-CLI, command-line cron) the remembered value is used, and failing that the
	 * root is worked out from the site folder and the home URL path. Returns '' when it cannot be known.
	 */
	public static function document_root() {
		$server = isset( $_SERVER['DOCUMENT_ROOT'] ) && is_string( $_SERVER['DOCUMENT_ROOT'] ) ? trim( $_SERVER['DOCUMENT_ROOT'] ) : '';
		if ( '' !== $server ) {
			$real = realpath( $server );
			if ( $real && get_option( self::DOCROOT_OPTION ) !== $real ) {
				update_option( self::DOCROOT_OPTION, $real, false );
			}
			return $server;
		}

		$saved = get_option( self::DOCROOT_OPTION );
		if ( is_string( $saved ) && '' !== $saved && is_dir( $saved ) ) {
			return $saved;
		}

		// Last resort: the site folder minus the path of the home URL (WordPress in a subfolder).
		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$home = realpath( get_home_path() );
		if ( ! $home ) {
			return '';
		}
		$home = rtrim( wp_normalize_path( $home ), '/' );
		$path = (string) wp_parse_url( home_url(), PHP_URL_PATH );
		$path = '/' . trim( $path, '/' );
		if ( '/' === $path ) {
			return $home;
		}
		if ( substr( $home, -strlen( $path ) ) === $path ) {
			return substr( $home, 0, -strlen( $path ) );
		}
		return '';
	}

	/**
	 * URL-path of the pages cache directory relative to DOCUMENT_ROOT, or false if it is outside it.
	 */
	public static function pages_rel_path() {
		$root = self::document_root();
		if ( '' === $root ) {
			return false;
		}
		SLC_Cache::ensure_dirs();
		$docroot = realpath( $root );
		$pages   = realpath( SLC_PAGES_DIR );
		if ( ! $docroot || ! $pages ) {
			return false;
		}
		$docroot = rtrim( wp_normalize_path( $docroot ), '/' );
		$pages   = wp_normalize_path( $pages );
		if ( 0 !== strpos( $pages, $docroot . '/' ) ) {
			return false;
		}
		return substr( $pages, strlen( $docroot ) );
	}

	/** Make a user-supplied value safe to embed in an Apache regex. */
	private static function regex_part( $value ) {
		$value = preg_replace( '/[^A-Za-z0-9_\-.]/', '', (string) $value );
		return str_replace( '.', '\.', $value );
	}

	/**
	 * Apache regex (for RewriteCond QUERY_STRING) that matches an empty query string or one made
	 * only of the "Ignore these URL parameters" names, e.g. ?utm_source=a&fbclid=b.
	 *
	 * It must never match something PHP would not ignore, so it is deliberately stricter:
	 * names are matched literally (case-insensitive via the [NC] flag on the condition), a name
	 * with a dot or any other unusual character is left out (PHP's parse_str() rewrites dots to
	 * underscores, so such a name would not behave the same), and anything unusual in the query
	 * (a[]=1, encoded names, empty segments) simply fails to match and falls through to the PHP
	 * path, which makes the exact decision.
	 */
	public static function query_regex() {
		$names = array();
		// A name that is also in "Cache these URL parameters" needs its own copy, so Apache must not
		// treat it as ignorable (it would serve the plain page for ?lang=fr). PHP decides those.
		$vary = array_map( 'strtolower', array_keys( SLC_Cache::vary_rules() ) );
		foreach ( SLC_Settings::lines( 'cache_ignore_params' ) as $name ) {
			if ( 1 === preg_match( '/^[A-Za-z0-9_\-]+$/', $name ) && ! in_array( strtolower( $name ), $vary, true ) ) {
				$names[] = $name;
			}
		}
		$names = array_values( array_unique( array_map( 'strtolower', $names ) ) );
		if ( ! $names ) {
			return '^$';
		}
		return '^(?:(?:' . implode( '|', $names ) . ')(?:=[^&]*)?(?:&|$))*$';
	}

	/**
	 * Apache regexes (for RewriteCond HTTP:Accept-Encoding, with [NC]) for one encoding: the first
	 * must match, the second (used negated) catches "q=0", which means "not acceptable". Kept
	 * stricter than SLC_Cache::parse_accept_encoding(): Apache never sends an encoding PHP would not.
	 */
	public static function accept_regex( $encoding ) {
		$name = preg_replace( '/[^a-z0-9]/', '', strtolower( (string) $encoding ) );
		return array(
			'(?:^|[\s,])' . $name . '\s*(?:[,;]|$)',
			'(?:^|[\s,])' . $name . '\s*;\s*q\s*=\s*0(?:\.0{0,3})?\s*(?:[,;]|$)',
		);
	}

	/** Cookie names (regex parts) that keep a visitor away from the saved pages. Shared by the Apache and Nginx rules. */
	public static function cookie_patterns() {
		$cookies = array( 'wordpress_logged_in_', 'wp-postpass_', 'comment_author_', 'woocommerce_items_in_cart', 'wp_woocommerce_session_' );
		foreach ( SLC_Settings::lines( 'cache_exclude_cookies' ) as $c ) {
			$c = self::regex_part( $c );
			if ( '' !== $c ) {
				$cookies[] = $c;
			}
		}
		return array_map(
			function ( $c ) {
				return false !== strpos( $c, '\\' ) ? $c : str_replace( '.', '\.', $c );
			},
			$cookies
		);
	}

	/** User-agent words (regex parts) that are never served a saved page. */
	public static function agent_patterns() {
		$agents = array();
		foreach ( SLC_Settings::lines( 'cache_exclude_agents' ) as $a ) {
			$a = self::regex_part( $a );
			if ( '' !== $a ) {
				$agents[] = $a;
			}
		}
		return $agents;
	}

	/**
	 * Phone browser words (regex parts, dots escaped) from SLC_Cache::mobile_patterns(), or an empty
	 * array while the separate phone cache is off. Shared by the Apache and Nginx rules, so the web
	 * server and PHP choose the same copy. Spaces are fine: the rules put the whole list in quotes.
	 */
	public static function mobile_patterns() {
		if ( ! SLC_Cache::mobile_enabled() ) {
			return array();
		}
		$out = array();
		foreach ( SLC_Cache::mobile_patterns() as $word ) {
			$out[] = str_replace( '.', '\\.', $word );
		}
		return $out;
	}

	public static function build_block() {
		$lines = array();

		// ---------- Serve cached pages without PHP.
		$rel = SLC_Settings::get( 'cache_enabled' ) ? self::pages_rel_path() : false;
		if ( $rel ) {
			$cookies = self::cookie_patterns();
			$agents  = self::agent_patterns();

			$mobile = self::mobile_patterns();
			// The device part is only in the file name while the phone copy is on: with it off the rules stay exactly as before.
			$file   = $rel . '/%{HTTP_HOST}%{REQUEST_URI}index%{ENV:SLC_SSL}' . ( $mobile ? '%{ENV:SLC_DEV}' : '' ) . '.html';

			$lines[] = '<IfModule mod_rewrite.c>';
			$lines[] = 'RewriteEngine On';
			if ( SLC_Cache::trusts_forwarded_proto() ) {
				$lines[] = 'RewriteCond %{HTTPS} on [OR]';
				$lines[] = 'RewriteCond %{HTTP:X-Forwarded-Proto} https [NC]';
				$lines[] = 'RewriteRule .* - [E=SLC_SSL:-https]';
			} else {
				// The header is only believed from a private / local address (same rule as SLC_Cache::is_https()).
				$lines[] = 'RewriteCond %{HTTPS} on';
				$lines[] = 'RewriteRule .* - [E=SLC_SSL:-https]';
				$lines[] = 'RewriteCond %{HTTP:X-Forwarded-Proto} https [NC]';
				$lines[] = 'RewriteCond %{REMOTE_ADDR} ' . self::private_addr_regex();
				$lines[] = 'RewriteRule .* - [E=SLC_SSL:-https]';
			}

			// Separate copy for phones: the same word list PHP uses decides, and the file name gets ".mobile".
			if ( $mobile ) {
				$lines[] = 'RewriteCond %{HTTP_USER_AGENT} "(' . implode( '|', $mobile ) . ')" [NC]';
				$lines[] = 'RewriteRule .* - [E=SLC_DEV:' . SLC_Cache::MOBILE_SUFFIX . ']';
			}

			// Pre-compressed copies: when the browser accepts Brotli or gzip and index.html.br / index.html.gz
			// exists, remember its extension. The rule below then sends that file instead of index.html. Needs
			// mod_mime: it is what labels those files with their Content-Encoding (see the block further down).
			$precompress = SLC_Cache::precompress_enabled();
			if ( $precompress ) {
				$first   = true;
				$lines[] = '<IfModule mod_mime.c>';
				foreach ( SLC_Cache::encoding_extensions() as $encoding => $suffix ) {
					if ( ! in_array( $encoding, SLC_Cache::available_encodings(), true ) ) {
						continue;
					}
					$accept  = self::accept_regex( $encoding );
					$lines[] = 'RewriteCond %{REQUEST_METHOD} GET';
					$lines[] = 'RewriteCond %{REQUEST_URI} /$';
					$lines[] = 'RewriteCond %{HTTP:Accept-Encoding} ' . $accept[0] . ' [NC]';
					$lines[] = 'RewriteCond %{HTTP:Accept-Encoding} !' . $accept[1] . ' [NC]';
					if ( ! $first ) {
						$lines[] = 'RewriteCond %{ENV:SLC_EXT} ^$'; // A better encoding was already chosen.
					}
					$lines[] = 'RewriteCond "%{DOCUMENT_ROOT}' . $file . $suffix . '" -f';
					$lines[] = 'RewriteRule .* - [E=SLC_EXT:' . $suffix . ']';
					$first   = false;
				}
				$lines[] = '</IfModule>';
			}

			$lines[] = 'RewriteCond %{REQUEST_METHOD} GET';
			$lines[] = 'RewriteCond %{HTTP:X-SLC-Refresh} ^$'; // Speedlane's own background refresh must reach PHP.
			if ( SLC_Tags::enabled() ) {
				$lines[] = 'RewriteCond %{HTTP:CF-Ray} ^$'; // Cloudflare's own requests go to PHP, which adds the Cache-Tag header.
			}
			$lines[] = 'RewriteCond %{QUERY_STRING} ' . self::query_regex() . ' [NC]';
			$lines[] = 'RewriteCond %{REQUEST_URI} /$';
			$lines[] = 'RewriteCond %{HTTP:Cookie} !(' . implode( '|', $cookies ) . ') [NC]';
			if ( $agents ) {
				$lines[] = 'RewriteCond %{HTTP_USER_AGENT} !(' . implode( '|', $agents ) . ') [NC]';
			}
			$lines[] = 'RewriteCond "%{DOCUMENT_ROOT}' . $file . '" -f'; // The page itself must exist, even when its copy is sent.
			$lines[] = 'RewriteRule .* "' . $file . ( $precompress ? '%{ENV:SLC_EXT}' : '' ) . '" [L,E=SLC_HIT:1]';
			$lines[] = '</IfModule>';
			$lines[] = '<IfModule mod_headers.c>';
			$lines[] = 'Header set X-Speedlane-Cache "HIT" env=REDIRECT_SLC_HIT';
			if ( $precompress ) {
				$lines[] = 'Header merge Vary Accept-Encoding env=REDIRECT_SLC_HIT';
			}
			if ( $mobile ) {
				$lines[] = 'Header merge Vary User-Agent env=REDIRECT_SLC_HIT';
			}
			if ( SLC_Server::is_litespeed() ) {
				// LiteSpeed does not always add the REDIRECT_ prefix after an internal rewrite: match both names.
				$lines[] = 'Header set X-Speedlane-Cache "HIT" env=SLC_HIT';
				if ( $precompress ) {
					$lines[] = 'Header merge Vary Accept-Encoding env=SLC_HIT';
				}
				if ( $mobile ) {
					$lines[] = 'Header merge Vary User-Agent env=SLC_HIT';
				}
			}
			$lines[] = '</IfModule>';
			if ( $precompress ) {
				// Label the copies: they are HTML, already compressed. mod_deflate / mod_brotli must leave them alone.
				$lines[] = '<IfModule mod_mime.c>';
				$lines[] = '<FilesMatch "\.html\.gz$">';
				$lines[] = 'ForceType text/html';
				$lines[] = 'AddEncoding gzip .gz';
				$lines[] = '</FilesMatch>';
				$lines[] = '<FilesMatch "\.html\.br$">';
				$lines[] = 'ForceType text/html';
				$lines[] = 'AddEncoding br .br';
				$lines[] = '</FilesMatch>';
				$lines[] = '</IfModule>';
				$lines[] = '<IfModule mod_setenvif.c>';
				$lines[] = 'SetEnvIfNoCase Request_URI "\.html\.(?:gz|br)$" no-gzip no-brotli';
				$lines[] = '</IfModule>';
			}
		}

		// ---------- WebP / AVIF: serve photo.jpg.webp / .avif (made by SLC_Images) when the browser accepts it.
		$formats = SLC_Images::rule_formats();
		if ( $formats ) {
			$lines = array_merge( $lines, self::image_rewrite_lines( $formats ) );
			$lines[] = '<IfModule mod_mime.c>';
			foreach ( $formats as $fmt ) {
				$lines[] = 'AddType image/' . $fmt . ' .' . $fmt;
			}
			$lines[] = '</IfModule>';
			$lines[] = '<IfModule mod_headers.c>';
			$lines[] = '<FilesMatch "\.(?i:jpe?g|png)(\.(?i:webp|avif))?$">';
			$lines[] = 'Header append Vary Accept';
			$lines[] = '</FilesMatch>';
			$lines[] = '</IfModule>';
		}

		// ---------- Browser caching.
		if ( SLC_Settings::get( 'browser_cache' ) ) {
			$lines[] = '<IfModule mod_expires.c>';
			$lines[] = 'ExpiresActive On';
			foreach ( array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif', 'image/svg+xml', 'image/x-icon', 'image/vnd.microsoft.icon', 'font/woff2', 'font/woff', 'font/ttf', 'font/otf', 'application/font-woff', 'application/font-woff2', 'video/mp4', 'video/webm' ) as $type ) {
				$lines[] = 'ExpiresByType ' . $type . ' "access plus 1 year"';
			}
			foreach ( array( 'text/css', 'text/javascript', 'application/javascript', 'application/x-javascript' ) as $type ) {
				$lines[] = 'ExpiresByType ' . $type . ' "access plus 1 month"';
			}
			$lines[] = 'ExpiresByType text/html "access plus 0 seconds"';
			$lines[] = '</IfModule>';

			// Files Speedlane writes to cache/speedlane/min and cache/speedlane/fonts are named after a hash of
			// their content/source, so a changed file always gets a new URL and can be cached "forever".
			$rel_pages = self::pages_rel_path();
			$rel_base  = $rel_pages ? preg_replace( '#/pages$#', '', $rel_pages ) : false;
			$immutable = $rel_base && 1 === preg_match( '#^/[A-Za-z0-9_\-./]+$#', $rel_base );
			if ( $immutable ) {
				$lines[] = '<IfModule mod_rewrite.c>';
				$lines[] = 'RewriteEngine On';
				$lines[] = 'RewriteCond %{REQUEST_URI} ^' . str_replace( '.', '\\.', $rel_base ) . '/(?:min/|fonts/[^/]+\.(?:woff2?|ttf|otf)$)';
				$lines[] = 'RewriteRule .* - [E=SLC_IMMUTABLE:1]';
				$lines[] = '</IfModule>';
			}

			// One Cache-Control per file type. <FilesMatch> sections are merged in the order they appear here,
			// and the last "Header set" wins, so the more specific rules come last.
			$lines[] = '<IfModule mod_headers.c>';
			$lines[] = '<FilesMatch "\.(?i:jpe?g|png|gif|webp|avif|svg|ico|woff2?|ttf|otf|mp4|webm)$">';
			$lines[] = 'Header set Cache-Control "public, max-age=31536000"';
			$lines[] = '</FilesMatch>';
			$lines[] = '<FilesMatch "\.(?i:css|js)$">';
			$lines[] = 'Header set Cache-Control "public, max-age=2592000"';
			$lines[] = '</FilesMatch>';
			if ( $immutable ) {
				$lines[] = '<FilesMatch "\.(?i:css|js|woff2?|ttf|otf)$">';
				$lines[] = 'Header set Cache-Control "public, max-age=31536000, immutable" env=SLC_IMMUTABLE';
				$lines[] = '</FilesMatch>';
			}
			$lines[] = '</IfModule>';
		}

		// ---------- GZIP.
		if ( SLC_Settings::get( 'gzip' ) ) {
			$lines[] = '<IfModule mod_deflate.c>';
			$lines[] = 'AddOutputFilterByType DEFLATE text/html text/plain text/xml text/css text/javascript application/javascript application/x-javascript application/json application/xml application/rss+xml application/xhtml+xml image/svg+xml font/ttf font/otf application/vnd.ms-fontobject';
			$lines[] = '</IfModule>';
		}

		if ( ! $lines ) {
			return '';
		}
		return self::BEGIN . "\n" . implode( "\n", $lines ) . "\n" . self::END;
	}

	/** Loopback, private and link-local addresses: the places a proxy we can trust usually sits. */
	public static function private_addr_regex() {
		return '^(127\\.|10\\.|192\\.168\\.|172\\.(1[6-9]|2[0-9]|3[01])\\.|169\\.254\\.|0\\.|::1$|[fF][cCdD][0-9a-fA-F]{2}:|[fF][eE][89abAB][0-9a-fA-F]:)';
	}

	/** The rewrite lines that hand out photo.jpg.webp / .avif. Shared by the main block and the uploads-folder file. */
	public static function image_rewrite_lines( $formats ) {
		$lines   = array();
		$lines[] = '<IfModule mod_rewrite.c>';
		$lines[] = 'RewriteEngine On';
		foreach ( $formats as $fmt ) { // AVIF first: it is the smaller one.
			$lines[] = 'RewriteCond %{HTTP_ACCEPT} image/' . $fmt;
			$lines[] = 'RewriteCond %{REQUEST_FILENAME} -f';
			$lines[] = 'RewriteCond %{REQUEST_FILENAME}.' . $fmt . ' -f';
			$lines[] = 'RewriteRule ^(.+)\.(jpe?g|png)$ $1.$2.' . $fmt . ' [NC,T=image/' . $fmt . ',L]';
		}
		$lines[] = '</IfModule>';
		return $lines;
	}

	/* ------------------------------------------------------------------
	 * Uploads-folder copy of the image rules.
	 *
	 * Apache does not merge rewrite rules between folders: when a folder below the one holding the
	 * Speedlane block has its own "RewriteEngine On" (WordPress in a subfolder, a security plugin),
	 * the main block is ignored for that folder and images are never swapped for their WebP/AVIF
	 * copy. "Test serving" detects that and adds this small block to wp-content/uploads/.htaccess.
	 * ------------------------------------------------------------------ */

	public static function uploads_file() {
		$u = wp_upload_dir( null, false );
		if ( ! is_array( $u ) || ! empty( $u['error'] ) || empty( $u['basedir'] ) ) {
			return '';
		}
		return trailingslashit( $u['basedir'] ) . '.htaccess';
	}

	/** The block for the uploads folder, or '' when no image format is switched on. */
	public static function uploads_block( $formats ) {
		if ( ! $formats ) {
			return '';
		}
		return self::IMG_BEGIN . "\n" . implode( "\n", self::image_rewrite_lines( $formats ) ) . "\n" . self::IMG_END;
	}

	/** Put $block (or nothing, when it is '') at the top of $old, replacing a previous block and leaving every other line alone. */
	public static function merge_uploads( $old, $block ) {
		$out = preg_replace( '/\s*' . preg_quote( self::IMG_BEGIN, '/' ) . '.*?' . preg_quote( self::IMG_END, '/' ) . '\s*/s', "\n", $old );
		if ( null === $out ) {
			$out = $old;
		}
		$out = ltrim( $out );
		if ( '' === $block ) {
			return $out;
		}
		return $block . ( '' !== $out ? "\n\n" . $out : "\n" );
	}

	public static function has_uploads_block() {
		$file = self::uploads_file();
		return '' !== $file && file_exists( $file ) && false !== strpos( (string) file_get_contents( $file ), self::IMG_BEGIN );
	}

	/** Write or refresh the uploads-folder block from the current image settings. True, or a WP_Error. */
	public static function write_uploads() {
		return self::apply_uploads( self::uploads_block( SLC_Images::rule_formats() ) );
	}

	/** Take the block out again (a file that only held our block is deleted). */
	public static function remove_uploads() {
		return self::apply_uploads( '' );
	}

	private static function apply_uploads( $block ) {
		$file = self::uploads_file();
		if ( '' === $file ) {
			return new WP_Error( 'slc_uploads', 'The uploads folder could not be found.' );
		}
		if ( '' !== $block && ! SLC_Server::uses_htaccess() ) {
			return new WP_Error( 'slc_uploads', SLC_Server::label() . ' does not read .htaccess files.' );
		}
		return self::locked(
			'htaccess-uploads',
			function () use ( $file, $block ) {
				if ( file_exists( $file ) ) {
					if ( ! is_writable( $file ) ) {
						return new WP_Error( 'slc_uploads', 'The .htaccess file in the uploads folder is not writable.' );
					}
					$old = self::read_file( $file );
					if ( false === $old ) {
						return new WP_Error( 'slc_uploads', 'The .htaccess file in the uploads folder could not be read, so it was left alone.' );
					}
				} else {
					if ( '' === $block ) {
						return true;
					}
					if ( ! is_dir( dirname( $file ) ) || ! is_writable( dirname( $file ) ) ) {
						return new WP_Error( 'slc_uploads', 'The uploads folder is not writable.' );
					}
					$old = '';
				}
				$new = self::merge_uploads( $old, $block );
				if ( $new === $old ) {
					return true;
				}
				$backup = $file . '.slc-backup';
				if ( '' !== $old && ! file_exists( $backup ) ) {
					self::write_file( $backup, $old );
				}
				if ( '' === trim( $new ) ) {
					@unlink( $file ); // The file only held our block.
				} else {
					$res = self::write_file( $file, $new, $old );
					if ( true !== $res ) {
						return new WP_Error( 'slc_uploads', 'Could not write the .htaccess file in the uploads folder (' . $res . ').' );
					}
				}
				SLC_Debug::log( 'htaccess', 'uploads-folder image rules ' . ( '' === $block ? 'removed' : 'written' ) );
				return true;
			}
		);
	}

	/** After the main block is rewritten: keep an existing uploads-folder block in step with the image settings. */
	private static function sync_uploads() {
		if ( self::has_uploads_block() ) {
			self::write_uploads();
		}
	}

	/* ------------------------------------------------------------------
	 * Safe file replacement (1.76.0)
	 *
	 * .htaccess is read by the web server on every request, so a half-written file can take the whole
	 * site down. The new text is written to a temporary file in the same folder, checked, and renamed
	 * over the real file in one step: a reader sees the old file or the new one, never a mix. A lock
	 * makes a second request wait instead of reading the old text while the first one is changing it.
	 * ------------------------------------------------------------------ */

	/** @var array Names of the locks this request already holds (so one function can call another). */
	private static $held = array();

	/**
	 * Run $callback while holding the named lock (a file in the locks folder). A lock that cannot be
	 * taken within 15 seconds, or a folder that cannot be written, never stops the work: it runs without.
	 */
	private static function locked( $name, $callback ) {
		if ( isset( self::$held[ $name ] ) ) {
			return call_user_func( $callback );
		}
		$fp  = false;
		$dir = defined( 'SLC_LOCK_DIR' ) ? SLC_LOCK_DIR : '';
		if ( '' !== $dir && ( is_dir( $dir ) || wp_mkdir_p( $dir ) ) ) {
			$fp = @fopen( $dir . '/' . $name . '.lock', 'c' );
			if ( $fp ) {
				$until = microtime( true ) + 15;
				$got   = false;
				while ( ! ( $got = @flock( $fp, LOCK_EX | LOCK_NB ) ) && microtime( true ) < $until ) {
					usleep( 100000 );
				}
				if ( ! $got ) {
					SLC_Debug::log( 'htaccess', 'could not get the ' . $name . ' lock, continuing without it' );
					@fclose( $fp );
					$fp = false;
				}
			}
		}
		self::$held[ $name ] = true;
		try {
			return call_user_func( $callback );
		} finally {
			unset( self::$held[ $name ] );
			if ( $fp ) {
				@flock( $fp, LOCK_UN );
				@fclose( $fp );
			}
		}
	}

	/** Read a file that exists. The text, or false when it cannot be read (never mistaken for an empty file). */
	private static function read_file( $file ) {
		$text = @file_get_contents( $file );
		return is_string( $text ) ? $text : false;
	}

	/**
	 * Replace $file with $data in one step. Returns true, or a short reason why it failed.
	 *
	 * The text goes to a temporary file next to the real one (.htaccess.slc-xxxx.tmp, which the web
	 * server refuses to show), is checked byte for byte, gets the permissions of the file it replaces,
	 * and is renamed over it. A symbolic link is followed, so the link stays a link. When the folder
	 * does not allow new files (rare) the file is written in place instead, and if that fails half way
	 * the previous text ($old) is put back.
	 */
	public static function write_file( $file, $data, $old = null ) {
		$data   = (string) $data;
		$target = $file;
		if ( is_link( $file ) ) {
			$real = realpath( $file );
			if ( $real ) {
				$target = $real;
			}
		}
		$len = strlen( $data );
		$dir = dirname( $target );
		if ( is_dir( $dir ) && is_writable( $dir ) ) {
			$tmp  = $target . '.slc-' . wp_generate_password( 8, false ) . '.tmp';
			$done = @file_put_contents( $tmp, $data );
			if ( $len === $done && @file_get_contents( $tmp ) === $data ) {
				$mode = file_exists( $target ) ? ( @fileperms( $target ) & 0777 ) : ( defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644 );
				@chmod( $tmp, $mode ? $mode : 0644 );
				if ( @rename( $tmp, $target ) ) {
					return true;
				}
			}
			@unlink( $tmp );
		}
		// Fallback: write in place.
		$done = @file_put_contents( $target, $data, LOCK_EX );
		if ( $len === $done ) {
			return true;
		}
		if ( null !== $old ) {
			@file_put_contents( $target, $old, LOCK_EX );
		}
		return false === $done ? 'the file could not be written' : 'the disk is full or over its quota';
	}

	/** Does this text hold the rules that hand out saved pages without PHP? */
	private static function has_fast_rules( $text ) {
		return false !== strpos( (string) $text, 'E=SLC_HIT:1' );
	}

	private static function strip( $contents ) {
		$out = preg_replace( '/\s*' . preg_quote( self::BEGIN, '/' ) . '.*?' . preg_quote( self::END, '/' ) . '\s*/s', "\n", $contents );
		return null === $out ? $contents : $out;
	}

	/**
	 * Write the block. Returns true or a WP_Error. Rolls back if the site starts returning a 5xx error.
	 * The file is replaced in one step (see write_file()) and only one request at a time may change it.
	 */
	public static function write() {
		if ( ! SLC_Server::uses_htaccess() ) {
			SLC_Debug::log( 'htaccess', SLC_Server::label() . ' does not read .htaccess, nothing written (see the Nginx rules section)' );
			delete_option( 'slc_htaccess_error' );
			return true;
		}
		return self::locked( 'htaccess', array( __CLASS__, 'write_locked' ) );
	}

	/** The body of write(), run while the lock is held. */
	public static function write_locked() {
		$file = self::file();
		if ( file_exists( $file ) ) {
			if ( ! is_writable( $file ) ) {
				return self::fail( '.htaccess is not writable.' );
			}
			$old = self::read_file( $file );
			if ( false === $old ) {
				// An unreadable file is not an empty one: writing now would wipe the rules that are in it.
				return self::fail( '.htaccess could not be read, so it was left alone.' );
			}
		} else {
			if ( ! is_writable( dirname( $file ) ) ) {
				return self::fail( 'The site folder is not writable, so .htaccess cannot be created.' );
			}
			$old = '';
		}

		$block = self::build_block();

		// No web root known (a command-line run that never saw a web request, and it could not be worked
		// out): the rules that serve pages without PHP cannot be rebuilt now. Keep the ones already there
		// rather than write a block without them.
		if ( '' === self::document_root() && SLC_Settings::get( 'cache_enabled' ) && self::has_fast_rules( $old ) && ! self::has_fast_rules( $block ) ) {
			SLC_Debug::log( 'htaccess', 'document root unknown (command line), existing rules kept' );
			delete_option( 'slc_htaccess_error' );
			return true;
		}

		$new = ( '' !== $block ? $block . "\n\n" : '' ) . ltrim( self::strip( $old ) );
		if ( $new === $old ) {
			SLC_Debug::log( 'htaccess', 'rules already up to date, nothing written' );
			delete_option( 'slc_htaccess_error' );
			self::sync_uploads();
			return true;
		}

		$backup = $file . '.slc-backup';
		if ( '' !== $old && ! file_exists( $backup ) ) {
			self::write_file( $backup, $old );
		}
		$res = self::write_file( $file, $new, $old );
		if ( true !== $res ) {
			return self::fail( 'Could not write .htaccess (' . $res . ').' );
		}

		// Safety net: if the homepage now returns a server error, restore the old file.
		if ( '' !== $block ) {
			$check = SLC_Cache::http_get( home_url( '/' ), array( 'timeout' => 10, 'redirection' => 3 ) );
			if ( ! is_wp_error( $check ) && (int) wp_remote_retrieve_response_code( $check ) >= 500 ) {
				$back = self::write_file( $file, $old );
				if ( true !== $back ) {
					return self::fail( 'The generated .htaccess rules caused a server error and the old file could not be put back (' . $back . '). Restore it from .htaccess.slc-backup.' );
				}
				return self::fail( 'The generated .htaccess rules caused a server error, so they were rolled back. Your host may not allow some directives.' );
			}
		}

		SLC_Debug::log( 'htaccess', 'rules written' . ( '' === $block ? ' (block empty)' : '' ) );
		delete_option( 'slc_htaccess_error' );
		self::sync_uploads();
		return true;
	}

	public static function remove() {
		self::remove_uploads();
		return self::locked(
			'htaccess',
			function () {
				$file = self::file();
				if ( ! file_exists( $file ) || ! is_writable( $file ) ) {
					return false;
				}
				$old = self::read_file( $file );
				if ( false === $old ) {
					return false;
				}
				$new = ltrim( self::strip( $old ) );
				if ( $new !== $old ) {
					return true === self::write_file( $file, $new, $old );
				}
				return true;
			}
		);
	}

	public static function has_block() {
		$file = self::file();
		return file_exists( $file ) && false !== strpos( (string) file_get_contents( $file ), self::BEGIN );
	}

	private static function fail( $message ) {
		SLC_Debug::log( 'htaccess', 'ERROR: ' . $message );
		update_option( 'slc_htaccess_error', $message, false );
		return new WP_Error( 'slc_htaccess', $message );
	}
}
