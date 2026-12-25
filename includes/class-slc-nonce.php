<?php
defined( 'ABSPATH' ) || exit;

/**
 * Fresh security codes (nonces) on saved pages.
 *
 * While a page is built for a visitor, WordPress passes every nonce action through "nonce_user_logged_out",
 * so we learn which actions there are. The ones whose code ends up in the page are listed in it, with a small
 * script that asks for current codes when the page is old and swaps them in.
 */
class SLC_Nonce {

	const OPTION = 'slc_nonce_actions';
	const MAX    = 200;

	private static $seen = array();

	public static function boot() {
		add_action( 'init', array( __CLASS__, 'watch' ), 0 );
		add_action( 'wp_ajax_nopriv_slc_nonces', array( __CLASS__, 'ajax' ) );
	}

	public static function watch() {
		if ( SLC_Settings::get( 'nonce_refresh' ) && ! SLC_Settings::get( 'safe_mode' ) && ! is_user_logged_in() ) {
			add_filter( 'nonce_user_logged_out', array( __CLASS__, 'record' ), PHP_INT_MAX, 2 );
		}
	}

	public static function record( $uid, $action = -1 ) {
		if ( is_string( $action ) && '' !== $action && strlen( $action ) <= 100 ) {
			self::$seen[ $action ] = true;
		}
		return $uid;
	}

	/** The script for this page, or '' when the page holds no nonce. Only actions found on a page are ever served. */
	public static function snippet( $html ) {
		$codes = array();
		foreach ( array_keys( self::$seen ) as $action ) {
			$action = (string) $action;
			$value  = wp_create_nonce( $action );
			if ( false !== strpos( $html, $value ) ) {
				$codes[ $action ] = $value;
			}
		}
		if ( ! $codes ) {
			return '';
		}
		$known = (array) get_option( self::OPTION, array() );
		$new   = array_diff( array_keys( $codes ), $known );
		if ( $new ) {
			update_option( self::OPTION, array_slice( array_merge( $known, $new ), -self::MAX ), false );
		}
		$data = array(
			'u' => admin_url( 'admin-ajax.php?action=slc_nonces' ),
			't' => time(),
			'a' => (int) apply_filters( 'slc_nonce_max_age', 6 * HOUR_IN_SECONDS ),
			'n' => $codes,
		) + self::places( $html, array_values( $codes ) );
		return '<script data-slc-skip data-slc-nonce>' . self::js( wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP ) ) . '</script>';
	}

	/**
	 * Where the codes sit on this page, so the script changes only those places:
	 * 's' = names of the HTML attributes that hold one, 'g' = names of the script variables set next to one.
	 */
	private static function places( $html, array $codes ) {
		$has   = static function ( $text ) use ( $codes ) {
			foreach ( $codes as $code ) {
				if ( false !== strpos( $text, $code ) ) {
					return true;
				}
			}
			return false;
		};
		$attrs = array();
		$vars  = array();

		preg_match_all( '/<[a-z](?:[^\'">]++|"[^"]*+"|\'[^\']*+\')*+>/i', $html, $tags );
		foreach ( $tags[0] as $tag ) {
			if ( ! $has( $tag ) ) {
				continue;
			}
			preg_match_all( '/\s([^\s=\/>"\']+)\s*=\s*("[^"]*+"|\'[^\']*+\'|[^\s>]++)/', $tag, $found, PREG_SET_ORDER );
			foreach ( $found as $a ) {
				if ( $has( $a[2] ) ) {
					$attrs[ strtolower( $a[1] ) ] = true;
				}
			}
		}

		preg_match_all( '#<script\b[^>]*>(.*?)</script>#is', $html, $scripts );
		foreach ( $scripts[1] as $script ) {
			if ( ! $has( $script ) ) {
				continue;
			}
			preg_match_all( '/(?:\b(?:var|let|const)\s+|\bwindow\.)([A-Za-z_$][\w$]*)\s*=|\bwindow\[\s*["\']([^"\']+)["\']\s*\]\s*=/', $script, $found, PREG_SET_ORDER );
			foreach ( $found as $v ) {
				$vars[ isset( $v[2] ) ? $v[2] : $v[1] ] = true;
			}
		}

		return array( 's' => array_keys( $attrs ), 'g' => array_keys( $vars ) );
	}

	private static function js( $data ) {
		return '(function(c){if(Date.now()/1000-c.t<c.a||!window.fetch)return;'
			. 'var q=Object.keys(c.n).map(function(a){return"a[]="+encodeURIComponent(a)}).join("&");'
			. 'function run(m){'
			. 'function sw(s){for(var o in m)if(s.indexOf(o)>-1)s=s.split(o).join(m[o]);return s}'
			// Attributes: only the names that held a code when the page was saved.
			. 'c.s.forEach(function(n){var s;try{s=document.querySelectorAll("["+CSS.escape(n)+"]")}catch(x){return}'
			. 's.forEach(function(e){var t=e.getAttribute(n),v=sw(t);if(v!==t)e.setAttribute(n,v);'
			. 'if(n==="value"&&e.tagName==="INPUT")e.value=sw(e.value)})});'
			// Data blocks and scripts that have not run yet.
			. 'document.querySelectorAll("script[type]").forEach(function(e){'
			. 'if(!/^(text\/javascript|module)$/.test(e.type)){var x=sw(e.text);if(x!==e.text)e.text=x}});'
			// Settings objects: only the variables set next to a code.
			. 'var done=new Set();function walk(o,d){if(!o||d>4||done.has(o))return;done.add(o);'
			. 'Object.keys(o).forEach(function(k){try{var v=o[k];if(typeof v==="string"){if(v.length<5000){var n=sw(v);if(n!==v)o[k]=n}}'
			. 'else if(v&&typeof v==="object"&&!v.nodeType&&v!==window)walk(v,d+1)}catch(e){}})}'
			. 'c.g.forEach(function(n){try{var v=window[n];if(typeof v==="string"){var s=sw(v);if(s!==v)window[n]=s}'
			. 'else if(v&&typeof v==="object"&&!v.nodeType&&v!==window)walk(v,1)}catch(e){}});'
			. 'document.dispatchEvent(new CustomEvent("slc:nonces"))}'
			. 'fetch(c.u+"&"+q,{credentials:"same-origin",cache:"no-store"}).then(function(r){return r.json()}).then(function(j){'
			. 'if(!j||!j.success)return;var m={},k;for(k in j.data)if(c.n[k]&&c.n[k]!==j.data[k])m[c.n[k]]=j.data[k];'
			. 'if(document.readyState==="complete")run(m);else window.addEventListener("load",function(){run(m)})}).catch(function(){})})(' . $data . ');';
	}

	public static function ajax() {
		nocache_headers();
		if ( ! SLC_Settings::get( 'nonce_refresh' ) ) {
			wp_send_json_error( null, 403 );
		}
		$asked = isset( $_GET['a'] ) && is_array( $_GET['a'] ) ? wp_unslash( $_GET['a'] ) : array(); // phpcs:ignore WordPress.Security
		$known = (array) get_option( self::OPTION, array() );
		$out   = array();
		foreach ( array_slice( $asked, 0, self::MAX ) as $action ) {
			if ( is_string( $action ) && in_array( $action, $known, true ) ) {
				$out[ $action ] = wp_create_nonce( $action );
			}
		}
		wp_send_json_success( $out );
	}
}
