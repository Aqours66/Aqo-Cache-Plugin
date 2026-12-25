<?php
/**
 * Part of SLC_Admin: screens, tabs, search and the small HTML helpers.
 * Moved out of class-slc-admin.php in 1.52.2 without any change to the code.
 */
defined( 'ABSPATH' ) || exit;

trait SLC_Admin_Render {

	public static function boot() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar' ), 100 );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( SLC_FILE ), array( __CLASS__, 'action_links' ) );

		add_action( 'admin_post_slc_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_slc_quick_apply', array( 'SLC_Quick', 'handle_apply' ) );
		add_action( 'admin_post_slc_quick_undo', array( 'SLC_Quick', 'handle_undo' ) );
		add_action( 'admin_post_slc_preset_apply', array( 'SLC_Presets', 'handle_apply' ) );
		add_action( 'admin_post_slc_preset_undo', array( 'SLC_Presets', 'handle_undo' ) );
		add_action( 'admin_post_slc_ui_mode', array( __CLASS__, 'handle_ui_mode' ) );
		add_action( 'admin_post_slc_next_skip', array( __CLASS__, 'handle_next_skip' ) );
		add_action( 'admin_post_slc_clear_all', array( __CLASS__, 'handle_clear_all' ) );
		add_action( 'admin_post_slc_usage_refresh', array( __CLASS__, 'handle_usage_refresh' ) );
		add_action( 'admin_post_slc_clear_pages', array( __CLASS__, 'handle_clear_pages' ) );
		add_action( 'admin_post_slc_clear_min', array( __CLASS__, 'handle_clear_min' ) );
		add_action( 'admin_post_slc_clear_url', array( __CLASS__, 'handle_clear_url' ) );
		add_action( 'admin_post_slc_reset_url_stats', array( __CLASS__, 'handle_reset_url_stats' ) );
		add_action( 'admin_post_slc_refresh_url', array( __CLASS__, 'handle_refresh_url' ) );
		add_action( 'wp_footer', array( __CLASS__, 'front_notice' ), 99 );
		add_action( 'wp_footer', array( __CLASS__, 'ttfb_script' ), 1001 );
		add_action( 'admin_post_slc_clear_post', array( __CLASS__, 'handle_clear_post' ) );
		add_action( 'wp_ajax_slc_clear_post', array( __CLASS__, 'ajax_clear_post' ) );
		add_filter( 'post_row_actions', array( __CLASS__, 'row_actions' ), 10, 2 );
		add_filter( 'page_row_actions', array( __CLASS__, 'row_actions' ), 10, 2 );
		add_action( 'admin_post_slc_preload', array( __CLASS__, 'handle_preload' ) );
		add_action( 'admin_post_slc_safe_mode', array( __CLASS__, 'handle_safe_mode' ) );
		add_action( 'admin_post_slc_page_switch', array( __CLASS__, 'handle_page_switch' ) );
		add_action( 'admin_post_slc_guard_reset', array( __CLASS__, 'handle_guard_reset' ) );
		add_action( 'admin_post_slc_reset', array( __CLASS__, 'handle_reset' ) );
		add_action( 'admin_post_slc_db_clean', array( __CLASS__, 'handle_db_clean' ) );
		add_action( 'admin_post_slc_db_save', array( __CLASS__, 'handle_db_save' ) );
		add_action( 'admin_post_slc_db_optimize', array( __CLASS__, 'handle_db_optimize' ) );
		add_action( 'admin_post_slc_rewrite', array( __CLASS__, 'handle_rewrite' ) );
		add_action( 'admin_post_slc_img_serving', array( __CLASS__, 'handle_img_serving' ) );
		add_action( 'admin_post_slc_nginx_test', array( __CLASS__, 'handle_nginx_test' ) );
		add_action( 'admin_post_slc_cf_rule', array( __CLASS__, 'handle_cf_rule' ) );
		add_action( 'admin_post_slc_cf_purge_by', array( __CLASS__, 'handle_cf_purge_by' ) );
		add_action( 'admin_post_slc_cf_save', array( __CLASS__, 'handle_cf_save' ) );
		add_action( 'admin_post_slc_cf_test', array( __CLASS__, 'handle_cf_test' ) );
		add_action( 'admin_post_slc_cf_purge', array( __CLASS__, 'handle_cf_purge' ) );
		add_action( 'admin_post_slc_cf_disconnect', array( __CLASS__, 'handle_cf_disconnect' ) );
	}

	/** Help text for the pre-compressed copies setting, including what this server can make. */
	private static function precompress_help() {
		$text = __( 'Saves a small, compressed copy of each page next to the normal one and sends that, so the server never has to compress the page again for every visitor. Pages are compressed once, when they are saved. Browsers that cannot read compressed copies get the normal page.', 'speedlane-cache' );
		if ( ! SLC_Cache::available_encodings() ) {
			return $text . ' ' . __( 'This server cannot make these copies, because its PHP “zlib” extension is missing.', 'speedlane-cache' );
		}
		if ( in_array( 'br', SLC_Cache::available_encodings(), true ) ) {
			return $text . ' ' . __( 'This server can make both types (gzip and Brotli).', 'speedlane-cache' );
		}
		return $text . ' ' . __( 'This server can make gzip copies. Brotli copies (even smaller) need the PHP “brotli” extension, which this server does not have.', 'speedlane-cache' );
	}

	private static function tab_fields() {
		return self::data( 'tab-fields' );
	}

	/** The name of a setting as the admin shows it (for messages), or '' when the key has no field. */
	public static function setting_label( $key ) {
		foreach ( self::tab_fields() as $fields ) {
			foreach ( (array) $fields as $f ) {
				if ( is_array( $f ) && isset( $f[0], $f[1] ) && $f[0] === $key ) {
					return (string) $f[1];
				}
			}
		}
		return '';
	}

	/* ------------------------------------------------------------------
	 * Admin screens: assets, navigation, layout
	 * ------------------------------------------------------------------ */

	/** Sidebar: group label => array( tab slug => name ). An empty label means no heading. */
	/** Sections the Simple view hides. They stay one click away in the Advanced view. */
	private static function simple_hidden_tabs() {
		return array( 'cdn', 'cloudflare', 'debug', 'critical' );
	}

	/**
	 * Which view this administrator uses: simple or advanced. Chosen per user. Until someone chooses,
	 * sites that were already using the plugin when this was added start in Advanced (nothing disappears
	 * for them), and new installs start in Simple.
	 */
	public static function ui_mode() {
		static $mode = null;
		if ( null !== $mode ) {
			return $mode;
		}
		$saved = get_user_meta( get_current_user_id(), 'slc_ui_mode', true );
		if ( 'simple' !== $saved && 'advanced' !== $saved ) {
			$saved = 'advanced' === get_option( 'slc_ui_default' ) ? 'advanced' : 'simple';
		}
		$mode = $saved;
		return $mode;
	}

	/** True when any WooCommerce setting differs from its default (so its tab stays visible on a site that has set it up). */
	private static function woo_configured() {
		foreach ( SLC_Settings::schema() as $key => $def ) {
			if ( 0 === strpos( $key, 'woo_' ) && str_replace( "\r", '', trim( (string) SLC_Settings::get( $key ) ) ) !== (string) $def[1] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Settings that do nothing on this site, as key => true. The Simple view hides them (unless they were changed from
	 * the default). They stay in the form, so saving never resets them, and the Advanced view shows them.
	 */
	private static function not_applicable() {
		$na = array();
		if ( ! defined( 'ELEMENTOR_VERSION' ) ) {
			$na['el_assets']      = true;
			$na['el_assets_keep'] = true;
		}
		return $na;
	}

	/** The Simple / Advanced switch at the top of the menu. */
	private static function render_view_switch( $tab ) {
		self::view( 'view-switch', compact( 'tab' ) );
	}

	/** The Quick setup card on the Overview. */
	private static function render_quick() {
		self::view( 'quick' );
	}

	private static function render_site_types() {
		self::view( 'site-types' );
	}

	private static function nav() {
		$nav = array(
			array( '', array( 'dashboard' => __( 'Overview', 'speedlane-cache' ) ) ),
			array( __( 'Caching', 'speedlane-cache' ), array( 'cache' => 'Cache' ) ),
			array(
				__( 'Speed', 'speedlane-cache' ),
				array(
					'files'    => __( 'File optimization', 'speedlane-cache' ),
					'critical' => __( 'Critical & unused CSS', 'speedlane-cache' ),
					'media'    => __( 'Media & fonts', 'speedlane-cache' ),
					'images'   => __( 'Images', 'speedlane-cache' ),
					'extras'   => __( 'Extras', 'speedlane-cache' ),
				),
			),
			array(
				__( 'Integrations', 'speedlane-cache' ),
				array(
					'cloudflare' => __( 'Cloudflare', 'speedlane-cache' ),
					'cdn'        => __( 'CDN', 'speedlane-cache' ),
					'woo'        => __( 'WooCommerce', 'speedlane-cache' ),
				),
			),
			array(
				__( 'Maintenance', 'speedlane-cache' ),
				array(
					'database' => __( 'Database', 'speedlane-cache' ),
					'test'     => __( 'Test', 'speedlane-cache' ),
					'tools'    => __( 'Tools', 'speedlane-cache' ),
					'debug'    => __( 'Debug', 'speedlane-cache' ),
				),
			),
		);
		// The Nginx rules page is in the menu on Nginx servers; on others it is reached from Tools.
		$requested = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( SLC_Server::needs_manual_rules() || 'nginx' === $requested ) {
			$nav[ count( $nav ) - 1 ][1] = array_merge( array( 'nginx' => __( 'Nginx rules', 'speedlane-cache' ) ), $nav[ count( $nav ) - 1 ][1] );
		}
		// No WooCommerce, no WooCommerce tab. It comes back when the plugin is active, when the link points straight at it,
		// or when one of its settings was changed earlier (nothing a person set up ever disappears).
		if ( ! SLC_Woo::active() && 'woo' !== $requested && ! self::woo_configured() ) {
			foreach ( $nav as $i => $group ) {
				unset( $nav[ $i ][1]['woo'] );
				if ( empty( $nav[ $i ][1] ) ) {
					unset( $nav[ $i ] );
				}
			}
			$nav = array_values( $nav );
		}
		if ( 'simple' === self::ui_mode() ) {
			// Technical sections are hidden, except the one the person is looking at (a link or bookmark can still lead there).
			foreach ( $nav as $i => $group ) {
				foreach ( self::simple_hidden_tabs() as $hidden ) {
					if ( $hidden !== $requested ) {
						unset( $nav[ $i ][1][ $hidden ] );
					}
				}
				if ( empty( $nav[ $i ][1] ) ) {
					unset( $nav[ $i ] );
				}
			}
			$nav = array_values( $nav );
		}
		return $nav;
	}

	/** Settings tabs: tab => array( page title, intro, sections ). A section is array( title, description, keys ). */
	private static function layout() {
		return self::data( 'layout' );
	}

	/** Settings that only matter when another one is on: key => comma-separated parent keys. They are hidden while it is off, and still saved. */
	private static function depends() {
		return self::data( 'depends' );
	}

	/** Options whose own help text says to test the site after turning them on. */
	private static function risky() {
		return array( 'combine_css', 'combine_js', 'defer_js', 'delay_js', 'critical_css', 'unused_css', 'el_assets', 'lazy_bg', 'lazy_render', 'lazy_video', 'video_facade', 'map_facade', 'captcha_delay', 'disable_xmlrpc', 'woo_trim_blog', 'woo_trim_fragments', 'cdn_enabled', 'minify_html' );
	}

	/**
	 * Split a help text into a short summary and the rest. The summary is whole sentences, at least 60 characters
	 * when possible; the rest goes behind a "More detail" toggle.
	 */
	private static function split_help( $help ) {
		$help = trim( (string) $help );
		if ( strlen( $help ) <= 150 ) {
			return array( $help, '' );
		}
		$sentences = preg_split( '/(?<=[.!?])\s+(?=[A-Z"\'(<])/', $help );
		if ( ! is_array( $sentences ) || count( $sentences ) < 2 ) {
			return array( $help, '' );
		}
		$short = '';
		while ( $sentences && strlen( $short ) < 60 ) {
			$short .= ( '' === $short ? '' : ' ' ) . array_shift( $sentences );
		}
		return array( $short, implode( ' ', $sentences ) );
	}

	/**
	 * Load an admin template from includes/views/. Templates run inside this class (so self:: helpers work);
	 * $vars become local variables. Template names are fixed strings, never user input.
	 */
	private static function view( $slc_name, $slc_vars = array() ) {
		$slc_file = SLC_PATH . 'includes/views/' . $slc_name . '.php';
		if ( ! is_readable( $slc_file ) ) {
			return null;
		}
		extract( $slc_vars, EXTR_SKIP ); // phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- fixed internal template variables.
		return include $slc_file;
	}

	/** Load a settings/data array from includes/data/ (the file returns it). */
	private static function data( $slc_name ) {
		$slc_file = SLC_PATH . 'includes/data/' . $slc_name . '.php';
		return is_readable( $slc_file ) ? include $slc_file : array();
	}

	private static function page_head( $title, $intro = '' ) {
		echo '<div class="slc-page-head"><h2>' . esc_html( $title ) . '</h2>';
		if ( '' !== $intro ) {
			echo '<p>' . esc_html( $intro ) . '</p>';
		}
		echo '</div>';
	}

	private static function card_open( $title = '', $desc = '', $extra = '' ) {
		echo '<section class="slc-card' . ( '' !== $extra ? ' ' . esc_attr( $extra ) : '' ) . '">';
		if ( '' !== $title ) {
			echo '<div class="slc-card-head"><h3>' . esc_html( $title ) . '</h3>';
			if ( '' !== $desc ) {
				echo '<p>' . self::term_html( $desc ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in term_html().
			}
			echo '</div><div class="slc-card-body">';
		} else {
			echo '<div class="slc-card-body is-padded">';
		}
	}

	private static function card_close() {
		echo '</div></section>';
	}

	/* ------------------------------------------------------------------
	 * Settings rows
	 * ------------------------------------------------------------------ */

	private static function render_row( $key, $label, $help, $hide = false ) {
		self::view( 'row', compact( 'key', 'label', 'help', 'hide' ) );
	}

	/** Quick-add buttons for a keyword list: they only fill the box, the person still presses Save. */
	private static function render_presets( $key ) {
		static $script = false;
		echo '<p class="slc-presets">Quick add: ';
		foreach ( SLC_Settings::delay_presets() as $preset ) {
			echo '<button type="button" class="button button-small slc-preset" data-target="slc_' . esc_attr( $key ) . '" data-lines="' . esc_attr( implode( '|', $preset[1] ) ) . '" title="' . esc_attr( $preset[2] ) . '">+ ' . esc_html( $preset[0] ) . '</button> ';
		}
		echo '<span class="description">Adds only what is missing. Save changes afterwards.</span></p>';
		if ( ! $script ) {
			$script = true;
			echo '<script>document.addEventListener("click",function(e){var b=e.target.closest?e.target.closest(".slc-preset"):null;if(!b){return}'
				. 'var t=document.getElementById(b.getAttribute("data-target"));if(!t){return}'
				. 'var have=t.value.split(/\r?\n/).map(function(s){return s.trim()}),add=b.getAttribute("data-lines").split("|").filter(function(l){return have.indexOf(l)<0});'
				. 'if(add.length){t.value=(t.value.replace(/\s+$/,"")+"\n"+add.join("\n")).replace(/^\n/,"")}});</script>';
		}
	}

	/* ------------------------------------------------------------------
	 * Page renderers
	 * ------------------------------------------------------------------ */

	public static function render() {
		self::view( 'page' );
	}

	private static function render_settings_tab( $tab ) {
		self::view( 'settings-tab', compact( 'tab' ) );
	}

	/* ------------------------------------------------------------------
	 * Overview
	 * ------------------------------------------------------------------ */

	/**
	 * Plain-language explanations for technical words. Shown as a hover/focus bubble on the first
	 * time a word appears in a piece of text (see term_html()). Keys are regular expressions.
	 */
	private static function glossary() {
		return self::data( 'glossary' );
	}

	/* ------------------------------------------------------------------
	 * Search across every settings page
	 * ------------------------------------------------------------------ */

	/** Everyday words people type that do not appear in a setting's own wording. Used only by the search box. */
	private static function search_aliases() {
		return self::data( 'search-aliases' );
	}

	/** Everything the search box can find: each setting (with the page and section it lives in) and each page. */
	private static function search_index( $tabs ) {
		$fields = self::tab_fields();
		$layout = self::layout();
		$schema = SLC_Settings::schema();
		$items  = array();
		$alias  = self::search_aliases();
		foreach ( $fields as $tab => $list ) {
			if ( ! isset( $tabs[ $tab ] ) ) {
				continue;
			}
			$sect = array();
			if ( isset( $layout[ $tab ] ) ) {
				foreach ( $layout[ $tab ][2] as $section ) {
					foreach ( $section[2] as $k ) {
						$sect[ $k ] = empty( $section[3] ) ? $section[0] : __( 'Advanced settings', 'speedlane-cache' ) . ' › ' . $section[0];
					}
				}
			}
			foreach ( $list as $f ) {
				if ( ! isset( $schema[ $f[0] ] ) ) {
					continue;
				}
				list( $short, $more ) = self::split_help( $f[2] );
				$items[] = array(
					'l' => $f[1],
					'h' => $short,
					'x' => function_exists( 'mb_substr' ) ? mb_substr( $more, 0, 300 ) : substr( $more, 0, 300 ),
					'a' => isset( $alias[ $f[0] ] ) ? $alias[ $f[0] ] : '',
					's' => isset( $sect[ $f[0] ] ) ? $sect[ $f[0] ] : '',
					't' => $tabs[ $tab ],
					'u' => self::page_url( $tab ) . '#slc-row-' . $f[0],
				);
			}
		}
		foreach ( $tabs as $slug => $name ) {
			$items[] = array(
				'l' => $name,
				'h' => '',
				'x' => '',
				'a' => '',
				's' => '',
				't' => __( 'Page', 'speedlane-cache' ),
				'u' => self::page_url( $slug ),
			);
		}
		return $items;
	}

	/** The search box at the top of every Speedlane page. The matching is done by slc-admin.js. */
	private static function render_search( $tabs ) {
		self::view( 'search', compact( 'tabs' ) );
	}

	/* ------------------------------------------------------------------
	 * "What should I do next?" card on the Overview
	 * ------------------------------------------------------------------ */

	private static function render_next_step( $health ) {
		self::view( 'next-step', compact( 'health' ) );
	}

	/** Escape plain text and wrap the first use of each technical word in a hover explanation. Returns safe HTML. */
	private static function term_html( $text ) {
		$html = esc_html( $text );
		if ( '' === $html ) {
			return '';
		}
		$gloss = self::glossary();
		$seen  = array();
		$rx    = array();
		foreach ( array_keys( $gloss ) as $i => $pattern ) {
			$rx[] = '(?P<g' . $i . '>' . $pattern . ')';
		}
		$keys = array_values( $gloss );
		return preg_replace_callback(
			'/(?<![\w.\/-])(?:' . implode( '|', $rx ) . ')(?![\w-])/i',
			function ( $m ) use ( $keys, &$seen ) {
				foreach ( $keys as $i => $entry ) {
					if ( isset( $m[ 'g' . $i ] ) && '' !== $m[ 'g' . $i ] ) {
						if ( isset( $seen[ $i ] ) ) {
							return $m[0];
						}
						$seen[ $i ] = true;
						return '<span class="slc-term" tabindex="0" data-tip="' . esc_attr( $entry[1] ) . '">' . $m[0] . '<span class="screen-reader-text"> (' . esc_html( $entry[1] ) . ')</span></span>';
					}
				}
				return $m[0];
			},
			$html
		);
	}

	/** The small round "?" next to a tile title. */
	private static function help_icon( $tip ) {
		return ' <span class="slc-q" tabindex="0" data-tip="' . esc_attr( $tip ) . '" aria-hidden="false">?<span class="screen-reader-text"> (' . esc_html( $tip ) . ')</span></span>';
	}

	/**
	 * One dashboard tile. $hint is a plain-language "what is this?" shown on hover or focus.
	 * $off greys the tile out (the feature behind it is not switched on, so a count would mean nothing).
	 */
	private static function stat( $label, $value, $small = '', $hint = '', $off = false ) {
		echo '<div class="slc-stat' . ( $off ? ' is-off' : '' ) . '"><dt>' . esc_html( $label );
		if ( '' !== $hint ) {
			echo self::help_icon( $hint ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside help_icon().
		}
		echo '</dt><dd>' . esc_html( $value );
		if ( '' !== $small ) {
			echo '<small>' . esc_html( $small ) . '</small>';
		}
		echo '</dd></div>';
	}

	private static function issue_row( $check ) {
		$cls = self::state_class( $check[1] );
		echo '<div class="slc-issue"><span class="slc-dot is-' . esc_attr( $cls ) . '" aria-hidden="true"></span><div><div class="slc-issue-title"><span class="screen-reader-text">' . esc_html( self::state_word( $check[1] ) ) . ': </span>' . esc_html( $check[0] ) . '</div>';
		echo '<p class="slc-issue-text">' . self::term_html( $check[2] ) . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in term_html().
		if ( ! empty( $check[3] ) ) {
			echo '<a class="button button-small" href="' . esc_url( $check[3]['url'] ) . '">' . esc_html( $check[3]['label'] ) . '</a>';
		}
		echo '</div>';
	}

	private static function render_dashboard( $checks, $health ) {
		self::view( 'dashboard', compact( 'checks', 'health' ) );
	}

	/* ------------------------------------------------------------------
	 * Safety net
	 * ------------------------------------------------------------------ */

	private static function render_guard() {
		self::view( 'guard' );
	}

	/* ------------------------------------------------------------------
	 * Per-URL statistics
	 * ------------------------------------------------------------------ */

	private static function render_url_stats() {
		self::view( 'url-stats' );
	}

	/* ------------------------------------------------------------------
	 * Tools
	 * ------------------------------------------------------------------ */

	/* ------------------------------------------------------------------
	 * Nginx rules
	 * ------------------------------------------------------------------ */

	private static function code_block( $id, $code ) {
		echo '<div class="slc-pre-wrap"><button type="button" class="button button-small" data-copy-from="#' . esc_attr( $id ) . '">Copy</button>';
		echo '<pre class="slc-pre" id="' . esc_attr( $id ) . '">' . esc_html( $code ) . '</pre></div>';
	}

	private static function render_nginx() {
		self::view( 'nginx' );
	}

	private static function render_test() {
		self::view( 'test' );
	}

	private static function render_tools() {
		self::view( 'tools' );
	}

	/* ------------------------------------------------------------------
	 * Cloudflare
	 * ------------------------------------------------------------------ */

	private static function cf_row( $id, $label, $help, $control, $attr = '' ) {
		echo '<div class="slc-row"' . $attr . '><div class="slc-row-text"><label class="slc-row-title" for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>'; // phpcs:ignore WordPress.Security.EscapeOutput
		if ( '' !== $help ) {
			echo '<p class="slc-row-help">' . self::term_html( $help ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in term_html().
		}
		echo '</div><div class="slc-row-control">' . $control . '</div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput
	}

	private static function cf_post_button( $action, $label, $class = 'button', $confirm = '' ) {
		$out  = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="slc-form-inline"' . ( '' !== $confirm ? ' onsubmit="return confirm(\'' . esc_js( $confirm ) . '\');"' : '' ) . '>';
		$out .= '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">' . wp_nonce_field( $action, '_wpnonce', true, false );
		$out .= '<button type="submit" class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></form> ';
		return $out;
	}

	private static function cf_op_button( $action, $op, $label, $class = 'button', $confirm = '' ) {
		$out  = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="slc-form-inline"' . ( '' !== $confirm ? ' onsubmit="return confirm(\'' . esc_js( $confirm ) . '\');"' : '' ) . '>';
		$out .= '<input type="hidden" name="action" value="' . esc_attr( $action ) . '"><input type="hidden" name="op" value="' . esc_attr( $op ) . '">' . wp_nonce_field( $action, '_wpnonce', true, false );
		$out .= '<button type="submit" class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></form> ';
		return $out;
	}

	/** The "Cache Everything" rule: status, create / update, check, remove. */
	private static function render_cf_rule( $has_credentials ) {
		self::view( 'cf-rule', compact( 'has_credentials' ) );
	}

	/** Purge by prefix and by Cache-Tag. */
	private static function render_cf_purge_by( $ready ) {
		self::view( 'cf-purge-by', compact( 'ready' ) );
	}

	private static function render_cloudflare() {
		self::view( 'cloudflare' );
	}

	/* ------------------------------------------------------------------
	 * Database
	 * ------------------------------------------------------------------ */

	private static function render_database() {
		self::view( 'database' );
	}

	/** Database tab: the biggest autoloaded options. Read-only. */
	private static function render_autoload() {
		self::view( 'autoload' );
	}
}
