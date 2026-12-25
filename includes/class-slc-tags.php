<?php
/**
 * Cache-Tag response headers (setting "cf_cache_tags", Cloudflare tab).
 *
 * Every page that Speedlane builds or sends from PHP carries a Cache-Tag header, so Cloudflare can later purge
 * "everything that shows post 12" with one call, whatever URL variants it stored. The tag names are the same
 * ones the REST API, WP-CLI and the purge form already know:
 *
 *   post:ID    the post itself, and every page that lists it (home, archives, related lists)
 *   term:ID    a category, tag or other term the post has, or the term archive that is shown
 *   type:name  the post type of the page (also its archive and the posts page)
 *   author:ID  the author of the post, or the author archive that is shown
 *   home       the front page and the posts page
 *   site       every page of this site (handy when several sites share one Cloudflare zone)
 *
 * Apache and Nginx send the saved file without PHP and cannot add a different header per page. So the tags are
 * also saved at the very end of each page file as an HTML comment, and the web server rules hand requests that
 * come through Cloudflare (they carry a CF-Ray header) to PHP, which reads the comment back and sends the header.
 * Those requests only happen when Cloudflare does not have the page (first visit, expiry, purge).
 *
 * Filters: slc_cache_tags (array of tags, before the prefix is added), slc_cache_tags_max (default 60).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SLC_Tags {

	const MARK      = 'slc-tags:';
	const MAX_BYTES = 2000;  // Cloudflare accepts 16 KB; this leaves room for other plugins' tags.
	const TAIL      = 3072;  // Bytes read from the end of a page file to find the comment.

	/** @var string[]|null Tags of the page being built (without prefix), null before start(). */
	private static $current = null;

	public static function enabled() {
		return (bool) SLC_Settings::get( 'cf_cache_tags' );
	}

	/** Optional text put in front of every tag, so several sites on one Cloudflare zone do not clash. */
	public static function prefix() {
		return self::clean_prefix( (string) SLC_Settings::get( 'cf_tag_prefix' ) );
	}

	public static function clean_prefix( $prefix ) {
		return substr( preg_replace( '/[^A-Za-z0-9_.\-]/', '', (string) $prefix ), 0, 20 );
	}

	/** One tag as Cloudflare accepts it: no spaces, no commas, plain characters, not too long. */
	private static function clean_tag( $tag ) {
		$tag = preg_replace( '/[^A-Za-z0-9:_.\-]/', '', (string) $tag );
		$tag = str_replace( '--', '-', $tag ); // A double hyphen must never end up inside the HTML comment.
		return substr( $tag, 0, 100 );
	}

	/** Add the prefix to a tag name ("post:12" becomes "shop-post:12"). Used for sending and for purging. */
	public static function with_prefix( $tag ) {
		$tag = self::clean_tag( $tag );
		return '' === $tag ? '' : self::prefix() . $tag;
	}

	/**
	 * Called when WordPress starts building a page that will be saved (template_redirect, the main query is
	 * known): works out the tags and sends the header.
	 */
	public static function start() {
		self::$current = null;
		if ( ! self::enabled() ) {
			return;
		}
		try {
			self::$current = self::collect();
		} catch ( \Throwable $e ) {
			self::$current = null;
			SLC_Debug::log( 'error', 'Cache-Tag could not be worked out: ' . $e->getMessage() );
			return;
		}
		if ( ! headers_sent() ) {
			self::send( self::$current );
		}
	}

	/** The HTML comment saved at the end of the page file ('' when there is nothing to save). */
	public static function comment() {
		if ( ! self::enabled() || ! self::$current ) {
			return '';
		}
		$keep = array();
		$size = 0;
		foreach ( self::$current as $tag ) {
			$size += strlen( $tag ) + 1;
			if ( $size > self::MAX_BYTES ) {
				break; // Same limit as the header, so the comment always fits in the part of the file that is read back.
			}
			$keep[] = $tag;
		}
		return "\n<!-- " . self::MARK . ' ' . implode( ',', $keep ) . ' -->';
	}

	/** Send the header for tags without prefix. A header another plugin already sent is kept, not replaced. */
	private static function send( array $tags ) {
		$value = self::header_value( $tags );
		if ( '' !== $value && ! headers_sent() ) {
			header( 'Cache-Tag: ' . $value, false );
		}
	}

	/** "prefix-post:12,prefix-type:post" within the size limit (the first tags are the most important). */
	private static function header_value( array $tags ) {
		$out  = array();
		$size = 0;
		foreach ( $tags as $tag ) {
			$full = self::with_prefix( $tag );
			if ( '' === $full ) {
				continue;
			}
			$size += strlen( $full ) + 1;
			if ( $size > self::MAX_BYTES ) {
				break;
			}
			$out[] = $full;
		}
		return implode( ',', $out );
	}

	/**
	 * PHP fallback: the page file is sent by serve(). Read the tags from the end of the file and send them.
	 * Never fails loudly, and costs one small read.
	 */
	public static function send_for_file( $file ) {
		if ( ! self::enabled() || headers_sent() ) {
			return;
		}
		try {
			self::send( self::read_from_file( $file ) );
		} catch ( \Throwable $e ) {
			return;
		}
	}

	/** Tags (without prefix) saved at the end of a page file. */
	public static function read_from_file( $file ) {
		$size = is_file( $file ) ? (int) filesize( $file ) : 0;
		if ( $size < 1 ) {
			return array();
		}
		$h = @fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
		if ( ! $h ) {
			return array();
		}
		if ( $size > self::TAIL ) {
			fseek( $h, -self::TAIL, SEEK_END );
		}
		$tail = (string) stream_get_contents( $h );
		fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! preg_match_all( '/<!-- ' . preg_quote( self::MARK, '/' ) . ' ([A-Za-z0-9:_.,\-]+) -->/', $tail, $m ) ) {
			return array();
		}
		$last = end( $m[1] );
		return $last ? array_values( array_filter( explode( ',', $last ), 'strlen' ) ) : array();
	}

	/** The tags of the page that is being built. Needs the main query, so it runs at template_redirect. */
	public static function collect() {
		global $wp_query;
		$max  = max( 1, (int) apply_filters( 'slc_cache_tags_max', 60 ) );
		$tags = array();

		if ( is_front_page() || is_home() ) {
			$tags[] = 'home';
		}

		if ( is_singular() ) {
			$post = get_queried_object();
			if ( $post instanceof WP_Post ) {
				$tags[] = 'post:' . (int) $post->ID;
				$tags[] = 'type:' . $post->post_type;
				if ( $post->post_author ) {
					$tags[] = 'author:' . (int) $post->post_author;
				}
				foreach ( get_object_taxonomies( $post->post_type, 'objects' ) as $tax ) {
					if ( empty( $tax->public ) ) {
						continue;
					}
					$terms = get_the_terms( $post, $tax->name );
					if ( is_array( $terms ) ) {
						foreach ( array_slice( $terms, 0, 20 ) as $term ) {
							$tags[] = 'term:' . (int) $term->term_id;
						}
					}
				}
			}
		} elseif ( is_category() || is_tag() || is_tax() ) {
			$term = get_queried_object();
			if ( $term instanceof WP_Term ) {
				$tags[] = 'term:' . (int) $term->term_id;
			}
		} elseif ( is_post_type_archive() ) {
			$type = get_query_var( 'post_type' );
			$type = is_array( $type ) ? reset( $type ) : $type;
			if ( is_string( $type ) && '' !== $type ) {
				$tags[] = 'type:' . $type;
			}
		} elseif ( is_author() ) {
			$tags[] = 'author:' . (int) get_queried_object_id();
		}

		if ( is_home() ) {
			$tags[] = 'type:post'; // The posts page lists posts.
		}

		// A page that lists posts is tagged with each of them, so editing one post purges every list that shows it.
		if ( ! is_singular() && $wp_query instanceof WP_Query && ! empty( $wp_query->posts ) ) {
			foreach ( array_slice( $wp_query->posts, 0, 30 ) as $p ) {
				if ( $p instanceof WP_Post ) {
					$tags[] = 'post:' . (int) $p->ID;
				}
			}
		}

		$tags[] = 'site';

		$tags  = (array) apply_filters( 'slc_cache_tags', $tags );
		$clean = array();
		foreach ( $tags as $tag ) {
			$tag = self::clean_tag( $tag );
			if ( '' !== $tag ) {
				$clean[ $tag ] = true;
			}
		}
		return array_slice( array_keys( $clean ), 0, $max );
	}
}
