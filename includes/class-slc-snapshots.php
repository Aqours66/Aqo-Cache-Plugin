<?php
defined( 'ABSPATH' ) || exit;

/**
 * Settings snapshots: saved copies of the settings that can be put back later.
 *
 * A snapshot is taken automatically
 *  - when the plugin has just been updated (before anything in the update changes a setting),
 *  - before "Import settings" and "Reset to defaults" replace the settings,
 *  - before a restore (so a restore can be undone),
 * and by hand with "Save a snapshot now". The newest MAX are kept (filter: slc_snapshot_max).
 *
 * Credentials (Cloudflare token and so on) are not part of a snapshot and are never restored,
 * the same rule as Import. A snapshot that holds the same settings as the newest one is not added again.
 * Storage: one option (slc_snapshots, not autoloaded): newest first, each array( id, time, label, from, values ).
 */
class SLC_Snapshots {

	const OPTION = 'slc_snapshots';
	const MAX    = 5;

	public static function max() {
		return max( 1, min( 20, (int) apply_filters( 'slc_snapshot_max', self::MAX ) ) );
	}

	/** The saved snapshots, newest first. */
	public static function all() {
		$list = get_option( self::OPTION, array() );
		$out  = array();
		if ( is_array( $list ) ) {
			foreach ( $list as $s ) {
				if ( is_array( $s ) && ! empty( $s['id'] ) && ! empty( $s['time'] ) && isset( $s['values'] ) && is_array( $s['values'] ) ) {
					$out[] = array_merge( array( 'label' => '', 'from' => '' ), $s );
				}
			}
		}
		return $out;
	}

	public static function get( $id ) {
		foreach ( self::all() as $s ) {
			if ( (string) $s['id'] === (string) $id ) {
				return $s;
			}
		}
		return null;
	}

	/** The settings as saved now, without credentials. Only what was saved: a setting never saved is at its default. */
	private static function current_values() {
		$saved = get_option( SLC_Settings::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			return array();
		}
		return array_diff_key( $saved, array_flip( SLC_Settings::secret_keys() ) );
	}

	/** Same settings? Missing keys count as the default, so an old snapshot is comparable with the settings of a newer version. */
	private static function same( array $a, array $b ) {
		$defaults = SLC_Settings::defaults();
		$a        = array_merge( $defaults, $a );
		$b        = array_merge( $defaults, $b );
		ksort( $a );
		ksort( $b );
		return wp_json_encode( $a ) === wp_json_encode( $b );
	}

	/**
	 * Save the settings as they are now. Returns the new snapshot, or null when nothing was saved
	 * (no settings yet, or they are the same as the newest snapshot).
	 */
	public static function take( $label, $from = '' ) {
		try {
			$values = self::current_values();
			if ( ! $values ) {
				return null;
			}
			$list = self::all();
			if ( $list && self::same( $list[0]['values'], $values ) ) {
				return null;
			}
			$snap = array(
				'id'     => substr( md5( uniqid( '', true ) ), 0, 12 ),
				'time'   => time(),
				'label'  => substr( (string) $label, 0, 120 ),
				'from'   => substr( (string) $from, 0, 20 ),
				'values' => $values,
			);
			array_unshift( $list, $snap );
			update_option( self::OPTION, array_slice( $list, 0, self::max() ), false );
			return $snap;
		} catch ( \Throwable $e ) {
			return null; // A snapshot must never stop an update or a save.
		}
	}

	/** Called first thing after the plugin files were updated: keep the settings of the version that is being replaced. */
	public static function before_update( $previous ) {
		if ( ! is_string( $previous ) || '' === $previous ) {
			return; // A new install has nothing to go back to.
		}
		self::take(
			/* translators: 1: old version, 2: new version */
			sprintf( __( 'Before the update from %1$s to %2$s', 'speedlane-cache' ), $previous, SLC_VERSION ),
			$previous
		);
	}

	public static function delete( $id ) {
		$list = array();
		foreach ( self::all() as $s ) {
			if ( (string) $s['id'] !== (string) $id ) {
				$list[] = $s;
			}
		}
		update_option( self::OPTION, $list, false );
	}

	/** Setting key => array( 'now' => current value, 'then' => snapshot value ) for every setting that differs. */
	public static function differences( array $snap ) {
		$now   = SLC_Settings::all_safe();
		$then  = array_merge( SLC_Settings::defaults(), $snap['values'] );
		$known = SLC_Settings::schema();
		$diff  = array();
		foreach ( $then as $key => $value ) {
			if ( ! isset( $known[ $key ] ) || 'secret' === $known[ $key ][0] || ! array_key_exists( $key, $now ) ) {
				continue;
			}
			if ( (string) $now[ $key ] !== (string) $value ) {
				$diff[ $key ] = array( 'now' => $now[ $key ], 'then' => $value );
			}
		}
		return $diff;
	}

	/**
	 * Put a snapshot back. The settings as they are now are saved first, so the restore can be undone.
	 * Settings the snapshot does not have (added by a later version) go to their default, which is what
	 * the older version effectively had. Returns false when the snapshot does not exist.
	 */
	public static function restore( $id ) {
		$snap = self::get( $id );
		if ( ! $snap ) {
			return false;
		}
		self::take( __( 'Before restoring an earlier snapshot', 'speedlane-cache' ) );
		self::put_back( $snap['values'] );
		return true;
	}

	/**
	 * Replace the settings by saved values (credentials stay as they are) and redo what a save does around them.
	 * Used by restore() and by SLC_Postcheck when it undoes a settings change that broke the home page (1.46.0).
	 * Settings the values do not have go to their default.
	 */
	public static function put_back( array $values ) {
		SLC_Settings::update_all( array_merge( SLC_Settings::defaults(), $values ) );
		SLC_DBClean::reschedule();
		SLC_Quick::after_change(); // .htaccess rules, saved pages, preload: the same follow-up as a save.
	}

	/* ------------------------------------------------------------------
	 * Admin actions
	 * ------------------------------------------------------------------ */

	public static function boot() {
		add_action( 'admin_post_slc_snapshot_take', array( __CLASS__, 'handle_take' ) );
		add_action( 'admin_post_slc_snapshot_restore', array( __CLASS__, 'handle_restore' ) );
		add_action( 'admin_post_slc_snapshot_delete', array( __CLASS__, 'handle_delete' ) );
	}

	private static function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You do not have permission to do this.', 403 );
		}
		check_admin_referer( $action );
	}

	private static function done( $msg ) {
		wp_safe_redirect( SLC_Admin::page_url( 'tools', array( 'slc_msg' => $msg ) ) );
		exit;
	}

	public static function handle_take() {
		self::guard( 'slc_snapshot_take' );
		$snap = self::take( __( 'Saved by hand', 'speedlane-cache' ) );
		self::done( $snap ? 'snapshot_taken' : 'snapshot_same' );
	}

	public static function handle_restore() {
		self::guard( 'slc_snapshot_restore' );
		$id = isset( $_GET['id'] ) ? sanitize_key( wp_unslash( $_GET['id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- checked in guard().
		self::done( self::restore( $id ) ? 'snapshot_restored' : 'snapshot_missing' );
	}

	public static function handle_delete() {
		self::guard( 'slc_snapshot_delete' );
		$id = isset( $_GET['id'] ) ? sanitize_key( wp_unslash( $_GET['id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- checked in guard().
		self::delete( $id );
		self::done( 'snapshot_deleted' );
	}
}
