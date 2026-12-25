<?php
defined( 'ABSPATH' ) || exit;

/**
 * Test tab, Images, video, iframes and lazy loading. Used by SLC_Tests.
 */
trait SLC_Tests_Images {

	private static function lazy() {
		if ( ! SLC_Settings::get( 'lazy_images' ) ) {
			return array( 'skip', 'Lazy load for images is off.' );
		}
		$why = self::blocked();
		if ( $why ) {
			return array( 'warn', $why );
		}
		$home = self::home();
		$all  = preg_match_all( '/<img\b[^>]*>/i', $home['body'], $m );
		if ( ! $all ) {
			return array( 'skip', 'The home page has no images.' );
		}
		$lazy  = count( preg_grep( '/loading=["\']lazy["\']/i', $m[0] ) );
		$proof = array( 'Address tested: ' . $home['url'], 'Images in the HTML: ' . $all, 'With loading="lazy": ' . $lazy, 'Loaded straight away (top of the page or excluded): ' . ( $all - $lazy ) );
		return $lazy
			? array( 'pass', $lazy . ' of ' . $all . ' images on the home page load lazily.', $proof )
			: array( 'warn', 'None of the ' . $all . ' images are lazy. That is normal if they are all near the top or excluded.', $proof );
	}

	private static function lazy_iframes_test() {
		if ( ! SLC_Settings::get( 'lazy_iframes' ) ) {
			return array( 'skip', 'Lazy load for iframes is off.' );
		}
		$why = self::blocked();
		if ( $why ) {
			return array( 'warn', $why );
		}
		$home = self::home();
		$a    = SLC_Optimizer::audit_lazy_iframes( $home['body'] );
		if ( ! $a['total'] ) {
			return array( 'skip', 'The home page has no iframe.' );
		}
		$proof = array( 'Address tested: ' . $home['url'], 'Iframes in the HTML: ' . $a['total'], 'With loading="lazy": ' . $a['lazy'], 'With another loading value (left as it is): ' . $a['other'], 'Left out by a skip word: ' . $a['excluded'], 'Without an address yet (filled in by a script): ' . $a['nosrc'] );
		foreach ( array_slice( $a['left'], 0, 5 ) as $u ) {
			$proof[] = 'Still loads straight away: ' . wp_html_excerpt( $u, 110, '...' );
		}
		if ( $a['left'] ) {
			return array( 'fail', count( $a['left'] ) . ' iframe(s) have no loading value, so they load straight away. Clear the cache and test again.', $proof );
		}
		if ( ! $a['lazy'] ) {
			return array( 'warn', 'None of the ' . $a['total'] . ' iframes is lazy, but each is left alone on purpose (a skip word, another loading value, or no address yet).', $proof );
		}
		return array( 'pass', $a['lazy'] . ' of ' . $a['total'] . ' iframes load lazily.', $proof );
	}

	private static function lazy_video_test() {
		if ( ! SLC_Settings::get( 'lazy_video' ) ) {
			return array( 'skip', 'Not downloading videos and audio before play is off.' );
		}
		$why = self::blocked();
		if ( $why ) {
			return array( 'warn', $why );
		}
		$home = self::home();
		$a    = SLC_Optimizer::audit_video_preload( $home['body'] );
		if ( ! $a['total'] ) {
			$js_player = (bool) preg_match( '#(?:youtube|vimeo|hosted)_url#i', $home['body'] );
			return array( 'skip', $js_player ? 'No video or audio tag in the HTML. The page has an Elementor video widget, which builds its player in the browser, so this test cannot see it.' : 'The home page has no video or audio tag.' );
		}
		$proof = array( 'Address tested: ' . $home['url'], 'Video and audio tags: ' . $a['total'], 'preload="none": ' . $a['none'], 'preload="metadata": ' . $a['metadata'], 'Another preload value (for example auto, set by the theme): ' . $a['auto'], 'Autoplay (left alone): ' . $a['autoplay'], 'Left out by a skip word: ' . $a['excluded'] );
		foreach ( array_slice( $a['left'], 0, 5 ) as $t ) {
			$proof[] = 'No preload value: ' . $t;
		}
		if ( $a['left'] ) {
			return array( 'fail', count( $a['left'] ) . ' video or audio tag(s) have no preload value, so the browser may download the file at once. Clear the cache and test again.', $proof );
		}
		if ( ! $a['none'] && ! $a['metadata'] ) {
			return array( 'warn', 'No tag is set to preload none or metadata. All ' . $a['total'] . ' are autoplay, excluded or set by the theme.', $proof );
		}
		return array( 'pass', ( $a['none'] + $a['metadata'] ) . ' of ' . $a['total'] . ' video or audio tags wait for the visitor (' . $a['none'] . ' none, ' . $a['metadata'] . ' metadata).', $proof );
	}

