<?php
/**
 * Speedlane admin view "view-switch" (moved out of SLC_Admin::render_view_switch() in 1.29.2).
 *
 * Runs inside SLC_Admin (see SLC_Admin::view()), so the private helpers (self::card_open() and so on) are available.
 * Variables: $tab.
 *
 * Colours: never write a colour or a style="" attribute in a view. Add a class to assets/slc-admin.css instead.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$simple = 'simple' === self::ui_mode();
$link   = function ( $mode, $label ) use ( $tab, $simple ) {
	$active = ( 'simple' === $mode ) === $simple;
	$url    = wp_nonce_url( admin_url( 'admin-post.php?action=slc_ui_mode&mode=' . $mode . '&tab=' . rawurlencode( $tab ) ), 'slc_ui_mode' );
	return '<a class="' . ( $active ? 'is-active' : '' ) . '" href="' . esc_url( $url ) . '"' . ( $active ? ' aria-current="true"' : '' ) . '>' . esc_html( $label ) . '</a>';
};
echo '<div class="slc-viewswitch"><span class="slc-viewswitch-label">' . esc_html__( 'View', 'speedlane-cache' ) . '</span>';
echo '<div class="slc-seg">' . $link( 'simple', __( 'Simple', 'speedlane-cache' ) ) . $link( 'advanced', __( 'Advanced', 'speedlane-cache' ) ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above.
echo '<p>' . esc_html( $simple ? __( 'Simple shows the main switches and hides the technical sections. Choose Advanced to see everything.', 'speedlane-cache' ) : __( 'Advanced shows every section and setting. Choose Simple for just the basics.', 'speedlane-cache' ) ) . '</p></div>';
