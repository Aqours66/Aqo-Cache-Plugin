<?php
// Run with `wp eval-file` while the plugin is active: stores a value under every name the code can write.
$found = json_decode( file_get_contents( $args[0] ), true );
if ( $found['unknown'] ) {
	WP_CLI::error( "find-keys.php cannot work out these names, review them:\n  " . implode( "\n  ", $found['unknown'] ) );
}
$post = (int) $args[1];
foreach ( $found['keys'] as $kind => $names ) {
	foreach ( $names as $name ) {
		if ( 'option' === $kind ) {
			add_option( $name, 'rc' ); // Keeps a real value if one is there.
		} elseif ( 'transient' === $kind ) {
			set_transient( $name, 'rc', HOUR_IN_SECONDS );
		} elseif ( 'usermeta' === $kind ) {
			update_user_meta( 1, $name, 'rc' );
		} elseif ( 'postmeta' === $kind ) {
			update_post_meta( $post, $name, 'rc' );
		} elseif ( 'cron' === $kind ) {
			wp_schedule_single_event( time() + DAY_IN_SECONDS, $name );
		}
	}
	WP_CLI::log( count( $names ) . " $kind names seeded" );
}