	private static function lazy_render_test() {
		if ( ! SLC_Settings::get( 'lazy_render' ) ) {
			return array( 'skip', 'Lazy rendering of sections is off.' );
		}
		$why = self::blocked();
		if ( $why ) {
			return array( 'warn', $why );
		}
		$home = self::home();
		$a    = SLC_Optimizer::audit_lazy_render( $home['body'] );
		if ( ! $a['classes'] ) {
			return array( 'skip', 'No section class name is set.' );
		}
		$style = (bool) preg_match( '#<style\b[^>]*\bid\s*=\s*["\']slc-lazy-render["\'][^>]*>[^<]*content-visibility\s*:\s*auto#i', $home['body'] );
		$proof = array( 'Address tested: ' . $home['url'], 'Class names looked for: ' . implode( ', ', $a['classes'] ), 'Sections with one of them: ' . $a['matched'], 'Drawn straight away on purpose (first ' . (int) SLC_Settings::get( 'lazy_render_skip' ) . ' or excluded): ' . ( $a['matched'] - $a['expected'] ), 'Should wait: ' . $a['expected'], 'Marked slc-cv: ' . $a['marked'], 'Marked although they must be drawn at once: ' . $a['wrong'], 'Style in the page: ' . ( $style ? 'yes' : 'no' ) );
		if ( ! $a['expected'] && ! $a['marked'] ) {
			return array( 'skip', $a['matched'] ? 'All ' . $a['matched'] . ' matching section(s) are within the first few or excluded, so nothing has to wait.' : 'No section on the home page has one of the class names.', $proof );
		}
		if ( $a['marked'] < $a['expected'] ) {
			return array( 'fail', 'Only ' . $a['marked'] . ' of ' . $a['expected'] . ' sections are marked to render later. Clear the cache and test again.', $proof );
		}
		if ( $a['wrong'] ) {
			return array( 'fail', $a['wrong'] . ' section(s) that must be drawn at once (a first one, or an excluded one) are marked to render later. The saved copy may be from before a setting changed: clear the cache and test again.', $proof );
		}
		if ( ! $style ) {
			return array( 'fail', 'Sections are marked, but the style that makes the mark work (content-visibility: auto) is missing from the page.', $proof );
		}
		return array( 'pass', $a['marked'] . ' of ' . $a['matched'] . ' sections wait until they are near the screen; the first ones are drawn at once.', $proof );
	}

	private static function dimensions() {
		if ( ! SLC_Settings::get( 'img_dimensions' ) ) {
			return array( 'skip', 'Adding image width and height is off.' );
		}
		$why = self::blocked();
		if ( $why ) {
			return array( 'warn', $why );
		}
		$home = self::home();
		$a    = SLC_Optimizer::audit_dimensions( $home['body'] );
		if ( ! $a['total'] ) {
			return array( 'skip', 'The home page has no images.' );
		}
		$proof = array( 'Address tested: ' . $home['url'], 'Images checked: ' . $a['total'], 'With width or height: ' . $a['sized'], 'Missing, although the file can be read: ' . count( $a['missing'] ), 'Cannot be sized (remote, SVG or placeholder): ' . count( $a['unknown'] ) );
		foreach ( array_slice( $a['missing'], 0, 5 ) as $u ) {
			$proof[] = 'Missing size: ' . wp_html_excerpt( $u, 110, '...' );
		}
		foreach ( array_slice( $a['unknown'], 0, 5 ) as $u ) {
			$proof[] = 'Cannot be sized: ' . wp_html_excerpt( $u, 110, '...' );
		}
		return $a['missing']
			? array( 'fail', count( $a['missing'] ) . ' image(s) have no width / height although Speedlane can read the file. Clear the cache and test again.', $proof )
			: array( 'pass', $a['sized'] . ' of ' . $a['total'] . ' images have a size' . ( $a['unknown'] ? '; ' . count( $a['unknown'] ) . ' cannot be sized (see the evidence).' : '.' ), $proof );
	}

