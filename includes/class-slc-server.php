<?php
defined( 'ABSPATH' ) || exit;

/**
 * Which web server runs the site, and whether its fast path (serving saved pages without PHP) is
 * known to work.
 *
 *  - Apache and LiteSpeed read .htaccess, so Speedlane writes its rules there.
 *  - OpenLiteSpeed reads the rewrite rules of an .htaccess file when "Auto Load from .htaccess" is on
 *    for the virtual host; other lines (Header, Expires, ...) are ignored by it.
 *  - Nginx never reads .htaccess. Speedlane generates the rules to paste into the server { } block
 *    (see SLC_Nginx); until then the PHP fallback serves the saved pages.
 */
class SLC_Server {

	const FAST = 'slc_fast_path'; // array( time, ok ): result of the last self-test.

	/** apache | litespeed | openlitespeed | nginx | iis | other. Filter: slc_server_type. */
	public static function type() {
		$software = isset( $_SERVER['SERVER_SOFTWARE'] ) && is_string( $_SERVER['SERVER_SOFTWARE'] ) ? strtolower( $_SERVER['SERVER_SOFTWARE'] ) : '';
		$edition  = isset( $_SERVER['LSWS_EDITION'] ) && is_string( $_SERVER['LSWS_EDITION'] ) ? strtolower( $_SERVER['LSWS_EDITION'] ) : '';
		$sapi     = strtolower( PHP_SAPI );
		if ( false !== strpos( $software, 'openlitespeed' ) || false !== strpos( $edition, 'openlitespeed' ) ) {
			$type = 'openlitespeed';
		} elseif ( false !== strpos( $software, 'litespeed' ) || false !== strpos( $edition, 'litespeed' ) || 0 === strpos( $sapi, 'litespeed' ) ) {
			$type = 'litespeed';
		} elseif ( false !== strpos( $software, 'apache' ) ) {
			$type = 'apache';
		} elseif ( false !== strpos( $software, 'nginx' ) || false !== strpos( $software, 'openresty' ) || false !== strpos( $software, 'tengine' ) ) {
			$type = 'nginx';
		} elseif ( false !== strpos( $software, 'microsoft-iis' ) ) {
			$type = 'iis';
		} else {
			$type = 'other';
		}
		$type = apply_filters( 'slc_server_type', $type );
		return in_array( $type, array( 'apache', 'litespeed', 'openlitespeed', 'nginx', 'iis', 'other' ), true ) ? $type : 'other';
	}

	/** Name for screens and messages. */
	public static function label() {
		$names = array(
			'apache'        => 'Apache',
			'litespeed'     => 'LiteSpeed',
			'openlitespeed' => 'OpenLiteSpeed',
			'nginx'         => 'Nginx',
			'iis'           => 'IIS',
		);
		$type = self::type();
		return isset( $names[ $type ] ) ? $names[ $type ] : 'The web server';
	}

	public static function is_litespeed() {
		return in_array( self::type(), array( 'litespeed', 'openlitespeed' ), true );
	}

	/** Nginx: the rules are not read from a file in the site folder, so the person has to add them. */
	public static function needs_manual_rules() {
		return 'nginx' === self::type();
	}

	/** Speedlane writes its block into .htaccess (everything except Nginx, which would ignore it). */
	public static function uses_htaccess() {
		return ! self::needs_manual_rules();
	}

	/* ------------------------------------------------------------------
	 * Is the fast path working?
	 * ------------------------------------------------------------------ */

	/** Remember the result of a self-test: true when the 2nd request was a HIT served without PHP. */
	public static function remember_fast( $ok ) {
		update_option( self::FAST, array( 'time' => time(), 'ok' => (bool) $ok ), false );
	}

	/** array( 'time' => int, 'ok' => bool ), or false when no test has run. */
	public static function last_test() {
		$v = get_option( self::FAST, false );
		return is_array( $v ) && isset( $v['time'], $v['ok'] ) ? array( 'time' => (int) $v['time'], 'ok' => (bool) $v['ok'] ) : false;
	}

	/**
	 * Are the rules that serve pages without PHP in place? Apache, LiteSpeed: the block is in .htaccess.
	 * Nginx: the last self-test saw a HIT served without PHP (the rules are not in a file we can read).
	 */
	public static function fast_rules_active() {
		if ( self::needs_manual_rules() ) {
			$t = self::last_test();
			return $t && $t['ok'];
		}
		return SLC_Htaccess::has_block();
	}
}
