<?php
defined( 'ABSPATH' ) || exit;

/**
 * Nginx rules. Nginx does not read .htaccess, so the same decisions the .htaccess block makes are
 * written as configuration to paste into the site's server { } block:
 *
 *  - a page is sent straight from disk only for a plain GET of a URL that ends with "/", with no
 *    query string (or only ignored tracking parameters), no login / cart / comment cookie, no
 *    excluded user agent and not Speedlane's own background refresh;
 *  - https and http visitors get their own copy (index-https.html), with the same trust rules for
 *    X-Forwarded-Proto as the Apache block;
 *  - everything else goes to WordPress, and the PHP fallback of the plugin still decides.
 *
 * Only core directives (set, if, try_files, add_header) are used, so the pages block works in the
 * server { } block of any Nginx build, also through panels that only allow "additional directives".
 */
class SLC_Nginx {

	const NAMED = '@slc_php';

	/** Why no rules can be made, or false. */
	public static function problem() {
		if ( ! SLC_Settings::get( 'cache_enabled' ) ) {
			return 'The page cache is off, so there is nothing to serve. Turn it on in the Cache section.';
		}
		$rel = SLC_Htaccess::pages_rel_path();
		if ( false === $rel ) {
			return 'The cache folder is not inside the document root of this site, so Nginx cannot send the saved pages from there. The slower but safe route keeps working.';
		}
		if ( 1 !== preg_match( '#^/[A-Za-z0-9_\-./]+$#', $rel ) ) {
			return 'The path of the cache folder (' . $rel . ') has characters that are not safe in an Nginx rule. The slower but safe route keeps working.';
		}
		return false;
	}

	/** Quote a value for an Nginx configuration file. */
	private static function q( $value ) {
		return '"' . str_replace( array( '\\"', '"' ), array( '', '' ), (string) $value ) . '"';
	}

	/** The rules that serve saved pages (put inside server { }, in place of the existing "location /"). */
	public static function pages_block() {
		if ( self::problem() ) {
			return '';
		}
		$rel     = SLC_Htaccess::pages_rel_path();
		$cookies = SLC_Htaccess::cookie_patterns();
		$agents  = SLC_Htaccess::agent_patterns();
		$mobile  = SLC_Htaccess::mobile_patterns();
		$gz      = SLC_Cache::precompress_enabled() && in_array( 'gzip', SLC_Cache::available_encodings(), true );
		$host    = (string) wp_parse_url( home_url(), PHP_URL_HOST );

		$l   = array();
		$l[] = '# BEGIN Speedlane Cache (Nginx rules for ' . $host . ')';
		$l[] = '# Put this inside the server { } block of this site, in place of the existing "location / { ... }".';
		$l[] = '# Then check and reload:  nginx -t && systemctl reload nginx';
		$l[] = '# Member copies are only ever sent by PHP, after it has checked who is logged in.';
		$l[] = 'location ~* ^' . str_replace( '.', '\\.', $rel ) . '/.*\\.r-[^/]*\\.html {';
		$l[] = '    deny all;';
		$l[] = '}';
		$l[] = '';
		$l[] = 'location / {';
		$l[] = '    # 1. Only a plain GET of a URL ending in "/" may be answered from disk.';
		$l[] = '    set $slc_skip "";';
		$l[] = '    if ($request_method != GET) { set $slc_skip 1; }';
		$l[] = '    if ($http_x_slc_refresh != "") { set $slc_skip 1; }';
		if ( SLC_Tags::enabled() ) {
			$l[] = '    if ($http_cf_ray != "") { set $slc_skip 1; } # Cloudflare requests go to PHP, which adds the Cache-Tag header.';
		}
		$l[] = '    if ($uri !~ "/$") { set $slc_skip 1; }';
		$l[] = '    if ($query_string !~* ' . self::q( SLC_Htaccess::query_regex() ) . ') { set $slc_skip 1; }';
		$l[] = '    if ($http_cookie ~* ' . self::q( '(' . implode( '|', $cookies ) . ')' ) . ') { set $slc_skip 1; }';
		if ( $agents ) {
			$l[] = '    if ($http_user_agent ~* ' . self::q( '(' . implode( '|', $agents ) . ')' ) . ') { set $slc_skip 1; }';
		}
		$l[] = '';
		$l[] = '    # 2. https and http visitors have separate copies.';
		$l[] = '    set $slc_ssl "";';
		$l[] = '    if ($https = on) { set $slc_ssl "-https"; }';
		if ( SLC_Cache::trusts_forwarded_proto() ) {
			$l[] = '    if ($http_x_forwarded_proto ~* https) { set $slc_ssl "-https"; }';
		} else {
			$l[] = '    # X-Forwarded-Proto is only believed from a private / local address (your proxy).';
			$l[] = '    set $slc_proxy "";';
			$l[] = '    if ($http_x_forwarded_proto ~* https) { set $slc_proxy "a"; }';
			$l[] = '    if ($remote_addr ~ ' . self::q( SLC_Htaccess::private_addr_regex() ) . ') { set $slc_proxy "${slc_proxy}b"; }';
			$l[] = '    if ($slc_proxy = ab) { set $slc_ssl "-https"; }';
		}
		$l[] = '';
		if ( $mobile ) {
			$l[] = '    # 3. Phones have their own copy (index.mobile.html), chosen with the same word list PHP uses.';
			$l[] = '    set $slc_dev "";';
			$l[] = '    if ($http_user_agent ~* ' . self::q( '(' . implode( '|', $mobile ) . ')' ) . ') { set $slc_dev ".mobile"; }';
			$l[] = '';
			$l[] = '    # 4. The saved page. A missing file falls through to WordPress.';
			$l[] = '    set $slc_file ' . self::q( $rel . '/${http_host}${uri}index${slc_ssl}${slc_dev}.html' ) . ';';
		} else {
			$l[] = '    # 3. The saved page. A missing file falls through to WordPress.';
			$l[] = '    set $slc_file ' . self::q( $rel . '/${http_host}${uri}index${slc_ssl}.html' ) . ';';
		}
		$l[] = '    if ($slc_skip) { set $slc_file "/slc-not-cached"; }';
		if ( $gz ) {
			$l[] = '';
			$l[] = '    # Sends index.html.gz instead of index.html to browsers that accept gzip (needs ngx_http_gzip_static_module,';
			$l[] = '    # present in most builds). If "nginx -t" does not know this directive, delete these two lines.';
			$l[] = '    gzip_static on;';
			$l[] = '    gzip_vary on;';
			$l[] = '    # With the ngx_brotli module you can add "brotli_static on;" for the .br copies.';
		}
		$l[] = '';
		$l[] = '    add_header X-Speedlane-Cache "HIT" always;';
		if ( $mobile ) {
			$l[] = '    add_header Vary "User-Agent" always;';
		}
		$l[] = '    try_files $slc_file ' . self::NAMED . ';';
		$l[] = '}';
		$l[] = '';
		$l[] = '# Everything that is not a saved page goes to WordPress as before.';
		$l[] = 'location ' . self::NAMED . ' {';
		$l[] = '    try_files $uri $uri/ /index.php?$args;';
		$l[] = '}';
		$l[] = '# END Speedlane Cache';
		return implode( "\n", $l );
	}