	private static function lazy_backgrounds() {
		if ( ! SLC_Settings::get( 'lazy_bg' ) ) {
			return array( 'skip', 'Lazy load for background images is off.' );
		}
		$why = self::blocked();
		if ( $why ) {
			return array( 'warn', $why );
		}
		$home = self::home();
		$a    = SLC_Optimizer::audit_lazy_bg( $home['body'] );
		if ( ! $a['classes'] ) {
			return array( 'skip', 'No lazy background class is set.' );
		}
		$style  = false !== strpos( $home['body'], 'id="slc-lazy-bg"' );
		$script = false !== strpos( $home['body'], 'querySelectorAll(".slc-lazybg")' );
		$proof  = array( 'Address tested: ' . $home['url'], 'Classes looked for: ' . implode( ', ', $a['classes'] ), 'Elements with one of them: ' . $a['matched'], 'Should wait (after the skipped first ones): ' . $a['expected'], 'Marked slc-lazybg: ' . $a['marked'], 'Style in the page: ' . ( $style ? 'yes' : 'no' ) . ', script: ' . ( $script ? 'yes' : 'no' ) );
		if ( ! $a['expected'] && ! $a['marked'] ) {
			return array( 'skip', $a['matched'] ? 'All ' . $a['matched'] . ' matching element(s) are within the skipped first ones, so nothing has to wait.' : 'No element on the home page has one of the lazy background classes.', $proof );
		}
		if ( $a['marked'] < $a['expected'] ) {
			return array( 'fail', 'Only ' . $a['marked'] . ' of ' . $a['expected'] . ' elements are marked to load their background later.', $proof );
		}
		if ( ! $style || ! $script ) {
			return array( 'fail', 'Elements are marked, but the style or the script that reveals them is missing from the page.', $proof );
		}
		return array( 'pass', $a['marked'] . ' element(s) load their background when scrolled near.', $proof );
	}

	private static function video_facades() {
		return self::facades( 'video_facade', 'video', 'YouTube / Vimeo', 'id="slc-facade-css"', 'closest(".slc-facade")' );
	}

	private static function map_facades() {
		return self::facades( 'map_facade', 'map', 'Google Map', 'id="slc-map-css"', 'closest(".slc-map-ov")' );
	}

	private static function facades( $setting, $kind, $label, $css_mark, $js_mark ) {
		if ( ! SLC_Settings::get( $setting ) ) {
			return array( 'skip', 'The ' . $label . ' facade is off.' );
		}
		$why = self::blocked();
		if ( $why ) {
			return array( 'warn', $why );
		}
		$home   = self::home();
		$a      = SLC_Optimizer::audit_facades( $home['body'], $kind );
		$style  = false !== strpos( $home['body'], $css_mark );
		$script = false !== strpos( $home['body'], $js_mark );
		$proof  = array( 'Address tested: ' . $home['url'], 'Facades in the HTML: ' . $a['made'], 'Iframes that should have one but still load: ' . count( $a['left'] ), 'Style in the page: ' . ( $style ? 'yes' : 'no' ) . ', script: ' . ( $script ? 'yes' : 'no' ) );
		foreach ( array_slice( $a['left'], 0, 5 ) as $u ) {
			$proof[] = 'Still loading: ' . wp_html_excerpt( $u, 110, '...' );
		}
		if ( $a['left'] ) {
			return array( 'fail', count( $a['left'] ) . ' ' . $label . ' iframe(s) still load straight away. Clear the cache and test again.', $proof );
		}
		if ( ! $a['made'] ) {
			$js_player = 'video' === $kind && preg_match( '#(?:youtube|vimeo)_url#i', $home['body'] );
			return array( 'skip', $js_player ? 'No video iframe in the HTML. The page has an Elementor video widget, which builds its player in the browser, so this test cannot see it.' : 'The home page has no ' . $label . ' iframe to replace.', $proof );
		}
		if ( ! $style || ! $script ) {
			return array( 'fail', 'The facade is in the page, but its style or click script is missing.', $proof );
		}
		return array( 'pass', $a['made'] . ' ' . $label . ' facade(s) in the page. Click one to check it loads.', $proof );
	}

