<?php
defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/tests/trait-slc-tests-definitions.php';
require_once __DIR__ . '/tests/trait-slc-tests-cache.php';
require_once __DIR__ . '/tests/trait-slc-tests-purge.php';
require_once __DIR__ . '/tests/trait-slc-tests-css-js.php';
require_once __DIR__ . '/tests/trait-slc-tests-fonts.php';
require_once __DIR__ . '/tests/trait-slc-tests-images.php';
require_once __DIR__ . '/tests/trait-slc-tests-network.php';
require_once __DIR__ . '/tests/trait-slc-tests-wordpress.php';
require_once __DIR__ . '/tests/trait-slc-tests-requests.php';
require_once __DIR__ . '/tests/trait-slc-tests-woo.php';

/**
 * Live tests of the features, run from the Test tab.
 *
 * A test never changes a setting and never clears the cache. (The image test may add the upload rules,
 * exactly as "Test serving" already does.) Each one answers array( state, message ):
 * pass, fail, warn (look at it) or skip (switched off or does not apply). A third item, a list of plain lines,
 * holds what the test saw (the evidence); the Test tab shows it next to the "how it is tested" text in all().
 */
class SLC_Tests {

	use SLC_Tests_Definitions;
	use SLC_Tests_Cache;
	use SLC_Tests_Purge;
	use SLC_Tests_CSS_JS;
	use SLC_Tests_Fonts;
	use SLC_Tests_Images;
	use SLC_Tests_Network;
	use SLC_Tests_WordPress;
	use SLC_Tests_Requests;
	use SLC_Tests_Woo;

	const OPTION = 'slc_feature_tests';

	/** The last few results of every test, kept so the Test tab can show whether a feature flips between runs. */
	const HISTORY = 'slc_feature_test_history';

	/** How many past results are kept per test. */
	const HISTORY_KEEP = 5;

	/** The last trial run of each feature that was tried while it was off (see SLC_Trial). */
	const TRIALS = 'slc_feature_trials';

	/** Tests that publish content: run only from their own button, never by "Run all tests". */
	const MANUAL = array( 'purge', 'purge_always', 'preloadpurge', 'avifauto', 'woopurge', 'objflush', 'dboptimize' );

	/** What the confirm box says before a manual test runs. Tests not listed use the temporary-post text. */
	const MANUAL_WHY = array(
		'avifauto'   => 'This adds a small temporary picture to the Media Library and deletes it again. Continue?',
		'woopurge'   => 'This creates a temporary hidden product, changes its price and stock, and deletes it again. Continue?',
		'objflush'   => 'If "Empty the object cache" is on, this empties the object cache once (on a shared Redis without a prefix that includes other sites). Continue?',
		'dboptimize' => 'This runs OPTIMIZE TABLE on six WordPress tables. Large tables are locked for a moment: best done when the site is quiet. Continue?',
	);

	/** Post meta that marks the temporary post of the purge test. */
	const TEMP_META = '_slc_purge_test';

	/** The home page as a visitor gets it: array( 'body', 'encoding' ) or array( 'error' ). Fetched once per run. */
	private static $home = null;

	/** The home page's stylesheets, read once per run for the font tests. */
	private static $sheets = null;

	public static function boot() {
		add_action( 'admin_post_slc_tests_run', array( __CLASS__, 'handle_run' ) );
		add_action( 'admin_post_slc_tests_fresh', array( __CLASS__, 'handle_fresh' ) );
		add_action( 'admin_post_slc_test_one', array( __CLASS__, 'handle_one' ) );
		add_action( 'admin_post_slc_tests_mail', array( __CLASS__, 'handle_mail' ) );
		add_action( 'admin_post_slc_test_trial', array( __CLASS__, 'handle_trial' ) );
	}

