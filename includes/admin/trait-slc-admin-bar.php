<?php
/**
 * Part of SLC_Admin: admin bar, front-end notice and the post list / editor purge actions.
 * Moved out of class-slc-admin.php in 1.52.2 without any change to the code.
 */
defined( 'ABSPATH' ) || exit;

trait SLC_Admin_Bar {

	public static function admin_bar( $bar ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$bar->add_node(
			array(
				'id'    => 'slc',
				'title' => SLC_Settings::get( 'safe_mode' ) ? 'Speedlane <span style="color:#f0b849">' . esc_html__( '(safe mode)', 'speedlane-cache' ) . '</span>' : 'Speedlane',
				'href'  => self::page_url(),
			)
		);
		$bar->add_node(
			array(
				'parent' => 'slc',
				'id'     => 'slc-clear-pages',
				'title'  => __( 'Clear cache', 'speedlane-cache' ),
				'href'   => wp_nonce_url( admin_url( 'admin-post.php?action=slc_clear_pages' ), 'slc_clear_pages' ),
			)
		);
		$bar->add_node(
			array(
				'parent' => 'slc',
				'id'     => 'slc-last-purge',
				'title'  => esc_html( SLC_Cache::last_purge_text() ),
				'meta'   => array( 'title' => SLC_Cache::last_purge_text( true ) ),
			)
		);
		self::admin_bar_page_status( $bar );
		SLC_Usage::admin_bar_node( $bar );
		$bar->add_node(
			array(
				'parent' => 'slc',
				'id'     => 'slc-clear-min',
				'title'  => __( 'Clear minified files', 'speedlane-cache' ),
				'href'   => wp_nonce_url( admin_url( 'admin-post.php?action=slc_clear_min' ), 'slc_clear_min' ),
			)
		);
		$bar->add_node(
			array(
				'parent' => 'slc',
				'id'     => 'slc-clear-all',
				'title'  => SLC_ObjectCache::active() && SLC_Settings::get( 'objcache_flush' ) ? __( 'Clear all, including the object cache', 'speedlane-cache' ) : __( 'Clear all', 'speedlane-cache' ),
				'href'   => wp_nonce_url( admin_url( 'admin-post.php?action=slc_clear_all' ), 'slc_clear_all' ),
			)
		);
		if ( SLC_Cloudflare::ready() ) {
			$bar->add_node(
				array(
					'parent' => 'slc',
					'id'     => 'slc-cf-purge',
					'title'  => __( 'Purge Cloudflare', 'speedlane-cache' ),
					'href'   => wp_nonce_url( admin_url( 'admin-post.php?action=slc_cf_purge' ), 'slc_cf_purge' ),
				)
			);
		}
		$bar->add_node(
			array(
				'parent' => 'slc',
				'id'     => 'slc-preload',
				'title'  => __( 'Start preload', 'speedlane-cache' ),
				'href'   => wp_nonce_url( admin_url( 'admin-post.php?action=slc_preload' ), 'slc_preload' ),
			)
		);
		$bar->add_node(
			array(
				'parent' => 'slc',
				'id'     => 'slc-safe-mode',
				'title'  => SLC_Settings::get( 'safe_mode' ) ? __( 'Turn safe mode off', 'speedlane-cache' ) : __( 'Turn safe mode on (all optimizations off)', 'speedlane-cache' ),
				'href'   => wp_nonce_url( admin_url( 'admin-post.php?action=slc_safe_mode' ), 'slc_safe_mode' ),
			)
		);
		if ( ! is_admin() && isset( $_SERVER['HTTP_HOST'], $_SERVER['REQUEST_URI'] ) ) {
			$here = ( is_ssl() ? 'https://' : 'http://' ) . wp_unslash( $_SERVER['HTTP_HOST'] ) . strtok( wp_unslash( $_SERVER['REQUEST_URI'] ), '?' );
			$bar->add_node(
				array(
					'parent' => 'slc',
					'id'     => 'slc-clear-page',
					'title'  => __( 'Clear this page', 'speedlane-cache' ),
					'href'   => wp_nonce_url( admin_url( 'admin-post.php?action=slc_clear_url&url=' . rawurlencode( esc_url_raw( $here ) ) ), 'slc_clear_url' ),
				)
			);
			if ( SLC_Settings::get( 'cache_enabled' ) ) {
				$bar->add_node(
					array(
						'parent' => 'slc',
						'id'     => 'slc-refresh-page',
						'title'  => __( 'Refresh this page', 'speedlane-cache' ),
						'href'   => wp_nonce_url( admin_url( 'admin-post.php?action=slc_refresh_url&url=' . rawurlencode( esc_url_raw( $here ) ) ), 'slc_refresh_url' ),
						'meta'   => array( 'title' => __( 'Delete the cached copy of this page and build it again now', 'speedlane-cache' ) ),
					)
				);
			}
			self::admin_bar_page_switches( $bar, $here );
		}
	}

