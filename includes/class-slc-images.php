<?php
defined( 'ABSPATH' ) || exit;

/**
 * WebP / AVIF conversion.
 *
 * Every JPEG and PNG in the media library (original + all generated sizes) gets a copy next to it:
 *   photo.jpg  ->  photo.jpg.webp  and  photo.jpg.avif
 * Apache (rules in the Speedlane .htaccess block) serves the copy when the browser's Accept header says it
 * understands the format. The page HTML and the image URLs never change, so this works for <img>, srcset,
 * CSS backgrounds (Elementor) and the single cached copy of every page.
 *
 * A copy is only kept when it is smaller than the original. Conversion needs the Imagick extension or GD
 * with WebP / AVIF support (AVIF needs PHP 8.1+ with GD, or ImageMagick with AVIF).
 *
 * Shrink on upload (optional): a new JPEG / PNG bigger than a maximum size is scaled down in place before
 * WordPress makes its sizes, and JPEGs can be re-saved at a set quality. Works with GD alone (no Imagick).
 */
class SLC_Images {

	const META       = '_slc_img';
	const MAX_PIXELS = 40000000;
	const STATS      = 'slc_img_resize_stats';
	/** Upload shrinking loads the whole picture: above this many pixels it is left alone (memory). */
	const RESIZE_MAX_PIXELS = 100000000;

