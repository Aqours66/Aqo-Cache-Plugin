<?php
defined( 'ABSPATH' ) || exit;

/**
 * Cloudflare cache purge.
 *
 * Whenever Speedlane deletes cached pages (post saved, comment, menu, "Clear pages" button...) the same
 * pages are purged from Cloudflare's edge, so visitors never get a stale copy from Cloudflare.
 *
 *  - Pages cleared one by one  -> purge those URLs (Smart mode) or everything (Everything mode).
 *  - All pages cleared         -> purge everything.
 *
 * Credentials can be saved in Speedlane Cache -> Cloudflare, or fixed in wp-config.php with
 * SLC_CF_API_TOKEN (or SLC_CF_EMAIL + SLC_CF_API_KEY) and SLC_CF_ZONE_ID.
 */
class SLC_Cloudflare {

	const API     = 'https://api.cloudflare.com/client/v4';
	const LAST    = 'slc_cf_last';
	const MAX_URL = 120; // More changed URLs / prefixes than this in one request: purge everything instead.

	const RULE      = 'slc_cf_rule';
	const RULE_NAME = 'Speedlane Cache: cache HTML pages';
	const PHASE     = 'http_request_cache_settings';

	private static $urls       = array();
	private static $prefixes   = array();
	private static $tags       = array();
	private static $everything = false;
	private static $scheduled  = false;
	private static $suspended  = false;

	public static function boot() {
		add_action( 'slc_url_deleted', array( __CLASS__, 'on_url_deleted' ), 10, 2 );
		add_action( 'slc_pages_cleared', array( __CLASS__, 'on_pages_cleared' ) );
		add_action( 'slc_prefix_deleted', array( __CLASS__, 'on_prefix_deleted' ) );
	}

	/** While suspended, clearing pages does not touch Cloudflare (API / CLI option "no Cloudflare"). */
	public static function suspend( $on = true ) {
		self::$suspended = (bool) $on;
	}

	/* ------------------------------------------------------------------
	 * Credentials
	 * ------------------------------------------------------------------ */

	private static function auth_mode() {
		if ( defined( 'SLC_CF_API_TOKEN' ) && SLC_CF_API_TOKEN ) {
			return 'token';
		}
		if ( defined( 'SLC_CF_API_KEY' ) && SLC_CF_API_KEY ) {
			return 'key';
		}
		return 'key' === SLC_Settings::get( 'cf_auth' ) ? 'key' : 'token';
	}

	private static function token() {
		return defined( 'SLC_CF_API_TOKEN' ) && SLC_CF_API_TOKEN ? (string) SLC_CF_API_TOKEN : (string) SLC_Settings::get( 'cf_token' );
	}

	private static function email() {
		return defined( 'SLC_CF_EMAIL' ) && SLC_CF_EMAIL ? (string) SLC_CF_EMAIL : (string) SLC_Settings::get( 'cf_email' );
	}

	private static function key() {
		return defined( 'SLC_CF_API_KEY' ) && SLC_CF_API_KEY ? (string) SLC_CF_API_KEY : (string) SLC_Settings::get( 'cf_key' );
	}

	public static function zone() {
		return defined( 'SLC_CF_ZONE_ID' ) && SLC_CF_ZONE_ID ? (string) SLC_CF_ZONE_ID : (string) SLC_Settings::get( 'cf_zone' );
	}

	/** True when credentials are present (the on/off switch is checked separately). */
	public static function has_credentials() {
		if ( 'token' === self::auth_mode() ) {
			return '' !== self::token();
		}
		return '' !== self::email() && '' !== self::key();
	}

	public static function from_constants() {
		return defined( 'SLC_CF_API_TOKEN' ) || defined( 'SLC_CF_API_KEY' ) || defined( 'SLC_CF_ZONE_ID' );
	}

	public static function enabled() {
		return (bool) SLC_Settings::get( 'cf_enabled' );
	}

	/** Switched on and fully configured. */
	public static function ready() {
		return self::enabled() && self::has_credentials() && '' !== self::zone();
	}

