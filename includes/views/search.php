<?php
/**
 * Speedlane admin view "search" (moved out of SLC_Admin::render_search() in 1.29.2).
 *
 * Runs inside SLC_Admin (see SLC_Admin::view()), so the private helpers (self::card_open() and so on) are available.
 * Variables: $tabs.
 *
 * Colours: never write a colour or a style="" attribute in a view. Add a class to assets/slc-admin.css instead.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$items = self::search_index( $tabs );
$count = 0;
foreach ( $items as $it ) {
	if ( false !== strpos( $it['u'], '#slc-row-' ) ) {
		$count++;
	}
}
/* translators: %d: number of settings */
$ph = sprintf( __( 'Search all %d settings, for example “photos”, “fonts” or “email”', 'speedlane-cache' ), $count );
echo '<div class="slc-search" role="search"><label class="screen-reader-text" for="slc-search-input">' . esc_html__( 'Search settings', 'speedlane-cache' ) . '</label>';
echo '<input type="search" id="slc-search-input" class="slc-search-input" placeholder="' . esc_attr( $ph ) . '" autocomplete="off" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="slc-search-list">';
echo '<span class="slc-search-key" aria-hidden="true">/</span>';
echo '<ul id="slc-search-list" class="slc-search-list" role="listbox" hidden></ul>';
echo '<p class="slc-search-none" id="slc-search-none" role="status" hidden>' . esc_html__( 'Nothing found. Try a simpler word, such as “photos”, “cache” or “speed”.', 'speedlane-cache' ) . '</p>';
$json = wp_json_encode( $items, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
echo '<script type="application/json" id="slc-search-data">' . ( $json ? $json : '[]' ) . '</script>'; // phpcs:ignore WordPress.Security.EscapeOutput -- JSON with every HTML-significant character escaped.
echo '</div>';
