<?php
/**
 * Lists every option, transient, meta key and cron hook the plugin's code writes, as JSON.
 * A name it cannot work out is an error, so nothing is skipped silently.
 * Usage: php find-keys.php <plugin-dir>
 */
$root  = $argv[1];
$calls = array( // function => array( kind, position of the name argument )
	'add_option' => array( 'option', 0 ), 'update_option' => array( 'option', 0 ), 'set_transient' => array( 'transient', 0 ),
	'add_user_meta' => array( 'usermeta', 1 ), 'update_user_meta' => array( 'usermeta', 1 ),
	'add_post_meta' => array( 'postmeta', 1 ), 'update_post_meta' => array( 'postmeta', 1 ),
	'wp_schedule_event' => array( 'cron', 2 ), 'wp_schedule_single_event' => array( 'cron', 1 ),
);

$files = array( "$root/speedlane-cache.php" );
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( "$root/includes", FilesystemIterator::SKIP_DOTS ) ) as $f ) {
	if ( '.php' === substr( $f->getPathname(), -4 ) ) {
		$files[] = $f->getPathname();
	}
}

// Class constants, plus which class uses which trait (self:: inside a trait).
$consts = $traits = $code = array();
foreach ( $files as $file ) {
	$src = file_get_contents( $file );
	$t   = array_values( array_filter( token_get_all( $src ), function ( $x ) {
		return ! is_array( $x ) || ! in_array( $x[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true );
	} ) );
	$code[ $file ] = $t;
	if ( preg_match( '/^\s*(?:final\s+|abstract\s+)?(class|trait)\s+(\w+)/m', $src, $m ) ) {
		preg_match_all( '/const\s+(\w+)\s*=\s*\'([^\']*)\'/', $src, $c, PREG_SET_ORDER );
		foreach ( $c as $x ) {
			$consts[ $m[2] ][ $x[1] ] = $x[2];
		}
		preg_match_all( '/^\s+use\s+(SLC_[\w\s,]+?)\s*[;{]/m', $src, $u );
		foreach ( $u[1] as $list ) {
			foreach ( preg_split( '/\s*,\s*/', $list ) as $trait ) {
				$traits[ $trait ] = $m[2];
			}
		}
	}
}

function text( $x ) {
	return is_array( $x ) ? $x[1] : $x;
}
/** Tokens from $i up to a top-level "," ")" or ";". */
function expr( $t, $i ) {
	$depth = 0;
	$out   = array();
	for ( ; $i < count( $t ); $i++ ) {
		$s = text( $t[ $i ] );
		if ( 0 === $depth && in_array( $s, array( ',', ')', ';' ), true ) ) {
			break;
		}
		$depth += in_array( $s, array( '(', '[' ), true ) ? 1 : ( in_array( $s, array( ')', ']' ), true ) ? -1 : 0 );
		$out[]  = $t[ $i ];
	}
	return array( $out, $i );
}
/** array( name, is_prefix ) or null. */
function resolve( $e, $t, $at, $class, $consts, $depth = 0 ) {
	if ( ! $e || $depth > 3 ) {
		return null;
	}
	if ( is_array( $e[0] ) && T_CONSTANT_ENCAPSED_STRING === $e[0][0] ) {
		$name = substr( $e[0][1], 1, -1 );
		$used = 1;
	} elseif ( isset( $e[1], $e[2] ) && T_DOUBLE_COLON === ( is_array( $e[1] ) ? $e[1][0] : 0 ) ) {
		$owner = in_array( text( $e[0] ), array( 'self', 'static' ), true ) ? $class : text( $e[0] );
		$name  = $consts[ $owner ][ text( $e[2] ) ] ?? null;
		$used  = 3;
	} elseif ( is_array( $e[0] ) && T_VARIABLE === $e[0][0] ) {
		// The closest earlier "$var = ...;" in the same function.
		for ( $j = $at - 1; $j > 0; $j-- ) {
			if ( is_array( $t[ $j ] ) && T_FUNCTION === $t[ $j ][0] ) {
				return null;
			}
			if ( text( $t[ $j ] ) === $e[0][1] && '=' === text( $t[ $j + 1 ] ) ) {
				list( $rhs ) = expr( $t, $j + 2 );
				$found       = resolve( $rhs, $t, $j, $class, $consts, $depth + 1 );
				return $found ? array( $found[0], $found[1] || count( $e ) > 1 ) : null;
			}
		}
		return null;
	} else {
		return null;
	}
	return null === $name ? null : array( $name, count( $e ) > $used );
}

// Names built in loops, checked by hand. "file fn($var)" => names (rcprobe marks a variable suffix).
$reviewed = array(
	'class-slc-guard.php:allow set_transient($name)'  => array( 'slc_gr_rcprobe' ),
	'class-slc-guard.php set_transient($name)'        => array( 'slc_g_rcprobe' ),
	'trait-slc-tests-wordpress.php:guard_auto update_option($name)' => array(), // Puts back SLC_Guard options, listed where they are first written.
);

$keys = $unknown = array();
foreach ( $code as $file => $t ) {
	$class = $method = '';
	foreach ( $t as $i => $x ) {
		if ( is_array( $x ) && in_array( $x[0], array( T_CLASS, T_TRAIT ), true ) && is_array( $t[ $i + 1 ] ) ) {
			$class = $traits[ $t[ $i + 1 ][1] ] ?? $t[ $i + 1 ][1];
		}
		if ( is_array( $x ) && T_FUNCTION === $x[0] && is_array( $t[ $i + 1 ] ) ) {
			$method = $t[ $i + 1 ][1];
		}
		$fn = is_array( $x ) ? ltrim( $x[1], '\\' ) : '';
		if ( ! isset( $calls[ $fn ] ) || '(' !== text( $t[ $i + 1 ] ) ) {
			continue;
		}
		list( $kind, $pos ) = $calls[ $fn ];
		$j = $i + 2;
		for ( $n = 0; $n <= $pos; $n++ ) {
			list( $arg, $end ) = expr( $t, $j );
			$j = $end + 1;
		}
		$found = resolve( $arg, $t, $i, $class, $consts );
		if ( $found ) {
			$keys[ $kind ][ $found[0] . ( $found[1] ? 'rcprobe' : '' ) ] = true;
			continue;
		}
		$expr  = implode( '', array_map( 'text', $arg ) );
		$known = $reviewed[ basename( $file ) . ":$method $fn($expr)" ] ?? $reviewed[ basename( $file ) . " $fn($expr)" ] ?? null;
		if ( null === $known ) {
			$unknown[] = substr( $file, strlen( $root ) + 1 ) . ":{$x[2]} $fn($expr)";
			continue;
		}
		foreach ( $known as $name ) {
			$keys[ $kind ][ $name ] = true;
		}
	}
}
// A variable suffix with a fixed set of values: check the real names instead of a probe.
if ( isset( $keys['transient']['slc_imw_rcprobe'] ) ) {
	unset( $keys['transient']['slc_imw_rcprobe'] );
	$keys['transient']['slc_imw_webp'] = $keys['transient']['slc_imw_avif'] = true;
}
echo json_encode( array( 'keys' => array_map( 'array_keys', $keys ), 'unknown' => $unknown ), JSON_PRETTY_PRINT ) . "\n";