	/** Last purge or test: array( time, ok, what, msg ), or empty. */
	public static function last() {
		$last = get_option( self::LAST );
		return is_array( $last ) ? $last : array();
	}

	private static function remember( $ok, $what, $msg ) {
		update_option(
			self::LAST,
			array(
				'time' => time(),
				'ok'   => (bool) $ok,
				'what' => (string) $what,
				'msg'  => (string) $msg,
			),
			false
		);
		SLC_Debug::log( 'purge', 'Cloudflare ' . $what . ': ' . ( $ok ? 'ok' : 'FAILED' ) . ' - ' . $msg );
	}

	/* ------------------------------------------------------------------
	 * API
	 * ------------------------------------------------------------------ */

	/**
	 * Call the Cloudflare API. Returns array( ok (bool), result (mixed), error (string), HTTP status (int) ).
	 */
	private static function request( $method, $path, $body = null ) {
		$headers = array( 'Content-Type' => 'application/json' );
		if ( 'token' === self::auth_mode() ) {
			$headers['Authorization'] = 'Bearer ' . self::token();
		} else {
			$headers['X-Auth-Email'] = self::email();
			$headers['X-Auth-Key']   = self::key();
		}
		$args = array(
			'method'  => $method,
			'timeout' => 15,
			'headers' => $headers,
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		$res = wp_remote_request( self::API . $path, $args );
		if ( is_wp_error( $res ) ) {
			return array( false, null, 'Could not reach Cloudflare: ' . $res->get_error_message(), 0 );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$json = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $json ) ) {
			return array( false, null, 'Unexpected answer from Cloudflare (HTTP ' . $code . ').', $code );
		}
		if ( empty( $json['success'] ) ) {
			$msg = '';
			if ( ! empty( $json['errors'][0]['message'] ) ) {
				$msg = (string) $json['errors'][0]['message'];
				if ( ! empty( $json['errors'][0]['code'] ) ) {
					$msg .= ' (code ' . (int) $json['errors'][0]['code'] . ')';
				}
			}
			if ( '' === $msg ) {
				$msg = 'Cloudflare refused the request (HTTP ' . $code . ').';
			}
			if ( in_array( $code, array( 401, 403 ), true ) ) {
				$msg .= ' Check the token permissions: Zone > Cache Purge > Purge, and Zone > Zone > Read.';
			}
			return array( false, null, $msg, $code );
		}
		return array( true, isset( $json['result'] ) ? $json['result'] : null, '', $code );
	}

	/** Purge every cached file of the zone. */
	public static function purge_everything() {
		if ( ! self::has_credentials() || '' === self::zone() ) {
			return array( false, 'Cloudflare is not set up yet.' );
		}
		list( $ok, , $err ) = self::request( 'POST', '/zones/' . rawurlencode( self::zone() ) . '/purge_cache', array( 'purge_everything' => true ) );
		self::remember( $ok, 'purge everything', $ok ? 'Everything purged.' : $err );
		return array( $ok, $ok ? 'Everything purged.' : $err );
	}

	/** Purge specific URLs (sent in batches of 30, the lowest limit across plans). */
	public static function purge_urls( $urls ) {
		$urls = array_values( array_unique( array_filter( (array) $urls ) ) );
		if ( ! $urls ) {
			return array( true, 'Nothing to purge.' );
		}
		if ( ! self::has_credentials() || '' === self::zone() ) {
			return array( false, 'Cloudflare is not set up yet.' );
		}
		$batch = max( 1, (int) apply_filters( 'slc_cf_batch_size', 30 ) );
		$by_dev = self::cache_key_by_device();
		if ( $by_dev ) {
			// Cloudflare keeps one copy per device type, and a purge by URL only removes the copy named in the
			// request (header CF-Device-Type). So every URL is sent three times, and one batch holds a third as many URLs.
			$batch = max( 1, (int) floor( $batch / 3 ) );
		}
		$done = 0;
		foreach ( array_chunk( $urls, $batch ) as $chunk ) {
			$files = $chunk;
			if ( $by_dev ) {
				$files = array();
				foreach ( $chunk as $u ) {
					foreach ( array( 'desktop', 'mobile', 'tablet' ) as $dev ) {
						$files[] = array(
							'url'     => $u,
							'headers' => array( 'CF-Device-Type' => $dev ),
						);
					}
				}
			}
			list( $ok, , $err ) = self::request( 'POST', '/zones/' . rawurlencode( self::zone() ) . '/purge_cache', array( 'files' => $files ) );
			if ( ! $ok ) {
				self::remember( false, 'purge ' . count( $urls ) . ' URL(s)', $err );
				return array( false, $err );
			}
			$done += count( $chunk );
		}
		$msg = $done . ' URL' . ( 1 === $done ? '' : 's' ) . ' purged.';
		self::remember( true, 'purge ' . $done . ' URL(s)', $msg );
		return array( true, $msg );
	}

