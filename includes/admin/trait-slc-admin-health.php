<?php
/**
 * Part of SLC_Admin: status checks, health and the suggested next steps.
 * Moved out of class-slc-admin.php in 1.52.2 without any change to the code.
 */
defined( 'ABSPATH' ) || exit;

trait SLC_Admin_Health {

	private static function state_class( $state ) {
		if ( true === $state ) {
			return 'ok';
		}
		if ( false === $state ) {
			return 'bad';
		}
		return null === $state ? 'warn' : 'info';
	}

	private static function state_word( $state ) {
		if ( true === $state ) {
			return __( 'OK', 'speedlane-cache' );
		}
		if ( false === $state ) {
			return __( 'Problem', 'speedlane-cache' );
		}
		return null === $state ? 'Warning' : 'Note';
	}

	/** The list of health checks: array( label, state (true ok, false problem, null warning, 'info' note), text, optional fix ). */
	public static function checks() {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$out    = array();
		$server = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : 'unknown';
		$type   = SLC_Server::type();
		if ( in_array( $type, array( 'apache', 'litespeed' ), true ) ) {
			$out[] = array( 'Web server', true, $server );
		} elseif ( 'openlitespeed' === $type ) {
			$out[] = array( 'Web server', null, $server . '. OpenLiteSpeed only reads the rewrite rules of .htaccess, and only when "Auto Load from .htaccess" is on for this virtual host (then restart it). Other lines of the block are ignored.' );
		} elseif ( 'nginx' === $type ) {
			$out[] = array( 'Web server', 'info', $server . '. Nginx does not read .htaccess: pages are served by the slower but safe route until the Nginx rules are added.' );
		} else {
			$out[] = array( 'Web server', null, $server . '. Not recognised: the .htaccess rules may not be used, the slower but safe route still works.' );
		}
		$out[]  = array( 'Pretty permalinks', (bool) get_option( 'permalink_structure' ), get_option( 'permalink_structure' ) ? 'Enabled.' : 'Disabled: pages with ?p=123 URLs are not cached. Use Settings > Permalinks.' );
		$out[]  = array( 'Cache folder writable', (bool) wp_is_writable( WP_CONTENT_DIR ), SLC_CACHE_DIR );

		$has   = SLC_Htaccess::has_block();
		$on    = (bool) SLC_Settings::get( 'cache_enabled' );
		$fix   = array(
			'label' => 'Rewrite rules',
			'url'   => wp_nonce_url( admin_url( 'admin-post.php?action=slc_rewrite' ), 'slc_rewrite' ),
		);
		if ( SLC_Server::needs_manual_rules() ) {
			$test = SLC_Server::last_test();
			$open = array( 'label' => 'Open Nginx rules', 'url' => self::page_url( 'nginx' ) );
			if ( ! $on ) {
				$out[] = array( 'Nginx rules active', 'info', 'Not needed while the page cache is off.' );
			} elseif ( $test && $test['ok'] ) {
				$out[] = array( 'Nginx rules active', true, 'Pages are served by Nginx without PHP (tested ' . human_time_diff( $test['time'] ) . ' ago).' );
			} elseif ( $test ) {
				$out[] = array( 'Nginx rules active', null, 'The last test (' . human_time_diff( $test['time'] ) . ' ago) did not see a page served without PHP. Pages come from the slower but safe route. Add the rules and test again.', $open );
			} else {
				$out[] = array( 'Nginx rules active', null, 'Not confirmed. Pages are served by the slower but safe route until the Nginx rules are added and tested.', $open );
			}
		} elseif ( $has ) {
			$out[] = array( '.htaccess rules active', true, 'Pages are served by ' . SLC_Server::label() . ' without PHP.' );
		} elseif ( $on ) {
			$out[] = array( '.htaccess rules active', null, 'Not found. Pages are served by the slower but safe route.', $fix );
		} else {
			$out[] = array( '.htaccess rules active', 'info', 'Not needed while the page cache is off.' );
		}
		$rel   = SLC_Htaccess::pages_rel_path();
		$out[] = array( 'Pages folder inside document root', false !== $rel, false !== $rel ? $rel : 'Not inside DOCUMENT_ROOT: only the slower but safe route can serve pages.' );

		$expiry = SLC_Cache::expiry_health();
		$out[]  = array( 'Page expiry', $expiry[0], $expiry[1] );
		if ( $on ) {
			if ( SLC_Cache::precompress_enabled() ) {
				$names = array_map(
					function ( $e ) {
						return 'br' === $e ? 'Brotli' : 'gzip';
					},
					SLC_Cache::available_encodings()
				);
				$out[] = array( 'Pre-compressed copies', true, implode( ' and ', $names ) . ' copies are saved next to each cached page' . ( in_array( 'br', SLC_Cache::available_encodings(), true ) ? '.' : ' (Brotli needs the PHP brotli extension, which this server does not have).' ) );
			} elseif ( SLC_Settings::get( 'precompress' ) ) {
				$out[] = array( 'Pre-compressed copies', null, 'Switched on, but this server has no zlib extension, so no copies can be made.' );
			} else {
				$out[] = array( 'Pre-compressed copies', 'info', 'Off. Turn it on in the Cache section to skip compression work on every visit.' );
			}
		}
		if ( SLC_Cloudflare::ready() ) {
			$cf_last = SLC_Cloudflare::last();
			$out[]   = array( 'Cloudflare purge', ! empty( $cf_last ) && empty( $cf_last['ok'] ) ? null : true, ! empty( $cf_last ) && empty( $cf_last['ok'] ) ? 'The last call failed: ' . $cf_last['msg'] : 'On. Cloudflare is purged whenever Speedlane clears pages.' );
		} elseif ( SLC_Cloudflare::enabled() ) {
			$out[] = array( 'Cloudflare purge', null, 'Switched on but not complete: add the API token and zone in the Cloudflare section.', array( 'label' => 'Open Cloudflare', 'url' => self::page_url( 'cloudflare' ) ) );
		}
		if ( SLC_Settings::get( 'cdn_enabled' ) ) {
			$out[] = SLC_CDN::active()
				? array( 'CDN', true, 'Files from wp-content and wp-includes are served from ' . SLC_Settings::get( 'cdn_url' ) . '.' )
				: array( 'CDN', null, 'Switched on but not used: enter a CDN address that is different from this site.', array( 'label' => 'Open CDN', 'url' => self::page_url( 'cdn' ) ) );
		}
		$stale = SLC_Settings::get( 'unused_css' ) ? SLC_Unused::stale() : array();
		if ( $stale ) {
			// Advice only (fifth value): the pages still look right, so no e-mail or header warning.
			$total = count( $stale );
			$lines = SLC_Unused::stale_lines( 5 );
			$more  = $total > count( $lines ) ? '; and ' . ( $total - count( $lines ) ) . ' more' : '';
			$out[] = array( 'Unused CSS out of date', null, $total . ( 1 === $total ? ' page is' : ' pages are' ) . ' out of date. ' . implode( '; ', $lines ) . $more . '. The other stylesheets load in full. Generate again on the Critical CSS tab.', array( 'label' => 'Generate again', 'url' => self::page_url( 'critical' ) ), true );
		}
		$out[]  = array( 'Elementor', 'info', defined( 'ELEMENTOR_VERSION' ) ? 'Detected v' . ELEMENTOR_VERSION . '. The cache clears when Elementor CSS is regenerated.' : 'Not detected.' );

		$others = array();
		$known  = array(
			'wp-rocket/wp-rocket.php'                    => 'WP Rocket',
			'w3-total-cache/w3-total-cache.php'          => 'W3 Total Cache',
			'wp-super-cache/wp-cache.php'                => 'WP Super Cache',
			'litespeed-cache/litespeed-cache.php'        => 'LiteSpeed Cache',
			'wp-fastest-cache/wpFastestCache.php'        => 'WP Fastest Cache',
			'autoptimize/autoptimize.php'                => 'Autoptimize',
			'sg-cachepress/sg-cachepress.php'            => 'SG Optimizer',
			'hummingbird-performance/wp-hummingbird.php' => 'Hummingbird',
			'cache-enabler/cache-enabler.php'            => 'Cache Enabler',
		);
		foreach ( $known as $file => $name ) {
			if ( is_plugin_active( $file ) ) {
				$others[] = $name;
			}
		}
		$out[] = array( 'Other cache plugins', $others ? false : true, $others ? 'Active: ' . implode( ', ', $others ) . '. Deactivate them to avoid conflicts.' : 'None detected.' );
		return $out;
	}