	public static function boot() {
		add_filter( 'wp_generate_attachment_metadata', array( __CLASS__, 'on_metadata' ), 20, 2 );
		add_action( 'slc_img_convert', array( __CLASS__, 'cron_convert' ) );
		add_filter( 'wp_delete_file', array( __CLASS__, 'on_delete_file' ) );
		add_filter( 'wp_handle_upload', array( __CLASS__, 'on_upload' ), 10, 2 );
		add_filter( 'big_image_size_threshold', array( __CLASS__, 'core_threshold' ), 20 );

		add_action( 'wp_ajax_slc_img_batch', array( __CLASS__, 'ajax_batch' ) );
		add_action( 'wp_ajax_slc_img_reset', array( __CLASS__, 'ajax_reset' ) );
		add_action( 'wp_ajax_slc_img_delete_all', array( __CLASS__, 'ajax_delete_all' ) );
		add_action( 'wp_ajax_slc_img_test', array( __CLASS__, 'ajax_test' ) );
		add_action( 'wp_ajax_slc_img_list', array( __CLASS__, 'ajax_list' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/** Loads the conversion screen script, only on the Images tab of the Speedlane settings page. */
	public static function enqueue( $hook = '' ) {
		if ( 'settings_page_' . SLC_Admin::PAGE !== $hook ) {
			return;
		}
		$tab = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( 'images' !== $tab || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_enqueue_script( 'slc-images', plugins_url( 'assets/slc-images.js', SLC_FILE ), array(), SLC_VERSION . '.' . (int) @filemtime( dirname( SLC_FILE ) . '/assets/slc-images.js' ), true );
		wp_localize_script(
			'slc-images',
			'SLC_IMG',
			array(
				'ajax'  => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( 'slc_img' ),
			)
		);
	}

	/* ------------------------------------------------------------------
	 * Capabilities
	 * ------------------------------------------------------------------ */

	/**
	 * Can Imagick really WRITE this format? queryFormats() also lists read-only formats (AVIF is often one),
	 * so a tiny picture is encoded once and the answer is kept for a day.
	 */
	private static function imagick_can_write( $fmt ) {
		$key = 'slc_imw_' . $fmt;
		if ( function_exists( 'get_transient' ) ) {
			$saved = get_transient( $key );
			if ( '1' === $saved || '0' === $saved ) {
				return '1' === $saved;
			}
		}
		$ok = false;
		try {
			$im = new Imagick();
			$im->newImage( 16, 16, new ImagickPixel( 'white' ) );
			$im->setImageFormat( $fmt );
			$blob = $im->getImagesBlob();
			$ok   = is_string( $blob ) && strlen( $blob ) > 0;
			$im->clear();
		} catch ( \Throwable $e ) {
			$ok = false;
		}
		if ( function_exists( 'set_transient' ) ) {
			set_transient( $key, $ok ? '1' : '0', DAY_IN_SECONDS );
		}
		return $ok;
	}

	/** Engines that can write this format, best first: array( 'imagick', 'gd' ). */
	public static function engines( $fmt ) {
		static $cache = array();
		if ( isset( $cache[ $fmt ] ) ) {
			return $cache[ $fmt ];
		}
		$list = array();
		if ( class_exists( 'Imagick' ) ) {
			try {
				// Listed is not the same as writable: some ImageMagick builds read AVIF but cannot write it.
				if ( Imagick::queryFormats( strtoupper( $fmt ) ) && self::imagick_can_write( $fmt ) ) {
					$list[] = 'imagick';
				}
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
		if ( function_exists( 'gd_info' ) ) {
			$gd = gd_info();
			if ( 'webp' === $fmt && function_exists( 'imagewebp' ) && ! empty( $gd['WebP Support'] ) ) {
				$list[] = 'gd';
			}
			if ( 'avif' === $fmt && function_exists( 'imageavif' ) && ! empty( $gd['AVIF Support'] ) ) {
				$list[] = 'gd';
			}
		}
		$cache[ $fmt ] = $list;
		return $list;
	}

	/**
	 * Why this server cannot write a format, in plain words: '' when it can.
	 * Names what is wrong with each engine, because "not supported" does not tell a host what to fix.
	 * Imagick that lists a format but cannot write it is the case that looks supported and still fails.
	 */
	public static function why_unavailable( $fmt ) {
		if ( self::engines( $fmt ) ) {
			return '';
		}
		$name  = strtoupper( $fmt );
		$parts = array();

		if ( ! class_exists( 'Imagick' ) ) {
			$parts[] = 'Imagick (the PHP image extension) is not installed';
		} else {
			$listed = false;
			try {
				$listed = (bool) Imagick::queryFormats( $name );
			} catch ( \Throwable $e ) {
				unset( $e );
			}
			if ( ! $listed ) {
				$parts[] = 'Imagick is installed but its ImageMagick build does not include ' . $name . ' (a codec library is missing)';
			} else {
				$parts[] = 'Imagick can read ' . $name . ' but not write it (its ImageMagick build has read-only support for this format)';
			}
		}

		if ( ! function_exists( 'gd_info' ) ) {
			$parts[] = 'GD is not installed';
		} else {
			$gd = gd_info();
			if ( 'webp' === $fmt ) {
				if ( ! function_exists( 'imagewebp' ) || empty( $gd['WebP Support'] ) ) {
					$parts[] = 'GD was built without WebP support';
				}
			} elseif ( 'avif' === $fmt ) {
				if ( PHP_VERSION_ID < 80100 ) {
					$parts[] = 'GD can only write AVIF from PHP 8.1 (this server runs PHP ' . PHP_VERSION . ')';
				} elseif ( ! function_exists( 'imageavif' ) ) {
					$parts[] = 'this PHP has no AVIF function in GD';
				} elseif ( empty( $gd['AVIF Support'] ) ) {
					$parts[] = 'GD was built without AVIF support (libavif)';
				}
			}
		}
		return implode( '; ', $parts ) . '.';
	}

	/** Formats that are switched on but cannot be written here: array( 'webp' => reason, ... ). */
	public static function unavailable_formats() {
		$out = array();
		foreach ( self::rule_formats() as $fmt ) {
			$why = self::why_unavailable( $fmt );
			if ( '' !== $why ) {
				$out[ $fmt ] = $why;
			}
		}
		return $out;
	}

	/** One sentence for tests and messages: what is switched on, cannot be used, and why. '' when nothing is wrong. */
	public static function unavailable_text() {
		$bits = array();
		foreach ( self::unavailable_formats() as $fmt => $why ) {
			$bits[] = strtoupper( $fmt ) . ': ' . $why;
		}
		return implode( ' ', $bits );
	}

	/** Formats that are switched on AND supported by this server. */
	public static function enabled_formats() {
		$out = array();
		foreach ( array( 'avif', 'webp' ) as $fmt ) {
			if ( SLC_Settings::get( 'img_' . $fmt ) && self::engines( $fmt ) ) {
				$out[] = $fmt;
			}
		}
		return $out;
	}

	/** Formats that are switched on (supported or not): decides the .htaccess rules. */
	public static function rule_formats() {
		$out = array();
		foreach ( array( 'avif', 'webp' ) as $fmt ) {
			if ( SLC_Settings::get( 'img_' . $fmt ) ) {
				$out[] = $fmt;
			}
		}
		return $out;
	}

	private static function excluded( $path ) {
		foreach ( SLC_Settings::lines( 'img_exclude' ) as $needle ) {
			if ( false !== stripos( $path, $needle ) ) {
				return true;
			}
		}
		return false;
	}

	/* ------------------------------------------------------------------
	 * Converting one file
	 * ------------------------------------------------------------------ */

	/** Orientation (1-8) from the EXIF block of a JPEG, 1 when there is none. */
	private static function jpeg_orientation( $path ) {
		$fh = @fopen( $path, 'rb' );
		if ( ! $fh ) {
			return 1;
		}
		$data = (string) fread( $fh, 131072 );
		fclose( $fh );
		$len = strlen( $data );
		if ( "\xFF\xD8" !== substr( $data, 0, 2 ) ) {
			return 1;
		}
		$pos = 2;
		while ( $pos + 4 < $len ) {
			if ( "\xFF" !== $data[ $pos ] ) {
				break;
			}
			$marker = ord( $data[ $pos + 1 ] );
			$size   = @unpack( 'n', substr( $data, $pos + 2, 2 ) );
			$size   = $size ? (int) $size[1] : 0;
			if ( 0xE1 === $marker && "Exif\0\0" === substr( $data, $pos + 4, 6 ) ) {
				$tiff = $pos + 10;
				$mark = substr( $data, $tiff, 2 );
				if ( 'II' !== $mark && 'MM' !== $mark ) {
					return 1;
				}
				$le  = 'II' === $mark;
				$u16 = function ( $off ) use ( $data, $le ) {
					$a = @unpack( $le ? 'v' : 'n', substr( $data, $off, 2 ) );
					return $a ? (int) $a[1] : 0;
				};
				$u32 = function ( $off ) use ( $data, $le ) {
					$a = @unpack( $le ? 'V' : 'N', substr( $data, $off, 4 ) );
					return $a ? (int) $a[1] : 0;
				};
				$ifd = $tiff + $u32( $tiff + 4 );
				$n   = $u16( $ifd );
				for ( $i = 0; $i < $n && $i < 64; $i++ ) {
					$e = $ifd + 2 + $i * 12;
					if ( 0x0112 === $u16( $e ) ) {
						$o = $u16( $e + 8 );
						return ( $o >= 1 && $o <= 8 ) ? $o : 1;
					}
				}
				return 1;
			}
			if ( 0xDA === $marker || $size < 2 ) {
				break;
			}
			$pos += 2 + $size;
		}
		return 1;
	}

	/** Returns 'ok', 'skip' or 'fail'. */
	private static function encode_gd( $src, $tmp, $fmt, $q, $info ) {
		$type = $info[2];
		if ( IMAGETYPE_JPEG === $type ) {
			if ( isset( $info['channels'] ) && 4 === (int) $info['channels'] ) {
				return 'skip'; // CMYK: GD would invert the colours.
			}
			$im = @imagecreatefromjpeg( $src );
		} elseif ( IMAGETYPE_PNG === $type ) {
			$im = @imagecreatefrompng( $src );
		} else {
			return 'skip';
		}
		if ( ! $im ) {
			return 'fail';
		}
		if ( IMAGETYPE_JPEG === $type ) {
			$o = self::jpeg_orientation( $src );
			if ( in_array( $o, array( 2, 4, 5, 7 ), true ) ) {
				imagedestroy( $im );
				return 'skip'; // Mirrored photos: keep the original, never show them wrong.
			}
			$deg = array( 3 => 180, 6 => -90, 8 => 90 );
			if ( isset( $deg[ $o ] ) ) {
				$rot = imagerotate( $im, $deg[ $o ], 0 );
				if ( $rot ) {
					imagedestroy( $im );
					$im = $rot;
				}
			}
		}
		if ( ! imageistruecolor( $im ) && function_exists( 'imagepalettetotruecolor' ) ) {
			imagepalettetotruecolor( $im );
		}
		imagealphablending( $im, false );
		imagesavealpha( $im, true );
		$ok = 'webp' === $fmt ? @imagewebp( $im, $tmp, $q ) : @imageavif( $im, $tmp, $q, 6 );
		imagedestroy( $im );
		return $ok ? 'ok' : 'fail';
	}

	private static function encode_imagick( $src, $tmp, $fmt, $q, $info ) {
		$type = $info[2];
		if ( IMAGETYPE_JPEG !== $type && IMAGETYPE_PNG !== $type ) {
			return 'skip';
		}
		$im = new Imagick();
		try {
			$im->readImage( $src );
			if ( IMAGETYPE_JPEG === $type ) {
				$o = self::jpeg_orientation( $src );
				if ( in_array( $o, array( 2, 4, 5, 7 ), true ) ) {
					$im->clear();
					return 'skip';
				}
				$deg = array( 3 => 180, 6 => 90, 8 => 270 );
				if ( isset( $deg[ $o ] ) ) {
					$im->rotateImage( new ImagickPixel( 'none' ), $deg[ $o ] );
				}
				$im->setImageOrientation( Imagick::ORIENTATION_TOPLEFT );
			}
			if ( Imagick::COLORSPACE_CMYK === $im->getImageColorspace() ) {
				$im->transformImageColorspace( Imagick::COLORSPACE_SRGB );
			}
			try {
				$im->removeImageProfile( 'exif' );
			} catch ( \Throwable $e ) {
				unset( $e );
			}
			$im->setImageFormat( $fmt );
			$im->setImageCompressionQuality( $q );
			$ok = $im->writeImage( $fmt . ':' . $tmp );
			$im->clear();
			return $ok ? 'ok' : 'fail';
		} catch ( \Throwable $e ) {
			$im->clear();
			return 'fail';
		}
	}

	/**
	 * Create FILE.webp / FILE.avif for one JPEG or PNG.
	 * Returns array( format => 'ok' | 'exists' | 'larger' | 'skip' | 'fail' ).
	 */
	public static function convert_file( $src, $force = false ) {
		$out = array();
		if ( ! is_file( $src ) || ! preg_match( '/\.(jpe?g|png)$/i', $src ) || self::excluded( $src ) ) {
			return $out;
		}
		$info = @getimagesize( $src );
		if ( ! $info || ( $info[0] * $info[1] ) > self::MAX_PIXELS ) {
			return $out;
		}
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'image' );
		}
		foreach ( self::enabled_formats() as $fmt ) {
			$dest = $src . '.' . $fmt;
			if ( ! $force && is_file( $dest ) && filemtime( $dest ) >= filemtime( $src ) ) {
				$out[ $fmt ] = 'exists';
				continue;
			}
			$q   = max( 1, min( 100, (int) SLC_Settings::get( 'img_' . $fmt . '_quality' ) ) );
			$tmp = $dest . '.' . wp_generate_password( 6, false ) . '.tmp';
			$res = 'fail';
			foreach ( self::engines( $fmt ) as $engine ) {
				try {
					$res = 'gd' === $engine ? self::encode_gd( $src, $tmp, $fmt, $q, $info ) : self::encode_imagick( $src, $tmp, $fmt, $q, $info );
				} catch ( \Throwable $e ) {
					$res = 'fail';
				}
				if ( 'ok' === $res && ( ! is_file( $tmp ) || 0 === filesize( $tmp ) ) ) {
					$res = 'fail';
				}
				if ( 'ok' === $res || 'skip' === $res ) {
					break;
				}
			}
			if ( 'ok' === $res ) {
				if ( filesize( $tmp ) >= filesize( $src ) ) {
					$res = 'larger'; // Not worth serving.
				} elseif ( ! @rename( $tmp, $dest ) ) {
					$res = 'fail';
				} else {
					@chmod( $dest, defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644 );
				}
			}
			if ( 'ok' !== $res ) {
				@unlink( $tmp );
				@unlink( $dest ); // Never leave an outdated copy that Apache would serve.
			}
			$out[ $fmt ] = $res;
		}
		return $out;
	}

	/* ------------------------------------------------------------------
	 * Shrink on upload (GD or Imagick)
	 * ------------------------------------------------------------------ */

	/** Longest side allowed, in pixels (never below 640). */
	public static function max_dim() {
		return max( 640, (int) SLC_Settings::get( 'img_max_dim' ) );
	}

	/**
	 * WordPress itself scales images over 2560 px and keeps the huge original next to the copy.
	 * When our maximum is bigger than that, step aside so a picture is not scaled twice.
	 */
	public static function core_threshold( $threshold ) {
		if ( $threshold && SLC_Settings::get( 'img_resize' ) ) {
			return max( (int) $threshold, self::max_dim() );
		}
		return $threshold;
	}

	/** Runs for every file WordPress accepts (Media Library, drag and drop, imports, sideloads). */
	public static function on_upload( $upload, $context = 'upload' ) {
		unset( $context );
		if ( ! is_array( $upload ) || ! empty( $upload['error'] ) || empty( $upload['file'] ) || empty( $upload['type'] ) ) {
			return $upload;
		}
		if ( ! SLC_Settings::get( 'img_resize' ) && ! SLC_Settings::get( 'img_jpeg_recompress' ) ) {
			return $upload;
		}
		if ( ! in_array( $upload['type'], array( 'image/jpeg', 'image/png' ), true ) ) {
			return $upload;
		}
		try {
			self::shrink_file( $upload['file'] );
		} catch ( \Throwable $e ) {
			unset( $e ); // The upload must never fail because of this.
		}
		return $upload;
	}

	/** True when this PNG is animated (APNG): GD would keep only the first frame. */
	private static function is_apng( $path ) {
		$fh = @fopen( $path, 'rb' );
		if ( ! $fh ) {
			return false;
		}
		$head = (string) fread( $fh, 16384 );
		fclose( $fh );
		$idat = strpos( $head, 'IDAT' );
		$actl = strpos( $head, 'acTL' );
		return false !== $actl && ( false === $idat || $actl < $idat );
	}

	/** Enough free PHP memory to open a picture of this size (GD needs roughly 5 bytes per pixel, plus the copy). */
	private static function enough_memory( $w, $h ) {
		$limit = function_exists( 'wp_convert_hr_to_bytes' ) ? (int) wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) ) : 0;
		if ( $limit <= 0 ) {
			return true; // Unlimited or unknown.
		}
		$need = (int) ( $w * $h * 5 * 1.7 ) + 8 * 1024 * 1024;
		return ( $limit - memory_get_usage( true ) ) > $need;
	}

	/**
	 * Scale one uploaded JPEG / PNG down and / or re-save the JPEG, in place.
	 * The result only replaces the original when it is smaller. Returns 'resized', 'recompressed', 'skip' or 'fail'.
	 */
	public static function shrink_file( $file ) {
		if ( ! is_file( $file ) || ! is_writable( $file ) || self::excluded( $file ) ) {
			return 'skip';
		}
		$info = @getimagesize( $file );
		if ( ! $info ) {
			return 'skip';
		}
		$type = (int) $info[2];
		$w    = (int) $info[0];
		$h    = (int) $info[1];
		if ( ( IMAGETYPE_JPEG !== $type && IMAGETYPE_PNG !== $type ) || $w < 1 || $h < 1 || ( $w * $h ) > self::RESIZE_MAX_PIXELS ) {
			return 'skip';
		}
		$max       = self::max_dim();
		$do_resize = SLC_Settings::get( 'img_resize' ) && max( $w, $h ) > $max;
		$do_jpeg   = IMAGETYPE_JPEG === $type && SLC_Settings::get( 'img_jpeg_recompress' );
		if ( ! $do_resize && ! $do_jpeg ) {
			return 'skip';
		}
		$orient = 1;
		if ( IMAGETYPE_JPEG === $type ) {
			if ( isset( $info['channels'] ) && 4 === (int) $info['channels'] ) {
				return 'skip'; // CMYK: the colours would shift.
			}
			$orient = self::jpeg_orientation( $file );
			if ( in_array( $orient, array( 2, 4, 5, 7 ), true ) ) {
				return 'skip'; // Mirrored photo: keep it exactly as it is.
			}
		} elseif ( self::is_apng( $file ) ) {
			return 'skip';
		}
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'image' );
		}
		if ( ! self::enough_memory( $w, $h ) ) {
			return 'skip'; // Better a big original than a crashed upload.
		}

		// Resizing alone saves at a high quality, so the photo is not visibly worse. The recompress switch sets its own.
		$q   = $do_jpeg ? max( 1, min( 100, (int) SLC_Settings::get( 'img_jpeg_quality' ) ) ) : 90;
		$tmp = $file . '.' . wp_generate_password( 6, false ) . '.tmp';
		$res = 'fail';
		if ( class_exists( 'Imagick' ) ) {
			try {
				$res = self::shrink_imagick( $file, $tmp, $type, $max, $do_resize, $q, $orient );
			} catch ( \Throwable $e ) {
				unset( $e );
				$res = 'fail';
			}
		}
		if ( 'ok' !== $res && function_exists( 'imagecreatetruecolor' ) ) {
			@unlink( $tmp );
			try {
				$res = self::shrink_gd( $file, $tmp, $type, $max, $do_resize, $q, $orient );
			} catch ( \Throwable $e ) {
				unset( $e );
				$res = 'fail';
			}
		}

		$before = (int) filesize( $file );
		if ( 'ok' !== $res || ! is_file( $tmp ) || filesize( $tmp ) < 1 || filesize( $tmp ) >= $before ) {
			@unlink( $tmp );
			return 'fail' === $res ? 'fail' : 'skip';
		}
		$perm = @fileperms( $file );
		if ( ! @rename( $tmp, $file ) ) {
			@unlink( $tmp );
			return 'fail';
		}
		@chmod( $file, $perm ? ( $perm & 0777 ) : ( defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644 ) );
		clearstatcache( true, $file );
		self::add_stats( $before - (int) filesize( $file ) );
		return $do_resize ? 'resized' : 'recompressed';
	}