	/** Optional rules: compression, browser caching, WebP / AVIF. Empty when none of them is switched on. */
	public static function static_block() {
		if ( self::problem() ) {
			return '';
		}
		$formats = SLC_Images::rule_formats();
		$cache   = (bool) SLC_Settings::get( 'browser_cache' );
		$gzip    = (bool) SLC_Settings::get( 'gzip' );
		if ( ! $formats && ! $cache && ! $gzip ) {
			return '';
		}
		$rel  = SLC_Htaccess::pages_rel_path();
		$base = preg_replace( '#/pages$#', '', $rel );

		$l   = array();
		$l[] = '# BEGIN Speedlane Cache (optional Nginx rules)';
		$l[] = '# Inside the same server { } block. They need the "location ' . self::NAMED . '" from the first part.';
		$l[] = '# If your site already has "location ~* \.(jpg|css|js ...)" blocks, merge these lines into them instead:';
		$l[] = '# Nginx uses the first matching regular-expression location only.';
		if ( $gzip ) {
			$l[] = '';
			$l[] = 'gzip on;';
			$l[] = 'gzip_vary on;';
			$l[] = 'gzip_comp_level 5;';
			$l[] = 'gzip_min_length 256;';
			$l[] = 'gzip_types text/plain text/xml text/css text/javascript application/javascript application/x-javascript application/json application/xml application/rss+xml application/xhtml+xml image/svg+xml font/ttf font/otf application/vnd.ms-fontobject;';
		}
		if ( $cache ) {
			if ( $base && 1 === preg_match( '#^/[A-Za-z0-9_\-./]+$#', $base ) ) {
				$l[] = '';
				$l[] = '# Files in the Speedlane min and fonts folders are named after a hash of their content: cache them for good.';
				$l[] = 'location ~* ^' . str_replace( '.', '\.', $base ) . '/(?:min/|fonts/[^/]+\.(?:woff2?|ttf|otf)$) {';
				$l[] = '    add_header Cache-Control "public, max-age=31536000, immutable";';
				$l[] = '    try_files $uri ' . self::NAMED . ';';
				$l[] = '}';
			}
		}
		if ( $formats ) {
			$l[] = '';
			$l[] = '# WebP / AVIF: photo.jpg.webp and photo.jpg.avif (made by Speedlane) are sent when the browser accepts them.';
			$l[] = '# AVIF needs "image/avif avif;" in mime.types (included since Nginx 1.21.7).';
			$l[] = 'location ~* \.(?:jpe?g|png)$ {';
			$try = array();
			foreach ( $formats as $fmt ) { // AVIF first: it is the smaller one.
				$l[]   = '    set $slc_' . $fmt . ' ".slc-none";';
				$try[] = '$uri$slc_' . $fmt;
			}
			foreach ( $formats as $fmt ) {
				$l[] = '    if ($http_accept ~ "image/' . $fmt . '") { set $slc_' . $fmt . ' ".' . $fmt . '"; }';
			}
			$l[] = '    add_header Vary Accept;';
			if ( $cache ) {
				$l[] = '    add_header Cache-Control "public, max-age=31536000";';
			}
			$l[] = '    try_files ' . implode( ' ', $try ) . ' $uri ' . self::NAMED . ';';
			$l[] = '}';
		}
		if ( $cache ) {
			$types = ( $formats ? '' : 'jpe?g|png|' ) . 'gif|webp|avif|svg|ico|woff2?|ttf|otf|mp4|webm';
			$l[]   = '';
			$l[]   = 'location ~* \.(?:' . $types . ')$ {';
			$l[]   = '    add_header Cache-Control "public, max-age=31536000";';
			$l[]   = '    try_files $uri ' . self::NAMED . ';';
			$l[]   = '}';
			$l[]   = '';
			$l[]   = 'location ~* \.(?:css|js)$ {';
			$l[]   = '    add_header Cache-Control "public, max-age=2592000";';
			$l[]   = '    try_files $uri ' . self::NAMED . ';';
			$l[]   = '}';
		}
		$l[] = '# END Speedlane Cache (optional Nginx rules)';
		return implode( "\n", $l );
	}
}
