<?php
defined( 'ABSPATH' ) || exit;

/**
 * Test tab, Purge and refresh after changes. Used by SLC_Tests.
 */
trait SLC_Tests_Purge {

	/** Remove temporary posts, also ones a stopped earlier run left behind. */
	public static function delete_temp_posts() {
		$ids = get_posts( array( 'post_type' => 'post', 'post_status' => 'any', 'meta_key' => self::TEMP_META, 'numberposts' => 20, 'fields' => 'ids', 'suppress_filters' => true ) );
		foreach ( $ids as $id ) {
			SLC_Purge::forget_done( $id );
			wp_delete_post( $id, true );
		}
	}

	private static function visit( $url ) {
		$res = SLC_Cache::http_get( $url, array( 'timeout' => 15, 'redirection' => 0, 'user-agent' => 'SpeedlaneDebug/1.0 (WordPress)' ) );
		if ( is_wp_error( $res ) ) {
			return array( 'error' => $res->get_error_message() );
		}
		return array(
			'code'  => (int) wp_remote_retrieve_response_code( $res ),
			'cache' => implode( ', ', array_filter( (array) wp_remote_retrieve_header( $res, 'x-speedlane-cache' ), 'strlen' ) ),
			'body'  => (string) wp_remote_retrieve_body( $res ),
		);
	}

	private static function purge_roundtrip() {
		if ( ! SLC_Settings::get( 'cache_enabled' ) ) {
			return array( 'skip', 'The page cache is off.' );
		}
		self::delete_temp_posts();
		// Runs even if PHP stops half way through, so the post is not left on the site.
		register_shutdown_function( array( __CLASS__, 'delete_temp_posts' ) );

		$mark = wp_rand( 100000, 999999 );
		$old  = 'slc-before-' . $mark;
		$new  = 'slc-after-' . $mark;
		$id   = wp_insert_post( array( 'post_title' => 'Speedlane purge test ' . $mark, 'post_content' => $old, 'post_status' => 'publish', 'post_type' => 'post', 'comment_status' => 'closed', 'ping_status' => 'closed', 'meta_input' => array( self::TEMP_META => 1 ) ), true );
		if ( is_wp_error( $id ) || ! $id ) {
			return array( 'warn', 'The temporary post could not be published' . ( is_wp_error( $id ) ? ': ' . $id->get_error_message() : '.' ) );
		}
		try {
			$url  = get_permalink( $id );
			$file = SLC_Cache::file_for_url( $url );
			if ( ! $file ) {
				return array( 'skip', 'Addresses like ' . $url . ' are never cached (plain permalinks). Choose another permalink structure.' );
			}
			$proof = array( 'Temporary post: ' . $url );
			self::visit( $url );
			$hit = self::visit( $url );
			if ( isset( $hit['error'] ) ) {
				return array( 'warn', 'The site could not request itself: ' . $hit['error'], $proof );
			}
			$proof[] = 'Before the edit: HTTP ' . $hit['code'] . ', X-Speedlane-Cache: ' . ( '' !== $hit['cache'] ? $hit['cache'] : '(none)' );
			clearstatcache( true, $file );
			if ( 200 !== $hit['code'] || 0 !== stripos( $hit['cache'], 'HIT' ) || ! is_file( $file ) ) {
				return array( 'warn', 'The temporary post was not cached, so there is nothing to purge. Run the Page cache test.', $proof );
			}
			if ( false === strpos( $hit['body'], $old ) ) {
				return array( 'warn', 'The post page does not show the post text, so old and new cannot be told apart.', $proof );
			}
			self::visit( home_url( '/' ) );
			$home_file = SLC_Cache::file_for_url( home_url( '/' ) );
			clearstatcache();
			$had_home = $home_file && is_file( $home_file );

			sleep( 1 ); // File times are whole seconds: a copy saved from now on is clearly newer.
			$edited = time();
			SLC_Purge::forget_done( $id ); // Publishing already purged it once in this request.
			$done = wp_update_post( array( 'ID' => $id, 'post_content' => $new ), true );
			if ( is_wp_error( $done ) || ! $done ) {
				return array( 'warn', 'The temporary post could not be edited.', $proof );
			}
			clearstatcache();
			// The preloader may already have rebuilt a page, so a newer copy is as good as none.
			$post_stale = is_file( $file ) && false !== strpos( (string) file_get_contents( $file ), $old );
			$home_stale = $had_home && is_file( $home_file ) && (int) filemtime( $home_file ) < $edited;
			$proof[]    = 'Saved copy of the post after the edit: ' . ( $post_stale ? 'still the old one' : ( is_file( $file ) ? 'rebuilt' : 'deleted' ) );
			$proof[]    = 'Saved home page: ' . ( $had_home ? ( $home_stale ? 'still the old one' : 'cleared' ) : 'none was saved, not checked' );

			$after = self::visit( $url );
			if ( isset( $after['error'] ) ) {
				return array( 'warn', 'The request after the edit failed: ' . $after['error'], $proof );
			}
			$fresh   = false !== strpos( $after['body'], $new ) && false === strpos( $after['body'], $old );
			$proof[] = 'Next visit: X-Speedlane-Cache: ' . ( '' !== $after['cache'] ? $after['cache'] : '(none)' ) . ', shows the ' . ( $fresh ? 'new' : 'old' ) . ' text';
			if ( $post_stale || ! $fresh ) {
				return array( 'fail', 'The post was edited, but the old copy is still there.', $proof );
			}
			if ( $home_stale ) {
				return array( 'fail', 'The post was purged, but the saved home page was not.', $proof );
			}
			return array( 'pass', 'Editing the post cleared the old copy, and the next visit showed the new text.', $proof );
		} finally {
			self::delete_temp_posts();
		}
	}

