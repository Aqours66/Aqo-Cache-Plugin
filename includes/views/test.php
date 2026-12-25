<?php
/**
 * Speedlane admin view "test": every test result in one place.
 *
 * Runs inside SLC_Admin (see SLC_Admin::view()), so the private helpers (self::card_open() and so on) are available.
 * Variables: none.
 *
 * How it works (1.80.31): a search box on top (assets/slc-admin.js) with live results in a dropdown; picking one jumps to it.
 * How it works (1.80.25): plain-words sections first; the technical ones only in the Advanced view (see includes/views/guide.php).
 * Layout (1.80.24): a summary on top (status, one tick per test, filters, the main buttons), then three tabs:
 *   Feature tests = the grouped list of every test; Other checks = the single-result checks; How it works = the guides.
 *
 * Colours: never write a colour or a style="" attribute in a view. Add a class to assets/slc-admin.css instead.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

self::page_head( __( 'Test', 'speedlane-cache' ), __( 'The latest result of every test, with how each one was checked, and how Speedlane works in simple words.', 'speedlane-cache' ) );

// One result line for a single check: a pill, how long ago, and the message. $ok null = could not tell.
$result = static function ( $ok, $time, $message ) {
	$state = null === $ok ? 'warn' : ( $ok ? 'ok' : 'bad' );
	$label = null === $ok ? 'Unsure' : ( $ok ? 'Passed' : 'Failed' );
	echo '<div class="slc-check-result"><span class="slc-pill is-' . esc_attr( $state ) . '"><span class="slc-dot" aria-hidden="true"></span>' . esc_html( $label ) . '</span> ';
	echo '<span class="description">' . esc_html( human_time_diff( (int) $time ) ) . ' ago</span></div>';
	if ( '' !== (string) $message ) {
		echo '<p class="slc-check-msg">' . esc_html( $message ) . '</p>';
	}
};
$not_run = static function () {
	echo '<div class="slc-check-result"><span class="slc-pill is-off"><span class="slc-dot" aria-hidden="true"></span>Not run yet</span></div>';
};
$back = '<input type="hidden" name="slc_return" value="test">';
// A post button that returns to this tab, in the foot of a check.
$button = static function ( $action, $label ) use ( $back ) {
	echo '<div class="slc-check-foot">';
	echo str_replace( '<button ', $back . '<button ', self::cf_post_button( $action, $label, 'button button-primary' ) ); // phpcs:ignore WordPress.Security.EscapeOutput
	echo '</div>';
};

// A fold-out line under a check that says how that test proves the feature works.
$how = static function ( $text ) {
	echo '<details class="slc-proof"><summary>' . esc_html__( 'How it is tested', 'speedlane-cache' ) . '</summary><p>' . esc_html( $text ) . '</p></details>';
};
// One single-result check is one small box in a grid.
$check_open = static function ( $title, $desc, $wide = false ) {
	echo '<section class="slc-check' . ( $wide ? ' is-wide' : '' ) . '"><header class="slc-check-head"><h4>' . esc_html( $title ) . '</h4><p>' . self::term_html( $desc ) . '</p></header>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in term_html().
};
$check_close = static function () {
	echo '</section>';
};

// ---- Work out every result first, so the summary on top can show them.
$suite = SLC_Tests::last();
$words = array( 'pass' => array( 'ok', 'Passed' ), 'fail' => array( 'bad', 'Failed' ), 'warn' => array( 'warn', 'Check' ), 'skip' => array( 'off', 'Skipped' ) );
$fixes = SLC_Tests::fixes();
$tests = SLC_Tests::all();

// Each row has a hidden form. The small "Run" button in the row header points at it with form="", so it works from inside the header.
$run_form = static function ( $key ) {
	$ask  = in_array( $key, SLC_Tests::MANUAL, true ) ? ' onsubmit="return confirm(\'' . esc_js( isset( SLC_Tests::MANUAL_WHY[ $key ] ) ? SLC_Tests::MANUAL_WHY[ $key ] : __( 'This publishes a temporary post and deletes it again. Plugins that announce new posts may react. Continue?', 'speedlane-cache' ) ) . '\')"' : '';
	$out  = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="slc-run-' . esc_attr( $key ) . '" class="slc-form-inline"' . $ask . '>';
	$out .= '<input type="hidden" name="action" value="slc_test_one"><input type="hidden" name="test" value="' . esc_attr( $key ) . '">';
	$out .= '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'slc_test_one' ) ) . '"></form>';
	return $out;
};
$run_btn = static function ( $key, $name ) {
	/* translators: %s: name of the feature */
	$label = sprintf( __( 'Run the test for %s', 'speedlane-cache' ), $name );
	return '<button type="submit" form="slc-run-' . esc_attr( $key ) . '" class="button button-small slc-trow-run" title="' . esc_attr( $label ) . '" aria-label="' . esc_attr( $label ) . '">' . esc_html__( 'Run', 'speedlane-cache' ) . '</button>';
};

