<?php
/**
 * Speedlane admin view "dashboard" (moved out of SLC_Admin::render_dashboard() in 1.29.2).
 *
 * Runs inside SLC_Admin (see SLC_Admin::view()), so the private helpers (self::card_open() and so on) are available.
 * Variables: $checks, $health.
 *
 * Colours: never write a colour or a style="" attribute in a view. Add a class to assets/slc-admin.css instead.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$stats       = SLC_Cache::stats();
$simple_view = 'simple' === self::ui_mode(); // Simple view: only what a beginner needs (1.39.0).

// ---- Status and how visitors are served.
if ( ! $health['on'] ) {
	$sub  = 'Every visit builds the page from scratch. Turn the page cache on in the Cache section.';
	$alt  = 'Without the cache, every request is built by WordPress.';
} elseif ( $health['fast'] ) {
	$sub  = 'Visitors get saved pages straight from ' . SLC_Server::label() . ', without loading PHP.';
	$alt  = 'Requests are served from saved pages by ' . SLC_Server::label() . '.';
} else {
	$sub  = SLC_Server::needs_manual_rules()
		? 'Visitors get saved pages through PHP. That works, but WordPress core loads first. Add the Nginx rules (Nginx rules section) to use the fast path.'
		: 'Visitors get saved pages through PHP. That works, but WordPress core loads first. Rewrite the .htaccess rules to use the fast path.';
	$alt  = 'Requests are served from saved pages by the slower but safe route.';
}
if ( $simple_view ) {
	// Plain words, no server jargon.
	if ( ! $health['on'] ) {
		$sub = __( 'Your site is not saving pages yet, so every visit is built from scratch. Turn on the Recommended settings in the Quick setup box below.', 'speedlane-cache' );
	} elseif ( $health['fast'] ) {
		$sub = __( 'Your site is fast: visitors get saved copies of your pages instead of waiting for them to be built.', 'speedlane-cache' );
	} else {
		$sub = __( 'Your pages are being saved and served, but not by the fastest route yet. Use the button in the Actions box below to fix that.', 'speedlane-cache' );
	}
}
echo '<section class="slc-card"><div class="slc-hero">';
echo '<div class="slc-hero-state is-' . esc_attr( $health['state'] ) . '"><span class="slc-dot" aria-hidden="true"></span><h2>' . esc_html( $health['label'] ) . '</h2></div>';
echo '<p>' . self::term_html( $sub ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in term_html().
if ( ! $simple_view ) {
echo '<div class="slc-lanes" role="img" aria-label="' . esc_attr( $alt ) . '">';
if ( $health['on'] ) {
	self::lane( __( 'Fast path', 'speedlane-cache' ), array( __( 'Visitor', 'speedlane-cache' ), SLC_Server::label() . ' ' . __( 'rules', 'speedlane-cache' ), __( 'Saved page', 'speedlane-cache' ) ), $health['fast'] );
	self::lane( __( 'Slower but safe route', 'speedlane-cache' ), array( __( 'Visitor', 'speedlane-cache' ), __( 'PHP and WordPress core', 'speedlane-cache' ), __( 'Saved page', 'speedlane-cache' ) ), ! $health['fast'] );
	self::lane( __( 'Page not saved yet', 'speedlane-cache' ), array( __( 'Visitor', 'speedlane-cache' ), __( 'WordPress builds it', 'speedlane-cache' ), __( 'Copy saved', 'speedlane-cache' ) ), false );
} else {
	self::lane( __( 'Without the cache', 'speedlane-cache' ), array( __( 'Visitor', 'speedlane-cache' ), __( 'WordPress builds the page', 'speedlane-cache' ), __( 'Visitor', 'speedlane-cache' ) ), true );
}
echo '</div>'; // The lanes.
}
echo '</div>'; // The hero.

if ( $simple_view ) {
	echo '</section>';
} else {
echo '<dl class="slc-stats">';
self::stat( 'Cached pages', number_format_i18n( $stats['pages'] ), size_format( $stats['bytes'] ), __( 'Ready-made copies of your pages. Visitors get these instead of waiting for WordPress to build each page from scratch.', 'speedlane-cache' ) );
self::stat( 'Minified files', number_format_i18n( $stats['min_files'] ), size_format( $stats['min_bytes'] ), __( 'Minified means made smaller. Spaces and comments are removed from your style and script files so they download faster. Your site looks exactly the same.', 'speedlane-cache' ) );
if ( ! empty( $stats['pre_files'] ) || SLC_Settings::get( 'precompress' ) ) {
	self::stat( 'Compressed copies', number_format_i18n( isset( $stats['pre_files'] ) ? $stats['pre_files'] : 0 ), size_format( isset( $stats['pre_bytes'] ) ? $stats['pre_bytes'] : 0 ), __( 'Zipped copies of your saved pages. They are smaller, so they reach visitors faster.', 'speedlane-cache' ) );
}
$cap_bytes = SLC_Cache::cap_bytes();
$cap_used  = SLC_Cache::cap_used( $stats );
$all_files = (int) $stats['pages'] + (int) $stats['min_files'] + ( isset( $stats['pre_files'] ) ? (int) $stats['pre_files'] : 0 );
$all_bytes = (int) $stats['bytes'] + (int) $stats['min_bytes'] + ( isset( $stats['pre_bytes'] ) ? (int) $stats['pre_bytes'] : 0 );
$cap_small = number_format_i18n( $all_files ) . ' files - ';
if ( $cap_bytes > 0 ) {
	/* translators: 1: percentage of the size limit used, 2: the size limit. */
	$cap_small .= sprintf( __( 'pages folder %1$s%% of the %2$s limit', 'speedlane-cache' ), number_format_i18n( min( 999, (int) round( $cap_used / $cap_bytes * 100 ) ) ), size_format( $cap_bytes ) );
} else {
	$cap_small .= __( 'no size limit', 'speedlane-cache' );
}
$cap_last = get_option( SLC_Cache::CAP_LAST );
if ( is_array( $cap_last ) && 3 === count( $cap_last ) && $cap_bytes > 0 ) {
	/* translators: 1: how long ago, 2: number of pages, 3: size freed. */
	$cap_small .= ' - ' . sprintf( __( 'last cleanup %1$s ago removed %2$s pages (%3$s)', 'speedlane-cache' ), human_time_diff( (int) $cap_last[0] ), number_format_i18n( (int) $cap_last[1] ), size_format( (int) $cap_last[2] ) );
}
self::stat( 'Cache size', size_format( $all_bytes ), $cap_small, __( 'Everything Speedlane keeps on your disk for page caching: saved pages, their compressed copies and minified files. If you set a size limit (Settings > Cache > Disk space), the oldest saved pages are deleted when the pages folder goes over it.', 'speedlane-cache' ) );
$lp = (int) get_option( 'slc_last_purge' );
$lw = (int) get_option( 'slc_last_preload' );
$lp_exact = $lp ? SLC_Cache::last_purge_text( true ) : '';
$lp_why   = $lp ? SLC_Health::reason_for( $lp ) : '';
self::stat( 'Last purge', $lp ? human_time_diff( $lp ) . ' ago' : 'never', ( $lp_exact ? $lp_exact . ' - ' : '' ) . ( '' !== $lp_why ? $lp_why . ' - ' : '' ) . ( $lw ? 'Preload started ' . human_time_diff( $lw ) . ' ago' : 'No preload yet' ), __( 'The last time the saved pages were cleared so visitors would see your newest changes. This happens by itself when you edit your site.', 'speedlane-cache' ) );
self::stat( 'Preload queue', number_format_i18n( SLC_Preload::remaining() ), 'pages waiting', __( 'Preload means visiting your pages in the background to save them before a visitor arrives. This is how many pages are still waiting their turn. 0 is fine: nothing is left to do.', 'speedlane-cache' ) );
$simple_view = 'simple' === self::ui_mode();
// Advanced features: hidden for beginners until switched on. In Advanced view they stay visible but greyed out while off.
$crit_on = (bool) SLC_Settings::get( 'critical_css' );
if ( ! $simple_view || $crit_on ) {
	self::stat( 'Critical CSS', $crit_on ? number_format_i18n( SLC_Critical::count() ) : 'Off', $crit_on ? 'pages prepared' : 'Not switched on', __( 'An optional extra. It puts the few style rules needed for the top of a page directly into the page, so the first screen shows up sooner. You do not need it to get a fast site.', 'speedlane-cache' ), ! $crit_on );
}
$unused_on = (bool) SLC_Settings::get( 'unused_css' );
$unused_old = $unused_on ? count( SLC_Unused::stale() ) : 0;
if ( ! $simple_view || $unused_on ) {
	self::stat( 'Unused CSS removal', $unused_on ? number_format_i18n( SLC_Unused::count() ) : 'Off', $unused_on ? 'pages prepared' . ( $unused_old ? ', ' . $unused_old . ' out of date' : '' ) : 'Not switched on', __( 'An optional extra for experienced users. It sends each page only the style rules it uses, which makes pages lighter. It is the riskiest speed-up, so test your pages after switching it on.', 'speedlane-cache' ), ! $unused_on );
}
if ( SLC_Settings::get( 'img_webp' ) || SLC_Settings::get( 'img_avif' ) ) {
	$ic = SLC_Images::counts();
	self::stat( 'WebP / AVIF images', number_format_i18n( $ic['done'] ), number_format_i18n( $ic['todo'] ) . ' waiting', __( 'WebP and AVIF are modern image formats. They look the same as your original pictures but are much smaller, so pages load faster.', 'speedlane-cache' ) );
}
if ( SLC_Settings::get( 'local_google_fonts' ) || $stats['fonts'] > 0 ) {
	self::stat( 'Local font stylesheets', number_format_i18n( $stats['fonts'] ), '', __( 'Copies of Google Fonts saved on your own site, so visitors do not have to contact Google to see your text in the right style.', 'speedlane-cache' ) );
}
$oc = SLC_ObjectCache::tile();
self::stat( 'Object cache', $oc[0], $oc[1], __( 'A short-term memory for WordPress (usually Redis or Memcached) that remembers database answers. It is optional and mostly helps busy or very dynamic sites.', 'speedlane-cache' ) );
echo '</dl></section>';
}

