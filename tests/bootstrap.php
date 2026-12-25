<?php
/**
 * PHPUnit bootstrap for Speedlane Cache.
 *
 * These are unit tests: they load the plugin's real classes against a tiny stand-in for the parts of
 * WordPress they call (options, transients, a few path helpers), and work on a throwaway folder under
 * the system temp directory. No WordPress install and no database are needed:
 *
 *     composer install && vendor/bin/phpunit
 *
 * The Test tab inside the plugin remains the check for a real site (real Apache, real requests).
 */

error_reporting( E_ALL );

define( 'SLC_TEST_PID', getmypid() );
define( 'ABSPATH', sys_get_temp_dir() . '/slc-tests-' . getmypid() . '/site/' );
define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
define( 'SLC_VERSION', 'test' );
define( 'WPINC', 'wp-includes' );
define( 'SLC_CACHE_DIR', WP_CONTENT_DIR . '/cache/speedlane' );
define( 'SLC_PAGES_DIR', SLC_CACHE_DIR . '/pages' );
define( 'SLC_MIN_DIR', SLC_CACHE_DIR . '/min' );
define( 'SLC_FONTS_DIR', SLC_CACHE_DIR . '/fonts' );
define( 'SLC_LOCK_DIR', SLC_CACHE_DIR . '/locks' );
define( 'SLC_CRITICAL_DIR', SLC_CACHE_DIR . '/critical' );
define( 'SLC_UNUSED_DIR', SLC_CACHE_DIR . '/unused' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'MB_IN_BYTES', 1048576 );
define( 'FS_CHMOD_FILE', 0644 );

mkdir( WP_CONTENT_DIR, 0777, true );
register_shutdown_function(
	function () {
		if ( getmypid() !== SLC_TEST_PID ) {
			return; // A forked child must not delete the folder its parent is still using.
		}
		slc_test_rmdir( dirname( rtrim( ABSPATH, '/' ) ) );
	}
);

/** Delete a folder tree (tests only; nothing here follows links). */
function slc_test_rmdir( $dir ) {
	if ( ! is_dir( $dir ) || is_link( $dir ) ) {
		return;
	}
	foreach ( scandir( $dir ) as $name ) {
		if ( '.' === $name || '..' === $name ) {
			continue;
		}
		$path = $dir . '/' . $name;
		if ( is_dir( $path ) && ! is_link( $path ) ) {
			slc_test_rmdir( $path );
		} else {
			@unlink( $path );
		}
	}
	@rmdir( $dir );
}

/* ---------------------------------------------------------------- WordPress stand-ins */

$GLOBALS['slc_options']    = array();
$GLOBALS['slc_transients'] = array();
$GLOBALS['slc_http']       = array( 'status' => 200, 'calls' => 0 ); // What the next wp_remote_get() "returns".
$GLOBALS['slc_throw_in_build'] = false;

class WP_Error {
	public $code;
	public $message;
	public function __construct( $code = '', $message = '' ) {
		$this->code    = $code;
		$this->message = $message;
	}
	public function get_error_message() {
		return $this->message;
	}
	public function get_error_code() {
		return $this->code;
	}
}

