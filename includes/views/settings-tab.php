<?php
/**
 * Speedlane admin view "settings-tab" (moved out of SLC_Admin::render_settings_tab() in 1.29.2).
 *
 * Runs inside SLC_Admin (see SLC_Admin::view()), so the private helpers (self::card_open() and so on) are available.
 * Variables: $tab.
 *
 * Colours: never write a colour or a style="" attribute in a view. Add a class to assets/slc-admin.css instead.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$fields = self::tab_fields();
$layout = self::layout();
if ( ! isset( $fields[ $tab ], $layout[ $tab ] ) ) {
	return;
}
$rows = array();
foreach ( $fields[ $tab ] as $f ) {
	$rows[ $f[0] ] = $f;
}
$def = $layout[ $tab ];
self::page_head( $def[0], $def[1] );
if ( 'woo' === $tab && ! SLC_Woo::active() ) {
	echo '<div class="notice notice-warning inline"><p>WooCommerce is not active. These options do nothing until it is.</p></div>';
}

echo '<form class="slc-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
echo '<input type="hidden" name="action" value="slc_save"><input type="hidden" name="slc_tab" value="' . esc_attr( $tab ) . '">';
wp_nonce_field( 'slc_save' );

$schema = SLC_Settings::schema();
$differs = function ( $key ) use ( $schema ) {
	return isset( $schema[ $key ] ) && str_replace( "\r", '', trim( (string) SLC_Settings::get( $key ) ) ) !== (string) $schema[ $key ][1];
};

// Simple view shows only the main switches, plus any switch the person has turned on. The rest is hidden with a
// class, never left out: every field must stay in the form, or saving would reset it.
$simple = self::data( 'simple' );
$main   = 'simple' === self::ui_mode() && isset( $simple[ $tab ] ) ? $simple[ $tab ] : null;
$is_simple = 'simple' === self::ui_mode();
$na        = $is_simple ? self::not_applicable() : array(); // Settings that do nothing on this site (e.g. Elementor ones without Elementor).
$hidden    = array();
foreach ( $rows as $key => $f ) {
	$turned_on = isset( $schema[ $key ] ) && 'bool' === $schema[ $key ][0] && ! $schema[ $key ][1] && SLC_Settings::get( $key );
	if ( null !== $main && ! in_array( $key, $main, true ) && ! $turned_on ) {
		$hidden[ $key ] = true;
	} elseif ( isset( $na[ $key ] ) && ! $differs( $key ) ) {
		$hidden[ $key ] = true;
	}
}
if ( $hidden ) {
	$n_changed = count( array_filter( array_keys( $hidden ), $differs ) );
	$all_url   = wp_nonce_url( admin_url( 'admin-post.php?action=slc_ui_mode&mode=advanced&tab=' . rawurlencode( $tab ) ), 'slc_ui_mode' );
	/* translators: %d: number of settings not shown */
	$note = sprintf( __( 'Simple view shows the main switches. %d more settings are hidden.', 'speedlane-cache' ), count( $hidden ) );
	if ( $n_changed ) {
		/* translators: %d: number of hidden settings that differ from their default */
		$note .= ' ' . sprintf( __( 'Changed from the default among them: %d.', 'speedlane-cache' ), $n_changed );
	}
	echo '<p class="slc-note">' . esc_html( $note ) . ' <a href="' . esc_url( $all_url ) . '">' . esc_html__( 'Show all settings', 'speedlane-cache' ) . '</a></p>';
}
$all_hidden = function ( $keys ) use ( $rows, $hidden ) {
	foreach ( $keys as $key ) {
		if ( isset( $rows[ $key ] ) && ! isset( $hidden[ $key ] ) ) {
			return false;
		}
	}
	return true;
};

$used     = array();
$advanced = array();
$print    = function ( $section ) use ( $rows, &$used, $hidden, $all_hidden ) {
	self::card_open( $section[0], $section[1], $all_hidden( $section[2] ) ? 'slc-simple-hide' : '' );
	foreach ( $section[2] as $key ) {
		if ( isset( $rows[ $key ] ) ) {
			self::render_row( $key, $rows[ $key ][1], $rows[ $key ][2], isset( $hidden[ $key ] ) );
			$used[ $key ] = true;
		}
	}
	self::card_close();
};
foreach ( $def[2] as $section ) {
	if ( empty( $section[3] ) ) {
		$print( $section );
	} else {
		$advanced[] = $section;
	}
}
// Anything not placed in a section above still gets shown.
$left = array_diff_key( $rows, $used );
foreach ( $advanced as $section ) {
	$left = array_diff_key( $left, array_flip( $section[2] ) );
}
if ( $left ) {
	self::card_open( __( 'More', 'speedlane-cache' ) );
	foreach ( $left as $f ) {
		self::render_row( $f[0], $f[1], $f[2] );
	}
	self::card_close();
}

// Rarely used sections, closed until asked for. Their fields are still part of the form, so Save keeps them.
if ( $advanced ) {
	$names   = array();
	$changed = 0;
	$keys    = array();
	foreach ( $advanced as $section ) {
		$names[] = $section[0];
		foreach ( $section[2] as $key ) {
			$keys[] = $key;
			if ( $differs( $key ) ) {
				$changed++;
			}
		}
	}
	echo '<details class="slc-advanced' . ( $all_hidden( $keys ) ? ' slc-simple-hide' : '' ) . '"><summary><span class="slc-advanced-title">' . esc_html__( 'Advanced settings', 'speedlane-cache' ) . '</span>';
	if ( $changed ) {
		/* translators: %d: number of settings that differ from their default */
		echo '<span class="slc-advanced-count">' . esc_html( sprintf( __( '%d changed', 'speedlane-cache' ), $changed ) ) . '</span>';
	}
	echo '<span class="slc-advanced-list">' . esc_html( implode( ' · ', $names ) ) . '</span></summary>';
	foreach ( $advanced as $section ) {
		$print( $section );
	}
	echo '</details>';
}

echo '<div class="slc-savebar"><div class="slc-savebar-msg"><strong>Unsaved changes.</strong>Saving clears the cached pages and warms them again.</div>';
echo '<button type="button" class="button slc-discard">Discard</button>';
echo '<button type="submit" class="button button-primary">Save and clear cache</button></div>';
echo '</form>';

if ( 'critical' === $tab ) {
	echo '<div class="slc-legacy">';
	SLC_AutoCss::status_line();
	SLC_Critical::render_panel();
	SLC_Unused::render_panel();
	echo '</div>';
}
if ( 'images' === $tab ) {
	echo '<div class="slc-legacy">';
	SLC_Images::render_panel();
	echo '</div>';
}