	private static function lcp_image() {
		if ( ! SLC_Settings::get( 'lazy_images' ) && ! SLC_Settings::get( 'lcp_preload' ) ) {
			return array( 'skip', 'Lazy load and the LCP preload are both off.' );
		}
		$why = self::blocked();
		if ( $why ) {
			return array( 'warn', $why );
		}
		$home = self::home();
		$a    = SLC_Optimizer::audit_lcp( $home['body'] );
		if ( ! $a['images'] ) {
			return array( 'skip', 'The home page has no images.' );
		}
		$proof = array( 'Address tested: ' . $home['url'], 'Preloaded image: ' . ( '' !== $a['preload'] ? wp_html_excerpt( $a['preload'], 110, '...' ) : '(none)' ), 'Matching image tags: ' . count( $a['found'] ), 'Of those, lazy: ' . count( $a['lazy'] ), 'Lazy among the first skipped images: ' . count( $a['first_lazy'] ) );
		foreach ( array_slice( array_unique( array_merge( $a['lazy'], $a['first_lazy'] ) ), 0, 5 ) as $u ) {
			$proof[] = 'Lazy: ' . wp_html_excerpt( $u, 110, '...' );
		}
		if ( $a['lazy'] ) {
			return array( 'fail', 'The likely main image is lazy, which delays the largest thing on screen.', $proof );
		}
		if ( $a['first_lazy'] ) {
			return array( 'fail', count( $a['first_lazy'] ) . ' of the first images are lazy although they should load straight away.', $proof );
		}
		if ( ! $a['found'] ) {
			return array( 'warn', 'No main image could be identified (no matching preload or fetchpriority="high"). Check the real one in PageSpeed.', $proof );
		}
		return array( 'pass', 'The likely main image loads straight away.', $proof );
	}

	private static function images() {
		if ( ! SLC_Images::enabled_formats() ) {
			$why = SLC_Images::unavailable_text();
			return '' !== $why
				? array( 'warn', 'WebP/AVIF is switched on but this server cannot write it. ' . $why )
				: array( 'skip', 'WebP/AVIF is switched off.' );
		}
		$r = SLC_Images::run_serving_test();
		if ( isset( $r['error'] ) ) {
			return array( 'warn', $r['error'] );
		}
		$proof = array();
		if ( ! empty( $r['url'] ) ) {
			$proof = array(
				'Image asked for: ' . $r['url'],
				'Sent: Accept: image/avif,image/webp,image/*',
				'Answer: HTTP ' . (int) $r['code'] . ', Content-Type: ' . ( '' !== $r['type'] ? $r['type'] : '(none)' ),
				'Vary header: ' . ( '' !== $r['vary'] ? $r['vary'] : '(none)' ),
			);
		}
		return array( $r['ok'] ? 'pass' : 'fail', $r['message'], $proof );
	}

	private static function image_resize() {
		if ( ! SLC_Settings::get( 'img_resize' ) ) {
			return array( 'skip', 'Image resizing is off.' );
		}
		if ( ! function_exists( 'imagecreatetruecolor' ) || ! function_exists( 'imagejpeg' ) ) {
			return array( 'warn', 'PHP has no GD extension, so a sample image cannot be made.' );
		}
		if ( false === has_filter( 'wp_handle_upload', array( 'SLC_Images', 'on_upload' ) ) ) {
			return array( 'fail', 'Uploads are not connected to the resize step.' );
		}
		$max  = SLC_Images::max_dim();
		$file = SLC_CACHE_DIR . '/selftest-' . wp_generate_password( 8, false ) . '.jpg';
		$im   = imagecreatetruecolor( $max + 400, 300 );
		if ( ! $im ) {
			return array( 'warn', 'The sample image could not be created.' );
		}
		// A plain picture: fewer pixels then always means a smaller file (the resize keeps a result only when it is smaller).
		imagefilledrectangle( $im, 0, 0, $max + 399, 299, imagecolorallocate( $im, 40, 110, 200 ) );
		$made = imagejpeg( $im, $file, 100 );
		imagedestroy( $im );
		if ( ! $made ) {
			return array( 'fail', 'The sample image could not be written to the cache folder.' );
		}
		$stats = get_option( 'slc_img_resize_stats' ); // Put back afterwards: a test is not a real upload.
		$res   = SLC_Images::shrink_file( $file );
		clearstatcache( true, $file );
		$size  = getimagesize( $file );
		SLC_Cache::fs_unlink( $file );
		if ( false === $stats ) {
			delete_option( 'slc_img_resize_stats' );
		} else {
			update_option( 'slc_img_resize_stats', $stats, false );
		}
		$width = $size ? (int) $size[0] : 0;
		$proof = array( 'Sample width: ' . ( $max + 400 ) . ' px. Maximum: ' . $max . ' px.', 'Result: ' . $res . ', width now ' . $width . ' px.' );
		if ( 'resized' === $res && $width === $max ) {
			return array( 'pass', 'A sample image was scaled down to ' . $max . ' px.', $proof );
		}
		return array( 'fail', 'The sample image was not scaled down. An exclude rule, memory limit or image library problem can cause this.', $proof );
	}