function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}
function get_option( $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['slc_options'] ) ? $GLOBALS['slc_options'][ $name ] : $default;
}
function update_option( $name, $value, $autoload = null ) {
	$GLOBALS['slc_options'][ $name ] = $value;
	return true;
}
function delete_option( $name ) {
	unset( $GLOBALS['slc_options'][ $name ] );
	return true;
}
function get_transient( $name ) {
	return array_key_exists( $name, $GLOBALS['slc_transients'] ) ? $GLOBALS['slc_transients'][ $name ] : false;
}
function set_transient( $name, $value, $ttl = 0 ) {
	$GLOBALS['slc_transients'][ $name ] = $value;
	return true;
}
function delete_transient( $name ) {
	unset( $GLOBALS['slc_transients'][ $name ] );
	return true;
}
function apply_filters( $tag, $value ) {
	return $GLOBALS['slc_filters'][ $tag ] ?? $value;
}
function do_action( $tag ) {}
function add_action( $hook = '', $callback = null ) {
	$GLOBALS['slc_hooks'][ $hook ][] = $callback;
}
function add_filter( $hook = '', $callback = null ) {
	$GLOBALS['slc_hooks'][ $hook ][] = $callback;
}
function did_action( $tag ) {
	return 0;
}
function current_filter() {
	return '';
}
function wp_schedule_single_event( $time = 0, $hook = '', $args = array() ) {
	$GLOBALS['slc_scheduled'][] = array( $hook, $args );
	return true;
}
function is_ssl() {
	return ! empty( $_SERVER['HTTPS'] ) && 'off' !== $_SERVER['HTTPS'];
}
function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component );
}
function wp_normalize_path( $path ) {
	return preg_replace( '|(?<=.)/+|', '/', str_replace( '\\', '/', (string) $path ) );
}
function trailingslashit( $s ) {
	return rtrim( $s, '/\\' ) . '/';
}
function wp_mkdir_p( $dir ) {
	return is_dir( $dir ) || @mkdir( $dir, 0777, true );
}
function wp_generate_password( $length = 12, $special = true ) {
	$chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
	$out   = '';
	for ( $i = 0; $i < $length; $i++ ) {
		$out .= $chars[ random_int( 0, strlen( $chars ) - 1 ) ];
	}
	return $out;
}
function esc_attr( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}
function home_url( $path = '' ) {
	return 'http://example.test' . ( '' === $path ? '' : '/' . ltrim( $path, '/' ) );
}
function content_url( $path = '' ) {
	return 'http://example.test/wp-content/' . ltrim( $path, '/' );
}
function includes_url( $path = '' ) {
	return 'http://example.test/wp-includes/' . ltrim( $path, '/' );
}
function site_url( $path = '' ) {
	return 'http://example.test' . ( '' === $path ? '' : '/' . ltrim( $path, '/' ) );
}
function untrailingslashit( $s ) {
	return rtrim( $s, '/\\' );
}
function esc_url_raw( $url ) {
	return (string) $url;
}
function wp_check_invalid_utf8( $s, $strip = false ) {
	return (string) $s;
}
function wp_json_encode( $data, $flags = 0 ) {
	return json_encode( $data, $flags );
}
function set_url_scheme( $url, $scheme = null ) {
	return (string) $url;
}
function wp_next_scheduled( $hook = '', $args = array() ) {
	return false;
}
function get_home_path() {
	return ABSPATH;
}
function wp_upload_dir( $time = null, $create = true ) {
	return array( 'basedir' => WP_CONTENT_DIR . '/uploads', 'baseurl' => content_url( 'uploads' ), 'error' => false );
}
function size_format( $bytes ) {
	return $bytes . ' B';
}
function human_time_diff( $from, $to = 0 ) {
	return abs( ( $to ? $to : time() ) - $from ) . ' secs';
}
function current_user_can( $cap ) {
	if ( ! empty( $GLOBALS['slc_can'] ) ) {
		return true;
	}
	if ( ! empty( $GLOBALS['slc_throw_in_build'] ) ) {
		throw new RuntimeException( 'simulated failure while the page is being handled' );
	}
	return false;
}
function wp_remote_get( $url, $args = array() ) {
	$GLOBALS['slc_http']['calls']++;
	if ( isset( $GLOBALS['slc_http']['during'] ) ) {
		call_user_func( $GLOBALS['slc_http']['during'] ); // Something another request does meanwhile.
	}
	return array( 'response' => array( 'code' => $GLOBALS['slc_http']['status'] ), 'body' => '' );
}
function wp_remote_retrieve_response_code( $res ) {
	return is_array( $res ) ? $res['response']['code'] : 0;
}
function wp_remote_retrieve_body( $res ) {
	return is_array( $res ) ? $res['body'] : '';
}

require_once __DIR__ . '/wp-stubs.php';

/* ---------------------------------------------------------------- the plugin's own classes */

spl_autoload_register(
	function ( $class ) {
		if ( 0 !== strpos( $class, 'SLC_' ) ) {
			return;
		}
		$file = dirname( __DIR__ ) . '/includes/class-slc-' . strtolower( str_replace( '_', '-', substr( $class, 4 ) ) ) . '.php';
		if ( is_file( $file ) ) {
			require_once $file;
		}
	}
);

require_once __DIR__ . '/SLC_TestCase.php';
require_once __DIR__ . '/FullDiskStream.php';
