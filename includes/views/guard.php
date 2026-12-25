<?php
/**
 * Speedlane admin view "guard" (moved out of SLC_Admin::render_guard() in 1.29.2).
 *
 * Runs inside SLC_Admin (see SLC_Admin::view()), so the private helpers (self::card_open() and so on) are available.
 * Variables: none.
 *
 * Colours: never write a colour or a style="" attribute in a view. Add a class to assets/slc-admin.css instead.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$labels = SLC_Page_Exclude::short_labels();
$pages  = SLC_Guard::pages();
$events = array_slice( SLC_Guard::events(), 0, 10 );
self::card_open( __( 'Safety net', 'speedlane-cache' ), __( 'Pages where an optimization was turned off: by you from the admin bar, or automatically after visitors hit errors.', 'speedlane-cache' ) );
if ( ! SLC_Settings::get( 'guard_enabled' ) ) {
	echo '<p class="slc-note">' . esc_html__( 'Watching is off (File optimization > Safety net). Switches you set by hand still work.', 'speedlane-cache' ) . '</p>';
}

// Check after an update: the server asks for the home page itself (SLC_Postcheck).
$pc = SLC_Postcheck::last();
$undone = SLC_Postcheck::reverted();
if ( $undone ) {
	// A settings change broke the page and was put back automatically (kept for 7 days).
	/* translators: 1: names of the settings, 2: what was wrong, 3: how long ago */
	$text = sprintf( __( 'Speedlane undid a settings change %3$s ago because it broke your site (%1$s). %2$s. The settings you saved are kept under Tools > Snapshots; try them again one at a time to find the one that causes it.', 'speedlane-cache' ), implode( ', ', array_map( 'strval', ! empty( $undone['labels'] ) ? (array) $undone['labels'] : (array) $undone['keys'] ) ), ucfirst( (string) $undone['why'] ), human_time_diff( (int) $undone['time'], time() ) );
	echo '<div class="notice notice-warning inline"><p>' . esc_html( $text ) . '</p></div>';
}
if ( SLC_Postcheck::enabled() || $pc ) {
	if ( $pc && empty( $pc['ok'] ) ) {
		$what = ! empty( $pc['what'] ) ? ' (' . lcfirst( (string) $pc['what'] ) . ')' : '';
		/* translators: 1: what was changed (may be empty), 2: what is wrong, 3: how long ago */
		$text = sprintf( __( 'The check found a problem%1$s: %2$s Found %3$s ago; Speedlane asks again every hour.', 'speedlane-cache' ), $what, ucfirst( (string) $pc['why'] ) . ( ! empty( $pc['plain'] ) ? '. ' . $pc['plain'] . '.' : '.' ), human_time_diff( (int) $pc['time'], time() ) );
		echo '<div class="notice notice-error inline"><p>' . esc_html( $text ) . '</p></div>';
	} elseif ( $pc ) {
		/* translators: %s: how long ago */
		echo '<p class="slc-ok-line"><span class="slc-dot is-ok" aria-hidden="true"></span>' . esc_html( sprintf( __( 'Your pages answered normally %s ago, in the last check.', 'speedlane-cache' ), human_time_diff( (int) $pc['time'], time() ) ) ) . '</p>';
	} else {
		echo '<p class="slc-note">' . esc_html__( 'After a plugin, theme or WordPress update, or a settings change, Speedlane asks for the home page itself (and the pages you list under Cache > Alerts) and checks that it works. Nothing has been checked yet.', 'speedlane-cache' ) . '</p>';
	}
	if ( SLC_Postcheck::enabled() ) {
		echo '<p><a class="button button-small" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=slc_postcheck_run' ), 'slc_postcheck_run' ) ) . '">' . esc_html__( 'Check my pages now', 'speedlane-cache' ) . '</a></p>';
	} else {
		echo '<p class="slc-note">' . esc_html__( 'The check after an update is off (Cache > Alerts).', 'speedlane-cache' ) . '</p>';
	}
}
if ( ! $pages && ! $events ) {
	echo '<p class="slc-ok-line"><span class="slc-dot is-ok" aria-hidden="true"></span>' . esc_html__( 'Nothing has needed turning off.', 'speedlane-cache' ) . '</p>';
	self::card_close();
	return;
}