	/** New pixel size that fits inside $max on the longest side (never larger than the original). */
	private static function fit( $w, $h, $max ) {
		if ( max( $w, $h ) <= $max ) {
			return array( $w, $h );
		}
		$scale = $max / max( $w, $h );
		return array( max( 1, (int) round( $w * $scale ) ), max( 1, (int) round( $h * $scale ) ) );
	}

	/** Returns 'ok' or 'fail'. */
	private static function shrink_gd( $src, $tmp, $type, $max, $do_resize, $q, $orient ) {
		$im = IMAGETYPE_JPEG === $type ? @imagecreatefromjpeg( $src ) : @imagecreatefrompng( $src );
		if ( ! $im ) {
			return 'fail';
		}
		// GD drops the EXIF block, so a rotated photo is turned upright here instead.
		$deg = array( 3 => 180, 6 => -90, 8 => 90 );
		if ( isset( $deg[ $orient ] ) ) {
			$rot = imagerotate( $im, $deg[ $orient ], 0 );
			if ( $rot ) {
				imagedestroy( $im );
				$im = $rot;
			}
		}
		if ( ! imageistruecolor( $im ) && function_exists( 'imagepalettetotruecolor' ) ) {
			imagepalettetotruecolor( $im );
		}
		if ( $do_resize ) {
			list( $nw, $nh ) = self::fit( imagesx( $im ), imagesy( $im ), $max );
			$dst             = imagecreatetruecolor( $nw, $nh );
			if ( ! $dst ) {
				imagedestroy( $im );
				return 'fail';
			}
			if ( IMAGETYPE_PNG === $type ) {
				imagealphablending( $dst, false );
				imagesavealpha( $dst, true );
				imagefill( $dst, 0, 0, imagecolorallocatealpha( $dst, 0, 0, 0, 127 ) );
			}
			$ok = imagecopyresampled( $dst, $im, 0, 0, 0, 0, $nw, $nh, imagesx( $im ), imagesy( $im ) );
			imagedestroy( $im );
			if ( ! $ok ) {
				imagedestroy( $dst );
				return 'fail';
			}
			$im = $dst;
		}
		if ( IMAGETYPE_JPEG === $type ) {
			imageinterlace( $im, true ); // Progressive JPEG: usually a little smaller and it paints sooner.
			$ok = @imagejpeg( $im, $tmp, $q );
		} else {
			imagealphablending( $im, false );
			imagesavealpha( $im, true );
			$ok = @imagepng( $im, $tmp, 9 );
		}
		imagedestroy( $im );
		return $ok ? 'ok' : 'fail';
	}

