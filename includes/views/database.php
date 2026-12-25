<?php
/**
 * Speedlane admin view "database" (moved out of SLC_Admin::render_database() in 1.29.2).
 *
 * Runs inside SLC_Admin (see SLC_Admin::view()), so the private helpers (self::card_open() and so on) are available.
 * Variables: none.
 *
 * Colours: never write a colour or a style="" attribute in a view. Add a class to assets/slc-admin.css instead.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$items  = SLC_DBClean::items();
$counts = SLC_DBClean::counts();
self::page_head( __( 'Database', 'speedlane-cache' ), __( 'Remove the clutter WordPress leaves behind. Take a database backup first, because deleted rows cannot be restored.', 'speedlane-cache' ) );

$report = get_transient( 'slc_db_report' );
if ( is_array( $report ) ) {
	delete_transient( 'slc_db_report' );
	$parts = array();
	$more = isset( $report['_more'] ) && is_array( $report['_more'] ) ? $report['_more'] : array();
	foreach ( $report as $key => $n ) {
		if ( isset( $items[ $key ] ) ) {
			$parts[] = esc_html( $items[ $key ][0] ) . ': ' . esc_html( number_format_i18n( $n ) );
		}
	}
	echo '<div class="notice notice-info inline"><p><strong>Removed:</strong> ' . ( $parts ? implode( ' &middot; ', $parts ) : 'nothing selected.' ) . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput
	if ( $more ) {
		$names = array();
		foreach ( $more as $key ) {
			if ( isset( $items[ $key ] ) ) {
				$names[] = $items[ $key ][0];
			}
		}
		echo '<div class="notice notice-warning inline"><p>' . esc_html( sprintf( /* translators: %s: list of items */ __( 'Cleaning was done in short steps to keep your site responsive, and some is left (%s). Press Clean selected again to continue.', 'speedlane-cache' ), implode( ', ', $names ) ) ) . '</p></div>';
	}
}

self::card_open( __( 'Clean now', 'speedlane-cache' ), __( 'Tick what to delete, then press Clean selected. Found is how many of each item exist right now; an item with 0 is greyed out because there is nothing to clean. Deleted rows cannot be restored, so take a backup first.', 'speedlane-cache' ) );
echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(\'Delete the selected items permanently?\');">';
echo '<input type="hidden" name="action" value="slc_db_clean">';
wp_nonce_field( 'slc_db_clean' );
echo '<table class="slc-table"><thead><tr><th class="slc-w-28"><span class="screen-reader-text">Select</span></th><th>Item</th><th class="num">Found</th></tr></thead><tbody>';
foreach ( $items as $key => $meta ) {
	echo '<tr><td><input type="checkbox" id="slc_db_' . esc_attr( $key ) . '" name="slc_db[]" value="' . esc_attr( $key ) . '" ' . ( $counts[ $key ] > 0 ? 'checked' : 'disabled' ) . '></td>';
	echo '<td><label for="slc_db_' . esc_attr( $key ) . '"><strong>' . esc_html( $meta[0] ) . '</strong></label>' . ( $meta[1] ? '<span class="slc-sub">' . esc_html( $meta[1] ) . '</span>' : '' ) . '</td>';
	echo '<td class="num">' . esc_html( number_format_i18n( $counts[ $key ] ) ) . '</td></tr>';
}
echo '</tbody></table>';
echo '<div class="slc-inline-actions"><button type="submit" class="button button-primary">Clean selected</button></div>';
echo '</form>';
self::card_close();

self::card_open( __( 'Optimize tables', 'speedlane-cache' ), __( 'Runs OPTIMIZE TABLE on the main WordPress tables. Do it at a quiet time.', 'speedlane-cache' ) );
echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
echo '<input type="hidden" name="action" value="slc_db_optimize">';
wp_nonce_field( 'slc_db_optimize' );
echo '<button type="submit" class="button">Optimize database tables</button>';
echo '</form>';
self::card_close();

self::render_autoload();

echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
echo '<input type="hidden" name="action" value="slc_db_save"><input type="hidden" name="slc_tab" value="database">';
wp_nonce_field( 'slc_db_save' );
self::card_open( __( 'Scheduled cleanup', 'speedlane-cache' ), __( 'Runs through WP-Cron. Only the items ticked here are cleaned.', 'speedlane-cache' ) );
self::render_row( 'db_schedule', 'Run automatically', 'Cleans the ticked items by itself on the schedule you pick, so you do not have to remember. It runs through WP-Cron, the timer built into WordPress, which starts when someone visits your site. Off means nothing is cleaned automatically. The choice is saved when you press Save schedule.' );
echo '<div class="slc-checklist">';
foreach ( $items as $key => $meta ) {
	echo '<label><input type="checkbox" name="db_auto_' . esc_attr( $key ) . '" value="1" ' . checked( (int) SLC_Settings::get( 'db_auto_' . $key ), 1, false ) . '> ' . esc_html( $meta[0] ) . '</label>';
}
echo '</div>';
echo '<div class="slc-inline-actions"><button type="submit" class="button button-primary">Save schedule</button></div>';
self::card_close();
echo '</form>';