// One feature turned off automatically on many pages: the setting itself is probably the problem.
$count = array();
foreach ( $pages as $e ) {
	foreach ( $e['auto'] as $f ) {
		$count[ $f ] = isset( $count[ $f ] ) ? $count[ $f ] + 1 : 1;
	}
}
foreach ( $count as $f => $n ) {
	if ( $n >= 3 && isset( $labels[ $f ] ) ) {
		/* translators: 1: name of an optimization, 2: number of pages */
		$text = sprintf( __( '%1$s was turned off automatically on %2$d pages. Consider turning it off for the whole site (File optimization), or add the file that causes it to the exclude list.', 'speedlane-cache' ), $labels[ $f ], $n );
		echo '<div class="notice notice-warning inline"><p>' . esc_html( $text ) . '</p></div>';
	}
}

if ( $pages ) {
	echo '<div class="slc-scroll-x"><table class="slc-table"><thead><tr><th>' . esc_html__( 'Page', 'speedlane-cache' ) . '</th><th>' . esc_html__( 'Turned off', 'speedlane-cache' ) . '</th><th>' . esc_html__( 'Why', 'speedlane-cache' ) . '</th><th></th></tr></thead><tbody>';
	foreach ( $pages as $key => $e ) {
		$off = array();
		foreach ( $e['manual'] as $f ) {
			$off[] = ( isset( $labels[ $f ] ) ? $labels[ $f ] : $f ) . ' (' . __( 'by hand', 'speedlane-cache' ) . ')';
		}
		foreach ( $e['auto'] as $f ) {
			$off[] = ( isset( $labels[ $f ] ) ? $labels[ $f ] : $f ) . ' (' . __( 'automatic', 'speedlane-cache' ) . ')';
		}
		$why = '';
		if ( '' !== $e['alert'] ) {
			$why = $e['alert'];
		} elseif ( '' !== $e['note'] ) {
			$why = $e['note'];
		} elseif ( $e['manual'] ) {
			$why = __( 'Turned off from the admin bar.', 'speedlane-cache' );
		}
		if ( (int) $e['mute'] > time() ) {
			$why .= ' ' . __( 'Script errors on this page are ignored until', 'speedlane-cache' ) . ' ' . gmdate( 'Y-m-d', (int) $e['mute'] ) . '.';
		}
		$url = add_query_arg(
			array(
				'action' => 'slc_guard_reset',
				'key'    => rawurlencode( $key ),
			),
			admin_url( 'admin-post.php' )
		);
		echo '<tr><td class="slc-break"><code>' . esc_html( $key ) . '</code></td><td>' . esc_html( $off ? implode( ', ', $off ) : '-' ) . '</td><td>' . esc_html( trim( $why ) ) . '</td>';
		echo '<td><a class="button button-small" href="' . esc_url( wp_nonce_url( $url, 'slc_guard_reset' ) ) . '">' . esc_html__( 'Turn back on', 'speedlane-cache' ) . '</a></td></tr>';
	}
	echo '</tbody></table></div>';
	echo '<p class="slc-note">' . esc_html__( 'Pages you turned off with the meta box or Elementor Page Settings are not listed here.', 'speedlane-cache' ) . '</p>';
}

if ( $events ) {
	echo '<details class="slc-checks-all"><summary>' . esc_html__( 'Latest safety net events', 'speedlane-cache' ) . '</summary><div class="slc-scroll-x"><table class="slc-table"><tbody>';
	foreach ( $events as $ev ) {
		echo '<tr><td class="slc-nowrap">' . esc_html( $ev[0] ) . ' UTC</td><td>' . esc_html( $ev[1] ) . '</td><td class="slc-break"><code>' . esc_html( $ev[2] ) . '</code></td><td>' . esc_html( $ev[3] ) . '</td></tr>';
	}
	echo '</tbody></table></div></details>';
}
self::card_close();
