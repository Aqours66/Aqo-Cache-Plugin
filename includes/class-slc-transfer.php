<?php
defined( 'ABSPATH' ) || exit;

/**
 * Move a setup from one site to another: export one JSON file, import it on the next site.
 *
 * Export (Tools screen or `wp speedlane settings-export`)
 *  - Everything on the settings screens, as one small .json file named after the site and the day.
 *  - Credentials (Cloudflare token, Google key) are never in the file.
 *  - Settings that belong to one site only (CDN address, Cloudflare zone, sitemap addresses, pages to
 *    measure and so on, see site_keys()) are left out unless "include this site's own addresses" is ticked.
 *
 * Import (Tools screen or `wp speedlane settings-import <file>`)
 *  - Two steps. Step 1 reads the file and shows what would change; nothing is saved yet. Step 2 applies
 *    only the settings that are ticked. Site-specific settings are never ticked by default.
 *  - A snapshot of the current settings is saved first (see SLC_Snapshots), so an import can be undone.
 *  - Files from before 1.32.0 (no format number, or a flat list of settings) are accepted as they are.
 *
 * Step 1 keeps the checked file in a transient for 15 minutes (key slc_import_<id>, only for the user who
 * uploaded it), so the file does not have to travel through the browser a second time.
 */
class SLC_Transfer {

	const FORMAT    = 2;
	const STASH     = 'slc_import_';
	const TTL       = 900;
	const MAX_BYTES = 262144;

	/**
	 * Settings that hold this site's own addresses, accounts or pages. They mean nothing (or do harm) on
	 * another site, so they are not exported by default and not ticked on import. Filter: slc_transfer_site_keys.
	 */
	public static function site_keys() {
		$keys = array(
			'cdn_enabled', 'cdn_url',
			'cf_enabled', 'cf_zone', 'cf_email',
			'preload_sitemaps', 'cache_extra_hosts', 'purge_always_urls', 'preload_fonts',
			'health_email_to',
		);
		$keys = apply_filters( 'slc_transfer_site_keys', $keys );
		return array_values( array_intersect( array_map( 'strval', (array) $keys ), array_keys( SLC_Settings::schema() ) ) );
	}

	/* ------------------------------------------------------------------
	 * Export
	 * ------------------------------------------------------------------ */

	/** The export file as an array. */
	public static function build( $with_site = false ) {
		$settings = SLC_Settings::all_safe();
		if ( ! $with_site ) {
			$settings = array_diff_key( $settings, array_flip( self::site_keys() ) );
		}
		return array(
			'_speedlane' => array(
				'format'                 => self::FORMAT,
				'version'                => SLC_VERSION,
				'exported'               => gmdate( 'Y-m-d H:i:s' ) . ' UTC',
				'site'                   => self::host(),
				'includes_site_settings' => (bool) $with_site,
			),
			'settings'   => $settings,
		);
	}

	public static function to_json( array $payload ) {
		return wp_json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
	}

	private static function host() {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		return is_string( $host ) ? $host : '';
	}

	public static function filename() {
		$host = trim( preg_replace( '/[^a-z0-9.-]+/i', '-', self::host() ), '-.' );
		return 'speedlane-settings-' . ( '' !== $host ? $host . '-' : '' ) . gmdate( 'Ymd' ) . '.json';
	}

	/* ------------------------------------------------------------------
	 * Import: read, compare, apply
	 * ------------------------------------------------------------------ */

