<?php
defined( 'ABSPATH' ) || exit;

/** SLC_Page_Exclude lives in includes/class-slc-page-exclude.php. */
function slc_load_class( $class ) {
	if ( 0 !== strpos( $class, 'SLC_' ) ) {
		return;
	}
	$file = __DIR__ . '/class-slc-' . strtolower( str_replace( '_', '-', substr( $class, 4 ) ) ) . '.php';
	if ( is_file( $file ) ) {
		require_once $file;
	}
}

/**
 * Read every class now. Used before an update replaces the plugin's files: a class read for the first time after
 * that would be missing, or from the new version while the rest is from the old one.
 * Hooked on a filter, so it hands the value on unchanged.
 */
function slc_load_all_classes( $value = null ) {
	foreach ( (array) glob( __DIR__ . '/class-slc-*.php' ) as $file ) {
		require_once $file;
	}
	return $value;
}