	/** The address of the page being viewed, without the query string (front end only), or '' when unknown. */
	private static function here_url() {
		if ( is_admin() || ! isset( $_SERVER['HTTP_HOST'], $_SERVER['REQUEST_URI'] ) ) {
			return '';
		}
		return ( SLC_Cache::is_https() ? 'https://' : 'http://' ) . wp_unslash( $_SERVER['HTTP_HOST'] ) . strtok( wp_unslash( $_SERVER['REQUEST_URI'] ), '?' );
	}

	/**
	 * "This page" lines in the Speedlane menu: is there a saved copy of this address, how old is it, how long did
	 * the last build take, and how fast was this visit. An administrator never gets a saved copy (logged-in visitors
	 * always get a fresh page), so the lines describe the copy that other visitors get.
	 */
	private static function admin_bar_page_status( $bar ) {
		$here = self::here_url();
		if ( '' === $here ) {
			return;
		}
		$detail = '';
		$path   = SLC_Cache::normalize_path( wp_parse_url( $here, PHP_URL_PATH ) );
		$file   = SLC_Cache::file_for_url( $here );
		if ( ! SLC_Settings::get( 'cache_enabled' ) ) {
			$status = __( 'This page: page cache is off', 'speedlane-cache' );
		} elseif ( false === $path || ! $file ) {
			$status = __( 'This page: this address is never saved', 'speedlane-cache' );
		} elseif ( SLC_Cache::url_excluded( $path ) ) {
			$status = __( 'This page: on your never-cache list', 'speedlane-cache' );
		} elseif ( is_file( $file ) ) {
			$age    = max( 0, time() - (int) filemtime( $file ) );
			$status = sprintf(
				/* translators: 1: age such as "5 mins", 2: empty or " (expired)" */
				__( 'This page: saved copy, %1$s old%2$s', 'speedlane-cache' ),
				human_time_diff( time() - $age, time() ),
				SLC_Cache::is_fresh( $file ) ? '' : ' ' . __( '(expired)', 'speedlane-cache' )
			);
		} else {
			$status = __( 'This page: no saved copy yet (the next visitor builds it)', 'speedlane-cache' );
		}
		if ( SLC_URL_Stats::enabled() ) {
			$row = SLC_URL_Stats::row_for_url( $here );
			if ( $row && $row['b'] > 0 ) {
				$detail = sprintf(
					/* translators: 1: last build time, 2: average build time, 3: number of builds */
					__( 'Build time: last %1$s, average %2$s (%3$d builds)', 'speedlane-cache' ),
					SLC_URL_Stats::format_ms( $row['l'] ),
					SLC_URL_Stats::format_ms( (int) round( $row['t'] / $row['b'] ) ),
					(int) $row['b']
				);
			} else {
				$detail = __( 'Build time: not measured yet', 'speedlane-cache' );
			}
		}
		$bar->add_node(
			array(
				'parent' => 'slc',
				'id'     => 'slc-page-status',
				'title'  => esc_html( $status ),
				'meta'   => array( 'title' => __( 'What other visitors get for this address. You are logged in, so you always get a fresh page.', 'speedlane-cache' ) ),
			)
		);
		if ( '' !== $detail ) {
			$bar->add_node(
				array(
					'parent' => 'slc',
					'id'     => 'slc-page-build',
					'title'  => esc_html( $detail ),
					'meta'   => array( 'title' => __( 'How long WordPress needed to build this page before it was saved. Shown when “Per-URL statistics” is on.', 'speedlane-cache' ) ),
				)
			);
		}
		$bar->add_node(
			array(
				'parent' => 'slc',
				'id'     => 'slc-page-visit',
				'title'  => '<span id="slc-ttfb">' . esc_html__( 'Your visit: measuring…', 'speedlane-cache' ) . '</span>',
				'meta'   => array( 'title' => __( 'Time until the first byte of this page arrived in your browser. It includes the network, and it is a fresh build because you are logged in.', 'speedlane-cache' ) ),
			)
		);
	}

