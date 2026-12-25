<?php
// Minifies every non-.min script of a WordPress copy. Usage: php minifier.php <wordpress-dir> <out-dir>
list( , $wp, $out ) = $argv;
define( 'ABSPATH', $wp . '/' );
require dirname( __DIR__, 2 ) . '/includes/class-slc-jsmin.php';

$pairs = array();
$left  = 0;
foreach ( array( 'wp-includes', 'wp-admin' ) as $top ) {
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( "$wp/$top", FilesystemIterator::SKIP_DOTS ) ) as $f ) {
		$path = $f->getPathname();
		if ( '.js' !== substr( $path, -3 ) || '.min.js' === substr( $path, -7 ) ) {
			continue;
		}
		$min = SLC_JS_Minifier::minify( file_get_contents( $path ) );
		if ( null === $min ) {
			++$left; // Safe: the plugin serves the original.
			echo 'left alone: ' . substr( $path, strlen( $wp ) + 1 ) . "\n";
			continue;
		}
		$to = $out . '/' . count( $pairs ) . '.js';
		file_put_contents( $to, $min );
		$pairs[] = array( $path, $to );
	}
}
file_put_contents( "$out/pairs.json", json_encode( $pairs ) );
echo count( $pairs ) . " minified, $left left alone\n";