	/** Overall verdict for the header pill and the overview. $checks is null on pages that skip the full check list. */
	private static function health( $checks = null ) {
		$on   = (bool) SLC_Settings::get( 'cache_enabled' );
		$fast = $on && SLC_Server::fast_rules_active() && false !== SLC_Htaccess::pages_rel_path();
		$bad  = 0;
		$warn = 0;
		if ( is_array( $checks ) ) {
			foreach ( $checks as $c ) {
				if ( ! empty( $c[4] ) ) {
					continue; // Advice only.
				}
				if ( false === $c[1] ) {
					$bad++;
				} elseif ( null === $c[1] ) {
					$warn++;
				}
			}
		}
		$out = array(
			'state' => 'ok',
			'label' => 'Cache is working',
			'fast'  => $fast,
			'on'    => $on,
		);
		if ( ! $on ) {
			$out['state'] = 'off';
			$out['label'] = 'Page cache is off';
		} elseif ( $bad ) {
			$out['state'] = 'bad';
			$out['label'] = $bad . ( 1 === $bad ? ' problem needs attention' : ' problems need attention' );
		} elseif ( $warn ) {
			$out['state'] = 'warn';
			$out['label'] = 'Working, ' . $warn . ( 1 === $warn ? ' warning' : ' warnings' );
		} elseif ( ! $fast ) {
			$out['state'] = 'warn';
			$out['label'] = 'Slower but safe route is in use';
		}
		return $out;
	}