	/** A plain test picture (gradient, a few shapes and some noise) written as a JPEG. False when GD cannot do it. */
	private static function sample_picture( $file, $w, $h, $quality ) {
		if ( ! function_exists( 'imagecreatetruecolor' ) || ! function_exists( 'imagejpeg' ) ) {
			return false;
		}
		$im = imagecreatetruecolor( $w, $h );
		if ( ! $im ) {
			return false;
		}
		for ( $y = 0; $y < $h; $y += 2 ) {
			imagefilledrectangle( $im, 0, $y, $w, $y + 1, imagecolorallocate( $im, (int) ( $y * 255 / $h ), 80 + ( $y % 90 ), 200 - (int) ( $y * 150 / $h ) ) );
		}
		mt_srand( 7 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_seeding_mt_srand -- the same picture every time.
		for ( $i = 0; $i < 300; $i++ ) {
			$x = mt_rand( 0, $w - 8 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_mt_rand
			$y = mt_rand( 0, $h - 8 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_mt_rand
			imagefilledrectangle( $im, $x, $y, $x + mt_rand( 2, 7 ), $y + mt_rand( 2, 7 ), imagecolorallocate( $im, mt_rand( 0, 255 ), mt_rand( 0, 255 ), mt_rand( 0, 255 ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_mt_rand
		}
		imageellipse( $im, (int) ( $w / 2 ), (int) ( $h / 2 ), (int) ( $w / 2 ), (int) ( $h / 2 ), imagecolorallocate( $im, 255, 255, 255 ) );
		$ok = imagejpeg( $im, $file, $quality );
		imagedestroy( $im );
		return (bool) $ok;
	}

	private static function avif_make() {
		if ( ! SLC_Settings::get( 'img_avif' ) ) {
			return array( 'skip', 'AVIF images are switched off.' );
		}
		$engines = SLC_Images::engines( 'avif' );
		if ( ! $engines ) {
			return array( 'warn', 'This server cannot write AVIF files. ' . SLC_Images::why_unavailable( 'avif' ) . ' Ask your host; WebP still works.' );
		}
		$src = SLC_CACHE_DIR . '/selftest-' . wp_generate_password( 8, false ) . '.jpg';
		if ( ! wp_mkdir_p( SLC_CACHE_DIR ) || ! self::sample_picture( $src, 640, 420, 95 ) ) {
			return array( 'warn', 'A sample picture could not be made (PHP GD is needed for the test picture).' );
		}
		$avif = $src . '.avif';
		try {
			$res   = SLC_Images::convert_file( $src, true );
			$state = isset( $res['avif'] ) ? $res['avif'] : 'none';
			clearstatcache();
			$made  = is_file( $avif ) ? (int) filesize( $avif ) : 0;
			$head  = $made ? (string) file_get_contents( $avif, false, null, 4, 8 ) : '';
			$proof = array(
				'Engine(s) that can write AVIF: ' . implode( ', ', $engines ),
				'Sample JPEG: ' . size_format( (int) filesize( $src ) ) . ', quality setting for AVIF: ' . (int) SLC_Settings::get( 'img_avif_quality' ),
				'Result of the conversion: ' . $state,
				'AVIF file: ' . ( $made ? size_format( $made ) . ', file type marker "' . $head . '"' : 'not created' ),
			);
			if ( 'ok' === $state && $made && 0 === strpos( $head, 'ftypavi' ) ) {
				return array( 'pass', 'A sample JPEG was converted to a real AVIF file (' . size_format( $made ) . ' instead of ' . size_format( (int) filesize( $src ) ) . ').', $proof );
			}
			if ( 'larger' === $state ) {
				return array( 'warn', 'The AVIF copy was not smaller than the JPEG, so it was not kept. Lower the AVIF quality number to test again.', $proof );
			}
			if ( 'none' === $state ) {
				return array( 'warn', 'Nothing was converted: the folder is on the "Do not convert" list, or the picture is not eligible.', $proof );
			}
			return array( 'fail', 'The AVIF conversion did not produce a valid AVIF file (' . $state . ').', $proof );
		} finally {
			foreach ( array( $src, $avif, $src . '.webp' ) as $f ) {
				if ( is_file( $f ) ) {
					SLC_Cache::fs_unlink( $f );
				}
			}
		}
	}

	/** Adds a small temporary picture to the Media Library (runs from its own button). */
	private static function avif_uploads() {
		if ( ! SLC_Settings::get( 'img_auto' ) ) {
			return array( 'skip', 'Converting new uploads automatically is switched off.' );
		}
		$formats = SLC_Images::enabled_formats();
		if ( ! $formats ) {
			return array( 'skip', 'No image format (WebP or AVIF) is switched on and supported, so there is nothing to convert to.' );
		}
		$proof = array( 'Formats switched on and supported: ' . implode( ', ', $formats ) );
		if ( false === has_filter( 'wp_generate_attachment_metadata', array( 'SLC_Images', 'on_metadata' ) ) || false === has_action( 'slc_img_convert', array( 'SLC_Images', 'cron_convert' ) ) ) {
			return array( 'fail', 'New uploads are not connected to the converter (the upload filter or the background job is missing).', $proof );
		}
		$tmp = SLC_CACHE_DIR . '/selftest-' . wp_generate_password( 8, false ) . '.jpg';
		if ( ! wp_mkdir_p( SLC_CACHE_DIR ) || ! self::sample_picture( $tmp, 800, 500, 95 ) ) {
			return array( 'warn', 'A sample picture could not be made (PHP GD is needed for the test picture).', $proof );
		}
		$bytes = (string) file_get_contents( $tmp );
		SLC_Cache::fs_unlink( $tmp );
		$up = wp_upload_bits( 'speedlane-test-' . wp_generate_password( 6, false ) . '.jpg', null, $bytes );
		if ( ! empty( $up['error'] ) ) {
			return array( 'warn', 'The sample picture could not be added to the uploads folder: ' . $up['error'], $proof );
		}
		$file = $up['file'];
		$id   = 0;
		try {
			require_once ABSPATH . 'wp-admin/includes/image.php';
			$id = wp_insert_attachment( array( 'post_mime_type' => 'image/jpeg', 'post_title' => 'Speedlane test picture', 'post_content' => '', 'post_status' => 'inherit' ), $file );
			if ( ! $id || is_wp_error( $id ) ) {
				return array( 'warn', 'The sample picture could not be added to the Media Library.', $proof );
			}
			wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $file ) );
			$job     = wp_next_scheduled( 'slc_img_convert', array( (int) $id ) );
			$proof[] = 'Picture added like an upload. Background conversion scheduled by Speedlane: ' . ( $job ? 'yes' : 'no' );
			if ( ! $job ) {
				return array( 'fail', 'A new upload was not scheduled for conversion.', $proof );
			}
			do_action( 'slc_img_convert', (int) $id ); // What WP-Cron runs a few seconds later.
			clearstatcache();
			$missing = array();
			foreach ( $formats as $fmt ) {
				$f       = $file . '.' . $fmt;
				$proof[] = strtoupper( $fmt ) . ' copy after the job: ' . ( is_file( $f ) ? size_format( (int) filesize( $f ) ) : 'not created' );
				if ( ! is_file( $f ) ) {
					$missing[] = strtoupper( $fmt );
				}
			}
			$meta    = get_post_meta( $id, SLC_Images::META, true );
			$proof[] = 'Marked as converted: ' . ( is_array( $meta ) && ! empty( $meta['done'] ) ? 'yes' : 'no' );
			if ( $missing ) {
				return array( 'fail', 'The new upload was scheduled, but the ' . implode( ' and ', $missing ) . ' copy was not created by the job.', $proof );
			}
			return array( 'pass', 'A new upload was scheduled for conversion and the job created its ' . implode( ' and ', $formats ) . ' copy.', $proof );
		} finally {
			if ( $id ) {
				wp_clear_scheduled_hook( 'slc_img_convert', array( (int) $id ) );
				wp_delete_attachment( $id, true );
			}
			foreach ( array( $file, $file . '.avif', $file . '.webp' ) as $f ) {
				if ( is_file( $f ) ) {
					@unlink( $f ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged
				}
			}
		}
	}

	private static function jpeg_recompress() {
		if ( ! SLC_Settings::get( 'img_jpeg_recompress' ) ) {
			return array( 'skip', 'Saving new JPEGs at a lower quality is switched off.' );
		}
		$file = SLC_CACHE_DIR . '/selftest-' . wp_generate_password( 8, false ) . '.jpg';
		if ( ! wp_mkdir_p( SLC_CACHE_DIR ) || ! self::sample_picture( $file, 600, 400, 100 ) ) {
			return array( 'warn', 'A sample picture could not be made (PHP GD is needed for the test picture).' );
		}
		$stats  = get_option( 'slc_img_resize_stats' ); // Put back afterwards: a test is not a real upload.
		$before = (int) filesize( $file );
		try {
			$res = SLC_Images::shrink_file( $file );
			clearstatcache( true, $file );
			$after = (int) filesize( $file );
			$info  = @getimagesize( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$ok    = $info && IMAGETYPE_JPEG === (int) $info[2] && 600 === (int) $info[0] && 400 === (int) $info[1];
			$proof = array(
				'Sample JPEG saved at quality 100: ' . size_format( $before ) . ', 600 x 400 px. Quality setting: ' . (int) SLC_Settings::get( 'img_jpeg_quality' ),
				'Result: ' . $res . '; size after: ' . size_format( $after ) . '; still a JPEG of the same size: ' . ( $ok ? 'yes' : 'no' ),
			);
			if ( 'recompressed' === $res && $after < $before && $ok ) {
				return array( 'pass', 'A JPEG saved at quality 100 was recompressed from ' . size_format( $before ) . ' to ' . size_format( $after ) . ' and is still a valid picture of the same size.', $proof );
			}
			if ( 'skip' === $res && $after === $before ) {
				return array( 'warn', 'The file was left as it was: either the quality number is so high that nothing got smaller, or the folder is on the "Do not convert" list.', $proof );
			}
			return array( 'fail', 'The recompression did not work (' . $res . ').', $proof );
		} finally {
			if ( is_file( $file ) ) {
				SLC_Cache::fs_unlink( $file );
			}
			if ( false === $stats ) {
				delete_option( 'slc_img_resize_stats' );
			} else {
				update_option( 'slc_img_resize_stats', $stats, false );
			}
		}
	}

	private static function hero_bg_test() {
		if ( ! SLC_Settings::get( 'lcp_bg' ) ) {
			return array( 'skip', 'The hero background preload is off.' );
		}
		$why = self::blocked();
		if ( $why ) {
			return array( 'warn', $why );
		}
		$home  = self::home();
		$re    = '#<link data-slc-hero [^>]*>#';
		$bare  = (string) preg_replace( $re, '', $home['body'] );
		preg_match_all( $re, $home['body'], $have );
		preg_match_all( $re, SLC_HeroBg::apply( $bare, array( 'SLC_Optimizer', 'read_css' ) ), $want );
		$proof = array_merge( array( 'Address tested: ' . $home['url'] ), $have[0] );
		if ( ! $want[0] && ! $have[0] ) {
			return array( 'skip', 'No background picture was found near the top of the home page.', $proof );
		}
		if ( $want[0] !== $have[0] ) {
			return array( 'fail', 'The preload links in the page differ from what the page needs now. Clear the cache and test again.', array_merge( $proof, array( 'Expected:' ), $want[0] ) );
		}
		foreach ( $have[0] as $tag ) {
			preg_match( '#href="([^"]+)"#', $tag, $m );
			$url = self::full_url( html_entity_decode( $m[1] ), $home['url'] );
			$res = self::fetch( $url );
			if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
				return array( 'fail', 'A preloaded picture does not load: ' . $url, $proof );
			}
		}
		return array( 'pass', count( $have[0] ) . ' background preload link(s) are in the home page and load.', $proof );
	}
}
