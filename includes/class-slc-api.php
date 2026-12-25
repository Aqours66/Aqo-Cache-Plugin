<?php
defined( 'ABSPATH' ) || exit;

/**
 * Shared purge helpers: the one place that clears pages by address, path prefix or tag (and Cloudflare with them).
 * Used by WP-CLI (wp speedlane clear) and by the Cloudflare tab's "purge by prefix / tag". The old deploy-hook
 * REST API (token, /purge, /refresh, /preload, /status) was removed in 1.47.0.
 */
class SLC_API {

	/** REST namespace. The safety net (SLC_Guard) reports from browsers to /guard in it. */
	const NS = 'speedlane/v1';

	/** A list from an array or from text separated by commas / spaces / new lines. */
	public static function list_param( $value ) {
		if ( is_string( $value ) ) {
			$value = preg_split( '/[\s,]+/', trim( $value ) );
		}
		$out = array();
		foreach ( is_array( $value ) ? $value : array() as $v ) {
			if ( is_scalar( $v ) && '' !== trim( (string) $v ) ) {
				$out[] = trim( (string) $v );
			}
		}
		return array_values( array_unique( $out ) );
	}

	/* ------------------------------------------------------------------
	 * Purging (shared by REST, WP-CLI and the admin screen)
	 * ------------------------------------------------------------------ */

	/** An address of this site (a path like "/about/" or a full URL), or false. */
	public static function own_url( $input ) {
		$input = trim( (string) $input );
		if ( '' === $input ) {
			return false;
		}
		$url  = preg_match( '#^https?://#i', $input ) ? $input : home_url( '/' . ltrim( $input, '/' ) );
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$home = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		return '' !== $host && $host === $home ? $url : false;
	}

	/** The path of a prefix given as a path or a full URL of this site, or false. */
	public static function own_path( $input ) {
		$input = trim( (string) $input );
		if ( preg_match( '#^https?://#i', $input ) ) {
			$url = self::own_url( $input );
			if ( ! $url ) {
				return false;
			}
			$input = (string) wp_parse_url( $url, PHP_URL_PATH );
		}
		if ( '' === $input ) {
			return false;
		}
		$trimmed = trim( $input, '/' );
		return '' === $trimmed ? '/' : '/' . $trimmed . '/'; // "/" stays "/" (the whole site), not "//".
	}

	/**
	 * Clear pages. Keys of $a (all optional):
	 *   scope            "pages" (every cached page) or "all" (pages and minified files). Default when nothing
	 *                    else is given: "pages".
	 *   urls             exact pages of this site
	 *   prefix           paths: "/blog/" clears /blog/, /blog/x/, /blog/page/2/ ...
	 *   tags             post:ID  term:ID  type:post_type  author:ID  home  (resolved from WordPress, not from
	 *                    what each page happens to show)
	 *   cloudflare_tags  Cache-Tag values to purge at Cloudflare only
	 *   cloudflare       false = leave Cloudflare alone (default true: it follows, as always)
	 *   preload          warm the cleared pages again (default: the preload setting)
	 * Returns array( ok, actions, ignored, cloudflare, preload_queued ).
	 */
	public static function run_purge( array $a ) {
		$a += array(
			'scope'           => '',
			'urls'            => array(),
			'prefix'          => array(),
			'tags'            => array(),
			'cloudflare_tags' => array(),
			'cloudflare'      => true,
			'preload'         => null,
		);
		$actions  = array();
		$ignored  = array();
		$warm     = array();
		$started  = time();
		$targeted = $a['urls'] || $a['prefix'] || $a['tags'] || $a['cloudflare_tags'];
		$preload  = null === $a['preload'] ? (bool) SLC_Settings::get( 'cache_preload' ) : (bool) $a['preload'];
		$preload  = $preload && SLC_Settings::get( 'cache_enabled' );

		if ( '' !== $a['scope'] && ! in_array( $a['scope'], array( 'pages', 'all' ), true ) ) {
			$ignored[]  = 'scope ' . $a['scope'] . ' (use pages or all)';
			$a['scope'] = '';
		}
		if ( ! $a['cloudflare'] ) {
			SLC_Cloudflare::suspend( true );
		}

		if ( 'all' === $a['scope'] ) {
			SLC_Cache::clear_min();
			$actions[] = 'cleared all pages and the minified files';
		} elseif ( 'pages' === $a['scope'] || ( ! $targeted && ! $ignored ) ) {
			SLC_Cache::clear_pages();
			$actions[] = 'cleared all pages';
		}
		if ( $actions && $preload ) {
			SLC_Preload::start();
			$actions[] = 'preload started';
		}

		foreach ( $a['urls'] as $input ) {
			$url = self::own_url( $input );
			if ( ! $url ) {
				$ignored[] = 'url ' . $input;
				continue;
			}
			SLC_Cache::delete_url( $url );
			$warm[]    = $url;
			$actions[] = 'cleared ' . $url;
		}

		foreach ( $a['prefix'] as $input ) {
			$path = self::own_path( $input );
			if ( ! $path ) {
				$ignored[] = 'prefix ' . $input;
			} elseif ( '/' === $path ) {
				SLC_Cache::clear_pages();
				$actions[] = 'cleared all pages (prefix "/")';
			} else {
				$n = SLC_Cache::delete_prefix( $path );
				if ( false === $n ) {
					$ignored[] = 'prefix ' . $input;
				} else {
					$actions[] = 'cleared ' . $path . ' (' . $n . ' pages)';
				}
			}
		}

		foreach ( $a['tags'] as $tag ) {
			if ( self::purge_tag( $tag, $warm ) ) {
				SLC_Cloudflare::queue_tags( array( trim( (string) $tag ) ) ); // Only when Cache-Tag headers are on; the purge below sends it.
				$actions[] = 'cleared tag ' . $tag;
			} else {
				$ignored[] = 'tag ' . $tag . ' (not found, or not one of post:ID, term:ID, type:name, author:ID, home)';
			}
		}

		$cf = null;
		if ( $a['cloudflare'] ) {
			if ( $a['cloudflare_tags'] ) {
				if ( SLC_Cloudflare::ready() ) {
					SLC_Cloudflare::purge_tags( $a['cloudflare_tags'] );
					$actions[] = 'purged ' . count( $a['cloudflare_tags'] ) . ' Cloudflare tag(s)';
				} else {
					$ignored[] = 'cloudflare_tags (Cloudflare is not switched on and set up)';
				}
			}
			SLC_Cloudflare::flush( false ); // Send what the clearing queued now, so the answer can say how it went.
			$last = SLC_Cloudflare::last();
			if ( $last && (int) $last['time'] >= $started ) {
				$cf = array( 'ok' => ! empty( $last['ok'] ), 'what' => $last['what'], 'message' => $last['msg'] );
			}
		} else {
			SLC_Cloudflare::suspend( false );
		}

		if ( $warm && $preload ) {
			SLC_Preload::enqueue( $warm );
		}

		return array(
			'ok'             => $actions || ! $ignored,
			'actions'        => $actions,
			'ignored'        => $ignored,
			'cloudflare'     => $cf,
			'preload_queued' => SLC_Preload::remaining(),
		);
	}

