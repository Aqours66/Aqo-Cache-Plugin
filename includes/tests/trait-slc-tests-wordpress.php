<?php
defined( 'ABSPATH' ) || exit;

/**
 * Test tab, WordPress clean-up, safety net, alerts and developer checks. Used by SLC_Tests.
 */
trait SLC_Tests_WordPress {

	private static function standins() {
		if ( ! SLC_Standins::available() ) {
			return array( 'skip', 'The tests folder is not installed here, or PHP cannot read code on this server.' );
		}
		$scan  = SLC_Standins::scan();
		$proof = array( 'Classes checked: ' . implode( ', ', $scan['classes'] ) );
		if ( ! $scan['missing'] ) {
			return array( 'pass', 'Every function the tested classes call has a stand-in.', $proof );
		}
		foreach ( $scan['missing'] as $name => $classes ) {
			$proof[] = $name . '() is called by ' . implode( ', ', $classes );
		}
		return array( 'warn', count( $scan['missing'] ) . ' stand-in(s) are missing from the tests (see the evidence).', $proof );
	}

	private static function db_cleanup() {
		global $wpdb;
		$proof = array();
		foreach ( array_keys( SLC_DBClean::items() ) as $key ) {
			$wpdb->last_error = '';
			$n                = SLC_DBClean::count( $key );
			if ( '' !== (string) $wpdb->last_error ) {
				return array( 'fail', 'Counting "' . $key . '" failed: ' . $wpdb->last_error, $proof );
			}
			$proof[] = $key . ': ' . $n;
		}
		if ( 'off' !== SLC_Settings::get( 'db_schedule' ) && SLC_DBClean::auto_items() && ! wp_next_scheduled( SLC_DBClean::HOOK ) ) {
			return array( 'fail', 'A schedule is chosen but no run is scheduled.', $proof );
		}
		return array( 'pass', 'All cleanup items can be read. Nothing was deleted.', $proof );
	}

	private static function revision_limit() {
		$limit = (int) SLC_Settings::get( 'revisions_limit' );
		if ( $limit <= 0 ) {
			return array( 'skip', 'No revision limit is set.' );
		}
		if ( SLC_Settings::get( 'safe_mode' ) ) {
			return array( 'warn', 'Safe mode is on, so the limit is not applied.' );
		}
		$posts = get_posts( array( 'post_type' => array( 'post', 'page' ), 'numberposts' => 1, 'post_status' => 'any' ) );
		if ( ! $posts || ! post_type_supports( $posts[0]->post_type, 'revisions' ) ) {
			return array( 'warn', 'There is no post or page with revisions to check.' );
		}
		$keep  = (int) wp_revisions_to_keep( $posts[0] );
		$proof = array( 'Your limit: ' . $limit . '. WordPress keeps: ' . $keep . '.' );
		return ( $keep >= 0 && $keep <= $limit )
			? array( 'pass', 'WordPress keeps at most ' . $keep . ' revisions.', $proof )
			: array( 'fail', 'WordPress would keep more revisions than your limit.', $proof );
	}

	private static function heartbeat() {
		$front = SLC_Settings::get( 'heartbeat_frontend' );
		$dash  = SLC_Settings::get( 'heartbeat_dashboard' );
		if ( 'default' === $front && 'default' === $dash ) {
			return array( 'skip', 'Heartbeat is left at the default.' );
		}
		if ( SLC_Settings::get( 'safe_mode' ) ) {
			return array( 'warn', 'Safe mode is on, so Heartbeat is not changed.' );
		}
		$proof = array();
		$bad   = array();
		$seen  = 0;
		if ( 'default' !== $dash && is_admin() ) {
			$seen++;
			if ( 'disable' === $dash ) {
				$ok = ! wp_script_is( 'heartbeat', 'registered' );
			} else {
				$set = apply_filters( 'heartbeat_settings', array() );
				$ok  = isset( $set['interval'] ) && 60 === (int) $set['interval'];
			}
			$proof[] = 'Overview (' . $dash . '): ' . ( $ok ? 'applied' : 'not applied' );
			if ( ! $ok ) {
				$bad[] = 'dashboard';
			}
		}
		if ( 'disable' === $front ) {
			$home = self::home();
			if ( ! isset( $home['error'] ) ) {
				$seen++;
				$ok      = false === strpos( $home['body'], 'wp-includes/js/heartbeat' );
				$proof[] = 'Front of the site: ' . ( $ok ? 'no Heartbeat script' : 'Heartbeat script found' );
				if ( ! $ok ) {
					$bad[] = 'front of the site';
				}
			}
		}
		if ( $bad ) {
			return array( 'fail', 'Not applied on: ' . implode( ', ', $bad ) . '.', $proof );
		}
		return $seen ? array( 'pass', 'The Heartbeat choices checked here are applied.', $proof ) : array( 'warn', 'These choices cannot be checked from here. Run this test from the Test tab.' );
	}

