<?php
defined( 'ABSPATH' ) || exit;

/**
 * Clears cached pages when content changes (WordPress, comments, menus, themes, Elementor...).
 */
class SLC_Purge {

	private static $all_pending = false;
	private static $min_too     = false;

	/** Posts already purged in this request. */
	private static $done = array();

	/** The "Always clear these pages" list was already cleared in this request. */
	private static $always_done = false;

	/** Let a post be purged again in the same request. The purge test edits a post it has just published. */
	public static function forget_done( $post_id ) {
		unset( self::$done[ $post_id ] );
	}

	/** Let the "Always clear these pages" list be cleared again in this request (used by its test). */
	public static function forget_always() {
		self::$always_done = false;
	}

	public static function boot() {
		// Single posts.
		add_action( 'save_post', array( __CLASS__, 'purge_post' ), 20 );
		add_action( 'post_updated', array( __CLASS__, 'on_post_updated' ), 20, 3 );
		add_action( 'transition_post_status', array( __CLASS__, 'on_transition' ), 20, 3 );
		add_action( 'before_delete_post', array( __CLASS__, 'purge_post' ), 20 );

		// Comments.
		// wp_insert_comment runs for every new comment: the front-end form, WP-CLI, imports and the REST API.
		add_action( 'wp_insert_comment', array( __CLASS__, 'on_insert_comment' ), 20, 2 );
		add_action( 'transition_comment_status', array( __CLASS__, 'on_comment_status' ), 20, 3 );

		// Terms.
		add_action( 'created_term', array( __CLASS__, 'on_term' ), 20, 3 );
		add_action( 'edited_term', array( __CLASS__, 'on_term' ), 20, 3 );
		add_action( 'delete_term', array( __CLASS__, 'on_term' ), 20, 3 );

		// Anything that affects every page.
		foreach ( array( 'switch_theme', 'customize_save_after', 'wp_update_nav_menu', 'wp_delete_nav_menu', 'activated_plugin', 'deactivated_plugin', 'elementor/core/files/clear_cache', 'elementor/maintenance_mode/mode_changed' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'queue_purge_all' ) );
		}
		// Plugin, theme and WordPress updates (and installs) change the output of many pages. The reason is kept for the Overview.
		add_action( 'upgrader_process_complete', array( __CLASS__, 'on_upgrade' ), 10, 2 );
		foreach ( array( 'sidebars_widgets', 'permalink_structure', 'blogname', 'blogdescription', 'page_on_front', 'page_for_posts', 'show_on_front', 'elementor_maintenance_mode_mode' ) as $option ) {
			add_action( 'update_option_' . $option, array( __CLASS__, 'queue_purge_all' ) );
		}
		// A new home/site URL changes URLs inside minified CSS, so those files go too.
		foreach ( array( 'home', 'siteurl' ) as $option ) {
			add_action( 'update_option_' . $option, array( __CLASS__, 'queue_purge_everything' ) );
		}
		add_filter( 'widget_update_callback', array( __CLASS__, 'filter_widget_update' ) );

		// Elementor saves.
		add_action( 'elementor/editor/after_save', array( __CLASS__, 'purge_post' ), 20 );