// ---- First visit: offer the Recommended settings once.
$show_welcome = ! SLC_Quick::backup()
	&& ! in_array( 'welcome', self::next_skipped(), true )
	&& ! in_array( SLC_Quick::current_level(), array( 'recommended', 'advanced' ), true );
if ( $show_welcome ) {
	echo '<section class="slc-card slc-next"><div class="slc-next-body">';
	echo '<span class="slc-next-badge">' . esc_html__( 'Welcome', 'speedlane-cache' ) . '</span>';
	echo '<h3>' . esc_html__( 'Turn on the Recommended settings?', 'speedlane-cache' ) . '</h3>';
	echo '<p>' . esc_html__( 'One click saves your pages so they load fast and makes your files smaller. It suits most sites, and you can undo it on this screen.', 'speedlane-cache' ) . '</p>';
	echo '<div class="slc-next-actions"><a class="button button-primary" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=slc_quick_apply&level=recommended' ), 'slc_quick_apply' ) ) . '">' . esc_html__( 'Yes, turn them on', 'speedlane-cache' ) . '</a>';
	echo '<a class="slc-next-skip" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=slc_next_skip&id=welcome' ), 'slc_next_skip' ) ) . '">' . esc_html__( 'Not now', 'speedlane-cache' ) . '</a></div>';
	echo '</div></section>';
}