	/** Fills the "Your visit" line from the browser's own timing (the server cannot know it when the admin bar is drawn). */
	public static function ttfb_script() {
		if ( is_admin() || ! is_admin_bar_showing() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		/* translators: %s: time such as "420 ms" */
		$label = __( 'Your visit: first byte after %s', 'speedlane-cache' );
		echo '<script>(function(){function f(){var e=document.getElementById("slc-ttfb");if(!e||!window.performance||!performance.getEntriesByType){return;}var n=performance.getEntriesByType("navigation")[0];if(!n||!n.responseStart){return;}var ms=Math.max(0,Math.round(n.responseStart-n.requestStart));e.textContent=' . wp_json_encode( $label ) . '.replace("%s",ms<1000?ms+" ms":(ms/1000).toFixed(2)+" s");}if(document.readyState==="complete"){f();}else{window.addEventListener("load",f);}})();</script>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput
	}

	/**
	 * "Turn off for this page": one item per optimization that is on in Settings. Clicking it turns that optimization off
	 * for this page only and builds the page again; clicking it again turns it back on. An item for something the safety
	 * net turned off says so.
	 */
	private static function admin_bar_page_switches( $bar, $here ) {
		$key = SLC_Guard::key( $here );
		if ( '' === $key ) {
			return;
		}
		$id     = SLC_Page_Exclude::current_id();
		$entry  = SLC_Guard::entry( $key );
		$manual = array_unique( array_merge( $id ? SLC_Page_Exclude::skipped( $id ) : array(), $entry['manual'] ) );
		$auto   = $entry['auto'];
		$show   = array_values( array_unique( array_merge( SLC_Page_Exclude::active_features(), $manual, $auto ) ) );
		if ( ! $show ) {
			return;
		}
		$labels = SLC_Page_Exclude::short_labels();
		$bar->add_node(
			array(
				'parent' => 'slc',
				'id'     => 'slc-page-switches',
				'title'  => __( 'This page: turn off an optimization', 'speedlane-cache' ),
				'href'   => false,
			)
		);
		$link = function ( $feature, $off ) use ( $id, $here ) {
			$args = 'action=slc_page_switch&feature=' . rawurlencode( $feature ) . '&off=' . ( $off ? 1 : 0 ) . ( $id ? '&post=' . (int) $id : '&url=' . rawurlencode( esc_url_raw( $here ) ) );
			return wp_nonce_url( admin_url( 'admin-post.php?' . $args ), 'slc_page_switch' );
		};
		foreach ( SLC_Page_Exclude::features() as $feature => $def ) {
			if ( ! in_array( $feature, $show, true ) ) {
				continue;
			}
			$is_off = in_array( $feature, $manual, true ) || in_array( $feature, $auto, true );
			if ( in_array( $feature, $auto, true ) ) {
				/* translators: %s: name of an optimization */
				$title = sprintf( __( 'Turn %s back on (the safety net turned it off)', 'speedlane-cache' ), $labels[ $feature ] );
			} elseif ( $is_off ) {
				/* translators: %s: name of an optimization */
				$title = sprintf( __( 'Turn %s back on', 'speedlane-cache' ), $labels[ $feature ] );
			} else {
				/* translators: %s: name of an optimization */
				$title = sprintf( __( 'Turn off %s', 'speedlane-cache' ), $labels[ $feature ] );
			}
			$bar->add_node(
				array(
					'parent' => 'slc-page-switches',
					'id'     => 'slc-page-' . $feature,
					'title'  => esc_html( $title ),
					'href'   => $link( $feature, ! $is_off ),
					'meta'   => array( 'title' => $def[0] ),
				)
			);
		}
		$active = SLC_Page_Exclude::active_features();
		$all_on = $active && ! array_diff( $active, array_merge( $manual, $auto ) );
		$bar->add_node(
			array(
				'parent' => 'slc-page-switches',
				'id'     => 'slc-page-all',
				'title'  => esc_html( $all_on ? __( 'Turn everything back on', 'speedlane-cache' ) : __( 'Turn off all optimizations', 'speedlane-cache' ) ),
				'href'   => $link( 'all', ! $all_on ),
			)
		);
	}

	/* ------------------------------------------------------------------
	 * Notices
	 * ------------------------------------------------------------------ */

	/** A short message on the page itself after an admin-bar action (notices only exist inside wp-admin). */
	public static function front_notice() {
		if ( is_admin() || ! is_admin_bar_showing() || ! current_user_can( 'manage_options' ) || empty( $_GET['slc_msg'] ) || ! is_string( $_GET['slc_msg'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$key   = sanitize_key( wp_unslash( $_GET['slc_msg'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$front = array( 'page_cleared', 'page_refreshed', 'page_refresh_failed', 'page_not_cacheable', 'page_switched_off', 'page_switched_on', 'page_switch_elementor', 'page_switch_failed' );
		$all   = self::messages();
		if ( ! in_array( $key, $front, true ) || ! isset( $all[ $key ] ) ) {
			return;
		}
		$ok = 'success' === $all[ $key ][0];
		echo '<div id="slc-toast" role="status" style="position:fixed;z-index:99999;left:50%;bottom:24px;transform:translateX(-50%);max-width:90vw;padding:10px 16px;border-radius:6px;font:14px/1.4 -apple-system,BlinkMacSystemFont,Segoe UI,sans-serif;color:#fff;box-shadow:0 4px 16px rgba(0,0,0,.25);background:' . ( $ok ? '#1e7e34' : '#b32d2e' ) . '">' . esc_html( $all[ $key ][1] ) . '</div>';
		echo '<script>(function(){var t=document.getElementById("slc-toast");setTimeout(function(){if(t&&t.parentNode){t.parentNode.removeChild(t);}},6000);try{var u=new URL(location.href);u.searchParams.delete("slc_msg");history.replaceState(null,"",u.toString());}catch(e){}})();</script>';
	}

	/** Types that are public but are not pages visitors read (templates, headers, popups...). */
	private static function row_skip_types() {
		return (array) apply_filters( 'slc_row_action_skip_types', array( 'elementor_library', 'wpcode', 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_navigation' ) );
	}

	public static function row_actions( $actions, $post ) {
		if ( ! $post || 'publish' !== $post->post_status || ! current_user_can( 'edit_post', $post->ID ) ) {
			return $actions;
		}
		if ( ! SLC_Settings::get( 'cache_enabled' ) && ! SLC_Cloudflare::ready() ) {
			return $actions;
		}
		if ( ! is_post_type_viewable( $post->post_type ) || in_array( $post->post_type, self::row_skip_types(), true ) ) {
			return $actions;
		}
		$url = wp_nonce_url( admin_url( 'admin-post.php?action=slc_clear_post&post=' . (int) $post->ID ), 'slc_clear_post_' . (int) $post->ID );
		$actions['slc_clear'] = '<a href="' . esc_url( $url ) . '" aria-label="' . esc_attr( 'Clear the cache of "' . get_the_title( $post ) . '"' ) . '">Clear cache</a>';
		return $actions;
	}

	/** Clears one published page and warms it again. Returns false when the post is not published or has no address. */
	public static function clear_post_cache( $id ) {
		$post = get_post( $id );
		if ( ! $post || 'publish' !== $post->post_status ) {
			return false;
		}
		$link = get_permalink( $post );
		if ( ! $link ) {
			return false;
		}
		SLC_Cache::delete_url( $link );
		if ( SLC_Settings::get( 'cache_preload' ) && SLC_Settings::get( 'cache_enabled' ) ) {
			SLC_Preload::enqueue( array( $link ) );
		}
		return true;
	}

	/** Clears one published page (and its Cloudflare copy) and warms it again. Anyone who can edit the post may do it. */
	public static function handle_clear_post() {
		$id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! $id || ! current_user_can( 'edit_post', $id ) ) {
			wp_die( 'You do not have permission to do this.', 403 );
		}
		check_admin_referer( 'slc_clear_post_' . $id );
		self::clear_post_cache( $id );
		self::back( 'page_cleared', 'dashboard', true );
	}

	/** Same as above for the button in the editor: no page reload, so unsaved changes are not lost. */
	public static function ajax_clear_post() {
		$id = isset( $_POST['post'] ) ? absint( $_POST['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! $id || ! current_user_can( 'edit_post', $id ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'speedlane-cache' ) ), 403 );
		}
		check_ajax_referer( 'slc_clear_post_' . $id, 'nonce' );
		if ( self::clear_post_cache( $id ) ) {
			wp_send_json_success( array( 'message' => __( 'Cache for this page cleared.', 'speedlane-cache' ) ) );
		}
		wp_send_json_error( array( 'message' => __( 'Only a published page has a cached copy.', 'speedlane-cache' ) ) );
	}
}