	/** Returns 'ok' or 'fail'. */
	private static function shrink_imagick( $src, $tmp, $type, $max, $do_resize, $q, $orient ) {
		$im = new Imagick();
		try {
			$im->readImage( $src );
			if ( $im->getNumberImages() > 1 ) {
				$im->clear();
				return 'fail';
			}
			$deg = array( 3 => 180, 6 => 90, 8 => 270 );
			if ( isset( $deg[ $orient ] ) ) {
				$im->rotateImage( new ImagickPixel( 'none' ), $deg[ $orient ] );
			}
			if ( IMAGETYPE_JPEG === $type ) {
				$im->setImageOrientation( Imagick::ORIENTATION_TOPLEFT );
			}
			if ( $do_resize ) {
				list( $nw, $nh ) = self::fit( $im->getImageWidth(), $im->getImageHeight(), $max );
				$im->resizeImage( $nw, $nh, Imagick::FILTER_LANCZOS, 1 );
			}
			try {
				$im->removeImageProfile( 'exif' ); // The colour profile stays.
			} catch ( \Throwable $e ) {
				unset( $e );
			}
			if ( IMAGETYPE_JPEG === $type ) {
				$im->setImageFormat( 'jpeg' );
				$im->setImageCompression( Imagick::COMPRESSION_JPEG );
				$im->setImageCompressionQuality( $q );
				$im->setInterlaceScheme( Imagick::INTERLACE_PLANE );
				$ok = $im->writeImage( 'jpeg:' . $tmp );
			} else {
				$im->setImageFormat( 'png' );
				$im->setImageCompressionQuality( 95 );
				$ok = $im->writeImage( 'png:' . $tmp );
			}
			$im->clear();
			return $ok ? 'ok' : 'fail';
		} catch ( \Throwable $e ) {
			$im->clear();
			return 'fail';
		}
	}

