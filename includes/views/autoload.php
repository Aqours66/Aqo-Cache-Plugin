<?php
/**
 * Speedlane admin view "autoload" (moved out of SLC_Admin::render_autoload() in 1.29.2).
 *
 * Runs inside SLC_Admin (see SLC_Admin::view()), so the private helpers (self::card_open() and so on) are available.
 * Variables: none.
 *
 * Colours: never write a colour or a style="" attribute in a view. Add a class to assets/slc-admin.css instead.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sum  = SLC_DBClean::autoload_summary();
$top  = SLC_DBClean::autoload_top( 20 );
$warn = (int) apply_filters( 'slc_autoload_warn_bytes', 1000000 );
self::card_open( __( 'Autoloaded options', 'speedlane-cache' ), __( 'WordPress reads these options from the database on every request, before it builds the page. A lot of data here slows down every page that is not cached yet, and the whole admin. This list only shows them: nothing is changed or deleted.', 'speedlane-cache' ) );

$class = ( $warn > 0 && $sum['bytes'] > $warn ) ? 'is-warn' : 'is-ok';
echo '<p class="slc-' . ( 'is-warn' === $class ? 'note' : 'ok-line' ) . '"><span class="slc-dot ' . esc_attr( $class ) . '" aria-hidden="true"></span> ';
echo esc_html(
	sprintf(
		/* translators: 1: size, 2: number of options */
		__( '%1$s in %2$s options.', 'speedlane-cache' ),
		size_format( $sum['bytes'] ),
		number_format_i18n( $sum['count'] )
	)
);
echo ' ' . esc_html( 'is-warn' === $class ? __( 'That is a lot. Look at the biggest ones below.', 'speedlane-cache' ) : __( 'That is a normal size. A common rule of thumb is to stay under about 1 MB.', 'speedlane-cache' ) ) . '</p>';

if ( $top ) {
	echo '<div class="slc-scroll-x"><table class="slc-table"><thead><tr><th>' . esc_html__( 'Option', 'speedlane-cache' ) . '</th><th class="num">' . esc_html__( 'Size', 'speedlane-cache' ) . '</th><th>' . esc_html__( 'Probably from', 'speedlane-cache' ) . '</th></tr></thead><tbody>';
	$transients = 0;
	foreach ( $top as $row ) {
		$name = strlen( $row['name'] ) > 60 ? substr( $row['name'], 0, 57 ) . '...' : $row['name'];
		if ( 0 === strpos( $row['owner'], 'Temporary' ) ) {
			$transients++;
		}
		echo '<tr><td><code title="' . esc_attr( $row['name'] ) . '">' . esc_html( $name ) . '</code></td><td class="num">' . esc_html( size_format( $row['bytes'] ) ) . '</td><td>' . ( '' !== $row['owner'] ? esc_html( $row['owner'] ) : '&mdash;' ) . '</td></tr>';
	}
	echo '</tbody></table></div>';
	echo '<p class="slc-sub">' . esc_html__( '“Probably from” is a guess made from the option’s name. Check before you act on it.', 'speedlane-cache' ) . '</p>';
	if ( $transients > 0 ) {
		echo '<p class="slc-sub">' . esc_html__( 'Temporary data (transients) that is already expired can be removed with “Expired transients” in Clean now above.', 'speedlane-cache' ) . '</p>';
	}
}
echo '<p class="slc-sub">' . esc_html__( 'If a big option belongs to a plugin you no longer use, removing that plugin’s data is the real fix. If it belongs to a plugin you keep, ask its support whether it can stop loading that option on every request. Take a database backup before changing anything.', 'speedlane-cache' ) . '</p>';
self::card_close();