	/** Purge by a list of keys (prefixes or tags), 30 per request (the lowest limit across plans). */
	private static function purge_by( $field, array $values, $noun ) {
		$values = array_values( array_unique( array_filter( array_map( 'trim', $values ), 'strlen' ) ) );
		if ( ! $values ) {
			return array( true, 'Nothing to purge.' );
		}
		if ( ! self::has_credentials() || '' === self::zone() ) {
			return array( false, 'Cloudflare is not set up yet.' );
		}
		$done = 0;
		foreach ( array_chunk( $values, 30 ) as $chunk ) {
			list( $ok, , $err ) = self::request( 'POST', '/zones/' . rawurlencode( self::zone() ) . '/purge_cache', array( $field => $chunk ) );
			if ( ! $ok ) {
				self::remember( false, 'purge ' . count( $values ) . ' ' . $noun, $err );
				return array( false, $err );
			}
			$done += count( $chunk );
		}
		$msg = $done . ' ' . $noun . ' purged.';
		self::remember( true, 'purge ' . $done . ' ' . $noun, $msg );
		return array( true, $msg );
	}

	/**
	 * Purge everything below URL prefixes, written without the scheme: "example.com/blog/".
	 * Available on every Cloudflare plan since April 2025.
	 */
	public static function purge_prefixes( $prefixes ) {
		$clean = array();
		foreach ( (array) $prefixes as $p ) {
			$p = preg_replace( '#^https?://#i', '', trim( (string) $p ) );
			if ( '' !== $p ) {
				$clean[] = $p;
			}
		}
		return self::purge_by( 'prefixes', $clean, 'prefix(es)' );
	}

	/** Purge files that carry one of these Cache-Tag response header values (every plan since April 2025). */
	public static function purge_tags( $tags ) {
		$clean = array();
		foreach ( (array) $tags as $t ) {
			$t = preg_replace( '/[\s,]+/', '', (string) $t );
			if ( '' !== $t ) {
				$clean[] = $t;
			}
		}
		return self::purge_by( 'tags', $clean, 'tag(s)' );
	}

	/* ------------------------------------------------------------------
	 * Cache rule: let Cloudflare keep the HTML pages at its edge ("Cache Everything")
	 * ------------------------------------------------------------------ */

	/** Edge cache time in seconds (setting is in hours). */
	public static function edge_ttl() {
		return max( 60, min( 31536000, (int) SLC_Settings::get( 'cf_edge_ttl' ) * 3600 ) );
	}

	/** Cookie names (literal) that send a visitor to the origin. */
	public static function bypass_cookies() {
		$out = array( 'wordpress_logged_in_', 'wp-postpass_', 'comment_author_', 'woocommerce_items_in_cart', 'wp_woocommerce_session_' );
		foreach ( SLC_Settings::lines( 'cache_exclude_cookies' ) as $c ) {
			$c = preg_replace( '/[^A-Za-z0-9_.\-]/', '', (string) $c );
			if ( '' !== $c ) {
				$out[] = $c;
			}
		}
		return array_slice( array_values( array_unique( $out ) ), 0, 40 );
	}