// The last few results of one test as small dots, oldest first. Shown from the second run on.
$history = static function ( $key ) use ( $words ) {
	$list = SLC_Tests::history( $key );
	if ( count( $list ) < 2 ) {
		return '';
	}
	$out = '<p class="slc-hist"><span>' . esc_html__( 'Last runs', 'speedlane-cache' ) . '</span>';
	foreach ( $list as $run ) {
		$word = isset( $words[ $run[1] ] ) ? $words[ $run[1] ] : array( 'off', 'Unknown' );
		$tip  = $word[1] . ', ' . human_time_diff( (int) $run[0] ) . ' ago' . ( '' !== $run[2] ? ': ' . $run[2] : '' );
		$out .= '<span class="slc-dot is-' . esc_attr( $word[0] ) . '" role="img" title="' . esc_attr( $tip ) . '" aria-label="' . esc_attr( $tip ) . '"></span>';
	}
	return $out . '</p>';
};
// Trial runs: features that are off can be tried for one request only (see SLC_Trial). Nothing is switched on for real.
$trials = SLC_Tests::trials();
$try    = static function ( $key ) {
	$out  = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="slc-form-inline">';
	$out .= '<input type="hidden" name="action" value="slc_test_trial"><input type="hidden" name="test" value="' . esc_attr( $key ) . '">';
	$out .= '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'slc_test_trial' ) ) . '">';
	$out .= '<button type="submit" class="button button-small">' . esc_html__( 'Try it anyway', 'speedlane-cache' ) . '</button></form>';
	return $out;
};
$offered = array();
foreach ( array_keys( SLC_Trial::map() ) as $trial_key ) {
	if ( SLC_Trial::offered( $trial_key ) ) {
		$offered[] = $trial_key;
	}
}

// One test is one line. Click the line to see the proof. Tests are put in groups so the list stays short.
$groups = array(
	'core'    => array( __( 'Core caching', 'speedlane-cache' ), array( 'folder', 'page', 'stale', 'gzip', 'browser', 'login', 'variations', 'agents', 'lifespan', 'lock', 'proxy', 'woo', 'woopurge', 'wootrim', 'safemode', 'sizecap' ) ),
	'speed'   => array( __( 'Page speed (HTML, CSS, JavaScript)', 'speedlane-cache' ), array( 'minify', 'minifyhtml', 'delay', 'defer', 'order', 'critcss', 'unusedcss', 'elassets', 'mixed', 'mixedskip', 'social', 'pingback', 'timing' ) ),
	'media'   => array( __( 'Images and media', 'speedlane-cache' ), array( 'lazy', 'lazyiframes', 'lazyvideo', 'lazysections', 'dims', 'lazybg', 'ytfacade', 'mapfacade', 'lcp', 'herobg', 'images', 'resize', 'avif', 'avifauto', 'jpeg' ) ),
	'fonts'   => array( __( 'Fonts', 'speedlane-cache' ), array( 'fontswap', 'gfonts', 'fontpreload' ) ),
	'network' => array( __( 'Network, CDN and browser hints', 'speedlane-cache' ), array( 'cdn', 'cloudflare', 'linkprefetch', 'dnsprefetch', 'speculation', 'cfedge', 'object', 'objflush' ) ),
	'wp'      => array( __( 'WordPress clean-up', 'speedlane-cache' ), array( 'dbclean', 'dboptimize', 'revisions', 'heartbeat', 'emojis', 'embeds', 'xmlrpc', 'blockcss' ) ),
	'purge'   => array( __( 'Purge and refresh', 'speedlane-cache' ), array( 'purge', 'purge_always', 'purge_outside', 'purge_stagger', 'preloadpurge', 'sitemap' ) ),
	'safety'  => array( __( 'Automation and safety', 'speedlane-cache' ), array( 'cron', 'guard', 'guardauto', 'postcheck', 'revert', 'alerts', 'health', 'urlstats', 'transfer', 'snapshots', 'presets' ) ),
	'other'   => array( __( 'Other', 'speedlane-cache' ), array() ),
);
// A test that is not in any group above still shows, under "Other".
$placed = array();
foreach ( $groups as $group ) {
	$placed = array_merge( $placed, $group[1] );
}
foreach ( array_keys( $tests ) as $test_key ) {
	if ( ! in_array( $test_key, $placed, true ) ) {
		$groups['other'][1][] = $test_key;
	}
}
$state_of = static function ( $key ) use ( $suite ) {
	return isset( $suite['items'][ $key ] ) ? $suite['items'][ $key ][0] : 'none';
};
$count = array( 'pass' => 0, 'fail' => 0, 'warn' => 0, 'skip' => 0, 'none' => 0 );
foreach ( array_keys( $tests ) as $test_key ) {
	$s = $state_of( $test_key );
	++$count[ isset( $count[ $s ] ) ? $s : 'none' ];
}
$kinds = array(
	'fail' => array( 'bad', 'failed' ),
	'warn' => array( 'warn', 'to check' ),
	'pass' => array( 'ok', 'passed' ),
	'skip' => array( 'off', 'skipped' ),
	'none' => array( 'off', 'not run' ),
);

