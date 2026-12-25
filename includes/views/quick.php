<?php
/**
 * Speedlane admin view "quick" (moved out of SLC_Admin::render_quick() in 1.29.2).
 *
 * Runs inside SLC_Admin (see SLC_Admin::view()), so the private helpers (self::card_open() and so on) are available.
 * Variables: none.
 *
 * Colours: never write a colour or a style="" attribute in a view. Add a class to assets/slc-admin.css instead.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$levels  = SLC_Quick::levels();
$current = SLC_Quick::current_level();
$backup  = SLC_Quick::backup();

self::card_open( __( 'Quick setup', 'speedlane-cache' ), __( 'Not sure which settings to use? Pick a level. One click sets a sensible group of settings and clears the cache. You can still change any setting afterwards, and Undo puts your old settings back.', 'speedlane-cache' ) );
if ( 'custom' === $current ) {
	echo '<p class="slc-quick-now">' . esc_html__( 'Your settings now: custom (you or a previous setup changed individual settings).', 'speedlane-cache' ) . '</p>';
} else {
	echo '<p class="slc-quick-now">' . esc_html__( 'Your settings now match:', 'speedlane-cache' ) . ' <span class="slc-badge">' . esc_html( $levels[ $current ]['title'] ) . '</span></p>';
}
echo '<div class="slc-quick-grid">';
foreach ( $levels as $id => $level ) {
	$is_now = $id === $current;
	$url    = wp_nonce_url( admin_url( 'admin-post.php?action=slc_quick_apply&level=' . $id ), 'slc_quick_apply' );
	$ask    = 'advanced' === $id
		? __( 'Apply the Advanced setup? It changes how scripts and images load, so check your main pages afterwards. The cache is cleared.', 'speedlane-cache' )
		: __( 'Apply this setup? Your current optimization settings are replaced and the cache is cleared. You can undo it.', 'speedlane-cache' );
	echo '<div class="slc-quick-opt' . ( $is_now ? ' is-current' : '' ) . ( 'recommended' === $id ? ' is-featured' : '' ) . '">';
	echo '<h4>' . esc_html( $level['title'] ) . '</h4><span class="slc-quick-tag">' . esc_html( $level['badge'] ) . '</span>';
	echo '<p>' . esc_html( $level['for'] ) . '</p>';
	if ( ! empty( $level['adjusted'] ) ) {
		echo '<p class="slc-quick-site">' . esc_html( sprintf( /* translators: %s: names of the plugins found, such as Elementor */ __( 'Adjusted for this site: %s', 'speedlane-cache' ), implode( ', ', $level['adjusted'] ) ) ) . '</p>';
	}
	echo '<ul>';
	foreach ( $level['items'] as $item ) {
		echo '<li>' . esc_html( $item ) . '</li>';
	}
	echo '</ul>';
	if ( $is_now ) {
		echo '<span class="button" aria-disabled="true">' . esc_html__( 'In use', 'speedlane-cache' ) . '</span>';
	} else {
		echo '<a class="button' . ( 'recommended' === $id ? ' button-primary' : '' ) . '" href="' . esc_url( $url ) . '" onclick="return confirm(' . esc_attr( wp_json_encode( $ask ) ) . ');">' . esc_html( sprintf( /* translators: %s: level name */ __( 'Use %s', 'speedlane-cache' ), $level['title'] ) ) . '</a>';
	}
	echo '</div>';
}
echo '</div>';
echo '<p class="slc-note">' . esc_html__( 'Quick setup does not change Critical CSS, Unused CSS, Merge files, Delay JavaScript, Cloudflare, the CDN or your never-cache lists. Those stay as you set them.', 'speedlane-cache' ) . '</p>';
if ( $backup ) {
	$undo = wp_nonce_url( admin_url( 'admin-post.php?action=slc_quick_undo' ), 'slc_quick_undo' );
	echo '<p class="slc-quick-undo"><a class="button" href="' . esc_url( $undo ) . '">' . esc_html__( 'Undo last Quick setup', 'speedlane-cache' ) . '</a> <span>' . esc_html( sprintf( /* translators: %s: how long ago */ __( 'Goes back to the settings you had %s ago.', 'speedlane-cache' ), human_time_diff( isset( $backup['time'] ) ? (int) $backup['time'] : time() ) ) ) . '</span></p>';
}
self::card_close();