	/** Path prefixes that always go to the origin: admin, login, REST, cron, plus the "Never cache these URLs" list. */
	public static function bypass_paths() {
		$base = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		$out  = array();
		foreach ( array( '/wp-admin', '/wp-login.php', '/wp-json', '/wp-cron.php', '/xmlrpc.php', '/wp-comments-post.php' ) as $p ) {
			$out[] = $base . $p;
		}
		foreach ( SLC_Settings::lines( 'cache_exclude_urls' ) as $line ) {
			$line = trim( (string) strtok( $line, '*' ) ); // "/shop/*/cart" is cut at the first star: excluding more is the safe side.
			if ( '' !== $line && '/' === $line[0] ) {
				$out[] = $base . $line;
			}
		}
		return array_slice( array_values( array_unique( $out ) ), 0, 60 );
	}

	/** Cloudflare rule expression: plain GETs of this site without a query string, except the excluded places and cookies. */
	public static function cache_rule_expression() {
		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$base = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		$q    = static function ( $s ) {
			return '"' . str_replace( array( '\\', '"' ), '', (string) $s ) . '"';
		};
		$p   = array();
		$p[] = 'http.host eq ' . $q( $host );
		$p[] = 'http.request.method eq "GET"';
		$p[] = 'http.request.uri.query eq ""';
		if ( '' !== $base ) {
			$p[] = 'starts_with(http.request.uri.path, ' . $q( $base . '/' ) . ')';
		}
		foreach ( self::bypass_paths() as $path ) {
			$p[] = 'not starts_with(http.request.uri.path, ' . $q( $path ) . ')';
		}
		foreach ( self::bypass_cookies() as $cookie ) {
			$p[] = 'not http.cookie contains ' . $q( $cookie );
		}
		return '(' . implode( ' and ', $p ) . ')';
	}

	/**
	 * With a separate phone copy, Cloudflare must keep its copies per device type too, or a phone could be
	 * handed the desktop page from the edge (and the other way round). Cloudflare decides phone, tablet and
	 * desktop itself; the origin still chooses by its own word list, so a tablet just gets the right page
	 * under its own key.
	 */
	public static function cache_key_by_device() {
		return SLC_Cache::mobile_enabled();
	}

	/** The rule as sent to Cloudflare. Filter: slc_cf_cache_rule. */
	public static function cache_rule() {
		$params = array(
			'cache'       => true,
			'edge_ttl'    => array(
				'mode'    => 'override_origin',
				'default' => self::edge_ttl(),
			),
			'browser_ttl' => array( 'mode' => 'respect_origin' ),
		);
		if ( self::cache_key_by_device() ) {
			$params['cache_key'] = array( 'custom_key' => array( 'user' => array( 'device_type' => true ) ) );
		}
		return apply_filters(
			'slc_cf_cache_rule',
			array(
				'description'       => self::RULE_NAME,
				'expression'        => self::cache_rule_expression(),
				'action'            => 'set_cache_settings',
				'action_parameters' => $params,
				'enabled'           => true,
			)
		);
	}

	/** What the last create / update / check found: array( time, exists, ttl, current, msg ), or empty. */
	public static function rule_state() {
		$s = get_option( self::RULE );
		return is_array( $s ) ? $s : array();
	}

	private static function save_rule_state( $exists, $ttl, $current, $msg ) {
		update_option(
			self::RULE,
			array(
				'time'    => time(),
				'exists'  => (bool) $exists,
				'ttl'     => (int) $ttl,
				'current' => (bool) $current,
				'msg'     => (string) $msg,
			),
			false
		);
	}

	private static function rule_error( $err ) {
		if ( false === stripos( $err, 'permission' ) && false === stripos( $err, 'authentication' ) && false === stripos( $err, 'unauthorized' ) ) {
			return $err;
		}
		return $err . ' The token also needs Zone > Cache Rules > Edit to manage the cache rule.';
	}

