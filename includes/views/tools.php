<?php
/**
 * Speedlane admin view "tools" (moved out of SLC_Admin::render_tools() in 1.29.2).
 *
 * Runs inside SLC_Admin (see SLC_Admin::view()), so the private helpers (self::card_open() and so on) are available.
 * Variables: none.
 *
 * Colours: never write a colour or a style="" attribute in a view. Add a class to assets/slc-admin.css instead.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

self::page_head( __( 'Tools', 'speedlane-cache' ), __( 'Back up, move or reset your settings.', 'speedlane-cache' ) );

// Step 2 of an import: the file that was read, with the list of changes to tick.
$import_id = isset( $_GET['slc_import'] ) ? sanitize_key( wp_unslash( $_GET['slc_import'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- only picks which checked file to show; nothing is changed here.
$import    = '' !== $import_id ? SLC_Transfer::fetch( $import_id ) : null;
if ( $import ) {
	$plan   = SLC_Transfer::plan( $import );
	$meta   = $import['meta'];
	$count  = 0;
	foreach ( $plan['rows'] as $list ) {
		$count += count( $list );
	}
	$names = array(
		'database'   => __( 'Database', 'speedlane-cache' ),
		'cloudflare' => __( 'Cloudflare', 'speedlane-cache' ),
	);
	$layout = self::data( 'layout' );
	$labels = array(
		'cf_enabled'      => __( 'Cloudflare: turned on', 'speedlane-cache' ),
		'cf_auth'         => __( 'Cloudflare: sign-in method', 'speedlane-cache' ),
		'cf_email'        => __( 'Cloudflare: account email', 'speedlane-cache' ),
		'cf_zone'         => __( 'Cloudflare: zone', 'speedlane-cache' ),
		'cf_mode'         => __( 'Cloudflare: what to save at the edge', 'speedlane-cache' ),
		'cf_edge_ttl'     => __( 'Cloudflare: hours kept at the edge', 'speedlane-cache' ),
		'db_schedule'     => __( 'Scheduled database cleanup', 'speedlane-cache' ),
	);
	foreach ( self::tab_fields() as $rows ) {
		foreach ( $rows as $row ) {
			$labels[ $row[0] ] = $row[1];
		}
	}

	$bits = array();
	if ( '' !== $meta['site'] ) {
		/* translators: %s: site address the file was exported from */
		$bits[] = sprintf( __( 'From %s', 'speedlane-cache' ), $meta['site'] );
	}
	if ( '' !== $meta['version'] ) {
		/* translators: %s: Speedlane version that wrote the file */
		$bits[] = sprintf( __( 'Speedlane %s', 'speedlane-cache' ), $meta['version'] );
	}
	if ( '' !== $meta['exported'] ) {
		/* translators: %s: date and time the file was exported */
		$bits[] = sprintf( __( 'exported %s', 'speedlane-cache' ), $meta['exported'] );
	}
	self::card_open( __( 'Check before importing', 'speedlane-cache' ), $bits ? implode( ' · ', $bits ) : __( 'Nothing is changed until you press Import.', 'speedlane-cache' ) );

	/* translators: 1: number of settings that differ, 2: number of settings that are the same here */
	echo '<p>' . esc_html( sprintf( _n( '%1$d setting in the file differs from this site (%2$d are the same).', '%1$d settings in the file differ from this site (%2$d are the same).', $count, 'speedlane-cache' ), $count, $plan['same'] ) );
	if ( $import['ignored'] > 0 ) {
		/* translators: %d: number of settings in the file that this version of Speedlane does not have */
		echo ' ' . esc_html( sprintf( _n( '%d more is not known to this version, or has a value that does not fit, and is skipped.', '%d more are not known to this version, or have a value that does not fit, and are skipped.', $import['ignored'], 'speedlane-cache' ), $import['ignored'] ) );
	}
	echo '</p>';
	if ( '' !== $meta['version'] && version_compare( $meta['version'], SLC_VERSION, '>' ) ) {
		echo '<p class="slc-note">' . esc_html__( 'The file was made by a newer Speedlane than this one. Update this site first to get every setting in it.', 'speedlane-cache' ) . '</p>';
	}

	if ( ! $count ) {
		echo '<p>' . esc_html__( 'Nothing to import: every setting in the file is already the same here.', 'speedlane-cache' ) . '</p>';
		echo '<p><a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=slc_import_cancel&id=' . $import_id ), 'slc_import_cancel' ) ) . '">' . esc_html__( 'Close', 'speedlane-cache' ) . '</a></p>';
	} else {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="slc_import_apply">';
		echo '<input type="hidden" name="id" value="' . esc_attr( $import_id ) . '">';
		wp_nonce_field( 'slc_import_apply' );
		echo '<div class="slc-scroll-x"><table class="slc-table slc-import-table"><thead><tr><th></th><th>' . esc_html__( 'Setting', 'speedlane-cache' ) . '</th><th>' . esc_html__( 'Here now', 'speedlane-cache' ) . '</th><th>' . esc_html__( 'In the file', 'speedlane-cache' ) . '</th></tr></thead>';
		foreach ( $plan['rows'] as $tab => $list ) {
			$title = isset( $names[ $tab ] ) ? $names[ $tab ] : ( isset( $layout[ $tab ][0] ) ? $layout[ $tab ][0] : ucfirst( $tab ) );
			echo '<tbody data-slc-group="' . esc_attr( $tab ) . '"><tr class="slc-group-row"><th colspan="4">' . esc_html( $title ) . ' <button type="button" class="button-link slc-tick-group">' . esc_html__( 'Tick all / none', 'speedlane-cache' ) . '</button></th></tr>';
			foreach ( $list as $key => $row ) {
				if ( isset( $labels[ $key ] ) ) {
					$label = $labels[ $key ];
				} elseif ( 0 === strpos( $key, 'db_auto_' ) ) {
					/* translators: %s: what the scheduled cleanup removes, such as "revisions" */
					$label = sprintf( __( 'Scheduled cleanup: %s', 'speedlane-cache' ), str_replace( '_', ' ', substr( $key, 8 ) ) );
				} else {
					$label = ucfirst( str_replace( '_', ' ', $key ) );
				}
				echo '<tr><td><input type="checkbox" name="keys[]" id="slc_imp_' . esc_attr( $key ) . '" value="' . esc_attr( $key ) . '"' . ( $row['site'] ? '' : ' checked' ) . '></td>';
				echo '<td><label for="slc_imp_' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label>';
				if ( $row['site'] ) {
					echo ' <span class="slc-badge is-warn">' . esc_html__( 'this site’s own', 'speedlane-cache' ) . '</span>';
				}
				echo '</td><td title="' . esc_attr( (string) $row['now'] ) . '">' . esc_html( SLC_Transfer::short( $key, $row['now'] ) ) . '</td>';
				echo '<td title="' . esc_attr( (string) $row['then'] ) . '">' . esc_html( SLC_Transfer::short( $key, $row['then'] ) ) . '</td></tr>';
			}
			echo '</tbody>';
		}
		echo '</table></div>';
		echo '<p class="slc-note">' . esc_html__( 'Settings marked “this site’s own” (CDN address, Cloudflare zone, sitemap addresses and so on) are not ticked: they belong to the site the file came from. Credentials are never imported. Your settings from just before are saved as a snapshot first, and the cache is cleared afterwards.', 'speedlane-cache' ) . '</p>';
		echo '<p class="slc-inline-actions"><button type="submit" class="button button-primary">' . esc_html__( 'Import the ticked settings', 'speedlane-cache' ) . '</button> ';
		echo '<a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=slc_import_cancel&id=' . $import_id ), 'slc_import_cancel' ) ) . '">' . esc_html__( 'Cancel', 'speedlane-cache' ) . '</a></p>';
		echo '</form>';
	}
	self::card_close();
}

