<?php
defined( 'ABSPATH' ) || exit;

/**
 * Object cache awareness.
 *
 * Speedlane does not ship an object-cache drop-in (Redis Object Cache, Object Cache Pro, LiteSpeed and others do
 * that). It only reports whether one is running, and flushes it when "Clear all" is pressed.
 */
class SLC_ObjectCache {

	/** A persistent object cache (Redis, Memcached, APCu ...) is in use right now. */
	public static function active() {
		return function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache();
	}

	public static function dropin_path() {
		return WP_CONTENT_DIR . '/object-cache.php';
	}

	/** Name of the engine, read from the first lines of the drop-in. '' when there is no drop-in. */
	public static function engine() {
		$file = self::dropin_path();
		if ( ! is_file( $file ) || ! is_readable( $file ) ) {
			return '';
		}
		$head = file_get_contents( $file, false, null, 0, 8192 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $head || '' === $head ) {
			return '';
		}
		// The first match wins, so the most specific names come first.
		$names = array(
			'Object Cache Pro' => 'Object Cache Pro (Redis)',
			'LiteSpeed'        => 'LiteSpeed Object Cache',
			'W3 Total Cache'   => 'W3 Total Cache',
			'Valkey'           => 'Valkey',
			'Redis'            => 'Redis',
			'Memcache'         => 'Memcached',
			'APCu'             => 'APCu',
		);
		foreach ( $names as $needle => $label ) {
			if ( false !== stripos( $head, $needle ) ) {
				return $label;
			}
		}
		return __( 'an unknown engine', 'speedlane-cache' );
	}

	/**
	 * array( state => 'active' | 'dropin_off' | 'none', active, dropin, engine, flush_on_clear )
	 * dropin_off: the object-cache.php file is there, but WordPress is not using it (the plugin that owns it
	 * switched it off, or it failed to start).
	 */
	public static function status() {
		$active = self::active();
		$dropin = is_file( self::dropin_path() );
		return array(
			'state'          => $active ? 'active' : ( $dropin ? 'dropin_off' : 'none' ),
			'active'         => $active,
			'dropin'         => $dropin,
			'engine'         => $dropin ? self::engine() : '',
			'flush_on_clear' => (bool) SLC_Settings::get( 'objcache_flush' ),
		);
	}

	/** Two short texts for the Overview tile: array( value, small ). */
	public static function tile() {
		$st = self::status();
		if ( 'active' === $st['state'] ) {
			$name = '' !== $st['engine'] ? $st['engine'] : __( 'Active', 'speedlane-cache' );
			return array(
				$name,
				$st['flush_on_clear'] ? __( 'Flushed by Clear all', 'speedlane-cache' ) : __( 'Not flushed by Clear all (turned off in Cache settings)', 'speedlane-cache' ),
			);
		}
		if ( 'dropin_off' === $st['state'] ) {
			return array( __( 'Installed, not running', 'speedlane-cache' ), __( 'An object-cache.php file exists, but WordPress is not using it.', 'speedlane-cache' ) );
		}
		return array( __( 'Not used', 'speedlane-cache' ), __( 'Only helps pages that skip the page cache: the admin, logged-in visitors, the cart.', 'speedlane-cache' ) );
	}

	/** One sentence about the current state, for the help text of the setting. */
	public static function sentence() {
		$st = self::status();
		if ( 'active' === $st['state'] ) {
			/* translators: %s: engine name, for example Redis */
			return sprintf( __( 'Right now: %s is active.', 'speedlane-cache' ), '' !== $st['engine'] ? $st['engine'] : __( 'an object cache', 'speedlane-cache' ) );
		}
		if ( 'dropin_off' === $st['state'] ) {
			return __( 'Right now: an object-cache.php file is installed, but WordPress is not using it, so there is nothing to flush.', 'speedlane-cache' );
		}
		return __( 'Right now: no object cache is active, so there is nothing to flush.', 'speedlane-cache' );
	}

	/**
	 * Flush the object cache. Returns 'flushed', 'failed', or 'skipped' (none active, or the setting is off and
	 * $force is false). Only the "Clear all" button calls this, never an automatic purge, because a shared Redis
	 * server is emptied for every site that uses it without its own key prefix.
	 */
	public static function flush( $force = false ) {
		if ( ! self::active() ) {
			return 'skipped';
		}
		if ( ! $force && ! SLC_Settings::get( 'objcache_flush' ) ) {
			return 'skipped';
		}
		$ok     = (bool) wp_cache_flush();
		$engine = self::engine();
		SLC_Debug::log( 'purge', 'object cache flushed' . ( '' !== $engine ? ' (' . $engine . ')' : '' ) . ( $ok ? '' : ' - the cache reported a failure' ) );
		return $ok ? 'flushed' : 'failed';
	}
}