	// Passes when none of the marks is in the home page.
	private static function absent( $setting, array $marks ) {
		if ( ! SLC_Settings::get( $setting ) ) {
			return array( 'skip', 'This switch is off.' );
		}
		$why = self::blocked();
		if ( $why ) {
			return array( 'warn', $why );
		}
		$home  = self::home();
		$found = array();
		foreach ( $marks as $mark ) {
			if ( false !== stripos( $home['body'], $mark ) ) {
				$found[] = $mark;
			}
		}
		$proof = array( 'Address tested: ' . $home['url'], 'Looked for: ' . implode( ', ', $marks ), 'Found: ' . ( $found ? implode( ', ', $found ) : 'none' ) );
		return $found
			? array( 'fail', 'Still in the home page: ' . implode( ', ', $found ) . '.', $proof )
			: array( 'pass', 'Removed from the home page.', $proof );
	}

	private static function emojis() {
		return self::absent( 'disable_emojis', array( 'wp-emoji-release', '_wpemojiSettings', 'wp-emoji-settings' ) );
	}

	private static function embeds() {
		return self::absent( 'disable_embeds', array( 'wp-embed.min.js', 'wp-embed.js', 'application/json+oembed' ) );
	}

	private static function xmlrpc() {
		$result = self::absent( 'disable_xmlrpc', array( 'rel="pingback"', 'xmlrpc.php?rsd' ) );
		if ( 'skip' !== $result[0] && ! SLC_Settings::get( 'safe_mode' ) && apply_filters( 'xmlrpc_enabled', true ) ) {
			return array( 'fail', 'WordPress still reports XML-RPC as enabled.' );
		}
		return $result;
	}

