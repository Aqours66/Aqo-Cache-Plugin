<?php
defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/admin/trait-slc-admin-bar.php';
require_once __DIR__ . '/admin/trait-slc-admin-actions.php';
require_once __DIR__ . '/admin/trait-slc-admin-services.php';
require_once __DIR__ . '/admin/trait-slc-admin-health.php';
require_once __DIR__ . '/admin/trait-slc-admin-render.php';

class SLC_Admin {

	use SLC_Admin_Bar;
	use SLC_Admin_Actions;
	use SLC_Admin_Services;
	use SLC_Admin_Health;
	use SLC_Admin_Render;

	const PAGE = 'speedlane-cache';

	public static function menu() {
		add_options_page( __( 'Speedlane Cache', 'speedlane-cache' ), __( 'Speedlane Cache', 'speedlane-cache' ), 'manage_options', self::PAGE, array( __CLASS__, 'render' ) );
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Settings', 'speedlane-cache' ) . '</a>' );
		return $links;
	}

	public static function page_url( $tab = 'dashboard', $extra = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE, 'tab' => $tab ), $extra ), admin_url( 'options-general.php' ) );
	}

	/* ------------------------------------------------------------------
	 * Admin bar
	 * ------------------------------------------------------------------ */

	/** Notice texts for the ?slc_msg= value: message key => array( type, text ). */
	private static function messages() {
		return self::data( 'messages' );
	}

	public static function notices() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$messages = self::messages();
		if ( isset( $_GET['slc_msg'] ) && is_string( $_GET['slc_msg'] ) && isset( $messages[ $_GET['slc_msg'] ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$m = $messages[ $_GET['slc_msg'] ]; // phpcs:ignore WordPress.Security.NonceVerification
			$text = $m[1];
			if ( in_array( $_GET['slc_msg'], array( 'cf_ok', 'cf_fail' ), true ) ) { // phpcs:ignore WordPress.Security.NonceVerification
				$last = SLC_Cloudflare::last();
				$text .= ' ' . ( ! empty( $last['msg'] ) ? $last['msg'] : '' );
			}
			echo '<div class="notice notice-' . esc_attr( $m[0] ) . ' is-dismissible"><p>' . esc_html( trim( $text ) ) . '</p></div>';
		}
		$err = get_option( 'slc_htaccess_error' );
		if ( $err ) {
			echo '<div class="notice notice-error"><p><strong>Speedlane Cache:</strong> ' . esc_html( $err ) . ' Pages are still served by the slower but safe route, but not at full speed. See Overview &rarr; Status.</p></div>';
		}
	}

	/* ------------------------------------------------------------------
	 * Handlers
	 * ------------------------------------------------------------------ */

	private static function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You do not have permission to do this.', 403 );
		}
		check_admin_referer( $action );
	}

	/** A button pressed on the Test tab comes back to the Test tab; anything else goes to $tab. */
	public static function return_tab( $tab ) {
		// phpcs:ignore WordPress.Security.NonceVerification -- only chooses between two fixed screens; the caller checked the nonce.
		return isset( $_REQUEST['slc_return'] ) && 'test' === $_REQUEST['slc_return'] ? 'test' : $tab;
	}

	private static function back( $msg, $tab = 'dashboard', $use_referer = false ) {
		if ( $use_referer ) {
			// Admin-bar links return to the page where the click happened.
			$ref = wp_get_referer();
			if ( $ref && false === strpos( $ref, 'page=' . self::PAGE ) ) {
				wp_safe_redirect( add_query_arg( 'slc_msg', $msg, remove_query_arg( 'slc_msg', $ref ) ) );
				exit;
			}
		}
		wp_safe_redirect( self::page_url( self::return_tab( $tab ), array( 'slc_msg' => $msg ) ) );
		exit;
	}

	public static function enqueue( $hook ) {
		if ( 'settings_page_' . self::PAGE !== $hook ) {
			return;
		}
		wp_enqueue_style( 'slc-admin', plugins_url( 'assets/slc-admin.css', SLC_FILE ), array(), SLC_VERSION . '.' . (int) @filemtime( dirname( SLC_FILE ) . '/assets/slc-admin.css' ) );
		wp_enqueue_script( 'slc-admin', plugins_url( 'assets/slc-admin.js', SLC_FILE ), array(), SLC_VERSION . '.' . (int) @filemtime( dirname( SLC_FILE ) . '/assets/slc-admin.js' ), true );
	}
}