if ( ! $simple_view ) {
	self::render_next_step( $health );
}

// One obvious way to start: the levels. Choosing by site type is folded away underneath.
$site_types = function () {
	echo '<details class="slc-setup"><summary><span>' . esc_html__( 'Or choose by site type', 'speedlane-cache' ) . '</span></summary>';
	self::render_site_types();
	echo '</details>';
};

// Once a setup is in use, both setup cards shrink to one line. They stay open while the cache is off.
$level  = SLC_Quick::current_level();
$preset = SLC_Presets::current();
if ( $health['on'] && ( 'custom' !== $level || '' !== $preset || SLC_Quick::backup() || SLC_Presets::backup() ) ) {
	if ( '' !== $preset ) {
		$presets = SLC_Presets::presets();
		$using   = $presets[ $preset ]['title'];
	} elseif ( 'custom' !== $level ) {
		$levels = SLC_Quick::levels();
		$using  = $levels[ $level ]['title'];
	} else {
		$using = __( 'your own settings', 'speedlane-cache' );
	}
	/* translators: %s: name of the setup in use, such as Recommended */
	echo '<details class="slc-setup"><summary><span>' . esc_html( sprintf( __( 'Using %s', 'speedlane-cache' ), $using ) ) . '</span><span class="slc-setup-change">' . esc_html__( 'Change', 'speedlane-cache' ) . '</span></summary>';
	self::render_quick();
	$site_types();
	echo '</details>';
} else {
	self::render_quick();
	$site_types();
}

if ( ! $simple_view ) {
	SLC_Usage::render_card();
}