	private static function block_css() {
		if ( ! SLC_Settings::get( 'remove_block_css' ) ) {
			return array( 'skip', 'This switch is off.' );
		}
		if ( SLC_Settings::get( 'safe_mode' ) ) {
			return array( 'warn', 'Safe mode is on, so nothing is removed.' );
		}
		$pages = get_posts( array( 'post_type' => 'page', 'post_status' => 'publish', 'numberposts' => 1, 'meta_key' => '_elementor_edit_mode', 'meta_value' => 'builder', 'has_password' => false ) );
		if ( ! $pages || ! class_exists( 'Elementor\\Plugin' ) ) {
			return array( 'skip', 'No published Elementor page to check.' );
		}
		$url = get_permalink( $pages[0] );
		$res = self::fetch( $url );
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return array( 'warn', 'The Elementor page could not be requested.' );
		}
		$body  = (string) wp_remote_retrieve_body( $res );
		$found = false !== strpos( $body, 'wp-block-library' ) || false !== strpos( $body, 'css/dist/block-library/' );
		$proof = array( 'Address tested: ' . $url );
		return $found
			? array( 'fail', 'Block CSS is still loaded on this Elementor page.', $proof )
			: array( 'pass', 'Block CSS is not loaded on this Elementor page.', $proof );
	}

	private static function safety_net() {
		if ( ! SLC_Settings::get( 'guard_enabled' ) ) {
			return array( 'skip', 'The safety net is off.' );
		}
		if ( ! array_filter( array_map( array( 'SLC_Settings', 'get' ), SLC_Guard::WATCHED ) ) ) {
			return array( 'skip', 'Minify, combine, defer and delay are all off, so there is nothing to watch.' );
		}
		$why = self::blocked();
		if ( $why ) {
			return array( 'warn', $why );
		}
		$home = self::home();
		if ( false === strpos( $home['body'], 'slc-guard' ) ) {
			return array( 'fail', 'The safety net script is not in the home page.' );
		}
		$res = wp_remote_post( rest_url( SLC_API::NS . '/guard' ), array( 'timeout' => 15, 'body' => '{}', 'headers' => array( 'Content-Type' => 'text/plain' ) ) );
		if ( is_wp_error( $res ) ) {
			return array( 'warn', 'The report address could not be requested: ' . $res->get_error_message() );
		}
		$code  = (int) wp_remote_retrieve_response_code( $res );
		$proof = array( 'Script found in the home page.', 'The report address answered HTTP ' . $code . '.' );
		return 204 === $code
			? array( 'pass', 'The script is in the page and reports can be received.', $proof )
			: array( 'fail', 'The report address answered HTTP ' . $code . ' instead of 204.', $proof );
	}

	private static function update_check() {
		if ( ! SLC_Postcheck::enabled() ) {
			return array( 'skip', 'The check after updates is off.' );
		}
		if ( false === has_action( 'upgrader_process_complete', array( 'SLC_Postcheck', 'on_upgrade' ) ) ) {
			return array( 'fail', 'The check is not connected to WordPress updates.' );
		}
		$sample = array( 'response' => array( 'code' => 500 ), 'headers' => array(), 'body' => '' );
		$judged = SLC_Postcheck::judge( $sample );
		if ( 'broken' !== $judged[0] ) {
			return array( 'fail', 'A sample error answer was not recognised as broken.' );
		}
		$result = SLC_Postcheck::probe(); // Only looks: it saves nothing and sends nothing.
		$proof  = array( 'Sample error 500: recognised as broken.', 'Address checked: ' . $result['url'] );
		if ( 'ok' === $result['state'] ) {
			return array( 'pass', 'The check works and your pages answer correctly.', $proof );
		}
		return array( 'broken' === $result['state'] ? 'fail' : 'warn', ucfirst( $result['why'] ) . '.', $proof );
	}

	private static function alert_emails() {
		if ( ! SLC_Settings::get( 'health_email' ) ) {
			return array( 'skip', 'Alert e-mails are off.' );
		}
		$to = SLC_Health::alert_address();
		if ( '' === $to ) {
			return array( 'fail', 'There is no valid alert address.' );
		}
		if ( ! wp_next_scheduled( 'slc_expire' ) ) {
			return array( 'fail', 'The hourly job that finds problems is not scheduled.' );
		}
		$mail  = get_option( 'slc_mail_test_last' );
		$proof = array( 'Alert address: ' . $to );
		if ( ! is_array( $mail ) ) {
			return array( 'warn', 'No test e-mail was sent yet. Press "Send test e-mail" on this tab, then run this again.', $proof );
		}
		$proof[] = 'Last test e-mail: ' . $mail['message'];
		return ! empty( $mail['ok'] )
			? array( 'pass', 'The last test e-mail was accepted for sending. Check the inbox to confirm it arrived.', $proof )
			: array( 'fail', 'The last test e-mail could not be sent.', $proof );
	}

	private static function guard_auto() {
		if ( ! SLC_Settings::get( 'guard_enabled' ) ) {
			return array( 'skip', 'The safety net (Guard) is switched off.' );
		}
		if ( ! SLC_Settings::get( 'guard_auto' ) ) {
			return array( 'skip', 'Automatic switch-off is off: the safety net only suggests what to turn off.' );
		}
		$proof = array();
		$need  = max( 2, (int) SLC_Settings::get( 'guard_threshold' ) );

		// 1. When does the safety net decide something?
		$bucket = function ( $n, $class ) {
			$b = array();
			for ( $i = 0; $i < $n; $i++ ) {
				$b[] = array( time(), 'visitor' . $i, $class );
			}
			return $b;
		};
		$few    = SLC_Guard::verdict( $bucket( $need - 1, 'file' ) );
		$file   = SLC_Guard::verdict( $bucket( $need, 'file' ) );
		$other  = SLC_Guard::verdict( $bucket( $need, 'other' ) );
		$proof[] = 'Visitors needed before it acts: ' . $need . '. With ' . ( $need - 1 ) . ' reporting a broken merged file: ' . ( false === $few ? 'no decision' : 'DECISION' ) . '; with ' . $need . ': ' . ( $file && $file['attributed'] ? 'blames Speedlane\'s files' : 'no decision' ) . '; with ' . $need . ' reporting only script errors: ' . ( $other && ! $other['attributed'] ? 'treated as maybe not Speedlane' : 'no decision' );
		if ( false !== $few || ! $file || empty( $file['attributed'] ) || ! $other || ! empty( $other['attributed'] ) ) {
			return array( 'fail', 'The safety net decides at the wrong moment: it must wait for ' . $need . ' different visitors and tell broken Speedlane files from other script errors.', $proof );
		}
		$ladder = SLC_Guard::ladder( true, array() );
		if ( ! $ladder ) {
			return array( 'warn', 'None of the features the safety net may turn off (minify, merge, defer, delay) is on, so there is nothing for it to switch off.', $proof );
		}
		$proof[] = 'Order in which it would switch things off for a page: ' . implode( ', then ', $ladder );
		if ( (int) get_transient( SLC_Guard::BUDGET ) >= max( 1, (int) apply_filters( 'slc_guard_max_auto_per_hour', SLC_Guard::MAX_AUTO_PER_HOUR ) ) ) {
			return array( 'warn', 'The hourly limit of automatic steps is used up (a real problem was handled recently), so the steps cannot be tried now. Try again later.', $proof );
		}

		// 2. The real steps on a made-up page, everything it touches put back afterwards.
		$key    = SLC_Guard::key( '/slc-guard-selftest-' . wp_rand( 100000, 999999 ) . '/' );
		$opt    = get_option( SLC_Guard::OPTION, null );
		$events = get_option( SLC_Guard::EVENTS, null );
		$budget = get_transient( SLC_Guard::BUDGET );
		$queue  = get_option( SLC_Preload::QUEUE, null );
		try {
			$act = new ReflectionMethod( 'SLC_Guard', 'act' );
			if ( PHP_VERSION_ID < 80100 ) {
				$act->setAccessible( true );
			}
			$verdict = array( 'attributed' => true, 'why' => 'test: a merged file failed for visitors' );
			$seen    = array();
			$skipped = array(); // What the page skips right after step 1; later steps put everything back on.
			for ( $i = 0; $i <= count( $ladder ) && $i < 4; $i++ ) {
				$act->invoke( null, $key, $verdict );
				$e       = SLC_Guard::entry( $key );
				$seen[]  = array( $e['auto'], $e['mute'] );
				if ( 0 === $i ) {
					$skipped = SLC_Guard::skips( $key );
				}
				$proof[] = 'Step ' . ( $i + 1 ) . ': switched off for the page: ' . ( $e['auto'] ? implode( ', ', $e['auto'] ) : 'nothing' ) . ( $e['mute'] > time() ? '; Speedlane cleared of blame, errors ignored for a week' : '' );
			}
			$first = $seen[0][0];
			$last  = end( $seen );
			$ok1   = $first && $first[0] === $ladder[0] && in_array( $ladder[0], $skipped, true );
			$ok2   = $last[0] === array() && $last[1] > time();
			if ( ! $ok1 ) {
				return array( 'fail', 'The first step did not switch ' . $ladder[0] . ' off for the page.', $proof );
			}
			if ( ! $ok2 ) {
				return array( 'fail', 'After every step the errors continued, but the safety net did not put everything back on and clear Speedlane.', $proof );
			}
			return array( 'pass', 'On a made-up page the safety net switched things off one step at a time (' . implode( ', ', $ladder ) . '), and when the errors continued it put everything back on and stopped blaming Speedlane.', $proof );
		} catch ( \Throwable $t ) {
			return array( 'fail', 'The test could not drive the safety net: ' . $t->getMessage(), $proof );
		} finally {
			foreach ( array( SLC_Guard::OPTION => $opt, SLC_Guard::EVENTS => $events ) as $name => $val ) {
				if ( null === $val ) {
					delete_option( $name );
				} else {
					update_option( $name, $val, false );
				}
			}
			if ( false === $budget ) {
				delete_transient( SLC_Guard::BUDGET );
			} else {
				set_transient( SLC_Guard::BUDGET, $budget, HOUR_IN_SECONDS );
			}
			if ( null === $queue ) {
				delete_option( SLC_Preload::QUEUE );
			} else {
				update_option( SLC_Preload::QUEUE, $queue, false );
			}
		}
	}

	private static function postcheck_revert() {
		if ( ! SLC_Postcheck::enabled() ) {
			return array( 'skip', 'The check after a change is switched off.' );
		}
		$proof = array();
		$page  = '<!DOCTYPE html><html><head><title>t</title></head><body>' . str_repeat( '<p>A visible paragraph of ordinary page text.</p>', 12 ) . '</body></html>';
		$resp  = function ( $code, $body, $headers = array() ) {
			return array( 'headers' => $headers, 'body' => $body, 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => null );
		};
		$cases = array(
			array( 'a normal page', $resp( 200, $page ), 'ok' ),
			array( 'error 500', $resp( 500, $page ), 'broken' ),
			array( 'an empty page', $resp( 200, '' ), 'broken' ),
			array( 'a page cut off half way', $resp( 200, substr( $page, 0, 400 ) ), 'broken' ),
			array( 'a PHP fatal error printed in the page', $resp( 200, str_replace( '<body>', '<body>Fatal error: Uncaught Error: Call to undefined function x() in /a.php:12', $page ) ), 'broken' ),
			array( 'WordPress critical error screen', $resp( 200, str_replace( '<body>', '<body>There has been a critical error on this website.', $page ) ), 'broken' ),
			array( 'the site not answering', new WP_Error( 'http_request_failed', 'timeout' ), 'broken' ),
			array( 'maintenance mode (503 with Retry-After)', $resp( 503, $page, array( 'retry-after' => '600' ) ), 'unsure' ),
			array( 'access refused (403)', $resp( 403, $page ), 'unsure' ),
		);
		$wrong = array();
		foreach ( $cases as $c ) {
			$j       = SLC_Postcheck::judge( $c[1] );
			$proof[] = 'Judging ' . $c[0] . ': ' . $j[0] . ( $j[0] === $c[2] ? '' : ' (WRONG, expected ' . $c[2] . ')' );
			if ( $j[0] !== $c[2] ) {
				$wrong[] = $c[0];
			}
		}
		if ( $wrong ) {
			return array( 'fail', 'The check misjudges: ' . implode( ', ', $wrong ) . '. It would revert a good change or miss a broken page.', $proof );
		}
		// The real home page right now, judged the same way.
		$res     = SLC_Cache::http_get( add_query_arg( 'slc_postcheck', (string) wp_rand( 100000, 999999 ), home_url( '/' ) ), array( 'timeout' => 20, 'redirection' => 3 ) );
		$j       = SLC_Postcheck::judge( $res );
		$proof[] = 'Your home page right now: ' . $j[0] . ' (' . $j[1] . ')';
		// What is watched, and is the revert connected.
		$watch   = SLC_Postcheck::watches( 'minify_css', 'files' ) && SLC_Postcheck::watches( 'delay_js', 'files' ) && ! SLC_Postcheck::watches( 'health_notice', 'extras' ) && ! SLC_Postcheck::watches( 'cf_edge_ttl', 'cloudflare' );
		$wired   = false !== has_action( 'slc_postcheck_change' ) && is_callable( array( 'SLC_Snapshots', 'put_back' ) );
		$revert  = (bool) SLC_Settings::get( 'postcheck_revert' );
		$proof[] = 'Speedlane files and scripts are watched, notices and Cloudflare are not: ' . ( $watch ? 'yes' : 'no' ) . '; background check connected to the revert: ' . ( $wired ? 'yes' : 'no' ) . '; "put the old settings back automatically": ' . ( $revert ? 'on' : 'off' );
		if ( ! $watch || ! $wired ) {
			return array( 'fail', 'The check after a change is not fully connected (' . ( $watch ? 'no background job or no way to put settings back' : 'it watches the wrong settings' ) . ').', $proof );
		}
		if ( 'ok' !== $j[0] ) {
			return array( 'warn', 'The check judges every kind of answer correctly, but your home page right now is judged "' . $j[0] . '": ' . $j[1] . '.', $proof );
		}
		return array( 'pass', 'The check tells good and broken pages apart in ' . count( $cases ) . ' kinds of answer, your home page passes, and a failing change would ' . ( $revert ? 'be undone automatically.' : 'only be reported (the automatic undo is off).' ), $proof );
	}

	private static function health_notice() {
		if ( ! SLC_Settings::get( 'health_notice' ) ) {
			return array( 'skip', 'The notice in wp-admin is switched off.' );
		}
		$uid     = get_current_user_id();
		$opt     = get_option( SLC_Health::OPTION, null );
		$meta    = get_user_meta( $uid, 'slc_health_dismissed', true );
		$had     = metadata_exists( 'user', $uid, 'slc_health_dismissed' );
		$proof   = array();
		$render  = function () {
			ob_start();
			SLC_Health::notice();
			return (string) ob_get_clean();
		};
		try {
			$items = array(
				array( 'k' => 'selftest-a', 'level' => 'error', 'label' => 'Speedlane test problem', 'text' => 'This is a made-up problem for the test.' ),
				array( 'k' => 'selftest-b', 'level' => 'warning', 'label' => 'Speedlane test warning', 'text' => 'A made-up warning.' ),
			);
			update_option( SLC_Health::OPTION, array( 'time' => time(), 'items' => $items ), false );
			delete_user_meta( $uid, 'slc_health_dismissed' );
			$a       = $render();
			$proof[] = 'Two made-up problems: notice shown: ' . ( '' !== $a ? 'yes' : 'no' ) . '; red (error) style: ' . ( false !== strpos( $a, 'notice-error' ) ? 'yes' : 'no' ) . '; names the problem: ' . ( false !== strpos( $a, 'Speedlane test problem' ) ? 'yes' : 'no' ) . '; says 2 things: ' . ( false !== strpos( $a, '2 things' ) ? 'yes' : 'no' ) . '; has a Hide button: ' . ( false !== strpos( $a, 'slc_health_dismiss' ) ? 'yes' : 'no' );
			if ( '' === $a || false === strpos( $a, 'notice-error' ) || false === strpos( $a, 'Speedlane test problem' ) || false === strpos( $a, '2 things' ) ) {
				return array( 'fail', 'The notice does not show the problems it is given.', $proof );
			}
			// Hidden for a week after "Hide", but back when the list of problems changes.
			update_user_meta( $uid, 'slc_health_dismissed', array( 'sig' => SLC_Health::signature( $items ), 'time' => time() ) );
			$b       = $render();
			update_option( SLC_Health::OPTION, array( 'time' => time(), 'items' => array_merge( $items, array( array( 'k' => 'selftest-c', 'level' => 'warning', 'label' => 'Another made-up problem', 'text' => 'New.' ) ) ) ), false );
			$c       = $render();
			$proof[] = 'After "Hide for 7 days": notice shown: ' . ( '' !== $b ? 'yes (WRONG)' : 'no' ) . '; after a new problem appears: ' . ( '' !== $c ? 'shown again' : 'still hidden (WRONG)' );
			if ( '' !== $b ) {
				return array( 'fail', 'The notice still shows after it was hidden.', $proof );
			}
			if ( '' === $c ) {
				return array( 'fail', 'A new problem did not bring the notice back while an older one was hidden.', $proof );
			}
			// Nothing wrong: nothing shown.
			update_option( SLC_Health::OPTION, array( 'time' => time(), 'items' => array() ), false );
			$d       = $render();
			$proof[] = 'With no problems: notice shown: ' . ( '' !== $d ? 'yes (WRONG)' : 'no' );
			if ( '' !== $d ) {
				return array( 'fail', 'The notice shows although there is no problem.', $proof );
			}
			$real    = SLC_Health::items();
			$proof[] = 'Problems found on your site right now: ' . count( $real ) . ( $real ? ' (' . implode( ', ', array_map( function ( $i ) {
				return $i['label'];
			}, array_slice( $real, 0, 4 ) ) ) . ')' : '' );
			$st      = SLC_Health::site_tests( array() );
			$proof[] = 'Added to WordPress Site Health: ' . ( is_array( $st ) && $st ? 'yes' : 'no' );
			return array( 'pass', 'The wp-admin notice shows problems, is hidden for a week by "Hide", comes back when something new goes wrong, and stays away when all is well.', $proof );
		} finally {
			if ( null === $opt ) {
				delete_option( SLC_Health::OPTION );
			} else {
				update_option( SLC_Health::OPTION, $opt, false );
			}
			if ( $had ) {
				update_user_meta( $uid, 'slc_health_dismissed', $meta );
			} else {
				delete_user_meta( $uid, 'slc_health_dismissed' );
			}
		}
	}

	private static function url_stats() {
		if ( ! SLC_URL_Stats::enabled() ) {
			return array( 'skip', 'URL statistics are switched off.' );
		}
		SLC_URL_Stats::fold(); // Whatever is waiting from real visitors goes in first.
		$key = 'slc-selftest.invalid/url-stats-' . wp_rand( 100000, 999999 ) . '/';
		$now = time();
		$ok  = SLC_URL_Stats::append( 'h', 0, $key, $now ) && SLC_URL_Stats::append( 'h', 0, $key, $now ) && SLC_URL_Stats::append( 'm', 420, $key, $now ) && SLC_URL_Stats::append( 'b', 380, $key, $now );
		$proof = array( 'Four made-up events for the made-up address ' . $key . ': 2 hits, 1 miss (420 ms), 1 build (380 ms)' );
		try {
			if ( ! $ok ) {
				return array( 'fail', 'The statistics file cannot be written (' . SLC_URL_Stats::dir() . '). Check the folder permissions.', $proof );
			}
			SLC_URL_Stats::fold();
			$all = SLC_URL_Stats::load();
			$row = isset( $all[ $key ] ) ? $all[ $key ] : null;
			if ( ! $row ) {
				return array( 'fail', 'The events were written but did not show up in the summary after folding.', $proof );
			}
			$proof[] = 'Summary row: hits ' . $row['h'] . ', misses ' . $row['m'] . ', builds ' . $row['b'] . ', total build time ' . $row['t'] . ' ms, slowest ' . $row['x'] . ' ms';
			$listed  = null;
			foreach ( SLC_URL_Stats::rows( 'misses', 0 ) as $r ) {
				if ( $r['url'] === $key ) {
					$listed = $r;
					break;
				}
			}
			$proof[] = 'In the table of the Overview: ' . ( $listed ? 'yes, hit rate ' . ( null === $listed['rate'] ? '-' : round( $listed['rate'] * 100 ) . '%' ) . ', average build ' . $listed['avg'] . ' ms' : 'no' );
			if ( 2 !== $row['h'] || 1 !== $row['m'] || 2 !== $row['b'] || 800 !== $row['t'] || 420 !== $row['x'] ) {
				return array( 'fail', 'The counts in the summary do not match the events that were written.', $proof );
			}
			if ( ! $listed || null === $listed['rate'] || abs( $listed['rate'] - 2 / 3 ) > 0.01 || 400 !== $listed['avg'] ) {
				return array( 'fail', 'The Overview table shows other figures (hit rate, average build time) than the events give.', $proof );
			}
			return array( 'pass', 'Events were counted correctly (2 hits, 1 miss, 2 builds, 400 ms average) and show up in the Overview table.', $proof );
		} finally {
			// Take the made-up address out of the summary again.
			$all = SLC_URL_Stats::load();
			if ( isset( $all[ $key ] ) ) {
				unset( $all[ $key ] );
				$save = new ReflectionMethod( 'SLC_URL_Stats', 'save' );
				if ( PHP_VERSION_ID < 80100 ) {
					$save->setAccessible( true );
				}
				$save->invoke( null, $all );
			}
		}
	}

	private static function settings_transfer() {
		$proof = array();
		$build = SLC_Transfer::build( false );
		$json  = SLC_Transfer::to_json( $build );
		$parsed = SLC_Transfer::parse( $json );
		$proof[] = 'Export: ' . count( $build['settings'] ) . ' settings, ' . size_format( strlen( (string) $json ) ) . ', format ' . ( isset( $build['_speedlane']['format'] ) ? $build['_speedlane']['format'] : '?' );
		if ( ! $parsed ) {
			return array( 'fail', 'A file exported just now cannot be read back by the importer.', $proof );
		}
		// 1. Round trip: what was just exported changes nothing when imported.
		$plan    = SLC_Transfer::plan( $parsed );
		$changes = 0;
		foreach ( $plan['rows'] as $list ) {
			$changes += count( $list );
		}
		$proof[] = 'Reading the file back: ' . $plan['same'] . ' setting(s) identical, ' . $changes . ' different, ' . (int) $parsed['ignored'] . ' ignored';
		// 2. Secrets and site settings stay out.
		$secret  = SLC_Settings::secret_keys();
		$leak    = array_intersect( $secret, array_keys( $build['settings'] ) );
		$site    = array_intersect( SLC_Transfer::site_keys(), array_keys( $build['settings'] ) );
		$proof[] = 'Passwords and API keys in the file: ' . ( $leak ? implode( ', ', $leak ) . ' (WRONG)' : 'none' ) . '; site-specific settings in a normal export: ' . ( $site ? implode( ', ', array_slice( $site, 0, 3 ) ) . ' (WRONG)' : 'none' );
		// 3. A changed value is found, junk is refused.
		$flip = null;
		foreach ( $parsed['settings'] as $k => $v ) {
			$def = SLC_Settings::schema();
			if ( isset( $def[ $k ] ) && 'bool' === $def[ $k ][0] && ! in_array( $k, SLC_Transfer::site_keys(), true ) ) {
				$flip = $k;
				break;
			}
		}
		$edited_ok = true;
		if ( $flip ) {
			$copy                     = $build;
			$copy['settings'][ $flip ] = $copy['settings'][ $flip ] ? 0 : 1;
			$copy['settings']['slc_no_such_setting'] = 1;
			$p2   = SLC_Transfer::parse( SLC_Transfer::to_json( $copy ) );
			$pl2  = $p2 ? SLC_Transfer::plan( $p2 ) : array( 'rows' => array(), 'same' => 0 );
			$n2   = 0;
			$hit  = false;
			foreach ( $pl2['rows'] as $list ) {
				$n2 += count( $list );
				if ( isset( $list[ $flip ] ) ) {
					$hit = true;
				}
			}
			$edited_ok = $p2 && 1 === $n2 && $hit && (int) $p2['ignored'] >= 1;
			$proof[]   = 'File with "' . $flip . '" flipped and an unknown setting added: ' . $n2 . ' change(s) found (the flipped one: ' . ( $hit ? 'yes' : 'no' ) . '), unknown ignored: ' . ( $p2 ? (int) $p2['ignored'] : '-' );
		}
		$junk = array( SLC_Transfer::parse( 'not json at all' ), SLC_Transfer::parse( '{"foo":1}' ), SLC_Transfer::parse( '' ) );
		$proof[] = 'Garbage files refused: ' . ( ! $junk[0] && ! $junk[1] && ! $junk[2] ? 'yes' : 'no' );
		if ( $changes > 0 || $leak || $site || ! $edited_ok || $junk[0] || $junk[1] || $junk[2] ) {
			$why = $changes > 0 ? 'A file exported now would change ' . $changes . ' setting(s) when imported.' : ( $leak || $site ? 'The export contains settings that must stay on the site (' . implode( ', ', array_merge( $leak, $site ) ) . ').' : 'The importer does not find exactly the changed setting, or accepts garbage.' );
			return array( 'fail', $why, $proof );
		}
		return array( 'pass', 'An export reads back with no differences, keeps passwords and site-specific settings out, shows exactly what a changed file would change, and garbage files are refused. Nothing was imported.', $proof );
	}

	private static function snapshots() {
		$raw   = get_option( SLC_Snapshots::OPTION, null ); // Put back at the end, so no real snapshot is lost to the limit.
		$proof = array( 'Snapshots kept: ' . count( SLC_Snapshots::all() ) . ' (the limit is ' . SLC_Snapshots::max() . ')' );
		try {
			$snap = SLC_Snapshots::take( 'Speedlane self-test' );
			if ( ! $snap ) {
				$list = SLC_Snapshots::all();
				$snap = $list ? $list[0] : null; // Identical to the newest one: that one is checked instead.
				$proof[] = 'The settings are identical to the newest snapshot, so no new one was needed.';
			} else {
				$proof[] = 'A snapshot of the current settings was taken: ' . count( $snap['values'] ) . ' values';
			}
			if ( ! $snap ) {
				return array( 'fail', 'A snapshot could not be taken or found.', $proof );
			}
			$diff    = SLC_Snapshots::differences( $snap );
			$proof[] = 'Differences between the snapshot and the settings now: ' . count( $diff );
			$def     = SLC_Settings::schema();
			$flip    = null;
			foreach ( $snap['values'] as $k => $v ) {
				if ( isset( $def[ $k ] ) && 'bool' === $def[ $k ][0] ) {
					$flip = $k;
					break;
				}
			}
			$changed = array();
			if ( $flip ) {
				$copy                   = $snap;
				$copy['values'][ $flip ] = $copy['values'][ $flip ] ? 0 : 1;
				$changed                = SLC_Snapshots::differences( $copy );
				$proof[]                = 'An edited copy with "' . $flip . '" flipped: ' . count( $changed ) . ' difference(s) (what a restore would change)';
			}
			$fetched = SLC_Snapshots::get( $snap['id'] );
			$proof[] = 'Found again by its id: ' . ( $fetched ? 'yes' : 'no' );
			if ( $diff ) {
				return array( 'fail', 'A snapshot taken just now differs from the settings in ' . count( $diff ) . ' place(s), so restoring it would not give the same settings back.', $proof );
			}
			if ( ! $fetched || ( $flip && ( 1 !== count( $changed ) || ! isset( $changed[ $flip ] ) ) ) ) {
				return array( 'fail', 'A snapshot cannot be found by its id, or the list of what a restore would change is wrong.', $proof );
			}
			return array( 'pass', 'A snapshot holds exactly the current settings and shows precisely what a restore would change. (An actual restore was not run: it would clear the saved pages.)', $proof );
		} finally {
			if ( null === $raw ) {
				delete_option( SLC_Snapshots::OPTION );
			} else {
				update_option( SLC_Snapshots::OPTION, $raw, false );
			}
		}
	}

	private static function presets() {
		$list  = SLC_Presets::presets();
		$proof = array( 'Presets: ' . ( $list ? implode( ', ', array_keys( $list ) ) : '(none)' ) );
		if ( ! $list ) {
			return array( 'fail', 'There are no presets.', $proof );
		}
		$schema = SLC_Settings::schema();
		$secret = SLC_Settings::secret_keys();
		$bad    = array();
		foreach ( $list as $id => $p ) {
			$n = 0;
			foreach ( (array) $p['values'] as $k => $v ) {
				++$n;
				if ( ! isset( $schema[ $k ] ) ) {
					$bad[] = $id . ': unknown setting ' . $k;
				} elseif ( in_array( $k, $secret, true ) ) {
					$bad[] = $id . ': would overwrite a password (' . $k . ')';
				} elseif ( null === SLC_Settings::normalize( $k, $v ) ) {
					$bad[] = $id . ': an invalid value for ' . $k;
				}
			}
			foreach ( (array) ( isset( $p['add'] ) ? $p['add'] : array() ) as $k => $lines ) {
				if ( ! isset( $schema[ $k ] ) || 'lines' !== $schema[ $k ][0] ) {
					$bad[] = $id . ': "' . $k . '" is not a list setting';
				}
			}
			$proof[] = ( isset( $p['name'] ) ? $p['name'] : $id ) . ': ' . $n . ' setting(s)';
		}
		$cur     = SLC_Presets::current();
		$backup  = SLC_Presets::backup();
		$proof[] = 'The preset your settings match now: ' . ( '' !== $cur ? $cur : 'none (your own mix)' ) . '; undo available: ' . ( $backup ? 'yes' : 'no' );
		$wired   = false !== has_action( 'admin_post_slc_preset_apply' ) && false !== has_action( 'admin_post_slc_preset_undo' );
		$proof[] = 'Apply and Undo buttons connected: ' . ( $wired ? 'yes' : 'no' );
		if ( $bad ) {
			return array( 'fail', 'A preset would not apply cleanly: ' . $bad[0] . '.', $proof );
		}
		if ( ! $wired ) {
			return array( 'fail', 'The preset buttons are not connected to WordPress.', $proof );
		}
		return array( 'pass', count( $list ) . ' presets were checked: every setting exists, every value is valid, none touches a password, and Apply / Undo are connected. (No preset was applied: that would change your settings.)', $proof );
	}

	/** Runs OPTIMIZE TABLE on six WordPress tables (runs from its own button). */
	private static function db_optimize() {
		global $wpdb;
		$tables = array( $wpdb->posts, $wpdb->postmeta, $wpdb->comments, $wpdb->commentmeta, $wpdb->options, $wpdb->term_relationships );
		$proof  = array();
		$before = array();
		foreach ( $tables as $t ) {
			$row            = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $t ), ARRAY_A );
			$before[ $t ]   = $row ? $row : null;
		}
		$wpdb->last_error = '';
		$n                = (int) SLC_DBClean::optimize_tables();
		$err              = (string) $wpdb->last_error;
		$proof[]          = 'Tables optimized: ' . $n . ' of ' . count( $tables ) . ( '' !== $err ? '; database message: ' . $err : '; no database error' );
		$bad              = array();
		foreach ( $tables as $t ) {
			$chk = $wpdb->get_results( 'CHECK TABLE `' . esc_sql( $t ) . '` QUICK', ARRAY_A );
			$txt = $chk ? (string) end( $chk )['Msg_text'] : 'no answer';
			$row = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $t ), ARRAY_A );
			$free_b = ( $before[ $t ] && isset( $before[ $t ]['Data_free'] ) ) ? (int) $before[ $t ]['Data_free'] : 0;
			$free_a = ( $row && isset( $row['Data_free'] ) ) ? (int) $row['Data_free'] : 0;
			$proof[] = $t . ' (' . ( $row && isset( $row['Engine'] ) ? $row['Engine'] : '?' ) . '): table check "' . $txt . '"; wasted space ' . size_format( $free_b ) . ' -> ' . size_format( $free_a );
			if ( 'OK' !== $txt ) {
				$bad[] = $t;
			}
		}
		if ( '' !== $err || $n !== count( $tables ) ) {
			return array( 'fail', 'The database refused the optimize command' . ( '' !== $err ? ': ' . $err : '.' ) . ' The database user may lack the right to optimize tables.', $proof );
		}
		if ( $bad ) {
			return array( 'fail', 'After optimizing, the table check does not say OK for ' . implode( ', ', $bad ) . '.', $proof );
		}
		return array( 'pass', 'All ' . $n . ' tables were optimized without an error and pass the table check afterwards.', $proof );
	}
}