	private static function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You do not have permission to do this.', 403 );
		}
		check_admin_referer( $action );
	}

	/** Back to the Test tab. $row (a test key) scrolls the page to that test's row. */
	private static function back( $msg, $row = '' ) {
		wp_safe_redirect( SLC_Admin::page_url( 'test', array( 'slc_msg' => $msg ) ) . ( '' !== $row ? '#slc-test-' . $row : '' ) );
		exit;
	}

	public static function handle_run() {
		self::guard( 'slc_tests_run' );
		self::run();
		self::back( 'tests_done' );
	}

	/** "Clear, rebuild, then test": every test judges copies made a moment ago, never a stale one. */
	public static function handle_fresh() {
		self::guard( 'slc_tests_fresh' );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		$ok = self::clear_and_rebuild();
		self::run();
		// The rest of the site is prepared afterwards, so it does not slow down or disturb the tests.
		if ( SLC_Settings::get( 'cache_enabled' ) && SLC_Settings::get( 'cache_preload' ) ) {
			SLC_Preload::start();
		}
		self::back( $ok ? 'tests_fresh_done' : 'tests_fresh_part' );
	}

	/**
	 * Delete every saved page and minified file at once (also when gentle clearing is on), then build the home
	 * page and the "Pages to check" again. False when one of them could not be saved.
	 */
	private static function clear_and_rebuild() {
		// A gentle clearing still in progress has nothing left to do.
		update_option( SLC_Refresh::QUEUE, array(), false );
		SLC_Cache::clear_all();
		// Cloudflare is normally purged when the request ends, which would be after the tests.
		SLC_Cloudflare::flush( false );
		if ( ! SLC_Settings::get( 'cache_enabled' ) ) {
			return true; // Nothing is saved while the page cache is off.
		}
		$more = array_merge( SLC_Settings::lines( 'postcheck_urls' ), (array) apply_filters( 'slc_postcheck_urls', array() ) );
		$urls = array( home_url( '/' ) );
		foreach ( array_slice( $more, 0, 5 ) as $url ) {
			$url = SLC_Preload::warmable( 0 === strpos( $url, '/' ) ? home_url( $url ) : $url );
			if ( $url ) {
				$urls[] = $url;
			}
		}
		$ok = true;
		foreach ( array_unique( $urls ) as $url ) {
			$ok = SLC_Cache::rebuild_url( $url ) && $ok;
		}
		return $ok;
	}

	/** The "Run this test" button on one row: runs that test alone and keeps the other results as they are. */
	public static function handle_one() {
		self::guard( 'slc_test_one' );
		$key = isset( $_POST['test'] ) ? sanitize_key( wp_unslash( $_POST['test'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- checked in guard().
		if ( ! self::run_one( $key ) ) {
			self::back( 'test_one_bad' );
		}
		self::back( 'test_one_done', $key );
	}

	/** The "Try it anyway" buttons: one test (field "test"), or every offered one when no test is named. */
	public static function handle_trial() {
		self::guard( 'slc_test_trial' );
		$key = isset( $_POST['test'] ) ? sanitize_key( wp_unslash( $_POST['test'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- checked in guard().
		if ( '' === $key ) {
			self::run_trials();
			self::back( 'test_trial_done' );
		}
		if ( ! self::run_trial( $key ) ) {
			self::back( 'test_trial_bad' );
		}
		self::back( 'test_trial_done', $key );
	}

	/** Saved trial results: key => array( time, state, message, proof ). Only for features that are still off. */
	public static function trials() {
		$v = get_option( self::TRIALS );
		if ( ! is_array( $v ) ) {
			return array();
		}
		foreach ( array_keys( $v ) as $key ) {
			if ( ! SLC_Trial::offered( $key ) ) {
				unset( $v[ $key ] ); // Switched on for real since: the normal result takes over.
			}
		}
		return $v;
	}

	/** Try every test that is offered. Results are saved after each one. */
	public static function run_trials() {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 240 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		$n = 0;
		foreach ( array_keys( SLC_Trial::map() ) as $key ) {
			if ( SLC_Trial::offered( $key ) && isset( self::all()[ $key ] ) ) {
				self::run_trial( $key );
				++$n;
			}
		}
		return $n;
	}

	/**
	 * Try one feature that is off: the home page is requested once with the feature switched on for that request
	 * only (see SLC_Trial), and the test's own check reads that page. Nothing is saved except this result, and
	 * the saved result of the normal test is left as it is. False when the test cannot be tried.
	 */
	public static function run_trial( $key ) {
		$map = SLC_Trial::map();
		$all = self::all();
		if ( ! isset( $map[ $key ], $all[ $key ] ) || ! SLC_Trial::offered( $key ) ) {
			return false;
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 90 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		$set = $map[ $key ]['set'];
		if ( SLC_Settings::get( 'safe_mode' ) ) {
			$result = array( 'warn', 'Safe mode is on, so no optimisation can be tried. Switch Safe mode off first.' );
		} else {
			$page = SLC_Trial::fetch( $set );
			SLC_Settings::override( $set ); // For the test's own checks in this request; undone below.
			try {
				if ( isset( $page['error'] ) ) {
					$result = array( 'warn', $page['error'] );
				} else {
					self::$home = $page;
					$result     = call_user_func( array( __CLASS__, $all[ $key ][1] ) );
				}
			} catch ( \Throwable $e ) {
				$result = array( 'fail', 'The trial itself stopped: ' . $e->getMessage() );
			}
			SLC_Settings::override( array() );
			self::$home = null;
		}
		$proof = array( 'Trial run: switched on for one request only, nothing was saved and the cache was not touched.' );
		foreach ( $set as $setting => $value ) {
			$proof[] = 'Switched on for the request: ' . $setting . ( 1 === $value ? '' : ' = ' . $value );
		}
		$all_trials         = get_option( self::TRIALS );
		$all_trials         = is_array( $all_trials ) ? $all_trials : array();
		$all_trials[ $key ] = array(
			'time'    => time(),
			'state'   => (string) $result[0],
			'message' => (string) $result[1],
			'proof'   => array_merge( $proof, isset( $result[2] ) ? (array) $result[2] : array() ),
		);
		update_option( self::TRIALS, $all_trials, false );
		return true;
	}

	public static function handle_mail() {
		self::guard( 'slc_tests_mail' );
		$to   = SLC_Health::alert_address();
		$sent = $to && wp_mail( $to, 'Speedlane Cache test e-mail', "This is a test. Alerts from Speedlane Cache on " . home_url() . " are sent to this address." );
		update_option(
			'slc_mail_test_last',
			array(
				'time'    => time(),
				'ok'      => (bool) $sent,
				'message' => $sent ? 'WordPress accepted the e-mail for ' . $to . '. Check the inbox and spam folder to confirm it arrived.' : 'The e-mail could not be sent. Check the alert address and the site\'s SMTP setup.',
			),
			false
		);
		self::back( $sent ? 'tests_mail_ok' : 'tests_mail_bad' );
	}

	/** array( 'time', 'items' => key => array( state, message ) ). */
	public static function last() {
		$v = get_option( self::OPTION );
		return is_array( $v ) && isset( $v['time'], $v['items'] ) ? $v : array( 'time' => 0, 'items' => array() );
	}

	public static function run() {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 180 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		self::$home = null;
		self::$sheets = null;
		$suite      = array( 'time' => time(), 'items' => array(), 'times' => array() );
		$before = self::last();
		foreach ( self::all() as $key => $test ) {
			if ( in_array( $key, self::MANUAL, true ) ) {
				if ( isset( $before['items'][ $key ] ) ) { // Keeps its last result.
					$suite['items'][ $key ] = $before['items'][ $key ];
					$suite['times'][ $key ] = self::ran_at( $before, $key );
				}
				continue;
			}
			$suite['items'][ $key ] = self::execute( $key, $test );
			$suite['times'][ $key ] = time();
			$suite['time']          = time();
			// Saved after every test, so a timeout on a slow host keeps what has finished.
			update_option( self::OPTION, $suite, false );
		}
		return $suite['items'];
	}

	/** Run one test by its key and keep every other saved result. False when there is no such test. */
	public static function run_one( $key ) {
		$all = self::all();
		if ( ! isset( $all[ $key ] ) ) {
			return false;
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 90 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		self::$home = null;
		self::$sheets = null;
		$suite      = self::last();
		if ( empty( $suite['times'] ) || ! is_array( $suite['times'] ) ) {
			$suite['times'] = array();
		}
		$suite['items'][ $key ] = self::execute( $key, $all[ $key ] );
		$suite['times'][ $key ] = time();
		$suite['time']          = time();
		update_option( self::OPTION, $suite, false );
		return true;
	}

	/** Call one test method. A test that crashes shows as Failed with the reason instead of stopping the others. The result is added to its history. */
	private static function execute( $key, array $test ) {
		try {
			$result = call_user_func( array( __CLASS__, $test[1] ) );
		} catch ( \Throwable $e ) {
			$result = array( 'fail', 'The test itself stopped: ' . $e->getMessage() );
		}
		self::remember( $key, $result );
		return $result;
	}

	/* ------------------------------------------------------------------
	 * History, "Fix it" links and the text for support
	 * ------------------------------------------------------------------ */

	private static function remember( $key, array $result ) {
		$all = get_option( self::HISTORY );
		$all = is_array( $all ) ? $all : array();
		$old = isset( $all[ $key ] ) && is_array( $all[ $key ] ) ? $all[ $key ] : array();
		$old[] = array( time(), (string) $result[0], wp_html_excerpt( isset( $result[1] ) ? (string) $result[1] : '', 160, '...' ) );
		$all[ $key ] = array_slice( $old, -self::HISTORY_KEEP );
		update_option( self::HISTORY, $all, false );
	}

	/** The last few results of one test, oldest first: a list of array( time, state, short message ). */
	public static function history( $key ) {
		$all  = get_option( self::HISTORY );
		$list = is_array( $all ) && isset( $all[ $key ] ) && is_array( $all[ $key ] ) ? $all[ $key ] : array();
		$out  = array();
		foreach ( $list as $run ) {
			if ( is_array( $run ) && isset( $run[0], $run[1] ) ) {
				$out[] = array( (int) $run[0], (string) $run[1], isset( $run[2] ) ? (string) $run[2] : '' );
			}
		}
		return $out;
	}

	/**
	 * Where to go when a test fails: test key => array( 'key' => a setting to jump to, 'tab' => a tab to open when no
	 * single setting fits, 'hint' => one plain sentence ). A test without 'key' and 'tab' shows the hint only.
	 */
	public static function fixes() {
		return array(
			'folder'     => array( 'hint' => 'Make the folder wp-content/cache writable for the web server (folders 755), or ask your host.' ),
			'page'       => array( 'key' => 'cache_enabled', 'hint' => 'The result above gives the likely reason.' ),
			'stale'      => array( 'key' => 'cache_swr', 'hint' => 'The result above says which step failed. The refresh needs the site to request itself, so also run the Page cache test.' ),
			'gzip'       => array( 'key' => 'gzip', 'hint' => 'Check the site can request itself, then test again.' ),
			'browser'    => array( 'key' => 'browser_cache', 'hint' => 'Use "Rewrite .htaccess rules" on the Overview, or add the Nginx rules.' ),
			'minify'     => array( 'key' => 'minify_css', 'hint' => 'The result lists the files that do not load. Try turning Minify or Combine off for that type.' ),
			'delay'      => array( 'key' => 'delay_js' ),
			'defer'      => array( 'key' => 'defer_js', 'hint' => 'If every script is on the "Exclude from defer" list or marked async, there is nothing to defer. Clear the cache and test again after changing the list.' ),
			'lazy'       => array( 'key' => 'lazy_images' ),
			'minifyhtml' => array( 'key' => 'minify_html', 'hint' => 'Clear the cache and test again. Also check that "Turn off for this page" is not set on the home page, and that another plugin or a CDN is not adding comments after Speedlane.' ),
			'lazyiframes' => array( 'key' => 'lazy_iframes', 'hint' => 'Clear the cache and test again. An iframe whose tag contains one of the "Exclude from lazy load" words is left alone on purpose.' ),
			'lazyvideo'  => array( 'key' => 'lazy_video', 'hint' => 'Clear the cache and test again. Autoplay media and tags with a skip word are left alone on purpose.' ),
			'lazysections' => array( 'key' => 'lazy_render', 'hint' => 'Clear the cache and test again. If you changed the class names or the number of first sections, the saved copy is from before the change.' ),
			'linkprefetch' => array( 'key' => 'link_prefetch', 'hint' => 'Clear the cache and test again. A saved copy from before you changed "Never cache these URLs" or Speculation Rules keeps the old script.' ),
			'herobg'     => array( 'key' => 'lcp_bg', 'hint' => 'Clear the cache and test again.' ),
			'nonce'      => array( 'key' => 'nonce_refresh', 'hint' => 'Clear the cache and test again. Check that a security plugin does not block admin-ajax.php for visitors.' ),
			'assets'     => array( 'tab' => 'cache', 'hint' => 'Clear the cache and test again. Open the page and use Page assets in the admin bar to change the rules.' ),
			'dnsprefetch' => array( 'key' => 'dns_prefetch_hosts', 'hint' => 'Write one address per line, like //www.googletagmanager.com, then clear the cache and test again.' ),
			'dims'       => array( 'key' => 'img_dimensions', 'hint' => 'Clear the cache and test again. Also check that \"Turn off for this page\" is not set on the home page.' ),
			'lazybg'     => array( 'key' => 'lazy_bg', 'hint' => 'Clear the cache and test again.' ),
			'ytfacade'   => array( 'key' => 'video_facade', 'hint' => 'Clear the cache and test again.' ),
			'mapfacade'  => array( 'key' => 'map_facade', 'hint' => 'Clear the cache and test again.' ),
			'lcp'        => array( 'key' => 'lazy_images', 'hint' => 'Raise the number of first images to skip, or add the image to the lazy load exclude list.' ),
			'elassets'   => array( 'key' => 'el_assets', 'hint' => 'Clear the cache and test again. If an icon, slider or animation is missing on a page, add its kind (fontawesome, eicons, swiper or animations) to "Always keep these Elementor files", or turn the feature off for that page.' ),
			'critcss'    => array( 'key' => 'critical_css', 'hint' => 'Generate the page on the Critical CSS tab, clear the cache and test again. Pages are inlined only when a result or a fallback CSS exists.' ),
			'unusedcss'  => array( 'key' => 'unused_css', 'hint' => 'Generate the page again on the Critical CSS tab (a changed stylesheet version makes its part of the saved result unusable), then clear the cache and test again.' ),
			'fontswap'   => array( 'key' => 'font_display', 'hint' => 'Clear the cache and test again. The evidence names the stylesheet to look at.' ),
			'gfonts'     => array( 'key' => 'local_google_fonts', 'hint' => 'Clear the cache and test again. A failed download is retried after an hour.' ),
			'fontpreload' => array( 'key' => 'preload_fonts', 'hint' => 'Correct or remove the font address, then clear the cache.' ),
			'mixed'      => array( 'key' => 'fix_mixed_content', 'hint' => 'Clear the cache and run this test again: a copy saved before the option was switched on keeps its http:// addresses. A host that cannot do https goes on the skip list under it.' ),
			'images'     => array( 'key' => 'img_webp', 'hint' => 'Use "Rewrite .htaccess rules" on the Overview. A CDN or another plugin can also hide the rules.' ),
			'cdn'        => array( 'key' => 'cdn_url', 'hint' => 'Check the CDN address is filled in and is not this site.' ),
			'cloudflare' => array( 'tab' => 'cloudflare', 'hint' => 'Check the token, its permissions and the zone.' ),
			'woo'        => array( 'key' => 'cache_exclude_urls', 'hint' => 'Add the page to the never-cache list, and check no other cache or CDN is keeping it.' ),
			'login'      => array( 'key' => 'cache_exclude_cookies', 'hint' => 'A login cookie must never get a saved page. Check that no other cache or CDN answers first, and use "Rewrite .htaccess rules" on the Overview.' ),
			'variations' => array( 'tab' => 'cache', 'hint' => 'The result above says which part failed: the phone copy (Keep a separate saved copy for phones), member copies (Also save pages for logged-in members) or URL parameters (Ignore tracking codes in links / Keep a separate saved copy for these link options). Clear the cache and test again after changing one.' ),
			'safemode'   => array( 'key' => 'safe_mode', 'hint' => 'Clear the cache and test again. If a mark stays, another cache or CDN in front of the site may be keeping an old copy of the page.' ),
			'timing'     => array( 'key' => 'server_timing', 'hint' => 'A CDN, proxy or another plugin may change or remove the header. Run the Page cache test too.' ),
			'speculation' => array( 'key' => 'speculation_rules', 'hint' => 'Clear the cache and test again. If you use the slc_speculation_rules filter, check what it returns.' ),
			'purge'      => array( 'key' => 'cache_enabled', 'hint' => 'Turn on debug logging, run the test again and look at the lines marked purge.' ),
			'purge_always' => array( 'key' => 'purge_always_urls', 'hint' => 'Write one address per line, like /blog/, and use pages of this site only. A page on the never-cache list is never saved, so it cannot be cleared.' ),
			'purge_outside' => array( 'key' => 'purge_detect_outside', 'hint' => 'Turn on the option and open any admin page once, so the fingerprint is saved. The result above says which part failed.' ),
			'purge_stagger' => array( 'key' => 'purge_stagger', 'hint' => 'The result above says which step failed. The rebuild needs the site to request itself and WordPress to run its scheduled tasks, so also run the Page cache and Scheduled tasks tests.' ),
			'sitemap'    => array( 'key' => 'preload_sitemaps', 'hint' => 'Set the right sitemap address, or check that your SEO plugin sitemap is on.' ),
			'cron'       => array( 'hint' => 'Scheduled tasks are not running. If WP-Cron is disabled in wp-config.php, set up a server cron job.' ),
			'sizecap'    => array( 'key' => 'cache_max_mb', 'hint' => 'Check the cache folder is writable, then test again.' ),
			'resize'     => array( 'key' => 'img_resize', 'hint' => 'Check that PHP has the GD extension and enough memory, and that no other image plugin takes over uploads.' ),
			'heartbeat' => array( 'key' => 'heartbeat_dashboard', 'hint' => 'Clear the cache and test again. Another plugin or the theme may add it back.' ),
			'emojis' => array( 'key' => 'disable_emojis', 'hint' => 'Clear the cache and test again. Another plugin or the theme may add it back.' ),
			'embeds' => array( 'key' => 'disable_embeds', 'hint' => 'Clear the cache and test again. Another plugin or the theme may add it back.' ),
			'xmlrpc' => array( 'key' => 'disable_xmlrpc', 'hint' => 'Clear the cache and test again. Another plugin or the theme may add it back.' ),
			'blockcss' => array( 'key' => 'remove_block_css', 'hint' => 'Clear the cache and test again. Another plugin or the theme may add it back.' ),
			'revisions' => array( 'key' => 'revisions_limit', 'hint' => 'Another plugin or wp-config.php may be overriding the limit.' ),
			'dbclean' => array( 'tab' => 'database', 'hint' => 'Save the cleanup schedule again, and check the database error in the result.' ),
			'guard' => array( 'key' => 'guard_enabled', 'hint' => 'Clear the cache and test again. A security plugin may be blocking the REST API.' ),
			'postcheck' => array( 'key' => 'postcheck_enabled', 'hint' => 'The result above says which page or step failed.' ),
			'alerts' => array( 'key' => 'health_email_to', 'hint' => 'Check the address and the SMTP setup, then press Send test e-mail.' ),
			'object'     => array( 'hint' => 'The object-cache.php drop-in is not working. Ask your host, or check the Redis / Memcached plugin.' ),
			'agents'     => array( 'key' => 'cache_exclude_agents', 'hint' => 'Clear the cache and test again. A CDN or another cache in front of the site may serve its own copy.' ),
			'lifespan'   => array( 'key' => 'cache_lifespan', 'hint' => 'Expiry runs from WP-Cron once an hour, so also run the Scheduled tasks test. A rule that is listed after a broader one never applies.' ),
			'lock'       => array( 'key' => 'cache_lock', 'hint' => 'The result above says what happened. A server that handles one request at a time cannot show the lock at work.' ),
			'preloadpurge' => array( 'key' => 'cache_preload', 'hint' => 'Preload needs the site to request itself and WP-Cron to run: also run the Page cache and Scheduled tasks tests.' ),
			'proxy'      => array( 'key' => 'cache_trust_proto', 'hint' => 'Turn on the proxy header option only when a proxy or load balancer in front of the site sends X-Forwarded-Proto. Host names must be written like example.com, one per line.' ),
			'avif'       => array( 'key' => 'img_avif', 'hint' => 'Ask your host to enable AVIF in Imagick (ImageMagick 7 with libheif / libavif), or PHP 8.1+ GD built with AVIF.' ),
			'avifauto'   => array( 'key' => 'img_auto', 'hint' => 'The result above says which step failed. Another image plugin may take over uploads, and the job needs WP-Cron.' ),
			'jpeg'       => array( 'key' => 'img_jpeg_recompress', 'hint' => 'Lower the JPEG quality number, and check PHP has the GD extension.' ),
			'social'     => array( 'key' => 'delay_keywords', 'hint' => 'Press the Social widgets button under the delay list, save, and clear the cache.' ),
			'pingback'   => array( 'key' => 'disable_self_pingback', 'hint' => 'Another plugin may remove or replace the pingback filter.' ),
			'mixedskip'  => array( 'key' => 'fix_mixed_skip', 'hint' => 'Write one host per line, like cdn.example.com or *.example.com.' ),
			'woopurge'   => array( 'key' => 'woo_purge_update', 'hint' => 'The result above says which change did not clear the page: switch on the matching \"Refresh pages when ...\" option.' ),
			'wootrim'    => array( 'key' => 'woo_trim_blog', 'hint' => 'Clear the cache and test again. A page builder or theme may add the WooCommerce files itself.' ),
			'cfedge'     => array( 'tab' => 'cloudflare', 'hint' => 'Use \"Update rule\" on the Cloudflare tab if the rule differs. For tags, the .htaccess rules must hand Cloudflare requests to PHP.' ),
			'objflush'   => array( 'key' => 'objcache_flush', 'hint' => 'The object cache drop-in must accept wp_cache_flush(). Ask your host if Redis refuses it.' ),
			'guardauto'  => array( 'key' => 'guard_auto', 'hint' => 'The result above says which step failed. Try again later if the hourly limit is used up.' ),
			'revert'     => array( 'key' => 'postcheck_revert', 'hint' => 'The result above says which kind of answer was misjudged or what is not connected.' ),
			'health'     => array( 'key' => 'health_notice', 'hint' => 'A security or admin-cleanup plugin may remove notices.' ),
			'urlstats'   => array( 'key' => 'url_stats', 'hint' => 'Make the folder wp-content/cache writable for the web server.' ),
			'transfer'   => array( 'tab' => 'tools', 'hint' => 'The result above says which check failed.' ),
			'snapshots'  => array( 'tab' => 'tools', 'hint' => 'The result above says which check failed.' ),
			'presets'    => array( 'tab' => 'tools', 'hint' => 'The result above names the preset and setting.' ),
			'dboptimize' => array( 'tab' => 'database', 'hint' => 'The database user needs the right to optimize tables (ALTER and INSERT on them). Ask your host.' ),
		);
	}

	/** The admin address for a fix: the setting's own row (the Settings screen scrolls to it and opens any fold), or a tab. '' when there is none. */
	public static function fix_url( array $fix ) {
		if ( ! empty( $fix['key'] ) ) {
			$tab = self::tab_of( $fix['key'] );
			if ( '' !== $tab ) {
				return SLC_Admin::page_url( $tab ) . '#slc-row-' . $fix['key'];
			}
		}
		return ! empty( $fix['tab'] ) ? SLC_Admin::page_url( $fix['tab'] ) : '';
	}

	/** Which tab shows a setting: the screen layout is the authority, the settings list the fallback. */
	private static function tab_of( $key ) {
		static $map = null;
		if ( null === $map ) {
			$map  = array();
			$file = SLC_PATH . 'includes/data/layout.php';
			$lay  = is_readable( $file ) ? include $file : array();
			foreach ( (array) $lay as $tab => $def ) {
				$sections = isset( $def[2] ) && is_array( $def[2] ) ? $def[2] : array();
				foreach ( $sections as $section ) {
					$keys = isset( $section[2] ) && is_array( $section[2] ) ? $section[2] : array();
					foreach ( $keys as $k ) {
						if ( ! isset( $map[ $k ] ) ) {
							$map[ $k ] = $tab;
						}
					}
				}
			}
		}
		if ( isset( $map[ $key ] ) ) {
			return (string) $map[ $key ];
		}
		$schema = SLC_Settings::schema();
		return isset( $schema[ $key ][2] ) ? (string) $schema[ $key ][2] : '';
	}

	/** When a test last ran: its own time when known, else the time of the last run of the suite. */
	public static function ran_at( array $suite, $key ) {
		return isset( $suite['times'][ $key ] ) ? (int) $suite['times'][ $key ] : ( isset( $suite['time'] ) ? (int) $suite['time'] : 0 );
	}

	/** Every saved result as plain text, with the evidence and the last runs, to paste to support. */
	public static function report_text() {
		$suite = self::last();
		$words = array( 'pass' => 'PASS', 'fail' => 'FAIL', 'warn' => 'CHECK', 'skip' => 'SKIPPED' );
		$lines = array(
			'Speedlane Cache test results',
			'Site: ' . home_url( '/' ),
			'Speedlane Cache ' . SLC_VERSION . ' | WordPress ' . get_bloginfo( 'version' ) . ' | PHP ' . PHP_VERSION . ' | Server: ' . SLC_Server::label(),
			'Safe mode: ' . ( SLC_Settings::get( 'safe_mode' ) ? 'on' : 'off' ),
			'Copied: ' . gmdate( 'Y-m-d H:i' ) . ' UTC',
			'',
		);
		foreach ( self::all() as $key => $test ) {
			$item = isset( $suite['items'][ $key ] ) ? $suite['items'][ $key ] : null;
			$when = $item ? self::ran_at( $suite, $key ) : 0;
			$tag  = $item ? ( isset( $words[ $item[0] ] ) ? $words[ $item[0] ] : strtoupper( (string) $item[0] ) ) : 'NOT RUN';
			$lines[] = '[' . $tag . '] ' . $test[0] . ( $when ? ' (' . human_time_diff( $when ) . ' ago)' : '' );
			if ( $item ) {
				$lines[] = '    ' . $item[1];
				foreach ( (array) ( isset( $item[2] ) ? $item[2] : array() ) as $line ) {
					$lines[] = '      - ' . $line;
				}
			}
			$past = array();
			foreach ( self::history( $key ) as $run ) {
				$past[] = isset( $words[ $run[1] ] ) ? $words[ $run[1] ] : strtoupper( $run[1] );
			}
			if ( count( $past ) > 1 ) {
				$lines[] = '    Last runs, oldest first: ' . implode( ', ', $past );
			}
			$lines[] = '';
		}
		$trials = self::trials();
		if ( $trials ) {
			$lines[] = 'Trial runs (the feature is off; it was switched on for one request only)';
			$all     = self::all();
			foreach ( $trials as $key => $t ) {
				$lines[] = '[TRIAL ' . ( isset( $words[ $t['state'] ] ) ? $words[ $t['state'] ] : strtoupper( (string) $t['state'] ) ) . '] ' . ( isset( $all[ $key ] ) ? $all[ $key ][0] : $key ) . ' (' . human_time_diff( (int) $t['time'] ) . ' ago)';
				$lines[] = '    ' . $t['message'];
				foreach ( (array) $t['proof'] as $line ) {
					$lines[] = '      - ' . $line;
				}
				$lines[] = '';
			}
		}
		return rtrim( implode( "\n", $lines ) );
	}

	private static function fetch( $url, array $headers = array() ) {
		return SLC_Cache::http_get( $url, array( 'timeout' => 15, 'headers' => $headers ) );
	}

	private static function home() {
		if ( null === self::$home ) {
			$res = self::fetch( home_url( '/' ), array( 'Accept-Encoding' => 'gzip' ) );
			if ( is_wp_error( $res ) ) {
				self::$home = array( 'error' => 'The site could not request itself: ' . $res->get_error_message() );
			} elseif ( 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
				self::$home = array( 'error' => 'The home page answered HTTP ' . (int) wp_remote_retrieve_response_code( $res ) . '.' );
			} else {
				$body       = (string) wp_remote_retrieve_body( $res );
				self::$home = array(
					'body'     => $body,
					'encoding' => (string) wp_remote_retrieve_header( $res, 'content-encoding' ),
					'bytes'    => strlen( $body ),
					'url'      => home_url( '/' ),
				);
			}
		}
		return self::$home;
	}

	/** Why the optimisations cannot be judged right now, or ''. */
	private static function blocked() {
		if ( SLC_Settings::get( 'safe_mode' ) ) {
			return 'Safe mode is on, so optimisations are switched off.';
		}
		$home = self::home();
		return isset( $home['error'] ) ? $home['error'] : '';
	}

	/** Feature keys switched off for the home page (meta box, Elementor page settings, the safety net, the slc_page_skip filter). */
	private static function home_skips() {
		$front = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;
		$off   = $front ? SLC_Page_Exclude::skipped( $front ) : array();
		$path  = SLC_Cache::normalize_path( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
		if ( $path ) {
			$off = array_merge( $off, SLC_Guard::skips( $path ) );
		}
		$off = apply_filters( 'slc_page_skip', $off, $front );
		return is_array( $off ) ? $off : array();
	}

	/** The page's own markup: comments, scripts, noscript, templates and textareas removed, so text inside them is never taken for a tag. */
	private static function live_markup( $html ) {
		$out = preg_replace( '#<(script|noscript|template|textarea)\b.*?</\1>|<!--.*?-->#is', '', (string) $html );
		return null === $out ? (string) $html : $out;
	}

	private static function host_of( $url ) {
		return strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
	}

	/** The address as written in a page or stylesheet at $base, made complete. '' for data: addresses. */
	private static function full_url( $url, $base ) {
		$url = trim( html_entity_decode( (string) $url, ENT_QUOTES ), " \t\r\n\"'" );
		if ( '' === $url || 0 === stripos( $url, 'data:' ) ) {
			return '';
		}
		if ( preg_match( '#^https?://#i', $url ) ) {
			return $url;
		}
		$p      = wp_parse_url( $base );
		$origin = $p['scheme'] . '://' . $p['host'] . ( isset( $p['port'] ) ? ':' . $p['port'] : '' );
		if ( 0 === strpos( $url, '//' ) ) {
			return $p['scheme'] . ':' . $url;
		}
		if ( 0 === strpos( $url, '/' ) ) {
			return $origin . $url;
		}
		return $origin . preg_replace( '#[^/]*$#', '', isset( $p['path'] ) ? $p['path'] : '/' ) . $url;
	}

	/** A GET to this site, the CDN or elsewhere. Only this site's own requests use the site's SSL handling. */
	private static function get_file( $url ) {
		return self::host_of( $url ) === self::host_of( home_url() ) ? self::fetch( $url ) : wp_safe_remote_get( $url, array( 'timeout' => 15 ) );
	}

	/** The worst of several part results: skip < pass < warn < fail. */
	private static function worst_state( array $parts ) {
		$rank  = array( 'skip' => 0, 'pass' => 1, 'warn' => 2, 'fail' => 3 );
		$worst = 'skip';
		foreach ( $parts as $r ) {
			if ( isset( $rank[ $r[0] ] ) && $rank[ $r[0] ] > $rank[ $worst ] ) {
				$worst = $r[0];
			}
		}
		return $worst;
	}

	/** What happened to a saved copy since $since (a time): 'gone', 'rebuilt' (newer than $since) or 'old'. */
	private static function copy_state( $file, $since ) {
		clearstatcache( true, $file );
		if ( ! is_file( $file ) ) {
			return 'gone';
		}
		return (int) filemtime( $file ) >= (int) $since ? 'rebuilt' : 'old';
	}

	/** Remove a made-up saved page and any empty folders it leaves behind. */
	private static function drop_test_page( $file ) {
		if ( ! $file ) {
			return;
		}
		foreach ( array( '', '.gz', '.br' ) as $ext ) {
			if ( is_file( $file . $ext ) ) {
				SLC_Cache::fs_unlink( $file . $ext );
			}
		}
		$dir = dirname( $file );
		$min = strlen( wp_normalize_path( SLC_PAGES_DIR ) ) + 1;
		while ( strlen( wp_normalize_path( $dir ) ) > $min && @rmdir( $dir ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- only removes an empty folder.
			$dir = dirname( $dir );
		}
	}
}