// One row: name, result, a one-line message, when, and a Run button. The rest opens on click.
$render_row = static function ( $key, $test ) use ( $suite, $words, $fixes, $trials, $history, $run_form, $run_btn, $try, $state_of ) {
	$item  = isset( $suite['items'][ $key ] ) ? $suite['items'][ $key ] : null;
	$state = $state_of( $key );
	$word  = $item ? $words[ $item[0] ] : array( 'off', 'Not run' );
	$when  = $item ? SLC_Tests::ran_at( $suite, $key ) : 0;
	$msg   = $item ? (string) $item[1] : '';
	$open  = in_array( $state, array( 'fail', 'warn' ), true );
	echo '<details class="slc-trow is-' . esc_attr( $state ) . '" id="slc-test-' . esc_attr( $key ) . '" data-state="' . esc_attr( $state ) . '"' . ( $open ? ' open' : '' ) . '>';
	echo '<summary>';
	echo '<span class="slc-trow-name">' . esc_html( $test[0] ) . '</span>';
	echo '<span class="slc-pill is-' . esc_attr( $word[0] ) . '"><span class="slc-dot" aria-hidden="true"></span>' . esc_html( $word[1] ) . '</span>';
	echo '<span class="slc-trow-msg" title="' . esc_attr( $msg ) . '">' . esc_html( $msg ) . '</span>';
	echo '<span class="slc-trow-when">' . ( $when ? esc_html( human_time_diff( $when ) ) . ' ' . esc_html__( 'ago', 'speedlane-cache' ) : '' ) . '</span>';
	echo $run_btn( $key, $test[0] ); // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts above.
	echo '</summary>';
	echo '<div class="slc-trow-body">';
	if ( $item ) {
		echo '<p>' . esc_html( $item[1] ) . '</p>';
	}
	echo $history( $key ); // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts above.
	// A failed test says where to go to fix it: a link to the setting, and a hint where one helps.
	if ( $item && 'fail' === $item[0] && isset( $fixes[ $key ] ) ) {
		$fix_url = SLC_Tests::fix_url( $fixes[ $key ] );
		echo '<p class="slc-fix">';
		if ( '' !== $fix_url ) {
			echo '<a class="button button-small" href="' . esc_url( $fix_url ) . '">' . esc_html__( 'Fix it', 'speedlane-cache' ) . '</a> ';
		} elseif ( ! empty( $fixes[ $key ]['hint'] ) ) {
			echo '<strong>' . esc_html__( 'How to fix:', 'speedlane-cache' ) . '</strong> ';
		}
		if ( ! empty( $fixes[ $key ]['hint'] ) ) {
			echo '<span class="description">' . esc_html( $fixes[ $key ]['hint'] ) . '</span>';
		}
		echo '</p>';
	}
	// A feature that is off can be tried: the page is built once with it on, and the test reads that page.
	if ( SLC_Trial::offered( $key ) ) {
		if ( isset( $trials[ $key ] ) ) {
			$t     = $trials[ $key ];
			$tword = isset( $words[ $t['state'] ] ) ? $words[ $t['state'] ] : array( 'off', 'Unknown' );
			echo '<div class="slc-trial"><p><strong>' . esc_html__( 'Trial run', 'speedlane-cache' ) . '</strong> <span class="slc-pill is-' . esc_attr( $tword[0] ) . '"><span class="slc-dot" aria-hidden="true"></span>' . esc_html( $tword[1] ) . '</span> <span class="description">' . esc_html( human_time_diff( (int) $t['time'] ) ) . ' ' . esc_html__( 'ago, the feature is still off', 'speedlane-cache' ) . '</span></p>';
			echo '<p>' . esc_html( $t['message'] ) . '</p>';
			if ( ! empty( $t['proof'] ) ) {
				echo '<details class="slc-proof"><summary>' . esc_html__( 'What the trial saw', 'speedlane-cache' ) . '</summary><ul>';
				foreach ( (array) $t['proof'] as $line ) {
					echo '<li>' . esc_html( $line ) . '</li>';
				}
				echo '</ul></details>';
			}
			echo '</div>';
		}
		echo '<div class="slc-trial-ask">' . $try( $key ) . ' <span class="description">' . esc_html__( 'Switches it on for one request only. Nothing is saved.', 'speedlane-cache' ) . '</span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts above.
	}
	$info = is_array( $test[2] ) ? $test[2] : array( 'summary' => (string) $test[2] );
	echo '<details class="slc-proof"><summary>' . esc_html__( 'How it was tested', 'speedlane-cache' ) . '</summary>';
	echo '<p>' . esc_html( $info['summary'] ) . '</p>';
	if ( ! empty( $info['steps'] ) ) {
		echo '<p class="slc-proof-title">' . esc_html__( 'Step by step', 'speedlane-cache' ) . '</p><ol class="slc-how-steps">';
		foreach ( $info['steps'] as $step ) {
			echo '<li>' . esc_html( $step ) . '</li>';
		}
		echo '</ol>';
	}
	$rules = array(
		'pass'  => array( 'ok', 'Passed when' ),
		'check' => array( 'warn', 'Check when' ),
		'fail'  => array( 'bad', 'Failed when' ),
		'skip'  => array( 'off', 'Skipped when' ),
	);
	if ( array_intersect_key( $rules, $info ) ) {
		echo '<p class="slc-proof-title">' . esc_html__( 'When each result is given', 'speedlane-cache' ) . '</p><ul class="slc-rules">';
		foreach ( $rules as $rule_key => $rule ) {
			if ( ! empty( $info[ $rule_key ] ) ) {
				echo '<li><span class="slc-pill is-' . esc_attr( $rule[0] ) . '">' . esc_html( $rule[1] ) . '</span> ' . esc_html( $info[ $rule_key ] ) . '</li>';
			}
		}
		echo '</ul>';
	}
	if ( ! empty( $info['limit'] ) ) {
		echo '<p><strong>' . esc_html__( 'What it does not prove:', 'speedlane-cache' ) . '</strong> ' . esc_html( $info['limit'] ) . '</p>';
	}
	if ( $item && ! empty( $item[2] ) ) {
		echo '<p class="slc-proof-title">' . esc_html__( 'What it saw on the last run', 'speedlane-cache' ) . '</p><ul>';
		foreach ( (array) $item[2] as $line ) {
			echo '<li>' . esc_html( $line ) . '</li>';
		}
		echo '</ul>';
	} elseif ( ! $item ) {
		echo '<p class="slc-note">' . esc_html__( 'Run the tests to see the proof here.', 'speedlane-cache' ) . '</p>';
	} else {
		echo '<p class="slc-note">' . esc_html__( 'No evidence was collected on the last run (the test did not need to ask for anything).', 'speedlane-cache' ) . '</p>';
	}
	echo '</details>';
	echo $run_form( $key ); // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts above.
	echo '</div></details>';
};


