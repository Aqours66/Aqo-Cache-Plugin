<?php
// Runs when the plugin is deleted from the WordPress admin.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

foreach ( array( 'slc_settings', 'slc_quick_backup', 'slc_preset_backup', 'slc_ui_default', 'slc_preload_queue', 'slc_preload_defer', 'slc_refresh_queue', 'slc_refresh_defer', 'slc_refresh_last', 'slc_api_token', 'slc_cf_rule', 'slc_last_purge', 'slc_last_preload', 'slc_htaccess_error', 'slc_docroot', 'slc_version', 'slc_debug_log', 'slc_debug_until', 'slc_sitemap_status', 'slc_last_expire', 'slc_cf_last', 'slc_refresh_key', 'slc_guard', 'slc_guard_events', 'slc_postcheck', 'slc_health', 'slc_fingerprint', 'slc_last_purge_reason', 'slc_health_emailed', 'slc_3p_index', 'slc_3p_last', 'slc_img_resize_stats', 'slc_avatar_index', 'slc_psi_runs', 'slc_crux_history', 'slc_psi_queue', 'slc_file_errors', 'slc_snapshots', 'slc_proxy_last', 'slc_cap_last', 'slc_ssl_last', 'slc_report', 'slc_img_test_last', 'slc_feature_tests', 'slc_feature_test_history', 'slc_feature_trials', 'slc_mail_test_last', 'slc_fast_path', 'slc_css_auto_since', 'slc_css_auto_fail', 'slc_css_auto_last' ) as $option ) {
	delete_option( $option );
}
delete_transient( 'slc_stats' );
delete_transient( 'slc_css_auto_lock' );
delete_transient( 'slc_css_auto_urls' );
delete_transient( 'slc_guard_budget' );
delete_transient( 'slc_imw_avif' );
delete_transient( 'slc_imw_webp' );
delete_transient( 'slc_bfcache' );
delete_transient( 'slc_usage' );
delete_transient( 'slc_fonts_found' );
delete_transient( 'slc_av_cron' );
delete_transient( 'slc_ssl_relaxed' );
delete_transient( 'slc_expire_lock' );
delete_transient( 'slc_db_report' );
delete_transient( 'slc_fp_lock' );
delete_transient( 'slc_health_lock' );
delete_transient( 'slc_report_lock' );
delete_transient( 'slc_report_admin' );
delete_metadata( 'user', 0, 'slc_health_dismissed', '', true );
wp_clear_scheduled_hook( 'slc_db_clean' );
wp_unschedule_hook( 'slc_db_clean_more' );
wp_clear_scheduled_hook( 'slc_enforce_cap' );
wp_unschedule_hook( 'slc_postcheck' );
wp_unschedule_hook( 'slc_postcheck_change' );
delete_transient( 'slc_postcheck_lock' );
delete_transient( 'slc_postcheck_change_lock' );
delete_transient( 'slc_postcheck_mailed' );
delete_transient( 'slc_postcheck_mailed_change' );
delete_transient( 'slc_cap_check' );
wp_unschedule_hook( 'slc_preload_batch' );
wp_unschedule_hook( 'slc_preload_sitemap' );
wp_clear_scheduled_hook( 'slc_3p_refresh' );
wp_clear_scheduled_hook( 'slc_psi_start' );
wp_clear_scheduled_hook( 'slc_psi_cron' );
delete_post_meta_by_key( '_slc_no_cache' );
delete_post_meta_by_key( '_slc_skip' );
delete_post_meta_by_key( '_slc_img' ); // Only the record; the converted copies stay next to the images.
delete_metadata( 'user', 0, 'slc_next_skipped', '', true );
delete_transient( 'slc_debug_test' );
delete_transient( 'slc_debug_urlcheck' );

// Video facade thumbnail lookups (slc_vt_*) and background refresh locks (slc_rf_*).
global $wpdb;
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_slc\\_vt\\_%' OR option_name LIKE '\\_transient\\_timeout\\_slc\\_vt\\_%' OR option_name LIKE '\\_transient\\_slc\\_rf\\_%' OR option_name LIKE '\\_transient\\_timeout\\_slc\\_rf\\_%' OR option_name LIKE '\\_transient\\_slc\\_g\\_%' OR option_name LIKE '\\_transient\\_timeout\\_slc\\_g\\_%' OR option_name LIKE '\\_transient\\_slc\\_gr\\_%' OR option_name LIKE '\\_transient\\_timeout\\_slc\\_gr\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_slc\\_3p\\_%' OR option_name LIKE '\\_transient\\_timeout\\_slc\\_3p\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_slc\\_av\\_%' OR option_name LIKE '\\_transient\\_timeout\\_slc\\_av\\_%' OR option_name LIKE '\\_transient\\_slc\\_fs\\_%' OR option_name LIKE '\\_transient\\_timeout\\_slc\\_fs\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_slc\\_import\\_%' OR option_name LIKE '\\_transient\\_timeout\\_slc\\_import\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_slc\\_trial\\_%' OR option_name LIKE '\\_transient\\_timeout\\_slc\\_trial\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_slc\\_font\\_fail\\_%' OR option_name LIKE '\\_transient\\_timeout\\_slc\\_font\\_fail\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

delete_metadata( 'user', 0, 'slc_ui_mode', '', true );
delete_option( 'slc_asset_rules' );
delete_option( 'slc_nonce_actions' );
delete_option( 'slc_critical_index' );
delete_option( 'slc_unused_index' );
delete_option( 'slc_unused_stale' );
delete_option( 'slc_home_deps' );

// The .htaccess backups Speedlane made (site root and uploads folder). Only removed once our block is gone from the live file,
// so a backup is never deleted while it could still be the way back.
if ( ! function_exists( 'get_home_path' ) ) {
	require_once ABSPATH . 'wp-admin/includes/file.php';
}
$slc_ht_files = array( trailingslashit( get_home_path() ) . '.htaccess' );
$slc_up       = wp_upload_dir( null, false );
if ( is_array( $slc_up ) && empty( $slc_up['error'] ) && ! empty( $slc_up['basedir'] ) ) {
	$slc_ht_files[] = trailingslashit( $slc_up['basedir'] ) . '.htaccess';
}
foreach ( $slc_ht_files as $slc_ht ) {
	$slc_bak = $slc_ht . '.slc-backup';
	if ( ! is_file( $slc_bak ) ) {
		continue;
	}
	$slc_live = is_file( $slc_ht ) ? (string) file_get_contents( $slc_ht ) : '';
	if ( false === strpos( $slc_live, '# BEGIN Speedlane' ) ) {
		@unlink( $slc_bak );
	}
}

// The db-error.php drop-in, only when it is Speedlane's own.
$slc_dropin = WP_CONTENT_DIR . '/db-error.php';
if ( is_file( $slc_dropin ) ) {
	$slc_head = @file_get_contents( $slc_dropin, false, null, 0, 800 );
	if ( is_string( $slc_head ) && false !== strpos( $slc_head, 'Speedlane Cache db-error drop-in' ) ) {
		@unlink( $slc_dropin );
	}
}

$dir = WP_CONTENT_DIR . '/cache/speedlane';
if ( is_dir( $dir ) ) {
	$it = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::CHILD_FIRST
	);
	foreach ( $it as $f ) {
		if ( $f->isDir() && ! $f->isLink() ) {
			@rmdir( $f->getPathname() );
		} else {
			@unlink( $f->getPathname() );
		}
	}
	@rmdir( $dir );
}