	/** "Always refresh these pages too": publishing a post must clear the saved copies of the listed pages. */
	private static function purge_always_urls_test() {
		if ( ! SLC_Settings::get( 'cache_enabled' ) ) {
			return array( 'skip', 'The page cache is off.' );
		}
		$lines = SLC_Settings::lines( 'purge_always_urls' );
		if ( ! $lines ) {
			return array( 'skip', 'The "Always refresh these pages too" list is empty.' );
		}
		$urls = SLC_Purge::always_urls();
		if ( ! $urls ) {
			return array( 'warn', 'The list has ' . count( $lines ) . ' line(s), but none is an address of this site (other sites are ignored on purpose).' );
		}
		$proof   = array( 'Pages on the list: ' . count( $urls ) . ( count( $urls ) > 3 ? ' (the first 3 are tested)' : '' ) );
		$tracked = array();
		foreach ( array_slice( $urls, 0, 3 ) as $url ) {
			$file = SLC_Cache::file_for_url( $url );
			if ( ! $file ) {
				$proof[] = $url . ': this address is never cached, not tested';
				continue;
			}
			self::visit( $url );
			$hit = self::visit( $url );
			clearstatcache( true, $file );
			if ( isset( $hit['error'] ) || ! is_file( $file ) || 0 !== stripos( $hit['cache'], 'HIT' ) ) {
				$proof[] = $url . ': no saved copy could be made first (answer: ' . ( isset( $hit['error'] ) ? $hit['error'] : ( '' !== $hit['cache'] ? $hit['cache'] : 'no cache header' ) ) . '), not tested';
				continue;
			}
			$tracked[ $url ] = $file;
			$proof[]         = $url . ': saved copy exists';
		}
		if ( ! $tracked ) {
			return array( 'warn', 'None of the listed pages could be saved as a copy first, so there is nothing to clear. They may be on the never-cache list.', $proof );
		}

		self::delete_temp_posts();
		// Runs even if PHP stops half way through, so the post is not left on the site.
		register_shutdown_function( array( __CLASS__, 'delete_temp_posts' ) );
		sleep( 1 ); // File times are whole seconds: a copy saved from now on is clearly newer.
		$since = time();
		SLC_Purge::forget_always(); // The list is cleared once per request; this request has not done it yet.
		$mark = wp_rand( 100000, 999999 );
		$id   = wp_insert_post( array( 'post_title' => 'Speedlane purge test ' . $mark, 'post_content' => 'slc-always-' . $mark, 'post_status' => 'publish', 'post_type' => 'post', 'comment_status' => 'closed', 'ping_status' => 'closed', 'meta_input' => array( self::TEMP_META => 1 ) ), true );
		if ( is_wp_error( $id ) || ! $id ) {
			return array( 'warn', 'The temporary post could not be published' . ( is_wp_error( $id ) ? ': ' . $id->get_error_message() : '.' ), $proof );
		}
		try {
			$proof[] = 'Published a temporary post.';
			$kept    = 0;
			foreach ( $tracked as $url => $file ) {
				clearstatcache( true, $file );
				if ( ! is_file( $file ) ) {
					$state = 'deleted';
				} elseif ( (int) filemtime( $file ) >= $since ) {
					$state = 'rebuilt';
				} else {
					$state = 'still the old copy';
					++$kept;
				}
				$proof[] = 'After publishing: ' . $url . ' - ' . $state;
			}
			$proof[] = 'Preload after a purge: ' . ( SLC_Settings::get( 'cache_preload' ) ? 'on (cleared pages are queued to be built again)' : 'off (the next visitor builds them again)' );
			if ( $kept ) {
				return array( 'fail', $kept . ' of ' . count( $tracked ) . ' listed page(s) kept their old saved copy after a post was published.', $proof );
			}
			return array( 'pass', 'Publishing a post cleared ' . count( $tracked ) . ' listed page(s).', $proof );
		} finally {
			self::delete_temp_posts();
		}
	}