// ---- Checks: problems first, the full list one click away.
$issues = array();
foreach ( $checks as $c ) {
	if ( false === $c[1] || null === $c[1] ) {
		$issues[] = $c;
	}
}
echo '<section class="slc-card"><div class="slc-card-head"><h3>' . ( $issues ? 'Needs attention' : 'Checks' ) . '</h3><p>' . esc_html__( 'Quick health checks of your setup. A green dot means fine. Anything else says what is wrong and, where possible, has a button that takes you to the fix.', 'speedlane-cache' ) . '</p></div>';
if ( $issues ) {
	echo '<div class="slc-card-body">';
	foreach ( $issues as $c ) {
		self::issue_row( $c );
	}
	echo '</div>';
} else {
	echo '<p class="slc-ok-line"><span class="slc-dot is-ok" aria-hidden="true"></span>All ' . (int) count( $checks ) . ' checks passed.</p>';
}
if ( $simple_view ) {
	echo '</section>';
} else {
echo '<details class="slc-checks-all"><summary>Show all ' . (int) count( $checks ) . ' checks</summary><div class="slc-card-body">';
foreach ( $checks as $c ) {
	self::issue_row( $c );
}
echo '</div></details></section>';
}

// ---- Actions.
$actions = array(
	array( 'slc_clear_pages', 'Clear cache', 'Deletes the cached pages and keeps the minified CSS and JavaScript, so pages rebuild fast.', true ),
	array( 'slc_clear_min', 'Clear minified files', 'Deletes the minified files and the cached pages, because cached pages link to those files.', false ),
	array( 'slc_clear_all', 'Clear all', 'Deletes the cached pages and the minified files at once' . ( SLC_ObjectCache::active() && SLC_Settings::get( 'objcache_flush' ) ? ', empties the object cache' . ( '' !== SLC_ObjectCache::engine() ? ' (' . SLC_ObjectCache::engine() . ')' : '' ) : '' ) . ', then warms the pages again. Use it when something still looks old after Clear cache.', false ),
	array( 'slc_preload', 'Start preload', 'Visits your pages in the background so they are cached before a visitor arrives.', false ),
	array( 'slc_rewrite', 'Rewrite .htaccess rules', 'Writes the Speedlane block into .htaccess again. Use it if the fast path shows as not active.', false ),
);
if ( SLC_Server::needs_manual_rules() ) {
	// Nginx has no file to rewrite: the last action tests the rules the person added.
	$actions[4] = array( 'slc_nginx_test', 'Test the Nginx rules', 'Requests the home page twice and checks that the second answer was served without PHP. The rules to add are in the Nginx rules section.', false );
}
// Simple view: clearing and preloading are already in the top bar, so only a fix that is needed is offered here.
if ( $simple_view ) {
	$actions = $health['on'] && ! $health['fast']
		? array_values(
			array_filter(
				$actions,
				function ( $a ) {
					return in_array( $a[0], array( 'slc_rewrite', 'slc_nginx_test' ), true );
				}
			)
		)
		: array();
}
if ( $actions ) {
	self::card_open( __( 'Actions', 'speedlane-cache' ), __( 'One-off jobs. Each button does its job once; none of them changes your settings.', 'speedlane-cache' ) );
	foreach ( $actions as $a ) {
		echo '<div class="slc-action"><div><a class="button' . ( $a[3] || $simple_view ? ' button-primary' : '' ) . '" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . $a[0] ), $a[0] ) ) . '">' . esc_html( $a[1] ) . '</a></div><p>' . self::term_html( $a[2] ) . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in term_html().
	}
	self::card_close();
}

if ( $simple_view ) {
	echo '<p class="slc-note">' . esc_html__( 'Want more control? Switch to Advanced view at the top of the menu to see every setting, the statistics and the command-line check.', 'speedlane-cache' ) . '</p>';
	return;
}

self::render_guard();
self::render_url_stats();

// ---- Command-line check.
$curl = 'curl -sI ' . home_url( '/' ) . ' | grep -i x-speedlane';
self::card_open( __( 'Check it from the command line', 'speedlane-cache' ), __( 'Run it twice. The first request shows MISS, then HIT.', 'speedlane-cache' ) );
echo '<div class="slc-code"><code id="slc-curl">' . esc_html( $curl ) . '</code><button type="button" class="button button-small" data-copy-from="#slc-curl">Copy</button></div>';
echo '<p class="slc-note">HIT means ' . SLC_Server::label() . ' served the saved page. HIT (php) means the slower but safe route did. Logged-in visitors never get a cache header.</p>';
self::card_close();
