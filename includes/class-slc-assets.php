<?php
defined( 'ABSPATH' ) || exit;

/**
 * Per-page asset manager: stop chosen CSS and JavaScript files from loading on a page or a section of the site.
 * Rules are stored as path => list of "css:handle" / "js:handle". A path ending in * covers everything below it.
 */
class SLC_Assets {

	const OPTION = 'slc_asset_rules';
	const QUERY  = 'slc_assets';

	public static function boot() {
		add_filter( 'style_loader_tag', array( __CLASS__, 'style_tag' ), PHP_INT_MAX, 2 );
		add_filter( 'script_loader_tag', array( __CLASS__, 'script_tag' ), PHP_INT_MAX, 2 );
		add_action( 'admin_bar_menu', array( __CLASS__, 'bar' ), 101 );
		add_action( 'wp_footer', array( __CLASS__, 'panel' ), PHP_INT_MAX );
		add_action( 'admin_post_slc_assets', array( __CLASS__, 'save' ) );
	}

	public static function style_tag( $tag, $handle ) {
		return self::blocked( 'css:' . $handle ) ? '' : $tag;
	}

	public static function script_tag( $tag, $handle ) {
		return self::blocked( 'js:' . $handle ) ? '' : $tag;
	}

	private static function path() {
		$p = wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/', PHP_URL_PATH ); // phpcs:ignore WordPress.Security
		return $p ? $p : '/';
	}

	/** Items blocked for a path. Pure, for tests. */
	public static function for_path( $rules, $path ) {
		$out = array();
		foreach ( (array) $rules as $rule => $items ) {
			$rule = (string) $rule;
			$hit  = '*' === substr( $rule, -1 ) ? 0 === strpos( $path, substr( $rule, 0, -1 ) ) : $rule === $path;
			if ( $hit ) {
				$out = array_merge( $out, (array) $items );
			}
		}
		return array_values( array_unique( $out ) );
	}

	private static function blocked( $item ) {
		static $list = null, $for = null;
		if ( is_admin() || isset( $_GET['noslc'] ) || isset( $_GET['elementor-preview'] ) || SLC_Settings::get( 'safe_mode' ) ) { // phpcs:ignore WordPress.Security
			return false;
		}
		$path = self::path();
		if ( $for !== $path ) {
			$for  = $path;
			$list = self::for_path( get_option( self::OPTION, array() ), $path );
		}
		return 'js:admin-bar' !== $item && 'css:admin-bar' !== $item && in_array( $item, $list, true );
	}

	public static function bar( $bar ) {
		if ( is_admin() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$bar->add_node(
			array(
				'id'    => 'slc-assets',
				'title' => 'Page assets',
				'href'  => add_query_arg( self::QUERY, '1' ),
			)
		);
	}

	public static function panel() {
		if ( ! isset( $_GET[ self::QUERY ] ) || ! current_user_can( 'manage_options' ) ) { // phpcs:ignore WordPress.Security
			return;
		}
		$path  = self::path();
		$rules = (array) get_option( self::OPTION, array() );
		$here  = isset( $rules[ $path ] ) ? $rules[ $path ] : array();
		$below = isset( $rules[ $path . '*' ] ) ? $rules[ $path . '*' ] : array();

		echo '<div id="slc-assets" style="position:fixed;inset:40px 20px 20px;z-index:99999;overflow:auto;background:#fff;color:#1d2327;border:2px solid #2271b1;padding:16px;font:14px/1.5 sans-serif">';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'slc_assets' );
		echo '<input type="hidden" name="action" value="slc_assets"><input type="hidden" name="path" value="' . esc_attr( $path ) . '">';
		echo '<p><strong>Do not load on ' . esc_html( $path ) . '</strong> · <a href="' . esc_url( remove_query_arg( self::QUERY ) ) . '" style="color:#2271b1">Close</a></p>';
		echo '<p>Tick a file, save, then test the page. Unticking brings it back.</p><table style="width:100%;color:#1d2327"><tr><th align="left">This page</th><th align="left">This page and below</th><th align="left">File</th></tr>';
		foreach ( array( 'css' => wp_styles(), 'js' => wp_scripts() ) as $type => $deps ) {
			$handles = array_unique( $deps->done );
			foreach ( $handles as $handle ) {
				$item = $type . ':' . $handle;
				$src  = isset( $deps->registered[ $handle ] ) ? (string) $deps->registered[ $handle ]->src : '';
				if ( '' === $src || 'admin-bar' === $handle ) {
					continue;
				}
				echo '<tr><td><input type="checkbox" name="page[]" value="' . esc_attr( $item ) . '" ' . checked( in_array( $item, $here, true ), true, false ) . '></td>';
				echo '<td><input type="checkbox" name="below[]" value="' . esc_attr( $item ) . '" ' . checked( in_array( $item, $below, true ), true, false ) . '></td>';
				echo '<td>' . esc_html( strtoupper( $type ) . ' ' . $handle ) . '<br><small style="word-break:break-all">' . esc_html( $src ) . '</small></td></tr>';
			}
		}
		echo '</table><p><button type="submit" style="padding:8px 16px;background:#2271b1;color:#fff;border:0">Save</button></p></form></div>';
	}

	public static function save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'slc_assets' );
		$path  = isset( $_POST['path'] ) ? sanitize_text_field( wp_unslash( $_POST['path'] ) ) : '';
		$rules = (array) get_option( self::OPTION, array() );
		if ( '' === $path || '/' !== $path[0] ) {
			wp_die( 'Bad address.' );
		}
		$changed_below = false;
		foreach ( array( 'page' => $path, 'below' => $path . '*' ) as $field => $key ) {
			$items = isset( $_POST[ $field ] ) && is_array( $_POST[ $field ] ) ? array_values( preg_grep( '#^(css|js):[\w.\-]+$#', array_map( 'sanitize_text_field', wp_unslash( $_POST[ $field ] ) ) ) ) : array();
			$old   = isset( $rules[ $key ] ) ? $rules[ $key ] : array();
			if ( 'below' === $field && $items !== $old ) {
				$changed_below = true;
			}
			if ( $items ) {
				$rules[ $key ] = $items;
			} else {
				unset( $rules[ $key ] );
			}
		}
		update_option( self::OPTION, $rules );

		// home_url() may include a sub-folder that the request path already has.
		$home = wp_parse_url( home_url() );
		$url  = $home['scheme'] . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) . $path;
		if ( $changed_below ) {
			SLC_Purge::queue_purge_all();
		} else {
			SLC_Cache::delete_url( $url );
		}
		wp_safe_redirect( add_query_arg( self::QUERY, '1', $url ) );
		exit;
	}
}