	/** Find our rule in the zone's cache rules. Returns array( ok, ruleset id or '', rule array or null, error ). */
	private static function find_rule() {
		list( $ok, $set, $err, $code ) = self::request( 'GET', '/zones/' . rawurlencode( self::zone() ) . '/rulesets/phases/' . self::PHASE . '/entrypoint' );
		if ( ! $ok ) {
			if ( 404 === $code ) {
				return array( true, '', null, '' ); // The zone has no cache rules yet.
			}
			return array( false, '', null, self::rule_error( $err ) );
		}
		$id = is_array( $set ) && ! empty( $set['id'] ) ? (string) $set['id'] : '';
		foreach ( is_array( $set ) && ! empty( $set['rules'] ) ? $set['rules'] : array() as $rule ) {
			if ( isset( $rule['description'] ) && self::RULE_NAME === $rule['description'] ) {
				return array( true, $id, $rule, '' );
			}
		}
		return array( true, $id, null, '' );
	}

	private static function rule_ready() {
		return self::has_credentials() && '' !== self::zone();
	}

	/** Ask Cloudflare whether the rule exists and is up to date. Returns array( ok, message ). */
	public static function check_cache_rule() {
		if ( ! self::rule_ready() ) {
			return array( false, 'Cloudflare is not set up yet.' );
		}
		list( $ok, , $rule, $err ) = self::find_rule();
		if ( ! $ok ) {
			self::remember( false, 'check cache rule', $err );
			return array( false, $err );
		}
		if ( ! $rule ) {
			self::save_rule_state( false, 0, false, 'No Speedlane cache rule in this zone.' );
			self::remember( true, 'check cache rule', 'No Speedlane cache rule in this zone.' );
			return array( true, 'No Speedlane cache rule in this zone.' );
		}
		$ttl     = isset( $rule['action_parameters']['edge_ttl']['default'] ) ? (int) $rule['action_parameters']['edge_ttl']['default'] : 0;
		$by_dev  = ! empty( $rule['action_parameters']['cache_key']['custom_key']['user']['device_type'] );
		$current = isset( $rule['expression'] ) && self::cache_rule_expression() === $rule['expression'] && self::edge_ttl() === $ttl && $by_dev === self::cache_key_by_device();
		$msg     = $current ? 'The cache rule is in place and up to date.' : 'The cache rule exists but differs from the current settings: press Update rule.';
		self::save_rule_state( true, $ttl, $current, $msg );
		self::remember( true, 'check cache rule', $msg );
		return array( true, $msg );
	}

	/** Create the rule, or update it when it exists. Other cache rules of the zone are never touched. Returns array( ok, message ). */
	public static function apply_cache_rule() {
		if ( ! self::rule_ready() ) {
			return array( false, 'Cloudflare is not set up yet.' );
		}
		list( $ok, $set_id, $rule, $err ) = self::find_rule();
		if ( ! $ok ) {
			self::remember( false, 'cache rule', $err );
			return array( false, $err );
		}
		$zone = rawurlencode( self::zone() );
		$body = self::cache_rule();
		if ( $rule && ! empty( $rule['id'] ) ) {
			list( $ok, , $err ) = self::request( 'PATCH', '/zones/' . $zone . '/rulesets/' . rawurlencode( $set_id ) . '/rules/' . rawurlencode( $rule['id'] ), $body );
			$verb               = 'updated';
		} elseif ( '' !== $set_id ) {
			list( $ok, , $err ) = self::request( 'POST', '/zones/' . $zone . '/rulesets/' . rawurlencode( $set_id ) . '/rules', $body );
			$verb               = 'created';
		} else {
			list( $ok, , $err ) = self::request( 'PUT', '/zones/' . $zone . '/rulesets/phases/' . self::PHASE . '/entrypoint', array( 'rules' => array( $body ) ) );
			$verb               = 'created';
		}
		if ( ! $ok ) {
			$err = self::rule_error( $err );
			self::remember( false, 'cache rule', $err . ' If the time is the problem, try a longer edge cache time (the free plan has a minimum).' );
			return array( false, $err );
		}
		$msg = 'Cache rule ' . $verb . ': Cloudflare now keeps HTML pages for ' . round( self::edge_ttl() / 3600, 1 ) . ' hours at its edge.';
		self::save_rule_state( true, self::edge_ttl(), true, $msg );
		self::remember( true, 'cache rule', $msg );
		return array( true, $msg );
	}

