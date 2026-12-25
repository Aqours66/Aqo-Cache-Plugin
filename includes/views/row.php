<?php
/**
 * Speedlane admin view "row" (moved out of SLC_Admin::render_row() in 1.29.2).
 *
 * Runs inside SLC_Admin (see SLC_Admin::view()), so the private helpers (self::card_open() and so on) are available.
 * Variables: $key, $label, $help, $hide (true: not shown in Simple view, but still part of the form).
 *
 * Colours: never write a colour or a style="" attribute in a view. Add a class to assets/slc-admin.css instead.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$schema = SLC_Settings::schema();
if ( ! isset( $schema[ $key ] ) ) {
	return;
}
$type  = $schema[ $key ][0];
$value = SLC_Settings::get( $key );
$id    = 'slc_' . $key;
$deps  = self::depends();
$wide  = in_array( $type, array( 'lines', 'css' ), true );
$attr  = ( isset( $deps[ $key ] ) ? ' data-depends="' . esc_attr( $deps[ $key ] ) . '"' : '' ) . ' id="slc-row-' . esc_attr( $key ) . '"';
list( $short, $more ) = self::split_help( $help );

echo '<div class="slc-row' . ( $wide ? ' is-wide' : '' ) . ( ! empty( $hide ) ? ' slc-simple-hide' : '' ) . '"' . $attr . '>'; // phpcs:ignore WordPress.Security.EscapeOutput
echo '<div class="slc-row-text"><label class="slc-row-title" for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';
if ( in_array( $key, self::risky(), true ) ) {
	echo '<span class="slc-tag">Test after enabling</span>';
}
if ( '' !== $short ) {
	echo '<p class="slc-row-help">' . self::term_html( $short ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in term_html().
}
if ( '' !== $more ) {
	echo '<details class="slc-more"><summary>More detail</summary><p>' . self::term_html( $more ) . '</p></details>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in term_html().
}
if ( 'delay_keywords' === $key ) {
	self::render_presets( $key );
}
echo '</div><div class="slc-row-control">';
switch ( $type ) {
	case 'bool':
		echo '<span class="slc-switch"><input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $key ) . '" value="1" ' . checked( (int) $value, 1, false ) . '><span class="slc-switch-ui" aria-hidden="true"></span></span>';
		break;
	case 'int':
		echo '<input type="number" min="0" id="' . esc_attr( $id ) . '" name="' . esc_attr( $key ) . '" value="' . esc_attr( $value ) . '">';
		break;
	case 'enum':
		echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $key ) . '">';
		foreach ( $schema[ $key ][3] as $opt ) {
			echo '<option value="' . esc_attr( $opt ) . '" ' . selected( $value, $opt, false ) . '>' . esc_html( isset( $schema[ $key ][4][ $opt ] ) ? $schema[ $key ][4][ $opt ] : ucfirst( $opt ) ) . '</option>';
		}
		echo '</select>';
		break;
	case 'text':
		echo '<input type="text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $key ) . '" value="' . esc_attr( $value ) . '" class="regular-text" spellcheck="false" autocomplete="off"' . ( 'cdn_url' === $key ? ' placeholder="https://cdn.example.com"' : ( '' ) ) . '>';
		break;
	default:
		$rows = max( 3, min( 10, substr_count( (string) $value, "\n" ) + 2 ) );
		echo '<textarea id="' . esc_attr( $id ) . '" name="' . esc_attr( $key ) . '" rows="' . (int) $rows . '" spellcheck="false">' . esc_textarea( $value ) . '</textarea>';
}
echo '</div></div>';
