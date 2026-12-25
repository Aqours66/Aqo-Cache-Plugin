<?php
/**
 * Guard against the "invisible text" bug class.
 *
 * The Speedlane admin screens are dark. A colour written inside PHP or JS (style="color:..", "#1d2327",
 * element.style.color = ..) is picked for a light page, so it vanishes here. Colours belong in
 * assets/slc-admin.css, as variables on .slc-app, and the PHP/JS only adds a class.
 *
 * Run from the plugin folder:   php tools/check-admin-styles.php
 * Exit code 0 = clean, 1 = problems found (usable in CI).
 */

$root  = dirname( __DIR__ );
$files = array_merge(
	glob( $root . '/includes/views/*.php' ),
	glob( $root . '/assets/slc-*.js' ),
	glob( $root . '/includes/admin/*.php' ),
	array(
		$root . '/includes/class-slc-admin.php',
		$root . '/includes/class-slc-critical.php',
		$root . '/includes/class-slc-unused.php',
		$root . '/includes/class-slc-debug.php',
		$root . '/includes/class-slc-fontscan.php',
		$root . '/includes/class-slc-thirdparty.php',
		$root . '/includes/class-slc-images.php',
	)
);

// Lines that are allowed on purpose (not on the dark admin screens).
$allowed = array(
	'f0b849',      // "safe mode" label in the WordPress admin bar (the bar is dark on every screen).
	'slc-toast',   // The small toast shown on the public site after a purge.
);

$problems = 0;
foreach ( $files as $file ) {
	if ( ! is_file( $file ) ) {
		continue;
	}
	foreach ( file( $file ) as $n => $line ) {
		foreach ( $allowed as $ok ) {
			if ( false !== strpos( $line, $ok ) ) {
				continue 2;
			}
		}
		$why = '';
		if ( preg_match( '/style\s*=\s*\\\\?"[^"]*(color|background)\s*:/i', $line ) ) {
			$why = 'inline style with a colour/background';
		} elseif ( preg_match( '/\.style\.(color|background\w*)\s*=/', $line ) ) {
			$why = 'script sets a colour (toggle a class instead)';
		} elseif ( preg_match( '/#[0-9a-fA-F]{6}\b|\brgba?\s*\(/', $line ) && ! preg_match( '/^\s*(\/\/|\*|\/\*)/', $line ) ) {
			$why = 'hard-coded colour value';
		}
		if ( '' !== $why ) {
			++$problems;
			printf( "%s:%d  %s\n    %s\n", str_replace( $root . '/', '', $file ), $n + 1, $why, trim( substr( $line, 0, 160 ) ) );
		}
	}
}

echo $problems ? "\n$problems problem(s). Move the colour into assets/slc-admin.css and use a class.\n" : "OK: no hard-coded colours in the admin views or scripts.\n";
exit( $problems ? 1 : 0 );