	/** "Notice updates made outside WordPress": the fingerprint comparison and the checks that use it, without clearing the cache. */
	private static function purge_outside_test() {
		if ( ! SLC_Settings::get( 'purge_detect_outside' ) ) {
			return array( 'skip', 'Notice updates made outside WordPress is off.' );
		}
		if ( ! SLC_Settings::get( 'cache_enabled' ) ) {
			return array( 'skip', 'The page cache is off.' );
		}
		$now     = SLC_Health::snapshot();
		$stored  = get_option( SLC_Health::FINGERPRINT );
		$plugins = 0;
		foreach ( array_keys( $now ) as $k ) {
			if ( 0 === strpos( $k, 'plugin:' ) ) {
				++$plugins;
			}
		}
		$proof = array(
			'Now: WordPress ' . $now['core'] . ', ' . $plugins . ' active plugin(s), ' . ( count( $now ) - 1 - $plugins ) . ' theme(s)',
			'Saved fingerprint: ' . ( is_array( $stored ) ? count( $stored ) . ' entries' : 'none yet' ),
		);

		// 1. The comparison, on a copy: a changed version, a plugin added and a plugin removed.
		$ghost = 'plugin:slc-test-removed/slc-test-removed.php';
		$fake  = $now;
		$fake['core'] = '0.0.1';
		$fake[ $ghost ] = '1.0';
		$added = '';
		foreach ( array_keys( $fake ) as $k ) {
			if ( 0 === strpos( $k, 'plugin:' ) && $k !== $ghost ) {
				$added = $k;
				break;
			}
		}
		if ( '' !== $added ) {
			unset( $fake[ $added ] );
		}
		$found   = SLC_Health::diff( $fake, $now );
		$text    = implode( ' | ', $found );
		$version = false !== strpos( $text, 'WordPress 0.0.1 to ' . $now['core'] );
		$removed = false !== strpos( $text, 'slc-test-removed removed' );
		$plus    = '' === $added || false !== strpos( $text, ' added' );
		$proof[] = 'Test on a copy of the fingerprint: ' . ( $found ? implode( ', ', array_slice( $found, 0, 3 ) ) : 'nothing reported' );
		$proof[] = 'Changed version reported: ' . ( $version ? 'yes' : 'no' ) . '; plugin removed reported: ' . ( $removed ? 'yes' : 'no' ) . '; plugin added reported: ' . ( '' === $added ? 'not tested (no other plugin)' : ( $plus ? 'yes' : 'no' ) );
		if ( ! $version || ! $removed || ! $plus ) {
			return array( 'fail', 'The comparison missed a kind of change, so an update made outside WordPress could go unnoticed.', $proof );
		}

		// 2. The checks that run the comparison.
		$cron_job = false !== has_action( 'slc_expire', array( 'SLC_Health', 'cron' ) );
		$admin    = false !== has_action( 'admin_init', array( 'SLC_Health', 'maybe_refresh' ) );
		$next     = wp_next_scheduled( 'slc_expire' );
		$proof[]  = 'Hourly check registered: ' . ( $cron_job ? 'yes' : 'no' ) . '; admin check registered: ' . ( $admin ? 'yes' : 'no' ) . '; hourly task scheduled: ' . ( $next ? 'yes' : 'no' );
		if ( ! $cron_job || ! $admin ) {
			return array( 'fail', 'The checks that look for changes made outside WordPress are not registered.', $proof );
		}
		if ( ! $next ) {
			return array( 'warn', 'The hourly task is not scheduled, so only an admin page visit looks for changes. See the Scheduled tasks test.', $proof );
		}

		// 3. The state of this site right now.
		if ( ! is_array( $stored ) ) {
			return array( 'warn', 'No fingerprint is saved yet. It is saved the first time an admin page is opened or the hourly task runs. Open any admin page and test again.', $proof );
		}
		$waiting = SLC_Health::diff( $stored, $now );
		if ( $waiting ) {
			$proof[] = 'Waiting to be handled: ' . implode( ', ', array_slice( $waiting, 0, 5 ) );
			return array( 'warn', 'A change was found that has not been handled yet (' . implode( ', ', array_slice( $waiting, 0, 3 ) ) . '). The cache is cleared the next time the hourly task or an admin page looks, which is within about 10 minutes of an admin visit.', $proof );
		}
		return array( 'pass', 'Changes made outside WordPress would be noticed: a changed version, an added and a removed plugin are all reported, the checks are registered, and the saved fingerprint matches this site.', $proof );
	}