	/** Delete our rule (only that one). Returns array( ok, message ). */
	public static function remove_cache_rule() {
		if ( ! self::rule_ready() ) {
			return array( false, 'Cloudflare is not set up yet.' );
		}
		list( $ok, $set_id, $rule, $err ) = self::find_rule();
		if ( ! $ok ) {
			self::remember( false, 'remove cache rule', $err );
			return array( false, $err );
		}
		if ( ! $rule || empty( $rule['id'] ) ) {
			delete_option( self::RULE );
			return array( true, 'There was no Speedlane cache rule to remove.' );
		}
		list( $ok, , $err ) = self::request( 'DELETE', '/zones/' . rawurlencode( self::zone() ) . '/rulesets/' . rawurlencode( $set_id ) . '/rules/' . rawurlencode( $rule['id'] ) );
		if ( ! $ok ) {
			$err = self::rule_error( $err );
			self::remember( false, 'remove cache rule', $err );
			return array( false, $err );
		}
		delete_option( self::RULE );
		self::remember( true, 'remove cache rule', 'Cache rule removed.' );
		return array( true, 'Cache rule removed. Cloudflare goes back to its default (HTML is not cached).' );
	}

	/**
	 * Find the zone for this site from the zones the token can see.
	 * Returns array( zone_id|'', message, zone_name ).
	 */
	public static function detect_zone() {
		if ( ! self::has_credentials() ) {
			return array( '', 'Enter your API token first.', '' );
		}
		list( $ok, $zones, $err ) = self::request( 'GET', '/zones?per_page=50&status=active' );
		if ( ! $ok ) {
			return array( '', $err, '' );
		}
		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$best = null;
		foreach ( (array) $zones as $z ) {
			if ( empty( $z['id'] ) || empty( $z['name'] ) ) {
				continue;
			}
			$name = strtolower( $z['name'] );
			if ( $host === $name || ( strlen( $host ) > strlen( $name ) && '.' . $name === substr( $host, -strlen( $name ) - 1 ) ) ) {
				if ( ! $best || strlen( $name ) > strlen( $best['name'] ) ) {
					$best = $z;
				}
			}
		}
		if ( $best ) {
			return array( $best['id'], 'Found the zone for ' . $best['name'] . '.', $best['name'] );
		}
		if ( $zones ) {
			return array( '', 'This token cannot see a zone for ' . $host . '. Pick the right zone for the token, or enter the Zone ID by hand.', '' );
		}
		return array( '', 'This token cannot see any zone. Give it Zone > Zone > Read, or enter the Zone ID by hand.', '' );
	}

	/**
	 * Check the saved credentials and zone. Fills in the zone ID when it is empty.
	 * Returns array( ok, message ).
	 */
	public static function test() {
		if ( ! self::has_credentials() ) {
			return array( false, 'Enter your Cloudflare credentials first.' );
		}
		$zone = self::zone();
		if ( '' === $zone ) {
			list( $id, $msg ) = self::detect_zone();
			if ( '' === $id ) {
				self::remember( false, 'test', $msg );
				return array( false, $msg );
			}
			$zone = $id;
			if ( ! defined( 'SLC_CF_ZONE_ID' ) ) {
				SLC_Settings::update_all( array( 'cf_zone' => $id ) );
			}
		}
		list( $ok, $info, $err ) = self::request( 'GET', '/zones/' . rawurlencode( $zone ) );
		if ( ! $ok ) {
			self::remember( false, 'test', $err );
			return array( false, $err );
		}
		$name   = ! empty( $info['name'] ) ? $info['name'] : $zone;
		$status = ! empty( $info['status'] ) ? $info['status'] : 'unknown';
		$msg    = 'Connected to ' . $name . ' (zone status: ' . $status . ').';
		self::remember( true, 'test', $msg );
		return array( true, $msg );
	}

	/** Forget the saved credentials and zone (constants in wp-config.php are not touched). */
	public static function disconnect() {
		$all = SLC_Settings::all();
		foreach ( array( 'cf_token', 'cf_key', 'cf_email', 'cf_zone' ) as $key ) {
			$all[ $key ] = '';
		}
		$all['cf_enabled'] = 0;
		update_option( SLC_Settings::OPTION, $all );
		SLC_Settings::reset_cache();
		delete_option( self::LAST );
	}