	/**
	 * Read an export file (or pasted JSON). Returns array( meta, settings, ignored ) or false when it is not
	 * a Speedlane settings file. Settings the file has that this version does not know are counted in
	 * "ignored"; credentials are dropped without a word, because they are never imported.
	 */
	public static function parse( $json ) {
		if ( ! is_string( $json ) || '' === trim( $json ) || strlen( $json ) > self::MAX_BYTES ) {
			return false;
		}
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) ) {
			return false;
		}
		$meta = ( isset( $data['_speedlane'] ) && is_array( $data['_speedlane'] ) ) ? $data['_speedlane'] : array();
		if ( isset( $data['settings'] ) && is_array( $data['settings'] ) ) {
			$data = $data['settings'];
		}
		unset( $data['_speedlane'] );

		$schema   = SLC_Settings::schema();
		$secret   = array_flip( SLC_Settings::secret_keys() );
		$settings = array();
		$ignored  = 0;
		foreach ( $data as $key => $value ) {
			if ( ! is_string( $key ) ) {
				++$ignored;
				continue;
			}
			if ( isset( $secret[ $key ] ) ) {
				continue;
			}
			if ( ! isset( $schema[ $key ] ) || ! ( is_scalar( $value ) || null === $value ) || ! self::fits( $schema[ $key ], $value ) ) {
				++$ignored;
				continue;
			}
			$settings[ $key ] = $value;
		}
		if ( ! $settings ) {
			return false;
		}

		$text = function ( $k, $max ) use ( $meta ) {
			return ( isset( $meta[ $k ] ) && is_scalar( $meta[ $k ] ) ) ? sanitize_text_field( substr( (string) $meta[ $k ], 0, $max ) ) : '';
		};
		return array(
			'meta'     => array(
				'version'  => preg_replace( '/[^0-9A-Za-z.\-]/', '', $text( 'version', 20 ) ),
				'site'     => $text( 'site', 100 ),
				'exported' => $text( 'exported', 40 ),
			),
			'settings' => $settings,
			'ignored'  => $ignored,
		);
	}

	/**
	 * Does an imported value fit the setting's type? A value that does not (text in a number field, a choice
	 * the setting does not offer) is skipped and counted as ignored, instead of being turned into 0 or the default.
	 */
	private static function fits( array $def, $value ) {
		switch ( $def[0] ) {
			case 'bool':
				return is_bool( $value ) || in_array( $value, array( 0, 1, '0', '1', '', 'true', 'false', 'on', 'off' ), true );
			case 'int':
				return is_int( $value ) || ( is_string( $value ) && 1 === preg_match( '/^\s*-?\d+\s*$/', $value ) );
			case 'enum':
				return isset( $def[3] ) && is_array( $def[3] ) && in_array( $value, $def[3], true );
			default:
				return true;
		}
	}

	/**
	 * What would change. Returns array( rows => tab => key => array( now, then, site ), same => int ).
	 * Only settings whose value differs from this site are listed, in the order of the settings tabs.
	 */
	public static function plan( array $parsed ) {
		$now    = SLC_Settings::all();
		$schema = SLC_Settings::schema();
		$site   = array_flip( self::site_keys() );
		$rows   = array();
		$same   = 0;
		foreach ( $parsed['settings'] as $key => $value ) {
			$then = SLC_Settings::normalize( $key, $value );
			if ( null === $then || ! array_key_exists( $key, $now ) ) {
				continue;
			}
			if ( (string) $now[ $key ] === (string) $then ) {
				++$same;
				continue;
			}
			$rows[ $schema[ $key ][2] ][ $key ] = array(
				'now'  => $now[ $key ],
				'then' => $then,
				'site' => isset( $site[ $key ] ),
			);
		}
		$ordered = array();
		foreach ( SLC_Settings::tabs() as $tab ) {
			if ( isset( $rows[ $tab ] ) ) {
				$ordered[ $tab ] = $rows[ $tab ];
			}
		}
		foreach ( $rows as $tab => $list ) {
			if ( ! isset( $ordered[ $tab ] ) ) {
				$ordered[ $tab ] = $list;
			}
		}
		return array( 'rows' => $ordered, 'same' => $same );
	}

	/** The keys of a plan that are ticked by default: everything except the site-specific settings (unless asked for). */
	public static function default_keys( array $plan, $with_site = false ) {
		$keys = array();
		foreach ( $plan['rows'] as $list ) {
			foreach ( $list as $key => $row ) {
				if ( $with_site || ! $row['site'] ) {
					$keys[] = $key;
				}
			}
		}
		return $keys;
	}

	/**
	 * Save the chosen settings. The settings as they are now are saved as a snapshot first. Returns how many
	 * settings were set. Everything that depends on settings is brought up to date (schedules, .htaccess,
	 * cleared pages, preload), the same as after a restore.
	 */
	public static function apply( array $settings, array $keys ) {
		$pick = array_intersect_key( $settings, array_flip( $keys ) );
		if ( ! $pick ) {
			return 0;
		}
		SLC_Snapshots::take( __( 'Before importing settings', 'speedlane-cache' ) );
		SLC_Settings::update_all( $pick );
		SLC_DBClean::reschedule();
		SLC_Quick::after_change();
		return count( $pick );
	}

	/** A value as short text for a list: on / off, empty, or the first characters. */
	public static function short( $key, $value ) {
		$schema = SLC_Settings::schema();
		if ( isset( $schema[ $key ] ) && 'bool' === $schema[ $key ][0] ) {
			return $value ? __( 'on', 'speedlane-cache' ) : __( 'off', 'speedlane-cache' );
		}
		$value = trim( preg_replace( '/\s+/', ' ', (string) $value ) );
		if ( '' === $value ) {
			return __( 'empty', 'speedlane-cache' );
		}
		if ( function_exists( 'mb_strlen' ) ) {
			return mb_strlen( $value ) > 50 ? mb_substr( $value, 0, 50 ) . '…' : $value;
		}
		return strlen( $value ) > 50 ? substr( $value, 0, 50 ) . '...' : $value;
	}

	/* ------------------------------------------------------------------
	 * The checked file, kept for 15 minutes between step 1 and step 2
	 * ------------------------------------------------------------------ */

	public static function stash( array $parsed ) {
		$id = substr( md5( uniqid( '', true ) ), 0, 12 );
		set_transient( self::STASH . $id, array( 'user' => get_current_user_id(), 'parsed' => $parsed ), self::TTL );
		return $id;
	}

	/** The checked file for this id, or null when it has expired or belongs to another user. */
	public static function fetch( $id ) {
		$id = sanitize_key( (string) $id );
		if ( '' === $id ) {
			return null;
		}
		$held = get_transient( self::STASH . $id );
		if ( ! is_array( $held ) || empty( $held['parsed'] ) || (int) $held['user'] !== get_current_user_id() ) {
			return null;
		}
		return $held['parsed'];
	}

	public static function forget( $id ) {
		delete_transient( self::STASH . sanitize_key( (string) $id ) );
	}

	/* ------------------------------------------------------------------
	 * Admin actions
	 * ------------------------------------------------------------------ */

	public static function boot() {
		add_action( 'admin_post_slc_export', array( __CLASS__, 'handle_export' ) );
		add_action( 'admin_post_slc_import', array( __CLASS__, 'handle_import' ) );
		add_action( 'admin_post_slc_import_apply', array( __CLASS__, 'handle_apply' ) );
		add_action( 'admin_post_slc_import_cancel', array( __CLASS__, 'handle_cancel' ) );
	}

	private static function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You do not have permission to do this.', 403 );
		}
		check_admin_referer( $action );
	}

	private static function done( $msg, $extra = array() ) {
		wp_safe_redirect( SLC_Admin::page_url( 'tools', array_merge( array( 'slc_msg' => $msg ), $extra ) ) );
		exit;
	}

	public static function handle_export() {
		self::guard( 'slc_export' );
		$with_site = ! empty( $_GET['with_site'] ); // phpcs:ignore WordPress.Security.NonceVerification -- checked in guard().
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . self::filename() . '"' );
		echo self::to_json( self::build( $with_site ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- JSON file download.
		exit;
	}

	/** Step 1: read the uploaded file or the pasted JSON, keep it, and show the list of changes. Saves nothing. */
	public static function handle_import() {
		self::guard( 'slc_import' );
		$json = '';
		if ( ! empty( $_FILES['slc_file']['tmp_name'] ) && is_uploaded_file( $_FILES['slc_file']['tmp_name'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- checked in guard(); the path comes from PHP.
			if ( (int) $_FILES['slc_file']['size'] > self::MAX_BYTES ) {
				self::done( 'import_failed' );
			}
			$json = (string) file_get_contents( $_FILES['slc_file']['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.Security.ValidatedSanitizedInput
		} elseif ( isset( $_POST['slc_json'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- checked in guard().
			$json = (string) wp_unslash( $_POST['slc_json'] ); // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- JSON, parsed and checked key by key.
		}
		$parsed = self::parse( $json );
		if ( false === $parsed ) {
			self::done( 'import_failed' );
		}
		self::done( 'import_checked', array( 'slc_import' => self::stash( $parsed ) ) );
	}

	/** Step 2: apply the ticked settings. */
	public static function handle_apply() {
		self::guard( 'slc_import_apply' );
		$id     = isset( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- checked in guard().
		$parsed = self::fetch( $id );
		if ( ! $parsed ) {
			self::done( 'import_expired' );
		}
		$ticked = ( isset( $_POST['keys'] ) && is_array( $_POST['keys'] ) ) ? array_map( 'sanitize_key', wp_unslash( $_POST['keys'] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- checked in guard(); every key is checked against the plan below.
		$plan   = self::plan( $parsed );
		$known  = array();
		foreach ( $plan['rows'] as $list ) {
			$known = array_merge( $known, array_keys( $list ) );
		}
		$keys = array_values( array_intersect( $ticked, $known ) );
		if ( ! $keys ) {
			self::done( 'import_nothing', array( 'slc_import' => $id ) );
		}
		self::apply( $parsed['settings'], $keys );
		self::forget( $id );
		self::done( 'imported' );
	}

	public static function handle_cancel() {
		self::guard( 'slc_import_cancel' );
		$id = isset( $_GET['id'] ) ? sanitize_key( wp_unslash( $_GET['id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- checked in guard().
		self::forget( $id );
		self::done( 'import_cancelled' );
	}
}
