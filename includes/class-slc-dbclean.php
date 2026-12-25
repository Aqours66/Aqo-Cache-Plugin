<?php
defined( 'ABSPATH' ) || exit;

/**
 * Database cleanup: manual (Database tab) and scheduled (cron).
 * Always take a database backup before the first run.
 */
class SLC_DBClean {

	const HOOK      = 'slc_db_clean';
	const HOOK_MORE = 'slc_db_clean_more';

	/** Time limit (a microtime() value) for the run in progress, 0 = none. */
	private static $deadline = 0.0;

	/** Items the current run stopped before finishing. */
	private static $unfinished = array();

	public static function boot() {
		add_action( self::HOOK, array( __CLASS__, 'cron_run' ) );
		add_action( self::HOOK_MORE, array( __CLASS__, 'cron_more' ) );
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) );
	}

	public static function schedules( $s ) {
		if ( ! isset( $s['weekly'] ) ) {
			$s['weekly'] = array( 'interval' => WEEK_IN_SECONDS, 'display' => 'Once weekly' );
		}
		if ( ! isset( $s['slc_monthly'] ) ) {
			$s['slc_monthly'] = array( 'interval' => 30 * DAY_IN_SECONDS, 'display' => 'Once monthly' );
		}
		return $s;
	}

	/** key => [ label, description ] */
	public static function items() {
		$items = array(
			'revisions'         => array( 'Post revisions', 'Old saved versions of posts and pages.' ),
			'auto_drafts'       => array( 'Auto-drafts', 'Empty drafts WordPress creates automatically (older than 1 day).' ),
			'trashed_posts'     => array( 'Trashed posts', 'Posts and pages in the Trash (media and WooCommerce orders are not touched).' ),
			'spam_comments'     => array( 'Spam comments', '' ),
			'trashed_comments'  => array( 'Trashed comments', '' ),
			'orphan_postmeta'   => array( 'Orphaned post meta', 'Meta rows whose post no longer exists.' ),
			'orphan_commentmeta' => array( 'Orphaned comment meta', '' ),
			'expired_transients' => array( 'Expired transients', 'Temporary cached data that has already expired.' ),
			'oembed_cache'      => array( 'oEmbed cache', 'Saved embed results (they are rebuilt when needed).' ),
		);
		if ( self::as_tables() ) {
			$items['action_scheduler'] = array( 'Action Scheduler logs', 'Completed and cancelled scheduled actions older than 30 days (WooCommerce, etc.).' );
		}
		return $items;
	}

	private static function as_tables() {
		global $wpdb;
		static $ok = null;
		if ( null === $ok ) {
			$ok = (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'actionscheduler_actions' ) )
				&& (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'actionscheduler_logs' ) );
		}
		return $ok;
	}

	/* ---- Counting ---- */

	public static function count( $key ) {
		global $wpdb;
		$now = time();
		switch ( $key ) {
			case 'revisions':
				return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'revision'" );
			case 'auto_drafts':
				return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'auto-draft' AND post_modified_gmt < %s", gmdate( 'Y-m-d H:i:s', $now - DAY_IN_SECONDS ) ) );
			case 'trashed_posts':
				return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'trash' AND post_type NOT IN ('attachment','shop_order','shop_order_refund')" );
			case 'spam_comments':
				return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_approved = 'spam'" );
			case 'trashed_comments':
				return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_approved IN ('trash','post-trashed')" );
			case 'orphan_postmeta':
				return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} pm LEFT JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE p.ID IS NULL" );
			case 'orphan_commentmeta':
				return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->commentmeta} cm LEFT JOIN {$wpdb->comments} c ON c.comment_ID = cm.comment_id WHERE c.comment_ID IS NULL" );
			case 'expired_transients':
				$a = $wpdb->esc_like( '_transient_timeout_' ) . '%';
				$b = $wpdb->esc_like( '_site_transient_timeout_' ) . '%';
				return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE ( option_name LIKE %s OR option_name LIKE %s ) AND option_value < %d", $a, $b, $now ) );
			case 'oembed_cache':
				return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( '_oembed_' ) . '%' ) );
			case 'action_scheduler':
				return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}actionscheduler_actions WHERE status IN ('complete','canceled') AND scheduled_date_gmt < %s", gmdate( 'Y-m-d H:i:s', $now - 30 * DAY_IN_SECONDS ) ) );
		}
		return 0;
	}

	public static function counts() {
		$out = array();
		foreach ( array_keys( self::items() ) as $key ) {
			$out[ $key ] = self::count( $key );
		}
		return $out;
	}

	/* ---- Cleaning ---- */

	/* ------------------------------------------------------------------
	 * Batching. Every delete works on a small group of rows at a time (never one
	 * big DELETE ... JOIN), pauses briefly between groups and stops at a time
	 * limit, so a large site is not locked or timed out. Anything left is
	 * picked up by the next run.
	 * ------------------------------------------------------------------ */

	/** Rows handled per query. Filter: slc_dbclean_batch_size (50 to 5000). */
	private static function batch_size() {
		return max( 50, min( 5000, (int) apply_filters( 'slc_dbclean_batch_size', 500 ) ) );
	}

	/** Start the clock. Stays well inside PHP's max_execution_time when there is one. */
	private static function start_clock( $seconds ) {
		$php = (int) ini_get( 'max_execution_time' );
		if ( $php > 0 ) {
			$seconds = min( $seconds, max( 5, (int) floor( $php * 0.6 ) ) );
		}
		self::$deadline = microtime( true ) + max( 1, (int) $seconds );
	}

	private static function time_left() {
		return self::$deadline <= 0 || microtime( true ) < self::$deadline;
	}

	/** A short rest between groups so the database can serve visitors. Filter: slc_dbclean_pause (microseconds). */
	private static function pause() {
		$us = (int) apply_filters( 'slc_dbclean_pause', 50000 );
		if ( $us > 0 ) {
			usleep( min( $us, 1000000 ) );
		}
	}

	/**
	 * Call $step( $limit ) again and again. It returns how many rows it handled, 0 when nothing is left (or a
	 * query failed, which also ends the loop so it can never spin). A group smaller than the limit means the end.
	 */
	private static function drain( $key, $step ) {
		$total = 0;
		$limit = self::batch_size();
		while ( true ) {
			$done = (int) call_user_func( $step, $limit );
			if ( $done <= 0 ) {
				break;
			}
			$total += $done;
			if ( $done < $limit ) {
				break;
			}
			if ( ! self::time_left() ) {
				self::$unfinished[] = $key;
				break;
			}
			self::pause();
		}
		return $total;
	}

	/** One group of posts matching $where, with their term links and meta. Returns the number of posts removed. */
	private static function delete_posts( $where, array $args, $limit ) {
		global $wpdb;
		$args[] = $limit;
		$ids    = array_map( 'absint', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE {$where} ORDER BY ID LIMIT %d", $args ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $ids ) {
			return 0;
		}
		$in = implode( ',', $ids );
		// Children first and the post last: an interrupted group is simply found again next time.
		$wpdb->query( "DELETE FROM {$wpdb->term_relationships} WHERE object_id IN ($in)" ); // phpcs:ignore WordPress.DB.PreparedSQL
		$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE post_id IN ($in)" ); // phpcs:ignore WordPress.DB.PreparedSQL
		return false === $wpdb->query( "DELETE FROM {$wpdb->posts} WHERE ID IN ($in)" ) ? 0 : count( $ids ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/** One group of comments matching $where, with their meta. Returns the number of comments removed. */
	private static function delete_comments( $where, array $args, $limit ) {
		global $wpdb;
		$args[] = $limit;
		$ids    = array_map( 'absint', (array) $wpdb->get_col( $wpdb->prepare( "SELECT comment_ID FROM {$wpdb->comments} WHERE {$where} ORDER BY comment_ID LIMIT %d", $args ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $ids ) {
			return 0;
		}
		$in = implode( ',', $ids );
		$wpdb->query( "DELETE FROM {$wpdb->commentmeta} WHERE comment_id IN ($in)" ); // phpcs:ignore WordPress.DB.PreparedSQL
		return false === $wpdb->query( "DELETE FROM {$wpdb->comments} WHERE comment_ID IN ($in)" ) ? 0 : count( $ids ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/** One group of meta rows whose owner is gone. $table is postmeta or commentmeta. */
	private static function delete_orphan_meta( $table, $owner_table, $owner_key, $meta_key_col, $limit ) {
		global $wpdb;
		$ids = array_map( 'absint', (array) $wpdb->get_col( $wpdb->prepare( "SELECT m.meta_id FROM {$table} m LEFT JOIN {$owner_table} o ON o.{$owner_key} = m.{$meta_key_col} WHERE o.{$owner_key} IS NULL ORDER BY m.meta_id LIMIT %d", $limit ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $ids ) {
			return 0;
		}
		return false === $wpdb->query( "DELETE FROM {$table} WHERE meta_id IN (" . implode( ',', $ids ) . ')' ) ? 0 : count( $ids ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/** One group of expired transients of one kind ('_transient_' or '_site_transient_'): the timeout row and the value row. */
	private static function delete_expired_transients( $prefix, $now, $limit ) {
		global $wpdb;
		$timeout = $prefix . 'timeout_';
		$names   = (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value < %d ORDER BY option_id LIMIT %d", $wpdb->esc_like( $timeout ) . '%', $now, $limit ) );
		if ( ! $names ) {
			return 0;
		}
		$all = array();
		foreach ( $names as $name ) {
			$all[] = $name;
			$all[] = $prefix . substr( $name, strlen( $timeout ) );
		}
		$marks = implode( ',', array_fill( 0, count( $all ), '%s' ) );
		return false === $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name IN ($marks)", $all ) ) ? 0 : count( $names ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/* ---- Cleaning ---- */

	/**
	 * Clean one item in small groups. Returns how many items (posts, comments, rows) were removed.
	 * When the time limit stops it early the key is added to $unfinished and run() reports it.
	 */
	public static function clean( $key ) {
		global $wpdb;
		$now = time();
		$n   = 0;
		switch ( $key ) {
			case 'revisions':
				$n = self::drain( $key, function ( $limit ) {
					return SLC_DBClean::delete_posts( "post_type = 'revision'", array(), $limit );
				} );
				break;
			case 'auto_drafts':
				$cut = gmdate( 'Y-m-d H:i:s', $now - DAY_IN_SECONDS );
				$n   = self::drain( $key, function ( $limit ) use ( $cut ) {
					return SLC_DBClean::delete_posts( "post_status = 'auto-draft' AND post_modified_gmt < %s", array( $cut ), $limit );
				} );
				break;
			case 'trashed_posts':
				$n = self::drain( $key, function ( $limit ) {
					return SLC_DBClean::delete_posts( "post_status = 'trash' AND post_type NOT IN ('attachment','shop_order','shop_order_refund')", array(), $limit );
				} );
				break;
			case 'spam_comments':
				$n = self::drain( $key, function ( $limit ) {
					return SLC_DBClean::delete_comments( "comment_approved = 'spam'", array(), $limit );
				} );
				break;
			case 'trashed_comments':
				$n = self::drain( $key, function ( $limit ) {
					return SLC_DBClean::delete_comments( "comment_approved IN ('trash','post-trashed')", array(), $limit );
				} );
				break;
			case 'orphan_postmeta':
				$n = self::drain( $key, function ( $limit ) {
					global $wpdb;
					return SLC_DBClean::delete_orphan_meta( $wpdb->postmeta, $wpdb->posts, 'ID', 'post_id', $limit );
				} );
				break;
			case 'orphan_commentmeta':
				$n = self::drain( $key, function ( $limit ) {
					global $wpdb;
					return SLC_DBClean::delete_orphan_meta( $wpdb->commentmeta, $wpdb->comments, 'comment_ID', 'comment_id', $limit );
				} );
				break;
			case 'expired_transients':
				foreach ( array( '_transient_', '_site_transient_' ) as $prefix ) {
					if ( ! self::time_left() ) {
						self::$unfinished[] = $key;
						break;
					}
					$n += self::drain( $key, function ( $limit ) use ( $prefix, $now ) {
						return SLC_DBClean::delete_expired_transients( $prefix, $now, $limit );
					} );
				}
				self::$unfinished = array_values( array_unique( self::$unfinished ) );
				break;
			case 'oembed_cache':
				$like = $wpdb->esc_like( '_oembed_' ) . '%';
				$n    = self::drain( $key, function ( $limit ) use ( $like ) {
					global $wpdb;
					$rows = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s LIMIT %d", $like, $limit ) );
					return false === $rows ? 0 : (int) $rows;
				} );
				break;
			case 'action_scheduler':
				if ( self::as_tables() ) {
					$cut = gmdate( 'Y-m-d H:i:s', $now - 30 * DAY_IN_SECONDS );
					$n   = self::drain( $key, function ( $limit ) use ( $cut ) {
						global $wpdb;
						$ids = array_map( 'absint', (array) $wpdb->get_col( $wpdb->prepare( "SELECT action_id FROM {$wpdb->prefix}actionscheduler_actions WHERE status IN ('complete','canceled') AND scheduled_date_gmt < %s ORDER BY action_id LIMIT %d", $cut, $limit ) ) );
						if ( ! $ids ) {
							return 0;
						}
						$in = implode( ',', $ids );
						$wpdb->query( "DELETE FROM {$wpdb->prefix}actionscheduler_logs WHERE action_id IN ($in)" ); // phpcs:ignore WordPress.DB.PreparedSQL
						return false === $wpdb->query( "DELETE FROM {$wpdb->prefix}actionscheduler_actions WHERE action_id IN ($in)" ) ? 0 : count( $ids ); // phpcs:ignore WordPress.DB.PreparedSQL
					} );
				}
				break;
		}
		return max( 0, $n );
	}

	/**
	 * Clean several items. Returns key => rows deleted. If the time limit was reached, the report also holds
	 * '_more' => the keys that still have rows left, so the caller can run again.
	 */
	public static function run( array $keys, $seconds = 20 ) {
		$valid            = array_keys( self::items() );
		$report           = array();
		self::$unfinished = array();
		self::start_clock( (int) apply_filters( 'slc_dbclean_seconds', $seconds ) );
		foreach ( $keys as $key ) {
			if ( ! in_array( $key, $valid, true ) ) {
				continue;
			}
			if ( ! self::time_left() ) {
				self::$unfinished[] = $key;
				$report[ $key ]     = 0;
				continue;
			}
			$report[ $key ] = self::clean( $key );
		}
		self::$deadline = 0.0;
		$more           = array_values( array_unique( self::$unfinished ) );
		if ( $report ) {
			wp_cache_flush();
			if ( $more ) {
				$report['_more'] = $more;
			}
			SLC_Debug::log( 'dbclean', 'cleaned: ' . wp_json_encode( $report ) );
		}
		return $report;
	}

	public static function optimize_tables() {
		global $wpdb;
		$done = 0;
		foreach ( array( $wpdb->posts, $wpdb->postmeta, $wpdb->comments, $wpdb->commentmeta, $wpdb->options, $wpdb->term_relationships ) as $table ) {
			$wpdb->query( "OPTIMIZE TABLE `{$table}`" );
			$done++;
		}
		return $done;
	}

	/* ---- Schedule ---- */

	public static function auto_items() {
		$keys = array();
		foreach ( array_keys( self::items() ) as $key ) {
			if ( SLC_Settings::get( 'db_auto_' . $key ) ) {
				$keys[] = $key;
			}
		}
		return $keys;
	}

	public static function cron_run() {
		if ( 'off' === SLC_Settings::get( 'db_schedule' ) ) {
			return;
		}
		$keys = self::auto_items();
		if ( $keys ) {
			self::run_in_background( $keys );
		}
	}

	/** The follow-up run for what the last one could not finish within its time limit. */
	public static function cron_more( $keys = array() ) {
		if ( 'off' === SLC_Settings::get( 'db_schedule' ) || ! is_array( $keys ) || ! $keys ) {
			return;
		}
		self::run_in_background( $keys );
	}

	/** Scheduled runs are cut into short turns five minutes apart, so a very large backlog never hogs the database. */
	private static function run_in_background( array $keys ) {
		$report = self::run( $keys, 30 );
		if ( ! empty( $report['_more'] ) ) {
			$more = array_values( $report['_more'] );
			if ( ! wp_next_scheduled( self::HOOK_MORE, array( $more ) ) ) {
				wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, self::HOOK_MORE, array( $more ) );
			}
		}
	}

	/** Call after the schedule setting changes. */
	public static function reschedule() {
		wp_clear_scheduled_hook( self::HOOK );
		$map = array( 'daily' => 'daily', 'weekly' => 'weekly', 'monthly' => 'slc_monthly' );
		$s   = SLC_Settings::get( 'db_schedule' );
		if ( isset( $map[ $s ] ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, $map[ $s ], self::HOOK );
		}
	}

	/* ---- Autoloaded options (read-only report) ---- */

	/** The values of the autoload column that make WordPress load an option on every request. */
	private static function autoload_values() {
		$values = function_exists( 'wp_autoload_values_to_autoload' ) ? (array) wp_autoload_values_to_autoload() : array( 'yes' );
		$values = array_values( array_filter( array_map( 'strval', $values ) ) );
		return $values ? $values : array( 'yes' );
	}

	/** Total size and number of autoloaded options: array( 'bytes' => int, 'count' => int ). */
	public static function autoload_summary() {
		global $wpdb;
		$values = self::autoload_values();
		$in     = implode( ',', array_fill( 0, count( $values ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS n, COALESCE(SUM(LENGTH(option_value)),0) AS bytes FROM {$wpdb->options} WHERE autoload IN ($in)", $values ), ARRAY_A );
		return array(
			'bytes' => $row ? (int) $row['bytes'] : 0,
			'count' => $row ? (int) $row['n'] : 0,
		);
	}

	/** The biggest autoloaded options: list of array( 'name' => string, 'bytes' => int, 'owner' => string ). */
	public static function autoload_top( $limit = 20 ) {
		global $wpdb;
		$values = self::autoload_values();
		$in     = implode( ',', array_fill( 0, count( $values ), '%s' ) );
		$args   = array_merge( $values, array( max( 1, (int) $limit ) ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, LENGTH(option_value) AS bytes FROM {$wpdb->options} WHERE autoload IN ($in) ORDER BY bytes DESC LIMIT %d", $args ), ARRAY_A );
		$out  = array();
		$slugs = self::plugin_prefixes();
		foreach ( (array) $rows as $r ) {
			$out[] = array(
				'name'  => (string) $r['option_name'],
				'bytes' => (int) $r['bytes'],
				'owner' => self::autoload_owner( (string) $r['option_name'], $slugs ),
			);
		}
		return $out;
	}

	/** Normalised folder names of the active plugins, longest first: array( prefix => label ). */
	private static function plugin_prefixes() {
		$out = array();
		foreach ( (array) get_option( 'active_plugins', array() ) as $file ) {
			if ( ! is_string( $file ) || false === strpos( $file, '/' ) ) {
				continue;
			}
			$dir  = dirname( $file );
			$norm = strtolower( str_replace( '-', '_', $dir ) );
			if ( strlen( $norm ) >= 4 ) {
				$out[ $norm ] = $dir;
			}
		}
		uksort(
			$out,
			function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);
		return $out;
	}

	/**
	 * A best guess, from the option name only, of who owns an option. Never certain: it is a hint for where to look.
	 *
	 * @param string $name  Option name.
	 * @param array  $slugs Result of plugin_prefixes().
	 */
	public static function autoload_owner( $name, $slugs = array() ) {
		$n = strtolower( $name );
		if ( 0 === strpos( $n, '_transient_' ) || 0 === strpos( $n, '_site_transient_' ) ) {
			return 'Temporary data (transient)';
		}
		$core = array( 'cron', 'rewrite_rules', 'active_plugins', 'wp_user_roles', 'recently_activated', 'siteurl', 'home', 'blogname', 'blogdescription', 'sidebars_widgets', 'can_compress_scripts', 'fresh_site', 'db_upgraded', 'initial_db_version', 'sticky_posts', 'nav_menu_options', 'current_theme', 'template', 'stylesheet' );
		if ( in_array( $n, $core, true ) || 0 === strpos( $n, 'widget_' ) || 0 === strpos( $n, 'theme_mods_' ) ) {
			return 'WordPress / theme';
		}
		$known = array(
			'Speedlane Cache' => array( 'slc_' ),
			'Elementor'       => array( 'elementor', '_elementor' ),
			'WooCommerce'     => array( 'woocommerce', 'wc_', '_wc_' ),
			'Yoast SEO'       => array( 'wpseo' ),
			'Rank Math'       => array( 'rank_math', 'rank-math' ),
			'Jetpack'         => array( 'jetpack' ),
			'ACF'             => array( 'acf_', 'acf-' ),
			'WPCode'          => array( 'wpcode', 'ihaf_' ),
			'Akismet'         => array( 'akismet' ),
			'Wordfence'       => array( 'wordfence', 'wf_' ),
			'Contact Form 7'  => array( 'wpcf7' ),
		);
		foreach ( $known as $label => $prefixes ) {
			foreach ( $prefixes as $prefix ) {
				if ( 0 === strpos( $n, $prefix ) ) {
					return $label;
				}
			}
		}
		foreach ( $slugs as $norm => $dir ) {
			if ( 0 === strpos( $n, $norm ) ) {
				return $dir;
			}
		}
		return '';
	}
}
