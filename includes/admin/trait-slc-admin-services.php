<?php
/**
 * Part of SLC_Admin: cloudflare and database form handlers.
 * Moved out of class-slc-admin.php in 1.52.2 without any change to the code.
 */
defined( 'ABSPATH' ) || exit;

trait SLC_Admin_Services {

	public static function handle_cf_save() {
		self::guard( 'slc_cf_save' );
		$tags_before = array( (int) SLC_Settings::get( 'cf_cache_tags' ), (string) SLC_Settings::get( 'cf_tag_prefix' ) );
		SLC_Settings::update_tab( 'cloudflare', wp_unslash( $_POST ) );
		if ( $tags_before !== array( (int) SLC_Settings::get( 'cf_cache_tags' ), (string) SLC_Settings::get( 'cf_tag_prefix' ) ) ) {
			SLC_Htaccess::write(); // The Apache rules gain or lose the Cloudflare line.
			SLC_Cache::clear_pages(); // Saved pages carry the tags: build them again (Cloudflare is purged with them).
		}
		// Saving credentials does not clear any cache. Fill in the zone when it is empty.
		if ( SLC_Cloudflare::has_credentials() && '' === SLC_Cloudflare::zone() ) {
			SLC_Cloudflare::test();
		}
		self::back( 'cf_saved', 'cloudflare' );
	}

	public static function handle_cf_test() {
		self::guard( 'slc_cf_test' );
		list( $ok ) = SLC_Cloudflare::test();
		self::back( $ok ? 'cf_ok' : 'cf_fail', 'cloudflare' );
	}

	public static function handle_cf_purge() {
		self::guard( 'slc_cf_purge' );
		list( $ok ) = SLC_Cloudflare::purge_everything();
		self::back( $ok ? 'cf_ok' : 'cf_fail', 'cloudflare', true );
	}

	/** Create / update / check / remove the Cloudflare cache rule. */
	public static function handle_cf_rule() {
		self::guard( 'slc_cf_rule' );
		$op  = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		$map = array(
			'apply'  => array( 'SLC_Cloudflare', 'apply_cache_rule' ),
			'check'  => array( 'SLC_Cloudflare', 'check_cache_rule' ),
			'remove' => array( 'SLC_Cloudflare', 'remove_cache_rule' ),
		);
		if ( ! isset( $map[ $op ] ) ) {
			self::back( 'cf_fail', 'cloudflare' );
		}
		list( $ok ) = call_user_func( $map[ $op ] );
		self::back( $ok ? 'cf_ok' : 'cf_fail', 'cloudflare' );
	}

	/** Clear the saved pages below a path and purge the same prefix at Cloudflare, and/or purge Cache-Tag values there. */
	public static function handle_cf_purge_by() {
		self::guard( 'slc_cf_purge_by' );
		$prefix = isset( $_POST['slc_prefix'] ) ? sanitize_text_field( wp_unslash( $_POST['slc_prefix'] ) ) : '';
		$tags   = isset( $_POST['slc_cf_tags'] ) ? sanitize_text_field( wp_unslash( $_POST['slc_cf_tags'] ) ) : '';
		$prefix = SLC_API::list_param( $prefix );
		$tags   = SLC_API::list_param( $tags );
		if ( ! $prefix && ! $tags ) {
			self::back( 'cf_purge_by_failed', 'cloudflare' ); // Nothing given must never fall back to "clear everything".
		}
		$result = SLC_API::run_purge(
			array(
				'prefix'          => $prefix,
				'cloudflare_tags' => $tags,
				'preload'         => false,
			)
		);
		self::back( $result['ok'] && ( ! $result['cloudflare'] || $result['cloudflare']['ok'] ) ? 'cf_purged_by' : 'cf_fail', 'cloudflare' );
	}

	public static function handle_cf_disconnect() {
		self::guard( 'slc_cf_disconnect' );
		SLC_Cloudflare::disconnect();
		self::back( 'cf_disconnected', 'cloudflare' );
	}

	public static function handle_db_clean() {
		self::guard( 'slc_db_clean' );
		$keys   = isset( $_POST['slc_db'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['slc_db'] ) ) : array();
		$report = SLC_DBClean::run( $keys );
		set_transient( 'slc_db_report', $report, 10 * MINUTE_IN_SECONDS );
		self::back( 'db_cleaned', 'database' );
	}

	public static function handle_db_save() {
		self::guard( 'slc_db_save' );
		SLC_Settings::update_tab( 'database', wp_unslash( $_POST ) );
		SLC_DBClean::reschedule();
		self::back( 'db_saved', 'database' );
	}

	public static function handle_db_optimize() {
		self::guard( 'slc_db_optimize' );
		SLC_DBClean::optimize_tables();
		self::back( 'db_optimized', 'database' );
	}

	/* ------------------------------------------------------------------
	 * Settings page
	 * ------------------------------------------------------------------ */
}