$total = count( $tests );
if ( ! $suite['items'] ) {
	$tone  = 'off';
	$title = __( 'No results yet', 'speedlane-cache' );
	$sub   = __( 'Press "Run all tests". It takes about a minute and changes no setting.', 'speedlane-cache' );
} else {
	if ( $count['fail'] ) {
		$tone  = 'bad';
		/* translators: %d: number of tests */
		$title = sprintf( _n( '%d test failed', '%d tests failed', $count['fail'], 'speedlane-cache' ), $count['fail'] );
	} elseif ( $count['warn'] ) {
		$tone  = 'warn';
		/* translators: %d: number of tests */
		$title = sprintf( _n( '%d test needs a look', '%d tests need a look', $count['warn'], 'speedlane-cache' ), $count['warn'] );
	} else {
		$tone  = 'ok';
		$title = __( 'Everything that ran passed', 'speedlane-cache' );
	}
	/* translators: 1: tests with a result, 2: all tests, 3: how long ago, like "5 minutes" */
	$sub = sprintf( __( '%1$d of %2$d tests have a result. Updated %3$s ago.', 'speedlane-cache' ), $total - $count['none'], $total, human_time_diff( (int) $suite['time'] ) );
}
$check_n = 5 + ( SLC_Server::needs_manual_rules() ? 1 : 0 );

