<?php
/**
 * Speedlane admin view "site-types" (1.43.3): site-type presets (Elementor site, WooCommerce shop, Blog).
 *
 * Runs inside SLC_Admin (see SLC_Admin::view()), so the private helpers (self::card_open() and so on) are available.
 * Variables: none.
 *
 * Colours: never write a colour or a style="" attribute in a view. Add a class to assets/slc-admin.css instead.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$presets = SLC_Presets::presets();
$current = SLC_Presets::current();
$backup  = SLC_Presets::backup();

self::card_open( __( 'Site type', 'speedlane-cache' ), __( 'What kind of site is this? Pick the closest one. It starts from the Recommended setup, then sets what that kind of site needs, and adds the right pages to the never-cache list. You can still change any setting afterwards, and Undo puts your old settings back.', 'speedlane-cache' ) );
if ( '' !== $current ) {
	echo '<p class="slc-quick-now">' . esc_html__( 'Your settings now match:', 'speedlane-cache' ) . ' <span class="slc-badge">' . esc_html( $presets[ $current ]['title'] ) . '</span></p>';
}
echo '<div class="slc-quick-grid">';
foreach ( $presets as $id => $p ) {
	$is_now = $id === $current;
	$url    = wp_nonce_url( admin_url( 'admin-post.php?action=slc_preset_apply&preset=' . $id ), 'slc_preset_apply' );
	echo '<div class="slc-quick-opt' . ( $is_now ? ' is-current' : '' ) . '">';
	echo '<h4>' . esc_html( $p['title'] ) . '</h4><span class="slc-quick-tag">' . esc_html( $p['badge'] ) . '</span>';
	if ( ! empty( $p['detected'] ) ) {
		echo '<span class="slc-quick-tag">' . esc_html__( 'Found on this site', 'speedlane-cache' ) . '</span>';
	}
	echo '<p>' . esc_html( $p['for'] ) . '</p><ul>';
	foreach ( $p['items'] as $item ) {
		echo '<li>' . esc_html( $item ) . '</li>';
	}
	echo '</ul>';
	if ( $is_now ) {
		echo '<span class="button" aria-disabled="true">' . esc_html__( 'In use', 'speedlane-cache' ) . '</span>';
	} else {
		echo '<a class="button' . ( ! empty( $p['detected'] ) ? ' button-primary' : '' ) . '" href="' . esc_url( $url ) . '" onclick="return confirm(' . esc_attr( wp_json_encode( $p['ask'] ) ) . ');">' . esc_html( sprintf( /* translators: %s: preset name */ __( 'Use %s', 'speedlane-cache' ), $p['title'] ) ) . '</a>';
	}
	echo '</div>';
}
echo '</div>';
echo '<p class="slc-note">' . esc_html__( 'A site type does not change Delay JavaScript, Merge files, Critical CSS, Unused CSS, Cloudflare, the CDN or the lists you wrote yourself. Pages are only ever added to the never-cache lists, never taken off.', 'speedlane-cache' ) . '</p>';
if ( $backup ) {
	$undo = wp_nonce_url( admin_url( 'admin-post.php?action=slc_preset_undo' ), 'slc_preset_undo' );
	echo '<p class="slc-quick-undo"><a class="button" href="' . esc_url( $undo ) . '">' . esc_html__( 'Undo last site type', 'speedlane-cache' ) . '</a> <span>' . esc_html( sprintf( /* translators: %s: how long ago */ __( 'Goes back to the settings you had %s ago.', 'speedlane-cache' ), human_time_diff( (int) $backup['time'] ) ) ) . '</span></p>';
}
self::card_close();
