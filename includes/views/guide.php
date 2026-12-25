<?php
/**
 * Speedlane admin view "guide": the Test > How it works tab.
 *
 * Runs inside SLC_Admin (see SLC_Admin::view()), so self::card_open() and friends are available. Variables: none.
 * The content is in includes/data/guide.php (an array of sections). This file only draws it.
 * Sections written in plain words ('level' => 'simple') come first. The Simple view shows only those;
 * the Advanced view shows them and then the technical sections.
 *
 * Colours: never write a colour or a style="" attribute in a view. Add a class to assets/slc-admin.css instead.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$slc_sections = (array) self::data( 'guide' );
$slc_simple   = 'simple' === self::ui_mode();
$slc_plain    = array();
$slc_tech     = array();
foreach ( $slc_sections as $slc_section ) {
	if ( isset( $slc_section['level'] ) && 'simple' === $slc_section['level'] ) {
		$slc_plain[] = $slc_section;
	} else {
		$slc_tech[] = $slc_section;
	}
}
$slc_shown = $slc_simple ? $slc_plain : array_merge( $slc_plain, $slc_tech );

// Text with two tiny marks: `code` and **bold**. Everything else is escaped.
$slc_ink = static function ( $text ) {
	$html = esc_html( (string) $text );
	$code = preg_replace( '/`([^`]+)`/', '<code>$1</code>', $html );
	$html = null === $code ? $html : $code;
	$bold = preg_replace( '/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $html );
	return null === $bold ? $html : $bold;
};

// A table cell. [low], [mid] or [high] at the start draws a small risk pill; anything else is plain text.
$slc_cell = static function ( $cell ) use ( $slc_ink ) {
	$risk = array(
		'low'  => array( 'ok', __( 'Low', 'speedlane-cache' ) ),
		'mid'  => array( 'warn', __( 'Medium', 'speedlane-cache' ) ),
		'high' => array( 'bad', __( 'Higher', 'speedlane-cache' ) ),
	);
	if ( 1 === preg_match( '/^\[(low|mid|high)\]\s*(.*)$/s', (string) $cell, $m ) ) {
		return '<span class="slc-pill is-' . esc_attr( $risk[ $m[1] ][0] ) . '"><span class="slc-dot" aria-hidden="true"></span>' . esc_html( $risk[ $m[1] ][1] ) . '</span>' . ( '' !== $m[2] ? ' ' . $slc_ink( $m[2] ) : '' );
	}
	return $slc_ink( $cell );
};

$slc_render = null;
$slc_render = static function ( array $blocks ) use ( &$slc_render, $slc_ink, $slc_cell ) {
	foreach ( $blocks as $block ) {
		$kind = $block[0];
		if ( 'p' === $kind ) {
			$slc_why = 0 === strpos( (string) $block[1], '**Why' ) ? ' slc-gwhy' : ''; // A "Why" line is drawn as a callout.
			echo '<p class="slc-guide-p' . $slc_why . '">' . $slc_ink( $block[1] ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in $slc_ink.
		} elseif ( 'h' === $kind ) {
			echo '<h4 class="slc-howto-title">' . esc_html( $block[1] ) . '</h4>';
		} elseif ( 'note' === $kind ) {
			echo '<p class="slc-note slc-guide-note">' . $slc_ink( $block[1] ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput
		} elseif ( 'list' === $kind || 'steps' === $kind ) {
			// Each row has the term on the left and its text on the right; steps are numbered.
			echo 'list' === $kind ? '<ul class="slc-guide-list slc-gl">' : '<ol class="slc-guide-list slc-gl slc-gsteps">';
			foreach ( $block[1] as $row ) {
				if ( '' !== $row[0] ) {
					echo '<li><strong class="slc-gl-t">' . $slc_ink( $row[0] ) . '</strong> <span class="slc-gl-d">' . $slc_ink( $row[1] ) . '</span></li>'; // phpcs:ignore WordPress.Security.EscapeOutput
				} else {
					echo '<li class="is-plain"><span class="slc-gl-d">' . $slc_ink( $row[1] ) . '</span></li>'; // phpcs:ignore WordPress.Security.EscapeOutput
				}
			}
			echo 'list' === $kind ? '</ul>' : '</ol>';
		} elseif ( 'table' === $kind ) {
			echo '<div class="slc-guide-table"><table class="slc-table"><thead><tr>';
			foreach ( $block[1] as $head ) {
				echo '<th>' . $slc_ink( $head ) . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput
			}
			echo '</tr></thead><tbody>';
			foreach ( $block[2] as $row ) {
				echo '<tr>';
				foreach ( $row as $i => $cell ) {
					echo '<' . ( 0 === $i ? 'th scope="row" class="slc-guide-key"' : 'td' ) . '>' . $slc_cell( $cell ) . '</' . ( 0 === $i ? 'th' : 'td' ) . '>'; // phpcs:ignore WordPress.Security.EscapeOutput
				}
				echo '</tr>';
			}
			echo '</tbody></table></div>';
		} elseif ( 'flow' === $kind ) {
			echo '<ol class="slc-flow">';
			foreach ( $block[1] as $step ) {
				$tone = isset( $step[2] ) ? preg_replace( '/[^a-z]/', '', (string) $step[2] ) : '';
				echo '<li class="slc-flow-step' . ( '' !== $tone ? ' is-' . esc_attr( $tone ) : '' ) . '"><strong>' . $slc_ink( $step[0] ) . '</strong><span>' . $slc_ink( $step[1] ) . '</span></li>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in $slc_ink.
			}
			echo '</ol>';
		} elseif ( 'code' === $kind ) {
			echo '<figure class="slc-guide-code"><figcaption><code>' . esc_html( $block[1] ) . '</code><span>' . esc_html( $block[2] ) . '</span></figcaption><pre>' . esc_html( $block[3] ) . '</pre></figure>';
		} elseif ( 'pre' === $kind ) {
			echo '<pre class="slc-pre-log slc-guide-pre">' . esc_html( $block[1] ) . '</pre>';
		} elseif ( 'fold' === $kind ) {
			echo '<details class="slc-proof"><summary>' . esc_html( $block[1] ) . '</summary>';
			$slc_render( $block[2] );
			echo '</details>';
		}
	}
};

// ---- Search box: live results in a dropdown, like the settings search (assets/slc-admin.js).
echo '<div class="slc-search slc-guide-searchbar" role="search"><label class="screen-reader-text" for="slc-guide-q">' . esc_html__( 'Search this guide', 'speedlane-cache' ) . '</label>';
echo '<input type="search" id="slc-guide-q" class="slc-search-input" data-gsearch autocomplete="off" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="slc-guide-list" placeholder="' . esc_attr__( 'Search this guide, for example “logged-in”, “mobile”, “cookie” or “HIT”', 'speedlane-cache' ) . '"';
echo ' data-t-found="' . esc_attr__( '{n} results', 'speedlane-cache' ) . '" data-t-partial="' . esc_attr__( 'No exact match. {n} results match some of your words.', 'speedlane-cache' ) . '">';
echo '<ul id="slc-guide-list" class="slc-search-list" role="listbox" data-gsearch-list hidden></ul>';
echo '<p class="screen-reader-text" data-gsearch-status role="status" aria-live="polite"></p>';
echo '<p class="slc-search-none" data-gsearch-none hidden>' . esc_html__( 'Nothing found. Try a simpler word, such as “cookie”, “phone” or “purge”.', 'speedlane-cache' );
if ( $slc_simple && $slc_tech ) {
	echo ' <a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=slc_ui_mode&mode=advanced&tab=test' ), 'slc_ui_mode' ) ) . '">' . esc_html__( 'Search the technical details too', 'speedlane-cache' ) . '</a>';
}
echo '</p></div>';

// ---- Start here: what the plugin does, then how to check it.
echo '<div class="slc-guide-start">';
self::card_open( __( 'Start here', 'speedlane-cache' ), __( 'What Speedlane does, and how to check that it works.', 'speedlane-cache' ) );
?>
<ol class="slc-howto">
	<li><?php esc_html_e( 'Speedlane saves a ready-made copy of each page, so visitors get it at once and WordPress does not have to build it again.', 'speedlane-cache' ); ?></li>
	<li><?php esc_html_e( 'When you edit something it clears the copies that are now wrong, and makes them again in the background.', 'speedlane-cache' ); ?></li>
	<li><?php esc_html_e( 'Extra speed-ups (smaller files, lazy images, WebP) are optional. Switch them on one at a time and look at your pages after each one.', 'speedlane-cache' ); ?></li>
	<li><?php esc_html_e( 'To check everything, open your site in a private window, press "Run all tests" on the Feature tests tab, fix anything marked Failed and look at anything marked Check.', 'speedlane-cache' ); ?></li>
</ol>
<?php
self::card_close();
echo '</div>';

if ( $slc_simple && $slc_tech ) {
	$slc_adv = wp_nonce_url( admin_url( 'admin-post.php?action=slc_ui_mode&mode=advanced&tab=test' ), 'slc_ui_mode' );
	echo '<p class="slc-note slc-guide-note slc-guide-modenote">' . esc_html__( 'The technical sections (files, hooks, code) are hidden in the Simple view.', 'speedlane-cache' ) . ' <a href="' . esc_url( $slc_adv ) . '">' . esc_html__( 'Show the technical details', 'speedlane-cache' ) . '</a></p>';
}

// ---- Table of contents. With both kinds of section on show, the chips are grouped under two small labels.
$slc_chips = static function ( array $list ) {
	foreach ( $list as $slc_section ) {
		echo '<a class="slc-guide-chip" href="#slc-guide-' . esc_attr( $slc_section['id'] ) . '">' . esc_html( $slc_section['title'] ) . '</a>';
	}
};
echo '<nav class="slc-guide-nav" aria-label="' . esc_attr__( 'Sections of this guide', 'speedlane-cache' ) . '">';
if ( ! $slc_simple && $slc_plain && $slc_tech ) {
	echo '<span class="slc-guide-navlabel">' . esc_html__( 'In plain words', 'speedlane-cache' ) . '</span>';
	$slc_chips( $slc_plain );
	echo '<span class="slc-guide-navlabel">' . esc_html__( 'Technical details', 'speedlane-cache' ) . '</span>';
	$slc_chips( $slc_tech );
} else {
	$slc_chips( $slc_shown );
}
echo '</nav>';

// Splits a section at its numbered headings ("6. How it keeps pages correct"): the blocks before the first one, then one entry per part.
$slc_parts = static function ( array $blocks ) {
	$out = array( 'intro' => array(), 'parts' => array() );
	$cur = null;
	foreach ( $blocks as $block ) {
		if ( 'h' === $block[0] && 1 === preg_match( '/^(\d+)\.\s+(.+)$/', (string) $block[1], $m ) ) {
			$out['parts'][] = array( 'no' => (int) $m[1], 'title' => $m[2], 'blocks' => array() );
			$cur            = count( $out['parts'] ) - 1;
			continue;
		}
		if ( null === $cur ) {
			$out['intro'][] = $block;
		} else {
			$out['parts'][ $cur ]['blocks'][] = $block;
		}
	}
	return $out;
};

// ---- Every section is one card. Parts can be folded.
foreach ( $slc_shown as $slc_section ) {
	echo '<div class="slc-guide-sec" id="slc-guide-' . esc_attr( $slc_section['id'] ) . '">';
	self::card_open( $slc_section['title'], $slc_section['desc'] );
	echo '<div class="slc-explain slc-guide">';
	$slc_split = $slc_parts( $slc_section['blocks'] );
	if ( count( $slc_split['parts'] ) >= 6 ) {
		// A long script: a contents grid, then every numbered part as a fold-out.
		$slc_render( $slc_split['intro'] );
		$slc_pid = static function ( $no ) use ( $slc_section ) {
			return 'slc-part-' . preg_replace( '/[^a-z0-9_-]/i', '', (string) $slc_section['id'] ) . '-' . (int) $no;
		};
		echo '<nav class="slc-gparts" aria-label="' . esc_attr__( 'Parts of this script', 'speedlane-cache' ) . '">';
		foreach ( $slc_split['parts'] as $slc_part ) {
			echo '<a class="slc-gparts-link" href="#' . esc_attr( $slc_pid( $slc_part['no'] ) ) . '"><span class="slc-gparts-no">' . (int) $slc_part['no'] . '</span><span>' . esc_html( $slc_part['title'] ) . '</span></a>';
		}
		echo '</nav>';
		echo '<div class="slc-gparts-bar"><button type="button" class="button button-small" data-gparts="open">' . esc_html__( 'Open all parts', 'speedlane-cache' ) . '</button><button type="button" class="button button-small" data-gparts="close">' . esc_html__( 'Close all parts', 'speedlane-cache' ) . '</button></div>';
		foreach ( $slc_split['parts'] as $slc_i => $slc_part ) {
			echo '<details class="slc-gpart" id="' . esc_attr( $slc_pid( $slc_part['no'] ) ) . '"' . ( 0 === $slc_i ? ' open' : '' ) . '><summary><span class="slc-gpart-no">' . (int) $slc_part['no'] . '</span><h4 class="slc-howto-title">' . esc_html( $slc_part['title'] ) . '</h4></summary><div class="slc-gpart-body">';
			$slc_render( $slc_part['blocks'] );
			echo '</div></details>';
		}
	} else {
		$slc_render( $slc_section['blocks'] );
	}
	echo '</div>';
	self::card_close();
	echo '</div>';
}