		// ACF options pages (and other non-post locations) do not fire save_post.
		add_action( 'acf/save_post', array( __CLASS__, 'on_acf_save' ), 20 );
	}

	/**
	 * Content types that are not pages themselves but change the output of many pages:
	 * Elementor templates (header, footer, popups, global kit), WPCode snippets, block-theme templates.
	 * Saving a published one clears the whole page cache. Filter: slc_purge_all_post_types.
	 */
	private static function global_types() {
		return (array) apply_filters( 'slc_purge_all_post_types', array( 'elementor_library', 'wpcode', 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_navigation' ) );
	}

	/** The "Always clear these pages" list as full URLs of this site (paths or full URLs; other hosts are ignored). */
	public static function always_urls() {
		$home = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$out  = array();
		foreach ( SLC_Settings::lines( 'purge_always_urls' ) as $line ) {
			$url  = preg_match( '#^https?://#i', $line ) ? $line : home_url( '/' . ltrim( $line, '/' ) );
			$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
			if ( $host && $host === $home ) {
				$out[] = $url;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/** Clear (and re-warm) the pages from the "Always clear these pages" list. Once per request. */
	private static function purge_always() {
		if ( self::$always_done ) {
			return;
		}
		self::$always_done = true;
		$urls = self::always_urls();
		if ( ! $urls ) {
			return;
		}
		SLC_Debug::log( 'purge', 'always-clear list: ' . count( $urls ) . ' URL(s)' );
		foreach ( $urls as $url ) {
			SLC_Cache::delete_url( $url, true );
		}
		if ( SLC_Settings::get( 'cache_preload' ) ) {
			SLC_Preload::enqueue( $urls );
		}
	}

	public static function on_acf_save( $post_id ) {
		// Numbers are posts (save_post handled them); user / term / comment / block fields are not page content.
		if ( is_numeric( $post_id ) || ! is_string( $post_id ) || '' === $post_id || preg_match( '/^(?:user|term|comment|block)_/', $post_id ) ) {
			return;
		}
		self::queue_purge_all();
	}

	public static function filter_widget_update( $instance ) {
		self::queue_purge_all();
		return $instance;
	}

	public static function queue_purge_everything() {
		self::$min_too = true;
		self::queue_purge_all();
	}

	/** Purge everything once, at the end of the request. */
	public static function queue_purge_all() {
		if ( self::$all_pending ) {
			return;
		}
		self::$all_pending = true;
		SLC_Debug::log( 'purge', 'full purge queued by ' . current_filter() );
		add_action( 'shutdown', array( __CLASS__, 'run_purge_all' ) );
	}

	/** Staggered purge is on and usable: pages are rebuilt one batch at a time instead of all deleted at once. */
	public static function stagger_enabled() {
		return (bool) SLC_Settings::get( 'purge_stagger' ) && (bool) SLC_Settings::get( 'cache_enabled' );
	}

	/** WordPress finished an update or an install. Note what it was, then clear everything once. */
	public static function on_upgrade( $upgrader = null, $extra = array() ) {
		$extra  = is_array( $extra ) ? $extra : array();
		$type   = isset( $extra['type'] ) ? (string) $extra['type'] : '';
		$action = isset( $extra['action'] ) && 'install' === $extra['action'] ? 'installed' : 'updated';
		$names  = array();
		if ( 'plugin' === $type ) {
			$files = isset( $extra['plugins'] ) ? (array) $extra['plugins'] : array();
			if ( ! empty( $extra['plugin'] ) ) {
				$files[] = $extra['plugin'];
			}
			foreach ( $files as $file ) {
				if ( is_string( $file ) ) {
					$dir     = dirname( $file );
					$names[] = '.' === $dir ? basename( $file, '.php' ) : $dir;
				}
			}
			$what = $names ? 'plugin ' . implode( ', ', array_slice( $names, 0, 5 ) ) : 'a plugin';
		} elseif ( 'theme' === $type ) {
			$themes = isset( $extra['themes'] ) ? (array) $extra['themes'] : array();
			if ( ! empty( $extra['theme'] ) ) {
				$themes[] = $extra['theme'];
			}
			$themes = array_filter( array_map( 'strval', $themes ) );
			$what   = $themes ? 'theme ' . implode( ', ', array_slice( $themes, 0, 5 ) ) : 'a theme';
		} elseif ( 'core' === $type ) {
			$what = 'WordPress';
		} elseif ( 'translation' === $type ) {
			$what = 'translations';
			$action = 'updated';
		} else {
			$what = 'something';
		}
		SLC_Health::set_reason( 'After ' . $what . ' was ' . $action );
		self::queue_purge_all();
	}

	public static function run_purge_all() {
		if ( self::$min_too ) {
			SLC_Cache::clear_all(); // Pages point at minified files, so everything goes at once.
		} elseif ( self::stagger_enabled() ) {
			SLC_Refresh::start( null, 0, true );
		} else {
			SLC_Cache::clear_pages();
		}
		if ( SLC_Settings::get( 'cache_preload' ) ) {
			SLC_Preload::start();
		}
		// The pages are rebuilt under the code that is installed now.
		SLC_Health::remember_fingerprint();
	}

	public static function on_post_updated( $post_id, $after, $before ) {
		// Remove the OLD URL (covers slug changes and unpublishing).
		if ( $before && 'publish' === $before->post_status ) {
			$old = get_permalink( $before );
			if ( $old ) {
				SLC_Cache::delete_url( $old );
			}
		}
	}

	public static function on_transition( $new_status, $old_status, $post ) {
		if ( 'publish' === $new_status || 'publish' === $old_status ) {
			if ( in_array( $post->post_type, self::global_types(), true ) ) {
				SLC_Debug::log( 'purge', $post->post_type . ' ' . $post->ID . ' went live or was taken down, clearing all pages' );
				self::queue_purge_all();
				return;
			}
			self::purge_post( $post->ID );
		}
	}

	public static function purge_post( $post_id ) {
		if ( isset( self::$done[ $post_id ] ) ) {
			return;
		}
		$post = get_post( $post_id );
		if ( ! $post || wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
			return;
		}
		if ( in_array( $post->post_type, self::global_types(), true ) ) {
			if ( 'publish' === $post->post_status ) {
				SLC_Debug::log( 'purge', $post->post_type . ' ' . $post_id . ' changed, clearing all pages' );
				self::queue_purge_all();
			}
			return;
		}
		$type = get_post_type_object( $post->post_type );
		if ( ! $type || ! $type->public ) {
			return;
		}
		self::$done[ $post_id ] = true;
		SLC_Debug::log( 'purge', 'post ' . $post_id . ' (' . $post->post_type . ') changed, clearing related pages' );

		$single = array();
		$paged  = array( home_url( '/' ) );

		$link = get_permalink( $post );
		if ( $link ) {
			$single[] = $link;
		}

		$posts_page = (int) get_option( 'page_for_posts' );
		if ( $posts_page ) {
			$paged[] = get_permalink( $posts_page );
		}
		$archive = get_post_type_archive_link( $post->post_type );
		if ( $archive ) {
			$paged[] = $archive;
		}
		foreach ( get_object_taxonomies( $post->post_type, 'objects' ) as $tax ) {
			if ( ! $tax->public ) {
				continue;
			}
			$terms = wp_get_object_terms( $post->ID, $tax->name );
			if ( is_wp_error( $terms ) ) {
				continue;
			}
			foreach ( $terms as $term ) {
				$term_link = get_term_link( $term );
				if ( ! is_wp_error( $term_link ) ) {
					$paged[] = $term_link;
				}
			}
		}
		$paged[] = get_author_posts_url( $post->post_author );

		// Archives worth warming again (home, posts page, post type archive, terms, author). Date archives are left to the first visitor.
		$rewarm = array_slice( array_values( array_unique( array_filter( $paged ) ) ), 0, max( 0, (int) apply_filters( 'slc_rewarm_archives_limit', 12 ) ) );

		$ts    = strtotime( $post->post_date );
		$year  = (int) gmdate( 'Y', $ts );
		$month = (int) gmdate( 'n', $ts );
		$day   = (int) gmdate( 'j', $ts );
		$paged[] = get_year_link( $year );
		$paged[] = get_month_link( $year, $month );
		$paged[] = get_day_link( $year, $month, $day );

		foreach ( $single as $url ) {
			SLC_Cache::delete_url( $url );
		}
		foreach ( array_unique( array_filter( $paged ) ) as $url ) {
			SLC_Cache::delete_url( $url, true );
		}

		if ( ! in_array( $post->post_status, array( 'draft', 'auto-draft', 'pending', 'future', 'inherit' ), true ) ) {
			self::purge_always();
		}
		SLC_Cloudflare::queue_tags( array( 'post:' . (int) $post->ID ) ); // Every page that shows this post, whatever its address.

		// Warm the pages we just cleared: the post itself first, then the archives that list it.
		if ( 'publish' === $post->post_status && SLC_Settings::get( 'cache_preload' ) ) {
			SLC_Preload::enqueue( array_merge( $single, array( home_url( '/' ) ), $rewarm ) );
		}
	}

	public static function on_insert_comment( $comment_id, $comment ) {
		if ( $comment && 1 === (int) $comment->comment_approved ) {
			self::purge_post( (int) $comment->comment_post_ID );
		}
	}

	/** Kept for code that still calls it; the hook now uses on_insert_comment(). */
	public static function on_comment_post( $comment_id, $approved ) {
		if ( 1 === (int) $approved ) {
			$comment = get_comment( $comment_id );
			if ( $comment ) {
				self::purge_post( (int) $comment->comment_post_ID );
			}
		}
	}

	public static function on_comment_status( $new_status, $old_status, $comment ) {
		if ( ( 'approved' === $new_status || 'approved' === $old_status ) && $comment ) {
			self::purge_post( (int) $comment->comment_post_ID );
		}
	}

	public static function on_term( $term_id, $tt_id, $taxonomy ) {
		$link = get_term_link( (int) $term_id, $taxonomy );
		$warm = array( home_url( '/' ) );
		if ( ! is_wp_error( $link ) ) {
			SLC_Cache::delete_url( $link, true );
			$warm[] = $link; // A deleted term has no link any more, so only the home page is warmed then.
		}
		SLC_Cache::delete_url( home_url( '/' ), true );
		self::purge_always();
		SLC_Cloudflare::queue_tags( array( 'term:' . (int) $term_id ) );
		if ( SLC_Settings::get( 'cache_preload' ) ) {
			SLC_Preload::enqueue( $warm );
		}
	}
}