echo '<div class="slc-tpage">';

// ---- Summary: status, the main buttons, one tick per test, and the filters.
echo '<section class="slc-tsum">';
echo '<div class="slc-tsum-main"><div class="slc-tsum-text"><h3 class="slc-tsum-title is-' . esc_attr( $tone ) . '"><span class="slc-dot" aria-hidden="true"></span>' . esc_html( $title ) . '</h3><p>' . esc_html( $sub ) . '</p></div>';
echo '<div class="slc-actions">';
$button( 'slc_tests_run', 'Run all tests' );
$fresh_ask = __( 'This deletes all saved pages and minified files right away (even with gentle clearing on), rebuilds the main pages and runs all tests. Visitors may see slower pages for a while. Continue?', 'speedlane-cache' );
echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="slc-form-inline" onsubmit="return confirm(\'' . esc_js( $fresh_ask ) . '\')"><input type="hidden" name="action" value="slc_tests_fresh"><input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'slc_tests_fresh' ) ) . '">';
echo '<button type="submit" class="button">' . esc_html__( 'Clear, rebuild, then test', 'speedlane-cache' ) . '</button></form>';
if ( $offered ) {
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="slc-form-inline"><input type="hidden" name="action" value="slc_test_trial"><input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'slc_test_trial' ) ) . '">';
	echo '<button type="submit" class="button">' . esc_html( sprintf( /* translators: %d: number of features */ _n( 'Try the %d feature that is off', 'Try the %d features that are off', count( $offered ), 'speedlane-cache' ), count( $offered ) ) ) . '</button></form>';
}
echo '<button type="button" class="button" data-copy-from="#slc-tests-report"' . ( $suite['items'] ? '' : ' disabled' ) . '>' . esc_html__( 'Copy results', 'speedlane-cache' ) . '</button>';
echo '</div></div>';

// One tick for each test, in the order of the groups. A tick opens its row.
echo '<div class="slc-strip" role="list" aria-label="' . esc_attr__( 'One mark for each test. Select one to open it.', 'speedlane-cache' ) . '">';
foreach ( $groups as $group ) {
	foreach ( $group[1] as $group_key ) {
		if ( ! isset( $tests[ $group_key ] ) ) {
			continue;
		}
		$s    = $state_of( $group_key );
		$word = 'none' === $s || ! isset( $words[ $s ] ) ? array( 'off', 'Not run' ) : $words[ $s ];
		$tip  = $tests[ $group_key ][0] . ': ' . $word[1];
		echo '<a class="slc-tick is-' . esc_attr( $word[0] ) . '" role="listitem" href="#slc-test-' . esc_attr( $group_key ) . '" title="' . esc_attr( $tip ) . '" aria-label="' . esc_attr( $tip ) . '"></a>';
	}
}
echo '</div>';

// Filter chips with counts.
echo '<div class="slc-tfilter" role="group" aria-label="' . esc_attr__( 'Filter the results', 'speedlane-cache' ) . '">';
echo '<button type="button" class="slc-tchip is-on" data-tfilter="all" aria-pressed="true">' . esc_html__( 'All', 'speedlane-cache' ) . ' <b>' . (int) $total . '</b></button>';
foreach ( array( 'fail' => 'Failed', 'warn' => 'To check', 'pass' => 'Passed', 'skip' => 'Skipped', 'none' => 'Not run' ) as $chip => $chip_label ) {
	if ( 'none' === $chip && ! $count['none'] ) {
		continue;
	}
	echo '<button type="button" class="slc-tchip is-' . esc_attr( $kinds[ $chip ][0] ) . '" data-tfilter="' . esc_attr( $chip ) . '" aria-pressed="false">' . esc_html( $chip_label ) . ' <b>' . (int) $count[ $chip ] . '</b></button>';
}
echo '</div>';
echo '</section>';

