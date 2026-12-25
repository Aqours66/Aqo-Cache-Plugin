<?php
defined( 'ABSPATH' ) || exit;

class SLC_Plugin {

	public static function boot() {
		add_action( 'init', array( __CLASS__, 'load_textdomain' ), 0 );
		SLC_Trial::boot(); // First: a trial request switches its settings on before anything else reads them.
		SLC_Cache::boot();
		SLC_Purge::boot();
		SLC_Cloudflare::boot();
		SLC_Preload::boot();
		SLC_Refresh::boot();
		SLC_Critical::boot();
		SLC_Unused::boot();
		SLC_AutoCss::boot();
		SLC_Images::boot();
		SLC_Extras::boot();
		SLC_Page_Exclude::boot();
		SLC_Guard::boot();
		SLC_Health::boot();
		SLC_Postcheck::boot();
		SLC_DBClean::boot();
		SLC_Woo::boot();
		SLC_Nonce::boot();
		SLC_Assets::boot();
		SLC_Usage::boot();
		if ( is_admin() ) { // wp-admin, admin-ajax.php and admin-post.php.
			SLC_Admin::boot();
			SLC_Snapshots::boot();
			SLC_Transfer::boot();
		} else {
			self::front_admin_hooks();
		}
		SLC_Debug::boot();
		if ( is_admin() ) {
			SLC_Tests::boot();
		}
		add_action( 'admin_init', array( __CLASS__, 'maybe_upgrade' ) );
		add_filter( 'upgrader_pre_install', 'slc_load_all_classes' );

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WP_CLI::add_command( 'speedlane', 'SLC_CLI' );
		}
	}

	/**
	 * What SLC_Admin does on the front end, registered without reading its files (about 350 KB). The admin bar
	 * hook only runs when a bar is drawn; the two footer lines run for every visitor, so they ask first.
	 */
	private static function front_admin_hooks() {
		add_action( 'admin_bar_menu', array( 'SLC_Admin', 'admin_bar' ), 100 );
		add_action( 'wp_footer', array( __CLASS__, 'front_notice' ), 99 );
		add_action( 'wp_footer', array( __CLASS__, 'ttfb_script' ), 1001 );
	}

	public static function front_notice() {
		if ( is_admin_bar_showing() ) {
			SLC_Admin::front_notice();
		}
	}

	public static function ttfb_script() {
		if ( is_admin_bar_showing() ) {
			SLC_Admin::ttfb_script();
		}
	}

	public static function load_textdomain() {
		load_plugin_textdomain( 'speedlane-cache', false, dirname( plugin_basename( SLC_FILE ) ) . '/languages' );
	}

	/**
	 * Runs once after the plugin files are updated (activation does not run on update).
	 * 1.0.1: the separate mobile cache was removed, so drop its setting, rewrite the
	 * .htaccess block (old rules pointed at "-mobile" files) and clear stale pages.
	 */
	/**
	 * Remove what the features taken out in 1.46.1 and 1.47.0 left behind: PageSpeed Insights and its Overview card,
	 * the e-mail report, the deploy-hook API and token, the old copy shown on server errors (and its db-error.php
	 * drop-in), hosted analytics scripts, hosted profile pictures, the Varnish purge, and their settings.
	 * Runs once, on the first admin page load after an update. Pages are cleared right after, so none of them
	 * still points at a hosted script or picture.
	 */
	private static function drop_removed_features() {
		foreach ( array( 'slc_psi_start', 'slc_psi_cron', 'slc_3p_refresh' ) as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
		foreach ( array( 'slc_psi_runs', 'slc_psi_queue', 'slc_crux_history', 'slc_3p_index', 'slc_3p_last', 'slc_avatar_index', 'slc_proxy_last', 'slc_report', 'slc_api_token' ) as $option ) {
			delete_option( $option );
		}
		foreach ( array( 'slc_bfcache', 'slc_fonts_found', 'slc_av_cron', 'slc_report_lock', 'slc_report_admin', 'slc_stats', 'slc_usage' ) as $transient ) {
			delete_transient( $transient );
		}
		// The db-error.php drop-in, only when it is Speedlane's own.
		$dropin = WP_CONTENT_DIR . '/db-error.php';
		if ( is_file( $dropin ) ) {
			$head = @file_get_contents( $dropin, false, null, 0, 800 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( is_string( $head ) && false !== strpos( $head, 'Speedlane Cache db-error drop-in' ) ) {
				@unlink( $dropin ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			}
		}
		foreach ( array( 'stale', '3p', 'avatars' ) as $dir ) {
			if ( is_dir( SLC_CACHE_DIR . '/' . $dir ) ) {
				SLC_Cache::rrmdir( SLC_CACHE_DIR . '/' . $dir );
			}
		}
		$gone  = array( 'psi_key', 'psi_urls', 'psi_schedule', 'stale_on_error', 'stale_max_days', 'stale_db_dropin', 'local_ga', 'local_meta_pixel', 'local_scripts_refresh', 'local_avatars', 'local_avatars_hosts', 'proxy_purge', 'proxy_purge_url', 'report_schedule', 'report_email_to', 'api_enabled', 'api_url_token', 'strip_ver', 'strip_ver_exclude', 'disable_dashicons', 'remove_jquery_migrate', 'clean_head', 'clean_rest_links', 'remove_comment_reply', 'remove_global_styles', 'heartbeat_editor' );
		$saved = get_option( SLC_Settings::OPTION );
		if ( is_array( $saved ) && array_intersect( $gone, array_keys( $saved ) ) ) {
			update_option( SLC_Settings::OPTION, array_diff_key( $saved, array_flip( $gone ) ) );
			SLC_Settings::reset_cache();
		}
	}

	/**
	 * 1.48.0: the two alert e-mail switches ("E-mail me when a new problem appears", off by default, and "E-mail me at once
	 * when a page is broken after an update", on by default) became one: health_email. Anyone who had either one on keeps
	 * getting e-mail; someone who had both off still gets none.
	 */
	private static function merge_alert_switches( $previous ) {
		if ( ! is_string( $previous ) || '' === $previous || version_compare( $previous, '1.48.0', '>=' ) ) {
			return; // A new install uses the defaults; a site already on 1.48.0 was merged before.
		}
		$saved = get_option( SLC_Settings::OPTION );
		if ( ! is_array( $saved ) ) {
			return;
		}
		$problems = ! empty( $saved['health_email'] );
		$broken   = array_key_exists( 'postcheck_email', $saved ) ? ! empty( $saved['postcheck_email'] ) : true;
		$saved['health_email'] = ( $problems || $broken ) ? 1 : 0;
		unset( $saved['postcheck_email'] );
		update_option( SLC_Settings::OPTION, $saved );
		SLC_Settings::reset_cache();
	}

	public static function maybe_upgrade() {
		if ( get_option( 'slc_version' ) === SLC_VERSION ) {
			return;
		}
		SLC_Snapshots::before_update( get_option( 'slc_version' ) ); // First: keep the settings of the version that is being replaced.
		$saved = get_option( SLC_Settings::OPTION );
		self::keep_proxy_header_trust( get_option( 'slc_version' ), $saved );
		self::merge_alert_switches( get_option( 'slc_version' ) );
		$saved = get_option( SLC_Settings::OPTION );
		if ( is_array( $saved ) && array_key_exists( 'cache_mobile_separate', $saved ) ) {
			unset( $saved['cache_mobile_separate'] );
			update_option( SLC_Settings::OPTION, $saved );
			SLC_Settings::reset_cache();
		}
		add_option( SLC_Debug::UNTIL, 0, '', 'yes' );
		SLC_Cache::ensure_dirs(); // Upgrades the cache folder's .htaccess, also while the page cache is off.
		SLC_Htaccess::write();
		self::drop_removed_features(); // 1.46.1 and 1.47.0 took features out.
		SLC_Cache::clear_all();
		SLC_DBClean::reschedule();
		// 1.29.0 added the Simple view. Sites that already used the plugin keep seeing every section until someone picks Simple.
		$previous = get_option( 'slc_version' );
		if ( is_string( $previous ) && '' !== $previous && false === get_option( 'slc_ui_default' ) ) {
			add_option( 'slc_ui_default', 'advanced', '', 'no' );
		}
		update_option( 'slc_version', SLC_VERSION, false );
		if ( SLC_Settings::get( 'cache_preload' ) ) {
			SLC_Preload::start();
		}
	}

	/**
	 * 1.10.1 stopped believing X-Forwarded-Proto from any address. A site that was behind a proxy on a
	 * public address would silently lose its https copies, so when an administrator updates it from such
	 * a request the new "Trust the proxy HTTPS header" setting is turned on for them.
	 * Only done for a logged-in administrator: any visitor can send the header.
	 */
	private static function keep_proxy_header_trust( $previous, $saved ) {
		if ( ! is_string( $previous ) || version_compare( $previous, '1.10.1', '>=' ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( is_array( $saved ) && ! empty( $saved['cache_trust_proto'] ) ) {
			return;
		}
		$proto = isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) && is_string( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) ? $_SERVER['HTTP_X_FORWARDED_PROTO'] : '';
		if ( ! is_ssl() && false !== stripos( $proto, 'https' ) && ! SLC_Cache::remote_is_private() ) {
			$saved                      = is_array( $saved ) ? $saved : array();
			$saved['cache_trust_proto'] = 1;
			update_option( SLC_Settings::OPTION, $saved );
			SLC_Settings::reset_cache();
		}
	}

	public static function activate() {
		SLC_Cache::ensure_dirs();
		if ( false === get_option( SLC_Settings::OPTION ) ) {
			add_option( SLC_Settings::OPTION, SLC_Settings::defaults() );
		}
		SLC_Settings::reset_cache();
		update_option( 'slc_version', SLC_VERSION, false );
		add_option( SLC_Debug::UNTIL, 0, '', 'yes' );
		SLC_Htaccess::write();
		if ( ! wp_next_scheduled( 'slc_expire' ) ) {
			wp_schedule_event( time() + 600, 'hourly', 'slc_expire' );
		}
		SLC_DBClean::reschedule();
		if ( SLC_Settings::get( 'cache_preload' ) ) {
			SLC_Preload::start();
		}
	}

	public static function deactivate() {
		update_option( SLC_Debug::UNTIL, 0, true );
		SLC_Htaccess::remove();
		wp_clear_scheduled_hook( 'slc_expire' );
		wp_clear_scheduled_hook( 'slc_enforce_cap' );
		wp_clear_scheduled_hook( SLC_DBClean::HOOK );
		wp_unschedule_hook( SLC_DBClean::HOOK_MORE );
		wp_clear_scheduled_hook( SLC_Preload::HOOK );
		wp_clear_scheduled_hook( SLC_Preload::HOOK_SITEMAP );
		wp_clear_scheduled_hook( SLC_Refresh::HOOK );
		wp_unschedule_hook( SLC_Postcheck::HOOK ); // Open checks after an update or a settings change (1.46.0: also the settings one).
		wp_unschedule_hook( SLC_Postcheck::CHANGE_HOOK );
		wp_unschedule_hook( 'slc_img_convert' ); // One job per uploaded picture, each with its own ID.
		SLC_Cache::clear_all();
		// WordPress fires "deactivated_plugin" after this, which would queue a purge that starts the preload again.
		remove_action( 'deactivated_plugin', array( 'SLC_Purge', 'queue_purge_all' ) );
		remove_action( 'shutdown', array( 'SLC_Purge', 'run_purge_all' ) );
		remove_action( 'shutdown', array( 'SLC_Cache', 'maybe_expire_inline' ), 50 );
	}
}

/**
 * Manage Speedlane Cache from the command line.
 */
class SLC_CLI {

	/**
	 * The page(s) named on the command line. WP-CLI reserves --url for choosing the site and never passes it on,
	 * so the option is --page. --url is still read in case another caller passes it in directly.
	 */
	private static function page_arg( $assoc_args ) {
		foreach ( array( 'page', 'url' ) as $key ) {
			if ( ! empty( $assoc_args[ $key ] ) && is_string( $assoc_args[ $key ] ) ) {
				return $assoc_args[ $key ];
			}
		}
		return '';
	}

	/**
	 * Clear cached pages: all of them, some URLs, a path prefix or tags. Cloudflare follows, as always.
	 *
	 * ## OPTIONS
	 *
	 * [--page=<url>]
	 * : Clear only this URL (several: separate them with commas).
	 *
	 * [--prefix=<path>]
	 * : Clear everything below a path, e.g. /blog/ (clears /blog/, /blog/post/, /blog/page/2/ ...). Cloudflare is purged by prefix.
	 *
	 * [--tag=<tags>]
	 * : Clear the pages of tags, comma separated: post:ID, term:ID, type:post_type, author:ID, home.
	 *
	 * [--cf-tag=<tags>]
	 * : Also purge these Cache-Tag values at Cloudflare (for headers your own setup sends).
	 *
	 * [--minified]
	 * : Also delete the minified CSS/JS files.
	 *
	 * [--no-cloudflare]
	 * : Do not purge Cloudflare this time.
	 *
	 * [--preload]
	 * : Warm the cleared pages again, even if automatic preload is off.
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative args.
	 */
	public function clear( $args, $assoc_args ) {
		$page  = self::page_arg( $assoc_args );
		$no_cf = isset( $assoc_args['cloudflare'] ) && false === $assoc_args['cloudflare'];
		if ( ! empty( $assoc_args['prefix'] ) || ! empty( $assoc_args['tag'] ) || ! empty( $assoc_args['cf-tag'] ) || $no_cf || ( '' !== $page && false !== strpos( $page, ',' ) ) ) {
			$result = SLC_API::run_purge(
				array(
					'scope'           => ! empty( $assoc_args['minified'] ) ? 'all' : '',
					'urls'            => SLC_API::list_param( $page ),
					'prefix'          => SLC_API::list_param( isset( $assoc_args['prefix'] ) ? $assoc_args['prefix'] : '' ),
					'tags'            => SLC_API::list_param( isset( $assoc_args['tag'] ) ? $assoc_args['tag'] : '' ),
					'cloudflare_tags' => SLC_API::list_param( isset( $assoc_args['cf-tag'] ) ? $assoc_args['cf-tag'] : '' ),
					'cloudflare'      => ! $no_cf,
					'preload'         => ! empty( $assoc_args['preload'] ) ? true : null,
				)
			);
			foreach ( $result['actions'] as $line ) {
				WP_CLI::log( ucfirst( $line ) );
			}
			foreach ( $result['ignored'] as $line ) {
				WP_CLI::warning( 'Ignored: ' . $line );
			}
			if ( $result['cloudflare'] ) {
				WP_CLI::log( 'Cloudflare (' . $result['cloudflare']['what'] . '): ' . ( $result['cloudflare']['ok'] ? 'ok' : 'FAILED' ) . ' - ' . $result['cloudflare']['message'] );
			}
			if ( ! $result['ok'] ) {
				WP_CLI::error( 'Nothing was cleared.' );
			}
			WP_CLI::success( 'Done.' );
			return;
		}
		if ( '' !== $page ) {
			SLC_Cache::delete_url( $page );
			WP_CLI::success( 'Cleared ' . $page );
			return;
		}
		if ( ! empty( $assoc_args['minified'] ) ) {
			SLC_Cache::clear_min();
			WP_CLI::success( 'Cached pages and minified files cleared.' );
			return;
		}
		SLC_Cache::clear_pages();
		WP_CLI::success( 'Cached pages cleared (minified files kept).' );
	}

	/**
	 * Warm the cache now (runs in the foreground). Follows the preload settings (order, pages per batch,
	 * pause between pages) and waits while the server load is above the limit.
	 *
	 * ## OPTIONS
	 *
	 * [--ignore-load]
	 * : Do not wait for a quiet server.
	 *
	 * [--status]
	 * : Do not start anything: show where preload (and refresh) stand: queue, next run, waiting, server load.
	 *
	 * [--format=<format>]
	 * : With --status: text (default) or json.
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative args.
	 */
	public function preload( $args, $assoc_args ) {
		if ( ! empty( $assoc_args['status'] ) ) {
			$this->print_status( $assoc_args );
			return;
		}
		update_option( SLC_Preload::QUEUE, SLC_Preload::build_urls(), false );
		if ( SLC_Settings::get( 'preload_sitemap' ) ) {
			WP_CLI::log( 'Added ' . SLC_Preload::append_sitemap_urls() . ' URLs from the sitemap.' );
		}
		$total = SLC_Preload::remaining();
		WP_CLI::log( "Preloading up to {$total} URLs..." );
		$warmed = 0;
		$ignore = ! empty( $assoc_args['ignore-load'] );
		while ( SLC_Preload::remaining() > 0 ) {
			$warmed += SLC_Preload::run_batch( null, ! $ignore );
			if ( SLC_Preload::deferred() ) {
				WP_CLI::log( 'Server is busy or another batch is running, waiting 15 seconds.' );
				sleep( 15 );
			}
			WP_CLI::log( SLC_Preload::remaining() . ' left' );
		}
		wp_clear_scheduled_hook( SLC_Preload::HOOK );
		update_option( 'slc_last_preload', time(), false );
		WP_CLI::success( "Warmed {$warmed} pages." );
	}

	private function print_status( $assoc_args ) {
		$s       = SLC_Preload::status();
		$refresh = array( 'queued' => SLC_Refresh::remaining(), 'last' => SLC_Refresh::last() );
		if ( isset( $assoc_args['format'] ) && 'json' === $assoc_args['format'] ) {
			WP_CLI::line( wp_json_encode( array( 'preload' => $s, 'refresh' => $refresh ), JSON_PRETTY_PRINT ) );
			return;
		}
		$when = static function ( $ts ) {
			return $ts ? gmdate( 'Y-m-d H:i:s', (int) $ts ) . ' UTC' : 'never';
		};
		WP_CLI::log( 'Preload queue: ' . $s['queued'] . ' URLs' . ( $s['next_run'] ? ', next run ' . $when( $s['next_run'] ) : ( $s['queued'] ? ', nothing scheduled (WP-Cron has not picked it up yet)' : '' ) ) );
		WP_CLI::log( 'Last started: ' . $when( $s['last_started'] ) );
		WP_CLI::log( 'Order: ' . ( 'traffic' === $s['order'] ? 'most visited first' : 'recently modified first' ) . ', ' . $s['pages_per_batch'] . ' pages per batch, ' . $s['pause_ms'] . ' ms pause' );
		if ( $s['max_load_percent'] > 0 ) {
			WP_CLI::log( 'Server load: ' . ( null === $s['load'] ? 'unknown' : number_format( $s['load'], 2 ) ) . ' (waits above ' . $s['max_load_percent'] . '% of ' . $s['cpu_cores'] . ' cores)' . ( $s['server_busy'] ? ' - BUSY now' : '' ) . ( $s['postponed_batches'] ? ', ' . $s['postponed_batches'] . ' batch(es) postponed in a row' : '' ) );
		} else {
			WP_CLI::log( 'Server load check: off' );
		}
		$last = $refresh['last'];
		WP_CLI::log( 'Refresh queue: ' . $refresh['queued'] . ' URLs' . ( $last ? ', last run ' . $last['done'] . ' done, ' . $last['failed'] . ' failed of ' . $last['total'] . ' (' . $when( $last['updated'] ) . ')' : '' ) );
	}

	/**
	 * Rebuild cached pages in place, without clearing them first: visitors keep getting the old copy until the
	 * new one is ready. Use it after a deploy. Follows the preload settings (pages per batch, pause between
	 * pages) and waits while the server is busy.
	 *
	 * ## OPTIONS
	 *
	 * [--page=<urls>]
	 * : Only these pages (comma separated). A page that is not cached yet is built.
	 *
	 * [--limit=<n>]
	 * : At most this many pages, oldest copies first.
	 *
	 * [--ignore-load]
	 * : Do not wait for a quiet server.
	 *
	 * [--cloudflare]
	 * : Purge the refreshed pages at Cloudflare afterwards (everything when no --page is given).
	 *
	 * ## EXAMPLES
	 *
	 *     wp speedlane refresh
	 *     wp speedlane refresh --page=https://example.com/,https://example.com/shop/ --cloudflare
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative args.
	 */
	public function refresh( $args, $assoc_args ) {
		$page  = self::page_arg( $assoc_args );
		$urls  = '' !== $page ? SLC_API::list_param( $page ) : null;
		$limit = isset( $assoc_args['limit'] ) ? max( 0, (int) $assoc_args['limit'] ) : 0;
		$total = SLC_Refresh::start( $urls, $limit );
		if ( ! $total ) {
			wp_clear_scheduled_hook( SLC_Refresh::HOOK );
			WP_CLI::warning( null === $urls ? 'There are no cached pages to refresh. Run "wp speedlane preload" first.' : 'None of these URLs can be cached (other site, query string or excluded).' );
			return;
		}
		$list = get_option( SLC_Refresh::QUEUE, array() );
		WP_CLI::log( "Refreshing {$total} pages..." );
		$ignore = ! empty( $assoc_args['ignore-load'] );
		while ( SLC_Refresh::remaining() > 0 ) {
			SLC_Refresh::run_batch( null, ! $ignore );
			if ( SLC_Refresh::deferred() ) {
				WP_CLI::log( 'Server is busy or another batch is running, waiting 15 seconds.' );
				sleep( 15 );
			}
			WP_CLI::log( SLC_Refresh::remaining() . ' left' );
		}
		wp_clear_scheduled_hook( SLC_Refresh::HOOK );
		$last = SLC_Refresh::last();
		if ( ! empty( $assoc_args['cloudflare'] ) ) {
			if ( ! SLC_Cloudflare::ready() ) {
				WP_CLI::warning( 'Cloudflare is not switched on and set up: nothing purged there.' );
			} else {
				list( $ok, $msg ) = null === $urls && ! $limit ? SLC_Cloudflare::purge_everything() : SLC_Cloudflare::purge_urls( (array) $list );
				$ok ? WP_CLI::log( 'Cloudflare: ' . $msg ) : WP_CLI::warning( 'Cloudflare: ' . $msg );
			}
		}
		if ( ! empty( $last['failed'] ) ) {
			WP_CLI::warning( $last['failed'] . ' pages could not be refreshed (see the Debug log).' );
		}
		WP_CLI::success( 'Refreshed ' . ( isset( $last['done'] ) ? (int) $last['done'] : 0 ) . ' pages.' );
	}

	/**
	 * Manage the Cloudflare cache rule that lets Cloudflare keep HTML pages at its edge ("Cache Everything").
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : apply (create or update), remove, check or show (print the rule, change nothing).
	 *
	 * @subcommand cloudflare-rule
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative args.
	 */
	public function cloudflare_rule( $args, $assoc_args ) {
		$action = isset( $args[0] ) ? (string) $args[0] : '';
		if ( 'show' === $action ) {
			WP_CLI::line( wp_json_encode( SLC_Cloudflare::cache_rule(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}
		$map = array(
			'apply'  => array( 'SLC_Cloudflare', 'apply_cache_rule' ),
			'remove' => array( 'SLC_Cloudflare', 'remove_cache_rule' ),
			'check'  => array( 'SLC_Cloudflare', 'check_cache_rule' ),
		);
		if ( ! isset( $map[ $action ] ) ) {
			WP_CLI::error( 'Use: apply, remove, check or show.' );
		}
		list( $ok, $msg ) = call_user_func( $map[ $action ] );
		if ( $ok ) {
			WP_CLI::success( $msg );
		}
		WP_CLI::error( $msg );
	}

	/**
	 * Print the settings as JSON, to move a setup to another site. Credentials are never included. Settings that
	 * only fit this site (CDN address, Cloudflare zone, sitemap addresses ...) are left out unless --with-site is given.
	 *
	 * Example: wp speedlane settings-export > client-setup.json
	 *
	 * ## OPTIONS
	 *
	 * [--with-site]
	 * : Also include the settings that belong to this one site.
	 *
	 * @subcommand settings-export
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative args.
	 */
	public function settings_export( $args, $assoc_args ) {
		WP_CLI::line( SLC_Transfer::to_json( SLC_Transfer::build( ! empty( $assoc_args['with-site'] ) ) ) );
	}

	/**
	 * Import settings from a file made by settings-export. The settings as they are now are saved as a snapshot first
	 * (Tools screen > Settings snapshots), and the cache is cleared afterwards. Credentials are never imported.
	 *
	 * Example: wp speedlane settings-import client-setup.json --dry-run
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Path of the JSON file, or - to read it from standard input.
	 *
	 * [--dry-run]
	 * : Only list what would change.
	 *
	 * [--with-site]
	 * : Also apply the settings that belong to one site (CDN address, Cloudflare zone, sitemap addresses ...). They are skipped by default.
	 *
	 * @subcommand settings-import
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative args.
	 */
	public function settings_import( $args, $assoc_args ) {
		$file = isset( $args[0] ) ? (string) $args[0] : '';
		if ( '-' === $file ) {
			$json = (string) file_get_contents( 'php://stdin' );
		} elseif ( '' !== $file && is_readable( $file ) ) {
			$json = (string) file_get_contents( $file );
		} else {
			WP_CLI::error( 'Cannot read the file: ' . $file );
		}
		$parsed = SLC_Transfer::parse( $json );
		if ( false === $parsed ) {
			WP_CLI::error( 'That is not a Speedlane settings file (or it is larger than 256 KB).' );
		}
		$plan = SLC_Transfer::plan( $parsed );
		$keys = SLC_Transfer::default_keys( $plan, ! empty( $assoc_args['with-site'] ) );
		$skip = 0;
		foreach ( $plan['rows'] as $list ) {
			foreach ( $list as $key => $row ) {
				$take = in_array( $key, $keys, true );
				$skip += $take ? 0 : 1;
				WP_CLI::log( ( $take ? '  ' : '- ' ) . $key . ': ' . SLC_Transfer::short( $key, $row['now'] ) . ' -> ' . SLC_Transfer::short( $key, $row['then'] ) . ( $take ? '' : '  (this site\'s own, skipped; use --with-site)' ) );
			}
		}
		if ( $parsed['ignored'] > 0 ) {
			WP_CLI::warning( $parsed['ignored'] . ' setting(s) in the file are not known to this version, or have a value that does not fit, and were skipped.' );
		}
		if ( ! $keys ) {
			WP_CLI::success( 'Nothing to import: everything is already the same here' . ( $skip ? ' (apart from ' . $skip . ' of this site\'s own settings, skipped).' : '.' ) );
			return;
		}
		if ( ! empty( $assoc_args['dry-run'] ) ) {
			WP_CLI::success( 'Dry run: ' . count( $keys ) . ' setting(s) would change. Nothing was saved.' );
			return;
		}
		$n = SLC_Transfer::apply( $parsed['settings'], $keys );
		WP_CLI::success( 'Imported ' . $n . ' setting(s). The cache was cleared; the earlier settings are saved as a snapshot.' );
	}

	/**
	 * Convert media library images to WebP / AVIF (turn the formats on in Settings -> Speedlane Cache -> Images first).
	 *
	 * ## OPTIONS
	 *
	 * [--force]
	 * : Convert every image again, even the ones done before.
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative args.
	 */
	public function images( $args, $assoc_args ) {
		if ( ! SLC_Images::enabled_formats() ) {
			WP_CLI::error( 'Turn on WebP and/or AVIF first (and check this server supports it).' );
		}
		$force = ! empty( $assoc_args['force'] );
		if ( $force ) {
			SLC_Images::reset();
		}
		$done = 0;
		while ( $ids = SLC_Images::next_ids( 10 ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition
			foreach ( $ids as $id ) {
				SLC_Images::process_attachment( $id, $force );
				$done++;
			}
			WP_CLI::log( $done . ' images processed' );
		}
		WP_CLI::success( "Processed {$done} images." );
	}

	/**
	 * Purge the Cloudflare cache (needs Cloudflare set up in Speedlane Cache -> Cloudflare).
	 *
	 * ## OPTIONS
	 *
	 * [--page=<url>]
	 * : Purge only this URL. Without it, everything is purged.
	 *
	 * [--prefix=<prefixes>]
	 * : Purge everything below these prefixes, comma separated, without the scheme: example.com/blog/
	 *
	 * [--tag=<tags>]
	 * : Purge the files that carry these Cache-Tag header values, comma separated.
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative args.
	 */
	public function cloudflare( $args, $assoc_args ) {
		if ( ! SLC_Cloudflare::has_credentials() || '' === SLC_Cloudflare::zone() ) {
			WP_CLI::error( 'Cloudflare is not set up. Add the API token and zone in Speedlane Cache -> Cloudflare.' );
		}
		if ( ! empty( $assoc_args['prefix'] ) ) {
			list( $ok, $msg ) = SLC_Cloudflare::purge_prefixes( SLC_API::list_param( $assoc_args['prefix'] ) );
		} elseif ( ! empty( $assoc_args['tag'] ) ) {
			list( $ok, $msg ) = SLC_Cloudflare::purge_tags( SLC_API::list_param( $assoc_args['tag'] ) );
		} else {
			list( $ok, $msg ) = '' !== self::page_arg( $assoc_args ) ? SLC_Cloudflare::purge_urls( array( self::page_arg( $assoc_args ) ) ) : SLC_Cloudflare::purge_everything();
		}
		if ( $ok ) {
			WP_CLI::success( $msg );
		}
		WP_CLI::error( $msg );
	}

	/**
	 * Show cache statistics.
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative args.
	 */
	public function stats( $args, $assoc_args ) {
		$s = SLC_Cache::stats( true );
		WP_CLI::log( 'Cached pages: ' . $s['pages'] . ' (' . size_format( $s['bytes'] ) . ')' );
		WP_CLI::log( 'Minified files: ' . $s['min_files'] . ' (' . size_format( $s['min_bytes'] ) . ')' );
		WP_CLI::log( 'Pre-compressed copies: ' . $s['pre_files'] . ' (' . size_format( $s['pre_bytes'] ) . ')' );
		WP_CLI::log( 'Local font stylesheets: ' . $s['fonts'] );
		$cap = SLC_Cache::cap_bytes();
		WP_CLI::log( 'Size limit for saved pages: ' . ( $cap > 0 ? size_format( $cap ) . ' (' . size_format( SLC_Cache::cap_used( $s ) ) . ' used)' : 'none' ) );
	}

	/**
	 * Show per-URL statistics: PHP hits, misses, hit rate and build times.
	 *
	 * Only requests that reach PHP are counted; pages Apache serves straight from disk are not.
	 *
	 * ## OPTIONS
	 *
	 * [--sort=<sort>]
	 * : misses (default), hits, rate (lowest first), avg, slowest or recent.
	 *
	 * [--limit=<n>]
	 * : Number of URLs to show. Default 25, 0 for all.
	 *
	 * [--format=<format>]
	 * : table (default), json, csv or yaml.
	 *
	 * [--reset]
	 * : Forget every figure instead of showing them.
	 *
	 * @subcommand url-stats
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative args.
	 */
	public function url_stats( $args, $assoc_args ) {
		if ( ! empty( $assoc_args['reset'] ) ) {
			SLC_URL_Stats::reset();
			WP_CLI::success( 'Per-URL statistics reset.' );
			return;
		}
		$sort = isset( $assoc_args['sort'] ) ? (string) $assoc_args['sort'] : 'misses';
		if ( ! isset( SLC_URL_Stats::sorts()[ $sort ] ) ) {
			WP_CLI::error( 'Unknown --sort. Use one of: ' . implode( ', ', array_keys( SLC_URL_Stats::sorts() ) ) . '.' );
		}
		$limit = isset( $assoc_args['limit'] ) ? max( 0, (int) $assoc_args['limit'] ) : 25;
		$items = array();
		foreach ( SLC_URL_Stats::rows( $sort, $limit ) as $r ) {
			$items[] = array(
				'url'        => $r['url'],
				'php_hits'   => $r['hits'],
				'misses'     => $r['misses'],
				'hit_rate'   => null === $r['rate'] ? '' : round( $r['rate'] * 100 ) . '%',
				'avg_ms'     => $r['avg'],
				'slowest_ms' => $r['slowest'],
				'last_ms'    => $r['last'],
			);
		}
		if ( ! $items ) {
			WP_CLI::log( 'No per-URL statistics recorded yet.' );
			return;
		}
		WP_CLI\Utils\format_items( isset( $assoc_args['format'] ) ? $assoc_args['format'] : 'table', $items, array_keys( $items[0] ) );
	}

	/**
	 * Show the pages where an optimization is turned off (by hand or by the safety net), or give them back.
	 *
	 * ## OPTIONS
	 *
	 * [--reset=<path>]
	 * : Turn everything back on for one page, e.g. /about/ (the safety net's steps, its alert and its mute are cleared and the page is built again).
	 *
	 * [--reset-all]
	 * : Do that for every page.
	 *
	 * [--format=<format>]
	 * : table (default), json, csv or yaml.
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative args.
	 */
	public function guard( $args, $assoc_args ) {
		if ( ! empty( $assoc_args['reset'] ) ) {
			$key = SLC_Guard::key( (string) $assoc_args['reset'] );
			if ( '' === $key ) {
				WP_CLI::error( 'That is not a page path.' );
			}
			SLC_Guard::reset( $key );
			SLC_Guard::rebuild( $key );
			WP_CLI::success( 'Turned everything back on for ' . $key . '.' );
			return;
		}
		if ( ! empty( $assoc_args['reset-all'] ) ) {
			$pages = SLC_Guard::pages();
			foreach ( array_keys( $pages ) as $key ) {
				SLC_Guard::reset( $key );
				SLC_Guard::rebuild( $key );
			}
			SLC_Guard::reset_all();
			WP_CLI::success( 'Cleared ' . count( $pages ) . ' pages.' );
			return;
		}
		$items = array();
		foreach ( SLC_Guard::pages() as $key => $e ) {
			$items[] = array(
				'page'   => $key,
				'manual' => implode( ',', $e['manual'] ),
				'auto'   => implode( ',', $e['auto'] ),
				'muted'  => (int) $e['mute'] > time() ? gmdate( 'Y-m-d', (int) $e['mute'] ) : '',
				'note'   => '' !== $e['alert'] ? $e['alert'] : $e['note'],
			);
		}
		if ( ! $items ) {
			WP_CLI::log( 'No page has an optimization turned off.' );
			return;
		}
		WP_CLI\Utils\format_items( isset( $assoc_args['format'] ) ? $assoc_args['format'] : 'table', $items, array_keys( $items[0] ) );
	}

	/**
	 * Run the health checks again and show what needs attention.
	 *
	 * ## OPTIONS
	 *
	 * [--send]
	 * : Also send the alert e-mail now (ignores the once-a-day limit; works even when e-mail alerts are off).
	 *
	 * [--format=<format>]
	 * : table (default), json, csv or yaml.
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative args.
	 */
	public function health( $args, $assoc_args ) {
		$items = SLC_Health::compute();
		if ( ! $items ) {
			WP_CLI::success( 'No problems found.' );
		} else {
			$rows = array();
			foreach ( $items as $i ) {
				$rows[] = array(
					'level' => $i['level'],
					'check' => $i['label'],
					'text'  => wp_strip_all_tags( $i['text'] ),
				);
			}
			WP_CLI\Utils\format_items( isset( $assoc_args['format'] ) ? $assoc_args['format'] : 'table', $rows, array( 'level', 'check', 'text' ) );
		}
		if ( ! empty( $assoc_args['send'] ) ) {
			if ( ! $items ) {
				WP_CLI::log( 'Nothing to send.' );
			} elseif ( SLC_Health::maybe_email( $items, true ) ) {
				WP_CLI::success( 'Alert e-mail sent.' );
			} else {
				WP_CLI::warning( 'The alert e-mail could not be sent.' );
			}
		}
	}

	/**
	 * Ask for the home page the way the check after an update does, and say whether it works.
	 *
	 * Exit code 1 when the page is broken (usable after a deploy script: wp speedlane postcheck).
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative args.
	 */
	public function postcheck( $args, $assoc_args ) {
		$r = SLC_Postcheck::once( 'Checked with WP-CLI', 'manual' );
		if ( null === $r['ok'] ) {
			WP_CLI::warning( 'Could not tell: ' . $r['why'] . '.' );
			return;
		}
		if ( $r['ok'] ) {
			WP_CLI::success( 'The home page works.' );
			return;
		}
		WP_CLI::error( ucfirst( (string) $r['why'] ) . ( ! empty( $r['plain'] ) ? '. ' . $r['plain'] . '.' : '.' ) );
	}

	/**
	 * List the biggest autoloaded options (read-only).
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<n>]
	 * : Number of options to show. Default 20.
	 *
	 * [--format=<format>]
	 * : table (default), json, csv or yaml.
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative args.
	 */
	public function autoload( $args, $assoc_args ) {
		$sum  = SLC_DBClean::autoload_summary();
		$rows = array();
		foreach ( SLC_DBClean::autoload_top( isset( $assoc_args['limit'] ) ? max( 1, (int) $assoc_args['limit'] ) : 20 ) as $r ) {
			$rows[] = array(
				'option' => $r['name'],
				'bytes'  => $r['bytes'],
				'owner'  => $r['owner'],
			);
		}
		WP_CLI::log( 'Autoloaded: ' . size_format( $sum['bytes'] ) . ' in ' . $sum['count'] . ' options.' );
		if ( $rows ) {
			WP_CLI\Utils\format_items( isset( $assoc_args['format'] ) ? $assoc_args['format'] : 'table', $rows, array( 'option', 'bytes', 'owner' ) );
		}
	}

	/**
	 * Delete cached pages older than the configured lifespan.
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative args.
	 */
	public function expire( $args, $assoc_args ) {
		WP_CLI::success( 'Deleted ' . SLC_Cache::expire() . ' expired files.' );
	}
}