	/** "Gentle clearing for busy sites": the job, a stuck run, and one page rebuilt in place. */
	private static function purge_stagger_test() {
		if ( ! SLC_Settings::get( 'purge_stagger' ) ) {
			return array( 'skip', 'Gentle clearing for busy sites is off.' );
		}
		if ( ! SLC_Purge::stagger_enabled() ) {
			return array( 'skip', 'The page cache is off, so there is nothing to clear in steps.' );
		}
		$proof = array();

		// 1. The background job.
		$job     = false !== has_action( SLC_Refresh::HOOK, array( 'SLC_Refresh', 'run_batch' ) );
		$proof[] = 'Rebuild job (' . SLC_Refresh::HOOK . ') registered: ' . ( $job ? 'yes' : 'no' );
		if ( ! $job ) {
			return array( 'fail', 'The background job that rebuilds the pages one by one is not registered with WordPress.', $proof );
		}

		// 2. An earlier run that stopped moving.
		$last = SLC_Refresh::last();
		$left = SLC_Refresh::remaining();
		if ( $last ) {
			$proof[] = 'Last run: started ' . human_time_diff( (int) $last['started'] ) . ' ago, ' . (int) $last['done'] . ' of ' . (int) $last['total'] . ' pages rebuilt, ' . (int) $last['failed'] . ' failed' . ( ! empty( $last['purge'] ) ? ' (a staggered purge)' : '' );
		} else {
			$proof[] = 'Last run: none yet';
		}
		$proof[] = 'Pages waiting in the queue: ' . $left;
		if ( $left > 0 && ! empty( $last['updated'] ) && ( time() - (int) $last['updated'] ) > HOUR_IN_SECONDS ) {
			return array( 'warn', 'A staggered run looks stuck: ' . $left . ' pages are waiting and nothing moved for ' . human_time_diff( (int) $last['updated'] ) . '. Check that WordPress runs its scheduled tasks (see the Scheduled tasks test).', $proof );
		}

		// 3. One page rebuilt in place, the step the staggered purge repeats for every page.
		$home = self::home();
		if ( isset( $home['error'] ) ) {
			return array( 'warn', $home['error'], $proof );
		}
		$url  = home_url( '/' );
		$file = SLC_Cache::file_for_url( $url );
		if ( ! $file || ! is_file( $file ) ) {
			return array( 'warn', 'No saved copy of the home page was found, so nothing can be rebuilt in place. The home page may be on the never-cache list.', $proof );
		}
		sleep( 1 ); // File times are whole seconds: the rebuilt copy must be clearly newer.
		SLC_Cache::forget_refresh_lock( $file );
		$t0   = microtime( true );
		$ok   = SLC_Cache::refresh_file( $file );
		$took = round( microtime( true ) - $t0, 1 );
		clearstatcache( true, $file );
		$proof[] = 'Rebuilt the saved home page in place: ' . ( $ok ? 'yes, in ' . $took . ' s' : 'no' ) . '; the file is ' . ( is_file( $file ) ? 'still there' : 'missing' );
		if ( ! $ok || ! is_file( $file ) ) {
			return array( 'fail', 'The home page could not be rebuilt in place. The site must be able to request itself (run the Page cache test), and the certificate of an https site must be valid.', $proof );
		}

		// 4. The next visitor gets the new copy.
		$r = self::ask( $url );
		if ( isset( $r['error'] ) ) {
			return array( 'warn', 'The page was rebuilt, but the check afterwards failed: ' . $r['error'], $proof );
		}
		$proof[] = 'Next visit: HTTP ' . $r['code'] . ', X-Speedlane-Cache: ' . ( '' !== $r['cache'] ? $r['cache'] : '(none)' );
		if ( 0 !== stripos( $r['cache'], 'HIT' ) ) {
			return array( 'fail', 'The page was rebuilt, but the next visit did not get a HIT (answer: ' . ( '' !== $r['cache'] ? $r['cache'] : 'no cache header' ) . ').', $proof );
		}
		return array( 'pass', 'Staggered purge is ready: the job is registered, nothing is stuck, and the home page was rebuilt in place (' . $took . ' s) and served as a HIT.', $proof );
	}