// ---- Tabs.
$tab_list = array(
	'tests'  => array( __( 'Feature tests', 'speedlane-cache' ), $total ),
	'checks' => array( __( 'Other checks', 'speedlane-cache' ), $check_n ),
	'guide'  => array( __( 'How it works', 'speedlane-cache' ), 0 ),
);
echo '<div class="slc-ttabs" role="tablist" aria-label="' . esc_attr__( 'Test sections', 'speedlane-cache' ) . '">';
foreach ( $tab_list as $tab_key => $tab_info ) {
	$is_first = 'tests' === $tab_key;
	echo '<button type="button" role="tab" class="slc-ttab' . ( $is_first ? ' is-on' : '' ) . '" id="slc-ttab-' . esc_attr( $tab_key ) . '" data-ttab="' . esc_attr( $tab_key ) . '" aria-controls="slc-tpanel-' . esc_attr( $tab_key ) . '" aria-selected="' . ( $is_first ? 'true' : 'false' ) . '">' . esc_html( $tab_info[0] ) . ( $tab_info[1] ? ' <span class="slc-ttab-n">' . (int) $tab_info[1] . '</span>' : '' ) . '</button>';
}
echo '</div>';

// ---- Tab 1: every feature test, grouped. A group with a failed or to-check test, or with tests that have not run, starts open.
echo '<div class="slc-tpanel" id="slc-tpanel-tests" role="tabpanel" aria-labelledby="slc-ttab-tests" data-tpanel="tests"><div class="slc-tests">';
echo '<p class="slc-tintro">' . esc_html__( 'Checks each feature on the live site by asking for real pages and files, the way a visitor does, and reading the answer. No setting is changed and the whole cache is not cleared. Open a row to see the proof.', 'speedlane-cache' ) . '</p>';
?>
<div class="slc-ttools">
	<details class="slc-proof slc-tlegend">
		<summary><?php esc_html_e( 'What do the result words mean?', 'speedlane-cache' ); ?></summary>
		<ul class="slc-legend">
	<li><span class="slc-pill is-ok"><span class="slc-dot" aria-hidden="true"></span><?php esc_html_e( 'Passed', 'speedlane-cache' ); ?></span> <?php esc_html_e( 'The feature worked when it was tried on your live site.', 'speedlane-cache' ); ?></li>
	<li><span class="slc-pill is-warn"><span class="slc-dot" aria-hidden="true"></span><?php esc_html_e( 'Check', 'speedlane-cache' ); ?></span> <?php esc_html_e( 'The test could not fully prove it, or found something worth a look. Open the row to read why.', 'speedlane-cache' ); ?></li>
	<li><span class="slc-pill is-bad"><span class="slc-dot" aria-hidden="true"></span><?php esc_html_e( 'Failed', 'speedlane-cache' ); ?></span> <?php esc_html_e( 'The feature did not work as expected. Open the row: it shows what was found and, where there is one, a Fix it button or a hint.', 'speedlane-cache' ); ?></li>
	<li><span class="slc-pill is-off"><span class="slc-dot" aria-hidden="true"></span><?php esc_html_e( 'Skipped', 'speedlane-cache' ); ?></span> <?php esc_html_e( 'Not tested because the feature is switched off or does not apply to your site. Some can be tried for one request with Try it anyway; nothing is saved.', 'speedlane-cache' ); ?></li>
	<li><span class="slc-pill is-off"><span class="slc-dot" aria-hidden="true"></span><?php esc_html_e( 'Not run', 'speedlane-cache' ); ?></span> <?php esc_html_e( 'The test has not been run yet. Press Run all tests, or the small Run button on the row.', 'speedlane-cache' ); ?></li>
	<li><span class="slc-pill is-warn"><span class="slc-dot" aria-hidden="true"></span><?php esc_html_e( 'Unsure', 'speedlane-cache' ); ?></span> <?php esc_html_e( 'On the single-result boxes further down: Speedlane could not tell either way.', 'speedlane-cache' ); ?></li>
</ul>
	</details>
	<div class="slc-ttools-end">
		<button type="button" class="button button-small" data-tgroups="open"><?php esc_html_e( 'Expand all', 'speedlane-cache' ); ?></button>
		<button type="button" class="button button-small" data-tgroups="close"><?php esc_html_e( 'Collapse all', 'speedlane-cache' ); ?></button>
	</div>
