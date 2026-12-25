<?php
defined( 'ABSPATH' ) || exit;

/**
 * Trial pages for the Test tab: "what would this feature do on my site if it were on?"
 *
 * The Test tab asks the site for its home page with a secret one-time token (?slc_trial=...). For that one
 * request the listed settings are treated as on, the page is run through the optimizer and sent back, and
 * that is all: it is never read from or saved to the cache, no setting is saved, and visitors never see it.
 * Without a valid token, nothing in this class does anything.
 */
class SLC_Trial {

	const PARAM  = 'slc_trial';
	const PREFIX = 'slc_trial_';
	const TTL    = 120;

	/** True while the current request is a trial request. */
	private static $active = false;

	/**
	 * Features that can be tried while they are off. test key => 'when' (settings that must all be off for the
	 * trial to be offered) and 'set' (what is switched on for the one request). Only features that change the
	 * HTML of the page can be tried this way; anything that writes files or calls another service cannot.
	 */
	public static function map() {
		return array(
			'minifyhtml'   => array( 'when' => array( 'minify_html' ), 'set' => array( 'minify_html' => 1 ) ),
			'delay'        => array( 'when' => array( 'delay_js' ), 'set' => array( 'delay_js' => 1 ) ),
			'defer'        => array( 'when' => array( 'defer_js' ), 'set' => array( 'defer_js' => 1 ) ),
			'lazyiframes'  => array( 'when' => array( 'lazy_iframes' ), 'set' => array( 'lazy_iframes' => 1 ) ),
			'lazyvideo'    => array( 'when' => array( 'lazy_video' ), 'set' => array( 'lazy_video' => 1 ) ),
			'lazysections' => array( 'when' => array( 'lazy_render' ), 'set' => array( 'lazy_render' => 1 ) ),
			'lazybg'       => array( 'when' => array( 'lazy_bg' ), 'set' => array( 'lazy_bg' => 1 ) ),
			'ytfacade'     => array( 'when' => array( 'video_facade' ), 'set' => array( 'video_facade' => 1 ) ),
			'mapfacade'    => array( 'when' => array( 'map_facade' ), 'set' => array( 'map_facade' => 1 ) ),
			'linkprefetch' => array( 'when' => array( 'link_prefetch' ), 'set' => array( 'link_prefetch' => 1 ) ),
			'dnsprefetch'  => array( 'when' => array( 'hints_auto', 'dns_prefetch_hosts' ), 'set' => array( 'hints_auto' => 1, 'dns_prefetch_hosts' => '//slc-trial.example.com' ) ),
			'speculation'  => array( 'when' => array( 'speculation_rules' ), 'set' => array( 'speculation_rules' => 1 ) ),
		);
	}

	/** Is this test one that can be tried, and is its feature off right now? */
	public static function offered( $key ) {
		$map = self::map();
		if ( ! isset( $map[ $key ] ) ) {
			return false;
		}
		foreach ( $map[ $key ]['when'] as $setting ) {
			$value = SLC_Settings::get( $setting );
			if ( ! empty( $value ) && '' !== trim( (string) $value ) ) {
				return false;
			}
		}
		return true;
	}

	public static function active() {
		return self::$active;
	}

	/** Called first when the plugin starts: a request with a valid token becomes a trial request. */
	public static function boot() {
		if ( empty( $_GET[ self::PARAM ] ) || ! is_string( $_GET[ self::PARAM ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- the token itself is the check.
			return;
		}
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'GET' !== $_SERVER['REQUEST_METHOD'] ) {
			return;
		}
		$token = (string) wp_unslash( $_GET[ self::PARAM ] ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( 1 !== preg_match( '/^[a-f0-9]{32}$/', $token ) ) {
			return;
		}
		$data = get_transient( self::PREFIX . $token );
		if ( ! is_array( $data ) || empty( $data['set'] ) || ! is_array( $data['set'] ) ) {
			return;
		}
		// Only settings this class itself offers can be switched on, whatever the stored data says.
		$allowed = array();
		foreach ( self::map() as $def ) {
			$allowed += $def['set'];
		}
		$set = array_intersect_key( $data['set'], $allowed );
		if ( ! $set ) {
			return;
		}
		self::$active = true;
		SLC_Settings::override( $set );
		add_action( 'send_headers', array( __CLASS__, 'headers' ) );
		add_action( 'template_redirect', array( __CLASS__, 'start' ), 0 );
	}

	public static function headers() {
		nocache_headers();
		header( 'X-Speedlane-Cache: TRIAL' );
		header( 'X-Robots-Tag: noindex, nofollow' );
	}

	public static function start() {
		if ( is_user_logged_in() || is_admin() || is_feed() ) {
			return;
		}
		ob_start( array( __CLASS__, 'finish' ) );
	}

	/** The page as the optimizer would make it with the trial settings. Never saved. */
	public static function finish( $html ) {
		if ( ! is_string( $html ) || '' === $html ) {
			return $html;
		}
		try {
			return SLC_Optimizer::process( $html );
		} catch ( \Throwable $e ) {
			return $html;
		}
	}

	/**
	 * Ask the site for its home page with $set switched on for that one request.
	 * Returns array( 'body', 'encoding', 'bytes', 'url' ) like the Test tab's own home page, or array( 'error' ).
	 */
	public static function fetch( array $set ) {
		try {
			$token = bin2hex( random_bytes( 16 ) );
		} catch ( \Throwable $e ) {
			return array( 'error' => 'No secure random token could be made on this server.' );
		}
		set_transient( self::PREFIX . $token, array( 'set' => $set, 'time' => time() ), self::TTL );
		$url = add_query_arg( self::PARAM, $token, home_url( '/' ) );
		$res = SLC_Cache::http_get( $url, array( 'timeout' => 30, 'headers' => array( 'Accept-Encoding' => 'gzip' ) ) );
		delete_transient( self::PREFIX . $token ); // One use only.
		if ( is_wp_error( $res ) ) {
			return array( 'error' => 'The site could not request itself: ' . $res->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 200 !== $code ) {
			return array( 'error' => 'The trial page answered HTTP ' . $code . '.' );
		}
		$mark = strtoupper( trim( (string) wp_remote_retrieve_header( $res, 'x-speedlane-cache' ) ) );
		if ( 'TRIAL' !== $mark ) {
			return array( 'error' => 'The answer was not marked as a trial page (X-Speedlane-Cache: ' . ( '' === $mark ? 'none' : $mark ) . '). Another cache, a CDN or a security plugin may have answered before Speedlane.' );
		}
		$body = (string) wp_remote_retrieve_body( $res );
		return array(
			'body'     => $body,
			'encoding' => (string) wp_remote_retrieve_header( $res, 'content-encoding' ),
			'bytes'    => strlen( $body ),
			'url'      => home_url( '/' ),
		);
	}
}
