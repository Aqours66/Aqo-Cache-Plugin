<?php
/**
 * Speedlane admin view "page" (moved out of SLC_Admin::render() in 1.29.2).
 *
 * Runs inside SLC_Admin (see SLC_Admin::view()), so the private helpers (self::card_open() and so on) are available.
 * Variables: none.
 *
 * Colours: never write a colour or a style="" attribute in a view. Add a class to assets/slc-admin.css instead.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! current_user_can( 'manage_options' ) ) {
	return;
}
$nav  = self::nav();
$tabs = array();
foreach ( $nav as $group ) {
	foreach ( $group[1] as $slug => $name ) {
		$tabs[ $slug ] = $name;
	}
}
$tab = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'dashboard'; // phpcs:ignore WordPress.Security.NonceVerification
if ( ! isset( $tabs[ $tab ] ) ) {
	$tab = 'dashboard';
}

$checks = 'dashboard' === $tab ? self::checks() : null;
$health = self::health( $checks );

$theme = apply_filters( 'slc_admin_theme', 'calm' ); // 'calm' (light, default) or 'midnight' (dark).
echo '<div class="wrap slc-app' . ( 'midnight' === $theme ? '' : ' slc-calm' ) . '">';
echo '<header class="slc-top"><div class="slc-brand"><span class="slc-logo" aria-hidden="true"><svg viewBox="0 0 24 24" width="20" height="20" fill="currentColor" focusable="false"><path d="M13.2 2 4.5 13.6h5.6L9 22l9.5-12.2h-5.9L13.2 2z"/></svg></span><h1>Speedlane Cache</h1><span class="slc-version">v' . esc_html( SLC_VERSION ) . '</span></div>';
echo '<div class="slc-top-side"><span class="slc-pill is-' . esc_attr( $health['state'] ) . '"><span class="slc-dot" aria-hidden="true"></span>' . esc_html( $health['label'] ) . '</span>';
echo '<a class="button button-primary" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=slc_clear_pages' ), 'slc_clear_pages' ) ) . '">Clear cache</a>';
echo '<a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=slc_preload' ), 'slc_preload' ) ) . '">' . esc_html( 'simple' === self::ui_mode() ? __( 'Save pages ahead of time', 'speedlane-cache' ) : __( 'Start preload', 'speedlane-cache' ) ) . '</a>';
echo '<a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=slc_safe_mode' ), 'slc_safe_mode' ) ) . '">' . ( SLC_Settings::get( 'safe_mode' ) ? 'Turn safe mode off' : 'Safe mode' ) . '</a>';
echo '</div></header>';

echo '<div class="slc-shell"><nav class="slc-nav" aria-label="Speedlane Cache sections">';
self::render_view_switch( $tab );
foreach ( $nav as $group ) {
	if ( '' !== $group[0] ) {
		echo '<div class="slc-nav-group">' . esc_html( $group[0] ) . '</div>';
	}
	foreach ( $group[1] as $slug => $name ) {
		echo '<a href="' . esc_url( self::page_url( $slug ) ) . '"' . ( $slug === $tab ? ' aria-current="page"' : '' ) . '>' . esc_html( $name ) . '</a>';
	}
}
echo '</nav><main class="slc-main"><hr class="wp-header-end">';
self::render_search( $tabs );
if ( SLC_Settings::get( 'safe_mode' ) ) {
	echo '<div class="notice notice-warning inline"><p><strong>Safe mode is on.</strong> Pages are still cached and served fast, but minify, combine, defer/delay JS, critical CSS, unused CSS removal, lazy load, font and connection hints, and the Extras are switched off for every visitor. Your settings are kept. <a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=slc_safe_mode' ), 'slc_safe_mode' ) ) . '">Turn safe mode off</a></p></div>';
}

if ( 'dashboard' === $tab ) {
	self::render_dashboard( $checks, $health );
} elseif ( 'test' === $tab ) {
	self::render_test();
} elseif ( 'tools' === $tab ) {
	self::render_tools();
} elseif ( 'nginx' === $tab ) {
	self::render_nginx();
} elseif ( 'database' === $tab ) {
	self::render_database();
} elseif ( 'cloudflare' === $tab ) {
	self::render_cloudflare();
} elseif ( 'debug' === $tab ) {
	self::page_head( __( 'Debug', 'speedlane-cache' ), __( 'Find out why a page is or is not cached, and download a report for support.', 'speedlane-cache' ) );
	echo '<div class="slc-legacy">';
	SLC_Debug::render();
	echo '</div>';
} else {
	self::render_settings_tab( $tab );
}
echo '</main></div></div>';