</div>
<?php
// The groups. A group with a failed or to-check test, or with tests that have not run, starts open; the rest start closed.
foreach ( $groups as $group ) {
	$keys = array();
	foreach ( $group[1] as $group_key ) {
		if ( isset( $tests[ $group_key ] ) ) {
			$keys[] = $group_key;
		}
	}
	if ( ! $keys ) {
		continue;
	}
	$tally = array( 'pass' => 0, 'fail' => 0, 'warn' => 0, 'skip' => 0, 'none' => 0 );
	foreach ( $keys as $group_key ) {
		$s = $state_of( $group_key );
		++$tally[ isset( $tally[ $s ] ) ? $s : 'none' ];
	}
	$open = $tally['fail'] || $tally['warn'] || $tally['none'];
	echo '<details class="slc-tgroup"' . ( $open ? ' open' : '' ) . '><summary><span class="slc-tgroup-title">' . esc_html( $group[0] ) . '</span><span class="slc-tgroup-meta">';
	foreach ( $kinds as $kind => $kind_info ) {
		if ( $tally[ $kind ] ) {
			echo '<span class="slc-tcount is-' . esc_attr( $kind_info[0] ) . '">' . (int) $tally[ $kind ] . ' ' . esc_html( $kind_info[1] ) . '</span>';
		}
	}
	echo '</span></summary>';
	foreach ( $keys as $group_key ) {
		$render_row( $group_key, $tests[ $group_key ] );
	}
	echo '</details>';
}

echo '<p class="slc-tempty" hidden>' . esc_html__( 'No tests match this filter.', 'speedlane-cache' ) . '</p>';
echo '</div>';

// Notes about running the tests, folded away so they do not crowd the list.
echo '<details class="slc-proof slc-tnotes"><summary>' . esc_html__( 'About running the tests', 'speedlane-cache' ) . '</summary>';
echo '<p>' . esc_html__( 'Some tests make temporary changes (such as a test post or product) or touch the object cache or database, so they only run from their own Run button, after you confirm.', 'speedlane-cache' ) . '</p>';
if ( $offered ) {
	echo '<p><strong>' . esc_html__( 'Try it anyway:', 'speedlane-cache' ) . '</strong> ' . esc_html__( 'Asks for the home page once with the feature switched on for that one request, then checks the answer with the same test. The page is never saved or shown to visitors, and no setting changes. It shows whether the feature would work on your site before you turn it on. A pass is not a switch: to use the feature, turn it on in Settings.', 'speedlane-cache' ) . '</p>';
}
echo '<p>' . esc_html__( 'Run all tests can take about a minute. After changing settings, or if a result looks out of date, use "Clear, rebuild, then test" (it takes a little longer). To check one feature after changing a setting, use the "Run" button on its row. "Copy results" puts the results, the evidence and the last runs on your clipboard as plain text, ready to paste to support.', 'speedlane-cache' ) . '</p>';
echo '<details class="slc-proof"><summary>' . esc_html__( 'Preview the text that is copied', 'speedlane-cache' ) . '</summary><pre class="slc-pre-log" id="slc-tests-report">' . esc_html( SLC_Tests::report_text() ) . '</pre></details>';
echo '</details>';
echo '</div>';

// ---- Tab 2: the checks that give one result each.
echo '<div class="slc-tpanel" id="slc-tpanel-checks" role="tabpanel" aria-labelledby="slc-ttab-checks" data-tpanel="checks"><div class="slc-checks">';


// ---- Alert e-mail.
$check_open( __( 'Alert e-mail', 'speedlane-cache' ), __( 'Sends one short e-mail to the alert address.', 'speedlane-cache' ) );
$mail = get_option( 'slc_mail_test_last' );
if ( is_array( $mail ) ) {
	$result( ! empty( $mail['ok'] ), $mail['time'], $mail['message'] );
} else {
	$not_run();
}
$how( __( 'WordPress is asked to send one real e-mail to the alert address. "Passed" means WordPress accepted it for sending; only the inbox can confirm it arrived, so check it (and spam).', 'speedlane-cache' ) );
$button( 'slc_tests_mail', 'Send test e-mail' );
$check_close();

// ---- Image serving.
$check_open( __( 'WebP / AVIF images', 'speedlane-cache' ), __( 'Asks for a converted image the way a browser does. If the wrong file comes back, Speedlane tries to fix the rules by itself.', 'speedlane-cache' ) );
$img = SLC_Images::last_serving_test();
if ( $img ) {
	$result( ! empty( $img['ok'] ), $img['time'], $img['message'] );
} else {
	$not_run();
}
$how( __( 'An image that has a converted copy is requested with the header a browser sends (Accept: image/webp). It passes only if the answer really is a WebP or AVIF file.', 'speedlane-cache' ) );
$button( 'slc_img_serving', 'Test serving' );
$check_close();

