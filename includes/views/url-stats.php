<?php
/**
 * Speedlane admin view "url-stats" (moved out of SLC_Admin::render_url_stats() in 1.29.2).
 *
 * Runs inside SLC_Admin (see SLC_Admin::view()), so the private helpers (self::card_open() and so on) are available.
 * Variables: none.
 *
 * Colours: never write a colour or a style="" attribute in a view. Add a class to assets/slc-admin.css instead.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! SLC_Settings::get( 'url_stats' ) ) {
	self::card_open( __( 'Per-URL statistics', 'speedlane-cache' ), __( 'Turned off. Turn it on in Cache > Page cache.', 'speedlane-cache' ) );
	self::card_close();
	return;
}
$sorts = SLC_URL_Stats::sorts();
$sort  = isset( $_GET['slc_sort'] ) && is_string( $_GET['slc_sort'] ) && isset( $sorts[ $_GET['slc_sort'] ] ) ? $_GET['slc_sort'] : 'misses'; // phpcs:ignore WordPress.Security.NonceVerification
$rows  = SLC_URL_Stats::rows( $sort, 25 );
$total = SLC_URL_Stats::totals();

self::card_open( __( 'Per-URL statistics', 'speedlane-cache' ), __( 'How each page behaves when PHP is involved: a miss is a visitor who waited for the page to be built.', 'speedlane-cache' ) );
if ( ! $rows ) {
	echo '<p class="slc-note">' . esc_html__( 'Nothing recorded yet. Figures appear after pages have been built or served by PHP.', 'speedlane-cache' ) . '</p>';
	self::card_close();
	return;
}

echo '<p class="slc-note">' . esc_html(
	sprintf(
		/* translators: 1: number of pages, 2: PHP hits, 3: misses, 4: average build time */
		__( '%1$s pages tracked. %2$s PHP hits, %3$s misses, average build time %4$s.', 'speedlane-cache' ),
		number_format_i18n( $total['urls'] ),
		number_format_i18n( $total['hits'] ),
		number_format_i18n( $total['misses'] ),
		SLC_URL_Stats::format_ms( $total['avg'] )
	)
) . '</p>';

echo '<p class="slc-note">' . esc_html__( 'Sort by:', 'speedlane-cache' ) . ' ';
$links = array();
foreach ( $sorts as $key => $label ) {
	$links[] = $key === $sort ? '<strong>' . esc_html( $label ) . '</strong>' : '<a href="' . esc_url( self::page_url( 'dashboard', array( 'slc_sort' => $key ) ) ) . '">' . esc_html( $label ) . '</a>';
}
echo implode( ' &middot; ', $links ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- every part is escaped above.

echo '<div class="slc-scroll-x"><table class="slc-table"><thead><tr>';
foreach ( array( 'URL' => '', 'PHP hits' => 'num', 'Misses' => 'num', 'Hit rate' => 'num', 'Avg build' => 'num', 'Slowest' => 'num', 'Last build' => 'num' ) as $head => $cls ) {
	echo '<th' . ( $cls ? ' class="num"' : '' ) . '>' . esc_html( $head ) . '</th>';
}
echo '</tr></thead><tbody>';
foreach ( $rows as $r ) {
	echo '<tr><td class="slc-break"><code>' . esc_html( $r['url'] ) . '</code>';
	foreach ( SLC_URL_Stats::hints( $r ) as $hint ) {
		echo '<span class="slc-hint"><span class="slc-dot is-' . esc_attr( $hint[0] ) . '" aria-hidden="true"></span><span>' . esc_html( $hint[1] ) . '</span></span>';
	}
	echo '</td>';
	echo '<td class="num">' . esc_html( number_format_i18n( $r['hits'] ) ) . '</td>';
	echo '<td class="num">' . esc_html( number_format_i18n( $r['misses'] ) ) . '</td>';
	echo '<td class="num">' . esc_html( null === $r['rate'] ? '-' : number_format_i18n( $r['rate'] * 100, 0 ) . '%' ) . '</td>';
	echo '<td class="num">' . esc_html( SLC_URL_Stats::format_ms( $r['avg'] ) ) . '</td>';
	echo '<td class="num">' . esc_html( SLC_URL_Stats::format_ms( $r['slowest'] ) ) . '</td>';
	echo '<td class="num">' . esc_html( SLC_URL_Stats::format_ms( $r['last'] ) ) . ( $r['last_build_at'] ? '<br><small>' . esc_html( human_time_diff( $r['last_build_at'] ) . ' ago' ) . '</small>' : '' ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above.
}
echo '</tbody></table></div>';

echo '<p class="slc-note">' . esc_html__( 'The line under each address points at the most likely reason it is slow, worked out from these figures and from your settings. It is a pointer, not a diagnosis.', 'speedlane-cache' ) . '</p>';

echo '<p class="slc-note">' . esc_html__( 'Only requests that reach PHP are counted. When Apache serves a saved page straight from disk, PHP never starts, so those visits are not in these figures: the hit rate is the share of PHP-handled requests that found a saved page. Misses and build times are always complete. Background builds (preload, refresh) add to build times but not to misses.', 'speedlane-cache' ) . '</p>';

echo '<p><a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=slc_reset_url_stats' ), 'slc_reset_url_stats' ) ) . '" onclick="return confirm(\'' . esc_js( __( 'Reset all per-URL statistics?', 'speedlane-cache' ) ) . '\');">' . esc_html__( 'Reset statistics', 'speedlane-cache' ) . '</a></p>';
self::card_close();