	/** Running totals for the Images tab: how many files were shrunk and how many bytes that saved. */
	private static function add_stats( $bytes ) {
		$s = get_option( self::STATS );
		$s = is_array( $s ) ? $s : array();
		$s = array(
			'files' => ( isset( $s['files'] ) ? (int) $s['files'] : 0 ) + 1,
			'bytes' => ( isset( $s['bytes'] ) ? (int) $s['bytes'] : 0 ) + max( 0, (int) $bytes ),
		);
		update_option( self::STATS, $s, false );
	}

	public static function shrink_stats() {
		$s = get_option( self::STATS );
		return array(
			'files' => is_array( $s ) && isset( $s['files'] ) ? (int) $s['files'] : 0,
			'bytes' => is_array( $s ) && isset( $s['bytes'] ) ? (int) $s['bytes'] : 0,
		);
	}

	/* ------------------------------------------------------------------
	 * Attachments
	 * ------------------------------------------------------------------ */

	/** Every file of an attachment: original, generated sizes and the pre-scaling original. */
	private static function files_for( $id ) {
		$main = get_attached_file( $id );
		if ( ! $main ) {
			return array();
		}
		$dir   = dirname( $main );
		$files = array( $main );
		$meta  = wp_get_attachment_metadata( $id );
		if ( is_array( $meta ) ) {
			if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
				foreach ( $meta['sizes'] as $size ) {
					if ( ! empty( $size['file'] ) ) {
						$files[] = $dir . '/' . $size['file'];
					}
				}
			}
			if ( ! empty( $meta['original_image'] ) ) {
				$files[] = $dir . '/' . $meta['original_image'];
			}
		}
		return array_values( array_unique( $files ) );
	}

	public static function process_attachment( $id, $force = false ) {
		$id   = (int) $id;
		$mime = get_post_mime_type( $id );
		if ( ! in_array( $mime, array( 'image/jpeg', 'image/png' ), true ) ) {
			return;
		}
		// Marked first: if the server dies on a huge image, it is not tried again forever.
		update_post_meta( $id, self::META, array( 'time' => time(), 'webp' => 0, 'avif' => 0, 'done' => 0 ) );

		$saved = array( 'webp' => 0, 'avif' => 0 );
		foreach ( self::files_for( $id ) as $file ) {
			$res = self::convert_file( $file, $force );
			foreach ( $res as $fmt => $status ) {
				if ( in_array( $status, array( 'ok', 'exists' ), true ) && is_file( $file . '.' . $fmt ) ) {
					$saved[ $fmt ] += max( 0, (int) filesize( $file ) - (int) filesize( $file . '.' . $fmt ) );
				}
			}
		}
		update_post_meta( $id, self::META, array( 'time' => time(), 'webp' => $saved['webp'], 'avif' => $saved['avif'], 'done' => 1 ) );
	}

	/** New uploads: convert in the background so the upload itself is never slowed down (AVIF is slow). */
	public static function on_metadata( $meta, $id ) {
		if ( SLC_Settings::get( 'img_auto' ) && self::enabled_formats() ) {
			wp_schedule_single_event( time() + 5, 'slc_img_convert', array( (int) $id ) );
		}
		return $meta;
	}

	public static function cron_convert( $id ) {
		if ( self::enabled_formats() ) {
			self::process_attachment( $id, true );
		}
	}

	/** When WordPress deletes an image file, delete its copies too. */
	public static function on_delete_file( $file ) {
		if ( is_string( $file ) && preg_match( '/\.(jpe?g|png)$/i', $file ) ) {
			@unlink( $file . '.webp' );
			@unlink( $file . '.avif' );
		}
		return $file;
	}

	/* ------------------------------------------------------------------
	 * Bulk helpers
	 * ------------------------------------------------------------------ */

	private static function query( $exists, $limit, $found_rows = false ) {
		return new WP_Query(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => array( 'image/jpeg', 'image/png' ),
				'posts_per_page' => $limit,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'fields'         => 'ids',
				'no_found_rows'  => ! $found_rows,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery
					array(
						'key'     => self::META,
						'compare' => $exists ? 'EXISTS' : 'NOT EXISTS',
					),
				),
			)
		);
	}

	public static function next_ids( $limit = 5 ) {
		$q = self::query( false, $limit );
		return array_map( 'intval', $q->posts );
	}

	public static function reset() {
		delete_post_meta_by_key( self::META );
	}

	public static function counts() {
		$todo = self::query( false, 1, true );
		$done = self::query( true, 1, true );
		global $wpdb;
		$rows  = $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s LIMIT 50000", self::META ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$saved = array( 'webp' => 0, 'avif' => 0 );
		foreach ( (array) $rows as $row ) {
			$m = maybe_unserialize( $row );
			if ( is_array( $m ) ) {
				$saved['webp'] += isset( $m['webp'] ) ? (int) $m['webp'] : 0;
				$saved['avif'] += isset( $m['avif'] ) ? (int) $m['avif'] : 0;
			}
		}
		return array(
			'todo'       => (int) $todo->found_posts,
			'done'       => (int) $done->found_posts,
			'saved_webp' => $saved['webp'],
			'saved_avif' => $saved['avif'],
		);
	}

	/* ------------------------------------------------------------------
	 * AJAX (administrators only)
	 * ------------------------------------------------------------------ */

	private static function guard() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Permission denied.' ), 403 );
		}
		check_ajax_referer( 'slc_img', 'nonce' );
	}

	private static function counts_for_js() {
		$c = self::counts();
		return array(
			'todo' => $c['todo'],
			'done' => $c['done'],
			'webp' => size_format( $c['saved_webp'] ),
			'avif' => size_format( $c['saved_avif'] ),
		);
	}

	public static function ajax_batch() {
		self::guard();
		if ( ! self::enabled_formats() ) {
			wp_send_json_error( array( 'message' => 'Turn on WebP and/or AVIF (and save) first. If it is on, this server cannot write that format.' ) );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 90 );
		}
		// Stray notices must never break the JSON, and a PHP fatal (out of memory) must still answer in JSON.
		while ( ob_get_level() > 0 ) {
			@ob_end_clean();
		}
		@ini_set( 'display_errors', '0' );
		register_shutdown_function(
			function () {
				$e = error_get_last();
				if ( $e && in_array( $e['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR ), true ) ) {
					if ( ! headers_sent() ) {
						header( 'Content-Type: application/json; charset=utf-8' );
					}
					echo wp_json_encode( array( 'success' => false, 'data' => array( 'message' => 'PHP stopped: ' . $e['message'] ) ) );
				}
			}
		);
		$force = ! empty( $_POST['force'] ); // phpcs:ignore WordPress.Security.NonceVerification
		$start = microtime( true );
		$n     = 0;
		while ( microtime( true ) - $start < 6 ) { // Short batches stay under proxy / firewall timeouts (often 30s).
			$ids = self::next_ids( 1 );
			if ( ! $ids ) {
				break;
			}
			foreach ( $ids as $id ) {
				self::process_attachment( $id, $force );
				$n++;
				if ( microtime( true ) - $start > 10 ) {
					break 2;
				}
			}
		}
		$data              = self::counts_for_js();
		$data['processed'] = $n;
		wp_send_json_success( $data );
	}

	public static function ajax_reset() {
		self::guard();
		self::reset();
		wp_send_json_success( self::counts_for_js() );
	}

	public static function ajax_delete_all() {
		self::guard();
		$base  = wp_upload_dir();
		$base  = $base['basedir'];
		$count = 0;
		if ( is_dir( $base ) ) {
			$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $f ) {
				if ( $f->isFile() && preg_match( '/\.(jpe?g|png)\.(webp|avif)$/i', $f->getFilename() ) ) {
					if ( @unlink( $f->getPathname() ) ) {
						$count++;
					}
				}
			}
		}
		self::reset();
		$data            = self::counts_for_js();
		$data['deleted'] = $count;
		wp_send_json_success( $data );
	}

	/**
	 * Ask the site for a converted image the way a browser does.
	 * Returns array( 'error' => message ) or array( 'ok', 'message', 'code' ).
	 */
	private static function serving_check() {
		$fmt = self::enabled_formats();
		if ( ! $fmt ) {
			$why = self::unavailable_text();
			return array( 'error' => '' !== $why ? 'WebP/AVIF is switched on but this server cannot write it. ' . $why : 'WebP/AVIF is switched off.' );
		}
		$ids  = self::query( true, 20 )->posts;
		$url  = '';
		foreach ( $ids as $id ) {
			$file = get_attached_file( $id );
			foreach ( $fmt as $f ) {
				if ( $file && is_file( $file . '.' . $f ) ) {
					$url = wp_get_attachment_url( $id );
					break 2;
				}
			}
		}
		if ( '' === $url ) {
			return array( 'error' => 'No converted image found yet. Convert some images first.' );
		}
		$res = SLC_Cache::http_get(
			$url,
			array(
				'timeout'   => 15,
				'headers'   => array( 'Accept' => 'image/avif,image/webp,image/*,*/*;q=0.8' ),
			)
		);
		if ( is_wp_error( $res ) ) {
			return array( 'error' => 'The request failed: ' . $res->get_error_message() );
		}
		$type = (string) wp_remote_retrieve_header( $res, 'content-type' );
		$vary = (string) wp_remote_retrieve_header( $res, 'vary' );
		$ok   = 0 === strpos( $type, 'image/webp' ) || 0 === strpos( $type, 'image/avif' );
		return array(
			'ok'      => $ok,
			'url'     => $url,
			'type'    => $type,
			'vary'    => $vary,
			'code'    => (int) wp_remote_retrieve_response_code( $res ),
			'message' => ( $ok ? 'Working: the server answered ' . $type . ' for ' : 'NOT working: the server answered ' . ( $type ? $type : 'an unknown type' ) . ' for ' ) . $url . ( $ok ? '' : '. Click "Rewrite .htaccess rules" on the Overview; a CDN or another plugin in front of the site can also hide the rules.' ) . ( false === stripos( $vary, 'accept' ) ? ' (No "Vary: Accept" header seen: a CDN may cache one version for everybody.)' : '' ),
		);
	}

	/**
	 * "Test serving". When the images are not handed out as WebP/AVIF and the server reads .htaccess,
	 * the usual cause is a closer .htaccess (WordPress in a subfolder, a security plugin) that hides the
	 * main block. Speedlane then adds the same rules to the uploads folder, tests again, and takes the
	 * file out again if it did not help.
	 */
	public static function ajax_test() {
		self::guard();
		$r = self::run_serving_test();
		if ( isset( $r['error'] ) ) {
			wp_send_json_error( array( 'message' => $r['error'] ) );
		}
		wp_send_json_success( $r );
	}

	/** The last "Test serving" result: array( 'time', 'ok', 'message' ), or array() when it has not run. */
	public static function last_serving_test() {
		$v = get_option( 'slc_img_test_last' );
		return is_array( $v ) && isset( $v['time'], $v['message'] ) ? $v : array();
	}

	/** Run the test (with the automatic fix) and remember the outcome. Returns array( 'ok', 'message' ) or array( 'error' ). */
	public static function run_serving_test() {
		$r = self::serving_test_and_fix();
		update_option(
			'slc_img_test_last',
			array(
				'time'    => time(),
				'ok'      => ! isset( $r['error'] ) && $r['ok'],
				'message' => isset( $r['error'] ) ? $r['error'] : $r['message'],
			),
			false
		);
		return $r;
	}

	private static function serving_test_and_fix() {
		$r = self::serving_check();
		if ( isset( $r['error'] ) ) {
			return $r;
		}
		$note = '';
		if ( ! $r['ok'] && SLC_Server::uses_htaccess() && ! SLC_Htaccess::has_uploads_block() ) {
			$w = SLC_Htaccess::write_uploads();
			if ( true === $w ) {
				$r2 = self::serving_check();
				if ( ! isset( $r2['error'] ) && $r2['ok'] ) {
					return array_merge(
						$r2,
						array(
							'ok'      => true,
							'message' => 'Fixed automatically: another .htaccess file was hiding the rules, so Speedlane added them to the uploads folder as well. ' . $r2['message'],
						)
					);
				}
				SLC_Htaccess::remove_uploads(); // It did not help (or broke something): do not leave it behind.
				$note = ' Speedlane also tried adding the rules to the uploads folder, which did not help, so that file was removed again.';
			} else {
				$note = ' Speedlane could not add the rules to the uploads folder: ' . $w->get_error_message();
			}
		}
		return array_merge( $r, array( 'message' => $r['message'] . $note ) );
	}

	/* ------------------------------------------------------------------
	 * Image list (converted / not converted)
	 * ------------------------------------------------------------------ */

	const LIST_PER_PAGE = 20;

	/** One page of images. $filter: all | done | todo. */
	private static function list_query( $filter, $paged ) {
		$args = array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'post_mime_type' => array( 'image/jpeg', 'image/png' ),
			'posts_per_page' => self::LIST_PER_PAGE,
			'paged'          => max( 1, (int) $paged ),
			'orderby'        => 'ID',
			'order'          => 'DESC',
			'fields'         => 'ids',
		);
		if ( 'done' === $filter || 'todo' === $filter ) {
			$args['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery
				array(
					'key'     => self::META,
					'compare' => 'done' === $filter ? 'EXISTS' : 'NOT EXISTS',
				),
			);
		}
		return new WP_Query( $args );
	}

	private static function fmt_size( $path ) {
		return is_file( $path ) ? size_format( (int) filesize( $path ) ) : '';
	}

	/** Table rows (HTML) for one page, with the paging numbers. */
	private static function list_data( $filter, $paged ) {
		if ( ! in_array( $filter, array( 'all', 'done', 'todo' ), true ) ) {
			$filter = 'all';
		}
		$q    = self::list_query( $filter, $paged );
		$rows = '';
		foreach ( $q->posts as $id ) {
			$id   = (int) $id;
			$main = get_attached_file( $id );
			$meta = get_post_meta( $id, self::META, true );
			$name = $main ? wp_basename( $main ) : get_the_title( $id );
			$thumb = wp_get_attachment_image_url( $id, 'thumbnail' );

			// Count the generated sizes that have a copy.
			$files  = self::files_for( $id );
			$total  = count( $files );
			$with   = array( 'webp' => 0, 'avif' => 0 );
			foreach ( $files as $f ) {
				foreach ( array( 'webp', 'avif' ) as $fmt ) {
					if ( is_file( $f . '.' . $fmt ) ) {
						$with[ $fmt ]++;
					}
				}
			}
			$has_copy = $with['webp'] > 0 || $with['avif'] > 0;

			if ( ! is_array( $meta ) ) {
				$status = '<span class="slc-badge is-warn">Not converted yet</span>';
			} elseif ( $has_copy ) {
				$status = '<span class="slc-badge">Converted</span>';
			} else {
				$status = '<span class="slc-badge is-off" title="The WebP/AVIF copy was not smaller than the original, so none is served.">No smaller copy</span>';
			}

			$cell = function ( $fmt ) use ( $main, $with, $total ) {
				if ( ! $with[ $fmt ] ) {
					return '&mdash;';
				}
				return esc_html( self::fmt_size( $main . '.' . $fmt ) ) . '<span class="slc-sub">' . esc_html( $with[ $fmt ] . '/' . $total . ' sizes' ) . '</span>';
			};

			$link  = get_edit_post_link( $id );
			$title = $link ? '<a href="' . esc_url( $link ) . '">' . esc_html( $name ) . '</a>' : esc_html( $name );
			$rows .= '<tr>'
				. '<td class="slc-w-60">' . ( $thumb ? '<img class="slc-thumb" src="' . esc_url( $thumb ) . '" alt="" loading="lazy" width="44" height="44">' : '' ) . '</td>'
				. '<td>' . $title . '</td>'
				. '<td>' . esc_html( $main ? self::fmt_size( $main ) : '' ) . '</td>'
				. '<td>' . $cell( 'webp' ) . '</td>'
				. '<td>' . $cell( 'avif' ) . '</td>'
				. '<td>' . $status . '</td>'
				. '</tr>';
		}
		if ( '' === $rows ) {
			$rows = '<tr><td colspan="6">No images here.</td></tr>';
		}
		return array(
			'rows'   => $rows,
			'total'  => (int) $q->found_posts,
			'pages'  => max( 1, (int) $q->max_num_pages ),
			'page'   => max( 1, (int) $paged ),
			'filter' => $filter,
		);
	}

	public static function ajax_list() {
		self::guard();
		$filter = isset( $_POST['filter'] ) ? sanitize_key( wp_unslash( $_POST['filter'] ) ) : 'all'; // phpcs:ignore WordPress.Security.NonceVerification
		$paged  = isset( $_POST['page'] ) ? absint( $_POST['page'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification
		wp_send_json_success( self::list_data( $filter, $paged ) );
	}

	private static function render_list() {
		echo '<section class="slc-card"><div class="slc-card-head"><h3>Your images</h3><p>See which images already have a WebP / AVIF copy and which are still waiting. &ldquo;No smaller copy&rdquo; means the converted file was not smaller, so the original is kept.</p></div><div class="slc-card-body">';
		echo '<div class="slc-seg" id="slc-img-filters"><button type="button" class="is-on" data-filter="all">All</button><button type="button" data-filter="done">Converted</button><button type="button" data-filter="todo">Not converted yet</button></div>';
		echo '<div class="slc-imglist"><table class="slc-table"><thead><tr><th></th><th>File</th><th>Original</th><th>WebP</th><th>AVIF</th><th>Status</th></tr></thead>';
		echo '<tbody id="slc-img-rows"><tr><td colspan="6">Loading...</td></tr></tbody></table></div>';
		echo '<div class="slc-pager"><button type="button" class="button" id="slc-img-prev" disabled>&laquo; Previous</button><span id="slc-img-pageinfo"></span><button type="button" class="button" id="slc-img-next" disabled>Next &raquo;</button></div>';
		echo '</div></section>';
	}

	public static function render_panel() {
		$c     = self::counts();
		$total = max( 1, $c['done'] + $c['todo'] );
		$pct   = (int) round( 100 * $c['done'] / $total );

		echo '<dl class="slc-stats">';
		echo '<div class="slc-stat"><dt>Converted</dt><dd id="slc-img-done">' . esc_html( number_format_i18n( $c['done'] ) ) . '</dd></div>';
		echo '<div class="slc-stat"><dt>Waiting</dt><dd id="slc-img-todo">' . esc_html( number_format_i18n( $c['todo'] ) ) . '</dd></div>';
		echo '<div class="slc-stat"><dt>WebP saved</dt><dd id="slc-img-webp">' . esc_html( size_format( $c['saved_webp'] ) ) . '</dd></div>';
		echo '<div class="slc-stat"><dt>AVIF saved</dt><dd id="slc-img-avif">' . esc_html( size_format( $c['saved_avif'] ) ) . '</dd></div>';
		$shrunk = self::shrink_stats();
		if ( $shrunk['files'] ) {
			echo '<div class="slc-stat"><dt>Saved by shrinking uploads</dt><dd>' . esc_html( size_format( $shrunk['bytes'] ) ) . '<small>' . esc_html( sprintf( _n( '%s upload', '%s uploads', $shrunk['files'], 'speedlane-cache' ), number_format_i18n( $shrunk['files'] ) ) ) . '</small></dd></div>';
		}
		echo '</dl>';

		echo '<section class="slc-card"><div class="slc-card-head"><h3>Convert images</h3><p>Each JPEG/PNG (and every generated size) gets a <code>.webp</code> / <code>.avif</code> copy next to it, kept only if it is smaller. New uploads are converted in the background. Save the settings above first.</p></div><div class="slc-card-body is-padded">';
		echo '<ul class="slc-support">';
		foreach ( array( 'webp' => 'WebP', 'avif' => 'AVIF' ) as $fmt => $name ) {
			$eng = self::engines( $fmt );
			if ( $eng ) {
				echo '<li class="is-yes">&#10003; <b>' . esc_html( $name ) . '</b> ' . esc_html( implode( ' + ', $eng ) ) . '</li>';
			} else {
				echo '<li class="is-no">&#10007; <b>' . esc_html( $name ) . '</b> this server cannot create these files<small class="slc-why"> ' . esc_html( self::why_unavailable( $fmt ) ) . ' ' . esc_html( 'avif' === $fmt ? 'It needs Imagick with AVIF write support, or PHP 8.1+ with GD built with AVIF. Ask your host.' : 'It needs Imagick or GD with WebP. Ask your host.' ) . '</small></li>';
			}
		}
		$rules = SLC_Htaccess::has_block();
		echo '<li class="' . ( $rules ? 'is-yes' : 'is-no' ) . '">' . ( $rules ? '&#10003; <b>Serving rules</b> in .htaccess' . ( SLC_Htaccess::has_uploads_block() ? ' and uploads folder' : '' ) : '&#10007; <b>Serving rules</b> not found: use &ldquo;Rewrite .htaccess rules&rdquo; on the Overview' ) . '</li>';
		echo '</ul>';
		echo '<div class="slc-progress" title="' . esc_attr( $pct ) . '%"><i id="slc-img-bar" style="width:' . esc_attr( $pct ) . '%"></i></div>';
		echo '<div class="slc-actions"><button type="button" class="button button-primary" id="slc-img-run">Convert images</button>';
		echo '<button type="button" class="button" id="slc-img-force">Convert all again</button>';
		echo '<button type="button" class="button" id="slc-img-stop" disabled>Stop</button>';
		echo '<button type="button" class="button" id="slc-img-test">Test serving</button>';
		echo '<button type="button" class="button is-danger" id="slc-img-delete">Delete converted files</button></div>';
		echo '<p class="slc-msg" id="slc-img-progress"></p>';
		echo '</div></section>';

		self::render_list();
	}
}