// ---- Nginx fast path (only where the rules are added by hand).
if ( SLC_Server::needs_manual_rules() ) {
	$check_open( __( 'Nginx rules', 'speedlane-cache' ), __( 'Checks that a saved page is served without PHP.', 'speedlane-cache' ) );
	$fast = SLC_Server::last_test();
	if ( $fast ) {
		$result( $fast['ok'], $fast['time'], $fast['ok'] ? 'The saved page was served without PHP.' : 'The page came from PHP or not from the cache.' );
	} else {
		$not_run();
	}
	$how( __( 'A saved page is requested twice. It passes when the 2nd answer is a HIT that did not go through PHP.', 'speedlane-cache' ) );
	$button( 'slc_nginx_test', 'Test the Nginx rules' );
	$check_close();
}

// ---- Cloudflare.
$check_open( __( 'Cloudflare', 'speedlane-cache' ), __( 'The last answer from Cloudflare (a connection test, a purge or a rule change).', 'speedlane-cache' ) );
$cf = SLC_Cloudflare::last();
if ( ! empty( $cf['time'] ) ) {
	$result( ! empty( $cf['ok'] ), $cf['time'], ( isset( $cf['what'] ) ? $cf['what'] . ': ' : '' ) . ( isset( $cf['msg'] ) ? $cf['msg'] : '' ) );
} else {
	$not_run();
}
$how( __( 'The Cloudflare API is called with your saved token. It passes when Cloudflare accepts the login and finds your zone.', 'speedlane-cache' ) );
if ( SLC_Cloudflare::has_credentials() ) {
	$button( 'slc_cf_test', 'Test connection' );
} else {
	echo '<div class="slc-check-foot"><a class="button" href="' . esc_url( self::page_url( 'cloudflare' ) ) . '">Set up Cloudflare</a></div>';
}
$check_close();

// ---- Check of the site after an update or settings change.
$check_open( __( 'Site check', 'speedlane-cache' ), __( 'Asks for your pages and checks that they still work.', 'speedlane-cache' ) );
$pc = SLC_Postcheck::last();
if ( $pc ) {
	$message = ! empty( $pc['ok'] ) ? 'Your pages answered normally.' : ucfirst( (string) $pc['why'] );
	$result( ! empty( $pc['ok'] ), $pc['time'], $message . ( ! empty( $pc['url'] ) ? ' (' . $pc['url'] . ')' : '' ) );
} else {
	$not_run();
}
$how( __( 'Speedlane requests your pages from the server itself and checks for an error answer or an empty page. It passes when they answer normally.', 'speedlane-cache' ) );
if ( SLC_Postcheck::enabled() ) {
	echo '<div class="slc-check-foot"><a class="button button-primary" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=slc_postcheck_run&slc_return=test' ), 'slc_postcheck_run' ) ) . '">Check my pages now</a></div>';
} else {
	echo '<p class="slc-note">This check is off (Cache &gt; Alerts).</p>';
}
$check_close();

// ---- Page cache self-test and URL check (same blocks as on the Debug tab). Wide, because it holds a form and a table.
$check_open( __( 'Page cache', 'speedlane-cache' ), __( 'Proves that visitors really get a saved copy of your home page, and explains why any page you type in is or is not cached.', 'speedlane-cache' ), true );
$how( __( 'Your home page is requested twice from the server itself. The 2nd answer must carry the header X-Speedlane-Cache: HIT, which only appears when a saved copy was handed out. The URL check below asks the same for any page you type in and explains why it is or is not cached.', 'speedlane-cache' ) );
echo '<div class="slc-legacy">';
SLC_Debug::render_self_test();
SLC_Debug::render_url_check();
echo '</div>';
$check_close();

echo '</div></div>';

// ---- Tab 3: the guides.
echo '<div class="slc-tpanel" id="slc-tpanel-guide" role="tabpanel" aria-labelledby="slc-ttab-guide" data-tpanel="guide">';

// ---- The guide: what Speedlane does, where it stores things, and the logic of every feature (includes/views/guide.php, content in includes/data/guide.php).
self::view( 'guide' );

echo '</div>'; // guide panel
echo '</div>'; // .slc-tpage
