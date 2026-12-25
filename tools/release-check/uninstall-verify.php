<?php
// Run with `wp eval-file` after uninstall: anything of Speedlane's still stored is a leftover.
global $wpdb;
$left = array();
$find = array(
	'option'   => "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '%slc\\_%' AND option_name NOT LIKE '%slc\\_rc\\_%'",
	'usermeta' => "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE '%slc\\_%'",
	'postmeta' => "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE '%slc\\_%'",
);
foreach ( $find as $kind => $sql ) {
	foreach ( $wpdb->get_col( $sql ) as $name ) {
		$left[] = "$kind $name";
	}
}
foreach ( (array) _get_cron_array() as $hooks ) {
	foreach ( array_keys( (array) $hooks ) as $hook ) {
		if ( 0 === strpos( $hook, 'slc_' ) ) {
			$left[] = "cron $hook";
		}
	}
}
foreach ( array( WP_CONTENT_DIR . '/cache/speedlane', WP_CONTENT_DIR . '/db-error.php', ABSPATH . '.htaccess.slc-backup' ) as $path ) {
	if ( file_exists( $path ) ) {
		$left[] = "file $path";
	}
}
if ( is_file( ABSPATH . '.htaccess' ) && false !== strpos( file_get_contents( ABSPATH . '.htaccess' ), 'Speedlane' ) ) {
	$left[] = '.htaccess rules';
}
if ( $left ) {
	WP_CLI::error( count( $left ) . " leftover(s):\n  " . implode( "\n  ", $left ) );
}
WP_CLI::success( 'no leftovers' );