	private static function lane( $name, $nodes, $active ) {
		echo '<div class="slc-lane' . ( $active ? ' is-active' : '' ) . '"><span class="slc-lane-name">' . self::term_html( $name ) . '</span><div class="slc-track">';
		$last = count( $nodes ) - 1;
		foreach ( $nodes as $i => $node ) {
			echo '<span class="slc-node">' . esc_html( $node ) . '</span>';
			if ( $i < $last ) {
				echo '<i class="slc-link" aria-hidden="true"></i>';
			}
		}
		echo '</div></div>';
	}

	/** Tips the person chose to skip (ids). */
	private static function next_skipped() {
		$v = get_user_meta( get_current_user_id(), 'slc_next_skipped', true );
		return is_array( $v ) ? array_map( 'sanitize_key', $v ) : array();
	}

	/**
	 * The recommended steps in a safe order. Each: id, still to do?, page, setting to open, what to do (lower case, after "Next:"), why.
	 * Only things that are off are offered, and only on pages this person can see.
	 */
	private static function next_steps() {
		return array(
			array( 'cache_on', ! SLC_Settings::get( 'cache_enabled' ), 'cache', 'cache_enabled', __( 'turn on the page cache', 'speedlane-cache' ), __( 'It saves ready-made copies of your pages so visitors get them instantly. It is the biggest speed-up of all.', 'speedlane-cache' ) ),
			array( 'preload', ! SLC_Settings::get( 'cache_preload' ), 'cache', 'cache_preload', __( 'turn on automatic preload', 'speedlane-cache' ), __( 'Speedlane gets your pages ready in the background, so visitors rarely meet a page that is not saved yet.', 'speedlane-cache' ) ),
			array( 'browser', ! SLC_Settings::get( 'browser_cache' ) || ! SLC_Settings::get( 'gzip' ), 'cache', SLC_Settings::get( 'browser_cache' ) ? 'gzip' : 'browser_cache', __( 'let browsers remember and shrink your files', 'speedlane-cache' ), __( 'Returning visitors reuse files they already have, and everything is squeezed while it travels. It costs nothing and is safe.', 'speedlane-cache' ) ),
			array( 'images', ! SLC_Settings::get( 'img_webp' ) && ! SLC_Settings::get( 'img_avif' ), 'images', 'img_webp', __( 'turn on image compression', 'speedlane-cache' ), __( 'Pictures are usually the heaviest part of a page. WebP copies look the same but are much smaller. Your existing pictures are converted in the background.', 'speedlane-cache' ) ),
			array( 'lazy', ! SLC_Settings::get( 'lazy_images' ), 'media', 'lazy_images', __( 'load images only when needed', 'speedlane-cache' ), __( 'Pictures further down the page are only downloaded when a visitor scrolls near them, so the top of the page opens sooner.', 'speedlane-cache' ) ),
			array( 'minify', ! SLC_Settings::get( 'minify_css' ) || ! SLC_Settings::get( 'minify_js' ), 'files', SLC_Settings::get( 'minify_css' ) ? 'minify_js' : 'minify_css', __( 'make your style and script files smaller', 'speedlane-cache' ), __( 'Spaces and comments are removed from CSS and JavaScript files. Turn on one option, then look at your site before the next.', 'speedlane-cache' ) ),
			array( 'alerts', ! SLC_Settings::get( 'health_notice' ), 'cache', 'health_notice', __( 'get a warning if something goes wrong', 'speedlane-cache' ), __( 'Speedlane tells you in the admin when the cache stops working, instead of you finding out from a slow site.', 'speedlane-cache' ) ),
		);
	}
}
