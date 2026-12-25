<?php
defined( 'ABSPATH' ) || exit;

/**
 * Cache size and stats: how much disk space Speedlane uses and what it is made of, plus how well the
 * cache is working (hit rate, build time, age).
 *
 * Shown in three places: a card on the Overview, a widget on the WordPress Dashboard (the page you see
 * after logging in) and a line in the admin-bar menu.
 *
 * The figures are measured at most every 5 minutes (the walk through the folders can be slow on a big
 * site) and measured again when pages are cleared. The admin bar only ever shows figures that are
 * already measured; it never starts a walk.
 */
class SLC_Usage {

	const KEY = 'slc_usage';

	public static function boot() {
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'register_widget' ) );
		add_action( 'slc_pages_cleared', array( __CLASS__, 'forget' ) );
		add_action( 'slc_prefix_deleted', array( __CLASS__, 'forget' ) );
	}

	public static function forget() {
		delete_transient( self::KEY );
	}

	/** Measured figures kept from the last walk, or false. Never starts a walk. */
	public static function cached() {
		$c = get_transient( self::KEY );
		return is_array( $c ) ? $c : false;
	}

	/** What the parts are called, in the order they are listed. */
	public static function labels() {
		return array(
			'pages'    => __( 'Saved pages', 'speedlane-cache' ),
			'min'      => __( 'Minified and combined files', 'speedlane-cache' ),
			'critical' => __( 'Critical CSS', 'speedlane-cache' ),
			'unused'   => __( 'Unused CSS', 'speedlane-cache' ),
			'fonts'    => __( 'Local fonts', 'speedlane-cache' ),
			'other'    => __( 'Other (locks, statistics)', 'speedlane-cache' ),
		);
	}

	private static function dirs() {
		return array(
			'min'      => SLC_MIN_DIR,
			'critical' => SLC_CRITICAL_DIR,
			'unused'   => SLC_UNUSED_DIR,
			'fonts'    => SLC_FONTS_DIR,
		);
	}

	/** Files and bytes below a folder (index.php / .htaccess guards are not counted). */
	private static function walk( $dir ) {
		$files = 0;
		$bytes = 0;
		if ( ! is_dir( $dir ) ) {
			return array( 0, 0 );
		}
		try {
			$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $f ) {
				if ( $f->isFile() && ! in_array( $f->getFilename(), array( 'index.php', '.htaccess' ), true ) ) {
					$files++;
					$bytes += $f->getSize();
				}
			}
		} catch ( Exception $e ) {
			return array( $files, $bytes );
		}
		return array( $files, $bytes );
	}

	/**
	 * The figures: array( total, parts => key => array( files, bytes ), free, time ).
	 * Pass true to measure again now.
	 */
	public static function measure( $force = false ) {
		if ( ! $force ) {
			$c = self::cached();
			if ( $c ) {
				return $c;
			}
		}
		$stats = SLC_Cache::stats( $force );
		$parts = array(
			'pages' => array(
				(int) $stats['pages'] + (int) $stats['pre_files'],
				(int) $stats['bytes'] + (int) $stats['pre_bytes'],
			),
		);
		foreach ( self::dirs() as $key => $dir ) {
			$parts[ $key ] = self::walk( $dir );
		}
		// Whatever else sits in the cache folder (locks, statistics logs).
		$known = array_map( 'wp_normalize_path', array_merge( array( SLC_PAGES_DIR ), array_values( self::dirs() ) ) );
		$other = array( 0, 0 );
		if ( is_dir( SLC_CACHE_DIR ) ) {
			foreach ( (array) glob( SLC_CACHE_DIR . '/*' ) as $entry ) {
				if ( in_array( wp_normalize_path( $entry ), $known, true ) ) {
					continue;
				}
				if ( is_dir( $entry ) ) {
					$w         = self::walk( $entry );
					$other[0] += $w[0];
					$other[1] += $w[1];
				} elseif ( is_file( $entry ) && ! in_array( basename( $entry ), array( 'index.php', '.htaccess' ), true ) ) {
					$other[0]++;
					$other[1] += (int) filesize( $entry );
				}
			}
		}
		$parts['other'] = $other;
		$total          = 0;
		foreach ( $parts as $p ) {
			$total += $p[1];
		}
		$free = is_dir( SLC_CACHE_DIR ) ? @disk_free_space( SLC_CACHE_DIR ) : @disk_free_space( WP_CONTENT_DIR );
		$data = array(
			'total'  => $total,
			'parts'  => $parts,
			'free'   => false === $free ? 0 : (float) $free,
			'oldest' => (int) $stats['oldest'],
			'time'   => time(),
		);
		set_transient( self::KEY, $data, 5 * MINUTE_IN_SECONDS );
		return $data;
	}

	/** Hit rate and build time from the per-URL statistics, or false when they are off or empty. */
	public static function rates() {
		if ( ! SLC_URL_Stats::enabled() ) {
			return false;
		}
		$t     = SLC_URL_Stats::totals();
		$loads = (int) $t['hits'] + (int) $t['misses'];
		if ( $loads < 1 ) {
			return false;
		}
		return array(
			'rate'   => (int) round( 100 * (int) $t['hits'] / $loads ),
			'loads'  => $loads,
			'avg_ms' => (int) $t['avg'],
		);
	}

	/* ------------------------------------------------------------------
	 * Admin bar
	 * ------------------------------------------------------------------ */

	/** One menu line with the size, from figures that are already measured. */
	public static function admin_bar_node( $bar ) {
		$c      = self::cached();
		$refresh = wp_nonce_url( admin_url( 'admin-post.php?action=slc_usage_refresh' ), 'slc_usage_refresh' );
		$bar->add_node(
			array(
				'parent' => 'slc',
				'id'     => 'slc-size',
				'title'  => $c ? esc_html( sprintf( /* translators: %s: size such as 12 MB */ __( 'Cache size: %s', 'speedlane-cache' ), size_format( $c['total'] ) ) ) : esc_html__( 'Cache size: measure now', 'speedlane-cache' ),
				'href'   => $refresh,
				'meta'   => array( 'title' => $c ? __( 'Everything Speedlane keeps on disk. Click to measure again.', 'speedlane-cache' ) : __( 'Measure how much disk space the cache uses', 'speedlane-cache' ) ),
			)
		);
	}

	/* ------------------------------------------------------------------
	 * Overview card and WordPress Dashboard widget
	 * ------------------------------------------------------------------ */

	private static function bar( array $u ) {
		$total = max( 1, (int) $u['total'] );
		echo '<div class="slc-usage-bar" role="img" aria-label="' . esc_attr__( 'Share of each kind of file', 'speedlane-cache' ) . '">';
		$i = 0;
		foreach ( self::labels() as $key => $label ) {
			$bytes = isset( $u['parts'][ $key ] ) ? (int) $u['parts'][ $key ][1] : 0;
			if ( $bytes > 0 ) {
				echo '<span class="slc-usage-seg is-' . (int) ( $i % 8 ) . '" style="width:' . esc_attr( number_format( max( 1, 100 * $bytes / $total ), 2, '.', '' ) ) . '%" title="' . esc_attr( $label . ': ' . size_format( $bytes ) ) . '"></span>';
			}
			$i++;
		}
		echo '</div>';
	}

	private static function rows( array $u ) {
		echo '<ul class="slc-usage-list">';
		$i = 0;
		foreach ( self::labels() as $key => $label ) {
			$p = isset( $u['parts'][ $key ] ) ? $u['parts'][ $key ] : array( 0, 0 );
			if ( $p[1] > 0 || 'pages' === $key ) {
				echo '<li><span class="slc-usage-dot is-' . (int) ( $i % 8 ) . '" aria-hidden="true"></span><span class="slc-usage-name">' . esc_html( $label ) . '</span><span class="slc-usage-val">' . esc_html( size_format( $p[1] ) ) . '<small>' . esc_html( sprintf( /* translators: %s: number of files */ _n( '%s file', '%s files', (int) $p[0], 'speedlane-cache' ), number_format_i18n( (int) $p[0] ) ) ) . '</small></span></li>';
			}
			$i++;
		}
		echo '</ul>';
	}

	/** The card on the Overview, built from the same figures as the tiles above it. */
	public static function render_card() {
		$u     = self::measure();
		$rates = self::rates();
		echo '<section class="slc-card"><div class="slc-card-head"><h3>' . esc_html__( 'Cache size', 'speedlane-cache' ) . '</h3>';
		echo '<p>' . esc_html__( 'Everything Speedlane keeps on disk, and how well the saved pages are doing.', 'speedlane-cache' ) . '</p></div><div class="slc-card-body is-padded">';
		echo '<div class="slc-usage-total">' . esc_html( size_format( $u['total'] ) ) . '<small>' . esc_html( $u['free'] > 0 ? sprintf( /* translators: %s: free disk space */ __( 'Free space on this disk: %s', 'speedlane-cache' ), size_format( $u['free'] ) ) : __( 'Free disk space is not reported by this server.', 'speedlane-cache' ) ) . '</small></div>';
		self::bar( $u );
		self::rows( $u );
		echo '<dl class="slc-stats slc-usage-stats">';
		if ( $rates ) {
			self::tile( __( 'Hit rate', 'speedlane-cache' ), $rates['rate'] . '%', sprintf( /* translators: %s: number of page loads */ __( 'of %s loads came from the cache', 'speedlane-cache' ), number_format_i18n( $rates['loads'] ) ) );
			self::tile( __( 'Average build time', 'speedlane-cache' ), SLC_URL_Stats::format_ms( $rates['avg_ms'] ), __( 'for a page that was not saved yet', 'speedlane-cache' ) );
		} else {
			self::tile( __( 'Hit rate', 'speedlane-cache' ), '-', SLC_URL_Stats::enabled() ? __( 'no visits counted yet', 'speedlane-cache' ) : __( 'turn on per-URL statistics (Cache tab)', 'speedlane-cache' ) );
		}
		self::tile( __( 'Oldest saved page', 'speedlane-cache' ), $u['oldest'] ? human_time_diff( $u['oldest'] ) : '-', $u['oldest'] ? __( 'old', 'speedlane-cache' ) : __( 'no pages saved', 'speedlane-cache' ) );
		self::tile( __( 'Measured', 'speedlane-cache' ), human_time_diff( $u['time'] ), __( 'ago', 'speedlane-cache' ) );
		echo '</dl>';
		echo '<p><a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=slc_usage_refresh' ), 'slc_usage_refresh' ) ) . '">' . esc_html__( 'Measure again', 'speedlane-cache' ) . '</a></p>';
		echo '</div></section>';
	}

	private static function tile( $label, $value, $small = '' ) {
		echo '<div class="slc-stat"><dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value );
		if ( '' !== $small ) {
			echo '<small>' . esc_html( $small ) . '</small>';
		}
		echo '</dd></div>';
	}

	public static function register_widget() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_add_dashboard_widget( 'slc_usage_widget', __( 'Speedlane Cache', 'speedlane-cache' ), array( __CLASS__, 'render_widget' ) );
	}

	public static function render_widget() {
		if ( ! SLC_Settings::get( 'cache_enabled' ) ) {
			echo '<p>' . esc_html__( 'The page cache is switched off.', 'speedlane-cache' ) . '</p>';
		}
		$u = self::measure();
		self::widget_style();
		echo '<div class="slc-w">';
		echo '<div class="slc-usage-total">' . esc_html( size_format( $u['total'] ) ) . '<small>' . esc_html__( 'used by the cache', 'speedlane-cache' ) . '</small></div>';
		self::bar( $u );
		self::rows( $u );
		$bits  = array();
		$pages = isset( $u['parts']['pages'] ) ? (int) $u['parts']['pages'][0] : 0;
		$lp    = (int) get_option( 'slc_last_purge' );
		$bits[] = sprintf( /* translators: %s: number of files */ _n( '%s saved file', '%s saved files', $pages, 'speedlane-cache' ), number_format_i18n( $pages ) );
		$bits[] = $lp ? sprintf( /* translators: %s: how long ago */ __( 'last purge %s ago', 'speedlane-cache' ), human_time_diff( $lp ) ) : __( 'never purged', 'speedlane-cache' );
		echo '<p class="slc-w-meta">' . esc_html( implode( ' · ', $bits ) ) . '</p>';
		echo '<p class="slc-w-actions"><a class="button button-primary" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=slc_clear_pages' ), 'slc_clear_pages' ) ) . '">' . esc_html__( 'Clear cache', 'speedlane-cache' ) . '</a> ';
		echo '<a class="button" href="' . esc_url( SLC_Admin::page_url() ) . '">' . esc_html__( 'Open Speedlane', 'speedlane-cache' ) . '</a></p>';
		echo '</div>';
	}

	/** The WordPress Dashboard does not load the Speedlane stylesheet, so the widget carries its own small one. */
	private static function widget_style() {
		echo '<style>
.slc-w .slc-usage-total{font-size:26px;font-weight:600;line-height:1.2;margin:2px 0 8px}
.slc-w .slc-usage-total small{display:block;font-size:12px;font-weight:400;color:#646970}
.slc-w .slc-usage-bar{display:flex;height:10px;border-radius:5px;overflow:hidden;background:#dcdcde;margin:0 0 10px}
.slc-w .slc-usage-seg.is-0{background:#2271b1}.slc-w .slc-usage-seg.is-1{background:#00a32a}.slc-w .slc-usage-seg.is-2{background:#dba617}.slc-w .slc-usage-seg.is-3{background:#d63638}.slc-w .slc-usage-seg.is-4{background:#8c5ac8}.slc-w .slc-usage-seg.is-5{background:#3858e9}.slc-w .slc-usage-seg.is-6{background:#e65054}.slc-w .slc-usage-seg.is-7{background:#8c8f94}
.slc-w .slc-usage-dot.is-0{background:#2271b1}.slc-w .slc-usage-dot.is-1{background:#00a32a}.slc-w .slc-usage-dot.is-2{background:#dba617}.slc-w .slc-usage-dot.is-3{background:#d63638}.slc-w .slc-usage-dot.is-4{background:#8c5ac8}.slc-w .slc-usage-dot.is-5{background:#3858e9}.slc-w .slc-usage-dot.is-6{background:#e65054}.slc-w .slc-usage-dot.is-7{background:#8c8f94}
.slc-w .slc-usage-list{margin:0 0 8px;padding:0;list-style:none}
.slc-w .slc-usage-list li{display:flex;align-items:center;gap:8px;padding:3px 0}
.slc-w .slc-usage-dot{width:9px;height:9px;border-radius:50%;flex:none}
.slc-w .slc-usage-name{flex:1}
.slc-w .slc-usage-val{text-align:right;font-variant-numeric:tabular-nums}
.slc-w .slc-usage-val small{display:block;color:#646970;font-size:11px}
.slc-w .slc-w-meta{color:#646970;margin:6px 0}
</style>';
	}
}