echo '<div class="slc-cols">';
self::card_open( __( 'Export settings', 'speedlane-cache' ), __( 'Reuse your setup on another site: download one file here, import it there.', 'speedlane-cache' ) );
echo '<form method="get" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
echo '<input type="hidden" name="action" value="slc_export">';
wp_nonce_field( 'slc_export' );
echo '<p><label><input type="checkbox" name="with_site" value="1"> ' . esc_html__( 'Also include this site’s own addresses and accounts', 'speedlane-cache' ) . '</label></p>';
echo '<p class="slc-note">' . esc_html__( 'Normally left out, because they only fit this site: CDN address, Cloudflare zone and email, sitemap addresses, extra domains, “always refresh” pages, early-loaded font files and the alert email address. Credentials are never in the file.', 'speedlane-cache' ) . '</p>';
echo '<p class="slc-note">' . esc_html__( 'Per-page “Don’t cache” switches are stored on the pages themselves and are not included.', 'speedlane-cache' ) . '</p>';
echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Download settings (.json)', 'speedlane-cache' ) . '</button></p>';
echo '</form>';
echo '<details><summary>' . esc_html__( 'Show as text', 'speedlane-cache' ) . '</summary><textarea readonly rows="8" class="large-text code" onclick="this.select()">' . esc_textarea( SLC_Transfer::to_json( SLC_Transfer::build( false ) ) ) . '</textarea></details>';
self::card_close();