	/**
	 * Clear the pages that belong to one tag. $warm collects URLs to warm again. Returns false for a tag that
	 * is unknown, or whose post, term or type does not exist.
	 */
	private static function purge_tag( $tag, array &$warm ) {
		if ( 1 !== preg_match( '/^([a-z_]+)(?::([A-Za-z0-9_.\-]+))?$/', trim( (string) $tag ), $m ) ) {
			return false;
		}
		$kind = strtolower( $m[1] );
		$val  = isset( $m[2] ) ? $m[2] : '';
		$cap  = max( 1, (int) apply_filters( 'slc_api_tag_limit', 500 ) );
		$ids  = array();
		$urls = array();
		$home = home_url( '/' );

		if ( 'post' === $kind ) {
			if ( ! ctype_digit( $val ) || ! get_post( (int) $val ) ) {
				return false;
			}
			SLC_Purge::purge_post( (int) $val ); // The post, its archives, terms and author, and warms them again.
			return true;
		}
		if ( 'home' === $kind && '' === $val ) {
			SLC_Cache::delete_url( $home, true );
			$posts_page = (int) get_option( 'page_for_posts' );
			if ( $posts_page ) {
				SLC_Cache::delete_url( get_permalink( $posts_page ), true );
			}
			$warm[] = $home;
			return true;
		}
		if ( 'term' === $kind && ctype_digit( $val ) ) {
			$term = get_term( (int) $val );
			if ( ! $term || is_wp_error( $term ) ) {
				return false;
			}
			$link = get_term_link( $term );
			if ( ! is_wp_error( $link ) ) {
				SLC_Cache::delete_url( $link, true );
				$warm[] = $link;
			}
			$ids = get_posts(
				array(
					'post_type'        => 'any',
					'post_status'      => 'publish',
					'posts_per_page'   => $cap,
					'fields'           => 'ids',
					'no_found_rows'    => true,
					'suppress_filters' => true,
					'tax_query'        => array( array( 'taxonomy' => $term->taxonomy, 'field' => 'term_id', 'terms' => (int) $val ) ), // phpcs:ignore WordPress.DB.SlowDBQuery
				)
			);
		} elseif ( 'type' === $kind && '' !== $val && post_type_exists( $val ) ) {
			$archive = get_post_type_archive_link( $val );
			if ( $archive ) {
				SLC_Cache::delete_url( $archive, true );
				$warm[] = $archive;
			}
			$ids = get_posts(
				array(
					'post_type'        => $val,
					'post_status'      => 'publish',
					'posts_per_page'   => $cap,
					'fields'           => 'ids',
					'no_found_rows'    => true,
					'suppress_filters' => true,
				)
			);
		} elseif ( 'author' === $kind && ctype_digit( $val ) ) {
			$author = get_author_posts_url( (int) $val );
			if ( ! $author ) {
				return false;
			}
			SLC_Cache::delete_url( $author, true );
			$warm[] = $author;
			$ids    = get_posts(
				array(
					'post_type'        => 'any',
					'post_status'      => 'publish',
					'author'           => (int) $val,
					'posts_per_page'   => $cap,
					'fields'           => 'ids',
					'no_found_rows'    => true,
					'suppress_filters' => true,
				)
			);
		} else {
			return false;
		}
		if ( count( $ids ) >= $cap ) {
			SLC_Cache::clear_pages(); // The list may be cut off: clearing everything is better than leaving old pages.
			return true;
		}
		foreach ( $ids as $id ) {
			$link = get_permalink( $id );
			if ( $link ) {
				$urls[] = $link;
			}
		}
		foreach ( $urls as $url ) {
			SLC_Cache::delete_url( $url );
		}
		$warm = array_merge( $warm, array_slice( $urls, 0, 50 ) );
		return true;
	}
}
