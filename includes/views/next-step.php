<?php
/**
 * Speedlane admin view "next-step" (moved out of SLC_Admin::render_next_step() in 1.29.2).
 *
 * Runs inside SLC_Admin (see SLC_Admin::view()), so the private helpers (self::card_open() and so on) are available.
 * Variables: $health.
 *
 * Colours: never write a colour or a style="" attribute in a view. Add a class to assets/slc-admin.css instead.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( 'bad' === $health['state'] ) {
	return; // The problems card below comes first.
}
$tabs = array();
foreach ( self::nav() as $group ) {
	foreach ( $group[1] as $slug => $name ) {
		$tabs[ $slug ] = $name;
	}
}
$skipped = self::next_skipped();
$todo    = array();
foreach ( self::next_steps() as $st ) {
	if ( $st[1] && isset( $tabs[ $st[2] ] ) && ( 'cache_on' === $st[0] || ! in_array( $st[0], $skipped, true ) ) ) {
		$todo[] = $st;
	}
}
$reset = wp_nonce_url( admin_url( 'admin-post.php?action=slc_next_skip&id=reset' ), 'slc_next_skip' );

echo '<section class="slc-card slc-next"><div class="slc-next-body">';
if ( ! $todo ) {
	echo '<span class="slc-next-badge is-done">' . esc_html__( 'All set', 'speedlane-cache' ) . '</span>';
	echo '<h3>' . esc_html( $skipped ? __( 'You have been through every tip.', 'speedlane-cache' ) : __( 'Your cache is working and the basic speed-ups are on.', 'speedlane-cache' ) ) . '</h3>';
	echo '<p>' . esc_html( $skipped ? __( 'Some tips were skipped, which is fine.', 'speedlane-cache' ) : __( 'Nothing else is needed right now.', 'speedlane-cache' ) ) . ' ';
	if ( $skipped ) {
		echo '<a href="' . esc_url( $reset ) . '">' . esc_html__( 'Show the tips I skipped', 'speedlane-cache' ) . '</a>';
	}
	echo '</p></div></section>';
	return;
}
$st   = $todo[0];
$lead = $st[1] && 'cache_on' === $st[0] ? __( 'Next:', 'speedlane-cache' ) : ( 'ok' === $health['state'] ? __( 'Your cache is working. Next:', 'speedlane-cache' ) : __( 'Your cache is on. Next:', 'speedlane-cache' ) );
echo '<span class="slc-next-badge">' . esc_html__( 'Next step', 'speedlane-cache' ) . '</span>';
echo '<h3>' . esc_html( $lead . ' ' . $st[4] ) . '</h3>';
echo '<p>' . self::term_html( $st[5] ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in term_html().
echo '<div class="slc-next-actions"><a class="button button-primary" href="' . esc_url( self::page_url( $st[2] ) . '#slc-row-' . $st[3] ) . '">' . esc_html__( 'Show me where', 'speedlane-cache' ) . '</a>';
if ( 'cache_on' !== $st[0] ) {
	echo '<a class="slc-next-skip" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=slc_next_skip&id=' . $st[0] ), 'slc_next_skip' ) ) . '">' . esc_html__( 'Not now', 'speedlane-cache' ) . '</a>';
}
$more = count( $todo ) - 1;
if ( $more > 0 ) {
	/* translators: %d: number of further tips */
	echo '<span class="slc-next-more">' . esc_html( sprintf( _n( '%d more tip after this one', '%d more tips after this one', $more, 'speedlane-cache' ), $more ) ) . '</span>';
}
if ( $skipped ) {
	echo '<a class="slc-next-skip" href="' . esc_url( $reset ) . '">' . esc_html__( 'Show skipped tips', 'speedlane-cache' ) . '</a>';
}
echo '</div></div></section>';