self::card_open( __( 'Import settings', 'speedlane-cache' ), __( 'Upload an exported file, or paste the JSON. The next screen lists what would change, and nothing is saved until you confirm.', 'speedlane-cache' ) );
echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
echo '<input type="hidden" name="action" value="slc_import">';
wp_nonce_field( 'slc_import' );
echo '<p><input type="file" name="slc_file" accept=".json,application/json"></p>';
echo '<p><textarea name="slc_json" rows="5" class="large-text code" placeholder="' . esc_attr__( 'Or paste exported JSON here', 'speedlane-cache' ) . '"></textarea></p>';
echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Check the file', 'speedlane-cache' ) . '</button></p>';
echo '</form>';
self::card_close();
echo '</div>';

// Settings snapshots: automatic copies of the settings, to go back to.
$snapshots = SLC_Snapshots::all();
$labels    = array();
foreach ( self::tab_fields() as $rows ) {
	foreach ( $rows as $row ) {
		$labels[ $row[0] ] = $row[1];
	}
}
$schema = SLC_Settings::schema();
$show   = function ( $key, $value ) use ( $schema ) {
	if ( isset( $schema[ $key ] ) && 'bool' === $schema[ $key ][0] ) {
		return $value ? __( 'on', 'speedlane-cache' ) : __( 'off', 'speedlane-cache' );
	}
	$value = trim( preg_replace( '/\s+/', ' ', (string) $value ) );
	if ( '' === $value ) {
		return __( 'empty', 'speedlane-cache' );
	}
	if ( function_exists( 'mb_strlen' ) ) {
		return mb_strlen( $value ) > 40 ? mb_substr( $value, 0, 40 ) . '…' : $value;
	}
	return strlen( $value ) > 40 ? substr( $value, 0, 40 ) . '...' : $value;
};