	private static function preload_after_purge() {
		if ( ! SLC_Settings::get( 'cache_enabled' ) ) {
			return array( 'skip', 'The page cache is off.' );
		}
		if ( ! SLC_Settings::get( 'cache_preload' ) ) {
			return array( 'skip', 'Automatic preload is off, so cleared pages are not prepared again.' );
		}
		if ( SLC_Cache::cap_reached() ) {
			return array( 'warn', 'The saved pages are at their size limit, so preload is paused.' );
		}
		self::delete_temp_posts();
		register_shutdown_function( array( __CLASS__, 'delete_temp_posts' ) );

		$queue_before = get_option( SLC_Preload::QUEUE, null );
		$mark         = wp_rand( 100000, 999999 );
		$old          = 'slc-first-' . $mark;
		$new          = 'slc-second-' . $mark;
		$id           = wp_insert_post( array( 'post_title' => 'Speedlane preload test ' . $mark, 'post_content' => $old, 'post_status' => 'publish', 'post_type' => 'post', 'comment_status' => 'closed', 'ping_status' => 'closed', 'meta_input' => array( self::TEMP_META => 1 ) ), true );
		if ( is_wp_error( $id ) || ! $id ) {
			return array( 'warn', 'The temporary post could not be published' . ( is_wp_error( $id ) ? ': ' . $id->get_error_message() : '.' ) );
		}
		$url   = get_permalink( $id );
		$file  = SLC_Cache::file_for_url( $url );
		$proof = array( 'Temporary post: ' . $url );
		try {
			if ( ! $file ) {
				return array( 'skip', 'Addresses like ' . $url . ' are never cached (plain permalinks). Choose another permalink structure.' );
			}
			// 1. Publishing clears the post's pages, and that must queue them for preparing.
			$queue = (array) get_option( SLC_Preload::QUEUE, array() );
			$proof[] = 'Right after publishing: the post is ' . ( in_array( $url, $queue, true ) ? 'in the preload queue (' . count( $queue ) . ' page(s) waiting)' : 'NOT in the preload queue' ) . '; saved copy: ' . ( is_file( $file ) ? 'present' : 'none yet' );
			if ( ! in_array( $url, $queue, true ) ) {
				return array( 'fail', 'After the post was published its page was not put in the preload queue, so nobody prepares it before a visitor arrives.', $proof );
			}
			// 2. Run the preloader for one page: the post is first in the queue.
			if ( is_file( $file ) ) {
				SLC_Cache::fs_unlink( $file );
			}
			$warmed  = (int) SLC_Preload::run_batch( 1, false );
			clearstatcache( true, $file );
			$queue   = (array) get_option( SLC_Preload::QUEUE, array() );
			$proof[] = 'Preload batch of one page: ' . $warmed . ' page(s) prepared; saved copy now: ' . ( is_file( $file ) ? 'present' : 'missing' ) . '; still in the queue: ' . ( in_array( $url, $queue, true ) ? 'yes' : 'no' );
			if ( ! is_file( $file ) ) {
				return array( 'fail', 'The preloader ran but did not save the page. The site must be able to request itself (run the Page cache test).', $proof );
			}
			$hit     = self::visit( $url );
			$proof[] = 'A visitor right after: ' . ( isset( $hit['error'] ) ? 'failed (' . $hit['error'] . ')' : 'HTTP ' . $hit['code'] . ', X-Speedlane-Cache: ' . ( '' !== $hit['cache'] ? $hit['cache'] : '(none)' ) );
			if ( isset( $hit['error'] ) || 0 !== stripos( $hit['cache'], 'HIT' ) ) {
				return array( 'fail', 'The page was prepared, but the first visitor did not get a saved copy.', $proof );
			}

			// 3. A later edit clears it again, and the new copy must be prepared without a visitor.
			sleep( 1 ); // File times are whole seconds: a copy saved from now on is clearly newer.
			$edited = time();
			SLC_Purge::forget_done( $id );
			$done = wp_update_post( array( 'ID' => $id, 'post_content' => $new ), true );
			if ( is_wp_error( $done ) || ! $done ) {
				return array( 'warn', 'The temporary post could not be edited.', $proof );
			}
			$after   = self::copy_state( $file, $edited );
			$queue   = (array) get_option( SLC_Preload::QUEUE, array() );
			$proof[] = 'After the edit: saved copy ' . ( 'old' === $after ? 'still the old one' : $after ) . '; in the preload queue: ' . ( in_array( $url, $queue, true ) ? 'yes' : 'no' );
			if ( 'old' === $after ) {
				return array( 'fail', 'The edit did not clear the old copy (see the purge test).', $proof );
			}
			if ( 'gone' === $after ) {
				if ( ! in_array( $url, $queue, true ) ) {
					return array( 'fail', 'The old copy was cleared by the edit, but the page was not put back in the preload queue.', $proof );
				}
				$warmed2 = (int) SLC_Preload::run_batch( 1, false );
				$state   = self::copy_state( $file, $edited );
				$body    = is_file( $file ) ? (string) file_get_contents( $file ) : '';
				$proof[] = 'Preload batch of one page: ' . $warmed2 . ' prepared; saved copy ' . $state . '; shows the new text: ' . ( false !== strpos( $body, $new ) ? 'yes' : 'no' );
				if ( 'rebuilt' !== $state || false === strpos( $body, $new ) ) {
					return array( 'fail', 'After the edit the page was queued, but the preloader did not save a copy with the new text.', $proof );
				}
			} else {
				$body    = is_file( $file ) ? (string) file_get_contents( $file ) : '';
				$proof[] = 'The copy was already rebuilt by the time it was looked at; shows the new text: ' . ( false !== strpos( $body, $new ) ? 'yes' : 'no' );
				if ( false === strpos( $body, $new ) ) {
					return array( 'fail', 'A new copy was saved after the edit, but it still shows the old text.', $proof );
				}
			}
			return array( 'pass', 'After a purge the page went into the preload queue, the preloader saved it again without a visitor, and the first visitor got the new copy.', $proof );
		} finally {
			self::delete_temp_posts();
			if ( $file ) {
				self::drop_test_page( $file );
			}
			if ( null === $queue_before ) {
				delete_option( SLC_Preload::QUEUE );
			} else {
				update_option( SLC_Preload::QUEUE, $queue_before, false );
			}
		}
	}
}