	/* ------------------------------------------------------------------
	 * Automatic purge (follows what Speedlane clears)
	 * ------------------------------------------------------------------ */

	public static function on_pages_cleared() {
		if ( self::$suspended || ! self::ready() ) {
			return;
		}
		self::$everything = true;
		self::schedule();
	}

	/** A whole path was cleared ("example.com/blog/"): purge that prefix at Cloudflare. */
	public static function on_prefix_deleted( $host_path ) {
		if ( self::$suspended || ! self::ready() ) {
			return;
		}
		if ( 'everything' === SLC_Settings::get( 'cf_mode' ) ) {
			self::$everything = true;
			self::schedule();
			return;
		}
		self::$prefixes[ (string) $host_path ] = true;
		self::schedule();
	}

	/**
	 * Queue a purge of the pages that carry these Speedlane tags ("post:12", "term:3"; the prefix is added here).
	 * Only when Cache-Tag headers are switched on. It adds to the URL purge: it also reaches variants of a
	 * page that Cloudflare stored under another address (a ?query, a long archive).
	 */
	public static function queue_tags( $tags ) {
		if ( self::$suspended || ! SLC_Tags::enabled() || ! self::ready() || 'everything' === SLC_Settings::get( 'cf_mode' ) ) {
			return;
		}
		foreach ( (array) $tags as $tag ) {
			$tag = SLC_Tags::with_prefix( $tag );
			if ( '' !== $tag ) {
				self::$tags[ $tag ] = true;
			}
		}
		if ( self::$tags ) {
			self::schedule();
		}
	}

	public static function on_url_deleted( $url, $with_pagination = false ) {
		if ( self::$suspended || ! self::ready() ) {
			return;
		}
		if ( 'everything' === SLC_Settings::get( 'cf_mode' ) ) {
			self::$everything = true;
			self::schedule();
			return;
		}
		self::$urls[ $url ] = true;
		if ( $with_pagination ) {
			// Cloudflare cannot purge by wildcard on most plans, so the first few pages of an archive are listed.
			$depth = max( 0, (int) apply_filters( 'slc_cf_pagination_depth', 5 ) );
			$base  = trailingslashit( $url );
			for ( $i = 2; $i <= $depth + 1; $i++ ) {
				self::$urls[ $base . 'page/' . $i . '/' ] = true;
			}
		}
		self::schedule();
	}

	private static function schedule() {
		if ( self::$scheduled ) {
			return;
		}
		// When the purge is triggered from the "shutdown" hook itself, there is no later hook: send now.
		if ( doing_action( 'shutdown' ) || did_action( 'shutdown' ) ) {
			self::flush();
			return;
		}
		self::$scheduled = true;
		add_action( 'shutdown', array( __CLASS__, 'flush' ), 99 );
	}

	/**
	 * Send what was queued, once per request, after the page has been sent to the browser.
	 * $finish = false keeps the connection open (REST and CLI callers want to report the result).
	 */
	public static function flush( $finish = true ) {
		self::$scheduled = false;
		if ( ! self::$everything && ! self::$urls && ! self::$prefixes && ! self::$tags ) {
			return;
		}
		$everything = self::$everything || count( self::$urls ) + count( self::$prefixes ) > self::MAX_URL;
		$urls       = array_keys( self::$urls );
		$prefixes   = array_keys( self::$prefixes );
		$tags       = array_keys( self::$tags );
		self::$everything = false;
		self::$urls       = array();
		self::$prefixes   = array();
		self::$tags       = array();

		if ( ! self::ready() ) {
			return;
		}
		// Do not make the visitor or admin wait for the API call.
		if ( true === $finish && function_exists( 'fastcgi_finish_request' ) && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			@fastcgi_finish_request(); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		if ( $everything ) {
			self::purge_everything();
			return;
		}
		if ( $urls ) {
			self::purge_urls( $urls );
		}
		if ( $prefixes ) {
			self::purge_prefixes( $prefixes );
		}
		if ( $tags ) {
			self::purge_tags( $tags );
		}
	}
}