self::card_open( __( 'Settings snapshots', 'speedlane-cache' ), __( 'Saved copies of your settings that you can go back to. One is saved automatically every time the plugin is updated, and before an import or a reset. Your credentials (such as a Cloudflare token) are not part of a snapshot and stay as they are.', 'speedlane-cache' ) );
if ( ! $snapshots ) {
	echo '<p>' . esc_html__( 'No snapshot yet. The first one is saved when the plugin is next updated, or press the button to save one now.', 'speedlane-cache' ) . '</p>';
} else {
	echo '<div class="slc-scroll-x"><table class="slc-table"><thead><tr>';
	echo '<th>' . esc_html__( 'Saved', 'speedlane-cache' ) . '</th><th>' . esc_html__( 'Why', 'speedlane-cache' ) . '</th><th>' . esc_html__( 'Different from now', 'speedlane-cache' ) . '</th><th></th>';
	echo '</tr></thead><tbody>';
	foreach ( $snapshots as $snap ) {
		$diff = SLC_Snapshots::differences( $snap );
		echo '<tr><td>' . esc_html( human_time_diff( (int) $snap['time'], time() ) . ' ' . __( 'ago', 'speedlane-cache' ) ) . '<br><small>' . esc_html( wp_date( 'Y-m-d H:i', (int) $snap['time'] ) ) . '</small></td>';
		echo '<td>' . esc_html( $snap['label'] ) . '</td><td>';
		if ( ! $diff ) {
			echo esc_html__( 'Same as now', 'speedlane-cache' );
		} else {
			/* translators: %d: number of settings */
			echo '<details><summary>' . esc_html( sprintf( _n( '%d setting', '%d settings', count( $diff ), 'speedlane-cache' ), count( $diff ) ) ) . '</summary><ul>';
			$n = 0;
			foreach ( $diff as $key => $d ) {
				if ( ++$n > 15 ) {
					/* translators: %d: number of settings not listed */
					echo '<li>' . esc_html( sprintf( __( 'and %d more', 'speedlane-cache' ), count( $diff ) - 15 ) ) . '</li>';
					break;
				}
				$name = isset( $labels[ $key ] ) ? $labels[ $key ] : $key;
				/* translators: 1: setting name, 2: value in the snapshot, 3: value now */
				echo '<li>' . esc_html( sprintf( __( '%1$s: snapshot %2$s, now %3$s', 'speedlane-cache' ), $name, $show( $key, $d['then'] ), $show( $key, $d['now'] ) ) ) . '</li>';
			}
			echo '</ul></details>';
		}
		echo '</td><td>';
		$restore = wp_nonce_url( admin_url( 'admin-post.php?action=slc_snapshot_restore&id=' . rawurlencode( $snap['id'] ) ), 'slc_snapshot_restore' );
		$delete  = wp_nonce_url( admin_url( 'admin-post.php?action=slc_snapshot_delete&id=' . rawurlencode( $snap['id'] ) ), 'slc_snapshot_delete' );
		echo '<a class="button" href="' . esc_url( $restore ) . '" onclick="return confirm(\'' . esc_js( __( 'Put these settings back and clear the cache? Your current settings are saved as a snapshot first.', 'speedlane-cache' ) ) . '\');">' . esc_html__( 'Restore', 'speedlane-cache' ) . '</a> ';
		echo '<a class="button is-danger" href="' . esc_url( $delete ) . '" onclick="return confirm(\'' . esc_js( __( 'Delete this snapshot?', 'speedlane-cache' ) ) . '\');">' . esc_html__( 'Delete', 'speedlane-cache' ) . '</a>';
		echo '</td></tr>';
	}
	echo '</tbody></table></div>';
}
$take = wp_nonce_url( admin_url( 'admin-post.php?action=slc_snapshot_take' ), 'slc_snapshot_take' );
echo '<p><a class="button button-primary" href="' . esc_url( $take ) . '">' . esc_html__( 'Save a snapshot now', 'speedlane-cache' ) . '</a> <small>' . esc_html( sprintf( /* translators: %d: number of snapshots kept */ __( 'The newest %d are kept.', 'speedlane-cache' ), SLC_Snapshots::max() ) ) . '</small></p>';
self::card_close();

self::card_open( __( 'Nginx rules', 'speedlane-cache' ), __( 'Only needed when Nginx serves your site directly (not Apache or LiteSpeed).', 'speedlane-cache' ) );
echo '<p>Nginx cannot read .htaccess. Speedlane makes the equivalent rules for you to paste into the Nginx configuration, with a copy button and a test.</p>';
echo '<p><a class="button" href="' . esc_url( self::page_url( 'nginx' ) ) . '">Open Nginx rules</a></p>';
self::card_close();

self::card_open( __( 'Diagnostic report', 'speedlane-cache' ), __( 'For when something does not work and you need to ask for help.', 'speedlane-cache' ) );
echo '<p>The Debug section can download a report with the environment, status, settings, the current .htaccess block and the debug log. It has an option to hide your domain name, server paths and IP addresses.</p>';
echo '<p><a class="button" href="' . esc_url( self::page_url( 'debug' ) ) . '">Open Debug</a></p>';
self::card_close();

self::card_open( __( 'Command line', 'speedlane-cache' ), __( 'WP-CLI commands for cron jobs and deployments. You do not need them for daily use: everything here can also be done with the buttons in this plugin.', 'speedlane-cache' ) );
echo '<h4 class="slc-howto-title">How to run a command</h4>';
echo '<ol class="slc-howto">';
echo '<li><strong>Open a terminal on your server.</strong> On cPanel hosting: cPanel &rarr; <em>Terminal</em> (if your host offers it). Otherwise connect with SSH: <code>ssh username@your-server</code>. Ask your host if you are not sure which one you have.</li>';
echo '<li><strong>Go to the folder where WordPress is installed</strong> (the folder that contains <code>wp-config.php</code>). Your folder is: <code>' . esc_html( untrailingslashit( ABSPATH ) ) . '</code><br><code>cd ' . esc_html( untrailingslashit( ABSPATH ) ) . '</code></li>';
echo '<li><strong>Check that WP-CLI works:</strong> <code>wp --info</code>. If it says &ldquo;command not found&rdquo;, WP-CLI is not installed for your account: ask your host, or see wp-cli.org. Some hosts need the full path, for example <code>/usr/local/bin/wp</code>.</li>';
echo '<li><strong>Run a Speedlane command</strong>, for example <code>wp speedlane stats</code>. Start with a harmless one like this. The result is printed under the command, and a green &ldquo;Success&rdquo; line means it worked.</li>';
echo '<li><strong>Running it as the wrong user?</strong> If you see &ldquo;YIKES! You appear to be running this as root&rdquo;, run it as the website user instead (or add <code>--allow-root</code> if you know what you are doing). On a server with several sites add <code>--path=/full/path/to/wordpress</code> or <code>--url=https://your-site.com</code> to say which site you mean.</li>';
echo '</ol>';

echo '<h4 class="slc-howto-title">Commands</h4>';
echo '<ul class="slc-cmds">';
$cmds = array(
	array( 'wp speedlane clear', 'Clear all cached pages. Add --page=https://example.com/shop/ for one page (several: separate them with commas), --prefix=/blog/ for everything below a path, or --minified to also delete the minified files.' ),
	array( 'wp speedlane preload', 'Warm the cache now, in the foreground (it follows the preload settings). Add --status to only see where the queue stands.' ),
	array( 'wp speedlane refresh', 'Rebuild the saved pages one by one without clearing them first, so visitors never meet an empty cache. Good right after a deployment. Add --page=... for chosen pages or --cloudflare to purge them at Cloudflare afterwards.' ),
	array( 'wp speedlane stats', 'Show how many pages and files are cached and how much space they use.' ),
	array( 'wp speedlane url-stats', 'Show hits, misses and build times per page. Add --sort=... and --limit=...' ),
	array( 'wp speedlane expire', 'Delete pages that are older than their lifespan (the general one, or the one set in Different lifespan for some pages).' ),
	array( 'wp speedlane cloudflare', 'Purge Cloudflare. Add --page=... for one page.' ),
	array( 'wp speedlane health', 'Run the dashboard health checks and print the result. Add --send to send the alert e-mail now.' ),
	array( 'wp speedlane autoload', 'List the biggest autoloaded options in the database. Add --limit=50 to see more.' ),
);
foreach ( $cmds as $c ) {
	echo '<li><code>' . esc_html( $c[0] ) . '</code><span>' . esc_html( $c[1] ) . '</span></li>';
}
echo '</ul>';

echo '<h4 class="slc-howto-title">Examples</h4>';
echo '<ul class="slc-cmds slc-cmds-examples">';
$examples = array(
	array( 'wp speedlane clear --page=https://example.com/shop/', 'Clear one page after you changed something outside WordPress.' ),
	array( 'wp speedlane clear --prefix=/blog/ --preload', 'Clear everything under /blog/ and warm those pages again.' ),
	array( 'wp speedlane preload --status', 'See whether the preload queue is empty, running or waiting for a quiet server.' ),
	array( 'wp speedlane refresh --cloudflare', 'Run this at the end of a deployment script.' ),
);
foreach ( $examples as $c ) {
	echo '<li><code>' . esc_html( $c[0] ) . '</code><span>' . esc_html( $c[1] ) . '</span></li>';
}
echo '</ul>';

echo '<h4 class="slc-howto-title">Run a command automatically (cron job)</h4>';
echo '<p>In cPanel &rarr; <em>Cron Jobs</em>, add a job and paste a line like this one. It rebuilds your pages every night at 3:00. Change the folder to your WordPress folder shown above:</p>';
echo '<p><code class="slc-block">0 3 * * * cd ' . esc_html( untrailingslashit( ABSPATH ) ) . ' &amp;&amp; wp speedlane refresh &gt; /dev/null 2&gt;&amp;1</code></p>';
echo '<p class="slc-howto-note">If the job does not seem to run, use the full path to WP-CLI (find it with <code>which wp</code>) in place of <code>wp</code>. To check a command by hand first, run it in the terminal without the last part (<code>&gt; /dev/null 2&gt;&amp;1</code>).</p>';
self::card_close();

self::card_open( __( 'Reset settings', 'speedlane-cache' ), __( 'Puts every Speedlane setting back to its default and clears the cache.', 'speedlane-cache' ) );
echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(\'Reset every Speedlane setting to its default?\');">';
echo '<input type="hidden" name="action" value="slc_reset">';
wp_nonce_field( 'slc_reset' );
echo '<button type="submit" class="button is-danger">Reset to defaults</button>';
echo '</form>';
self::card_close();
