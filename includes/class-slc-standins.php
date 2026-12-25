<?php
defined( 'ABSPATH' ) || exit;

/**
 * Finds functions the unit-tested classes call that the tests have no stand-in for. Reads code, runs none of it.
 * Used by the Test tab and by tests/StandinsTest.php.
 */
class SLC_Standins {

	/** The files that define the stand-ins. */
	const FILES = array( 'tests/bootstrap.php', 'tests/wp-stubs.php' );

	private static function root() {
		return dirname( __DIR__ ) . '/';
	}

	public static function available() {
		return function_exists( 'token_get_all' ) && is_readable( self::root() . 'tests/bootstrap.php' );
	}

	/** The code of a file without spaces and comments. */
	private static function tokens( $source ) {
		return array_values(
			array_filter(
				token_get_all( $source ),
				function ( $t ) {
					return ! is_array( $t ) || ! in_array( $t[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true );
				}
			)
		);
	}

	/** Names (lower case) of the functions the stand-in files define. */
	private static function defined_names() {
		$out = array();
		foreach ( self::FILES as $file ) {
			if ( ! is_readable( self::root() . $file ) ) {
				continue;
			}
			$t = self::tokens( (string) file_get_contents( self::root() . $file ) );
			foreach ( $t as $i => $token ) {
				if ( is_array( $token ) && T_FUNCTION === $token[0] && isset( $t[ $i + 1 ] ) && is_array( $t[ $i + 1 ] ) ) {
					$out[ strtolower( $t[ $i + 1 ][1] ) ] = true;
				}
			}
		}
		return $out;
	}

	/** Names (lower case) of the plain functions a piece of code calls: no methods, no "new", no definitions. */
	public static function calls( $source ) {
		$t    = self::tokens( (string) $source );
		$skip = array( T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW );
		if ( defined( 'T_NULLSAFE_OBJECT_OPERATOR' ) ) {
			$skip[] = T_NULLSAFE_OBJECT_OPERATOR;
		}
		$names = array( T_STRING );
		if ( defined( 'T_NAME_FULLY_QUALIFIED' ) ) {
			$names[] = T_NAME_FULLY_QUALIFIED; // PHP 8 reads "\name" as one token.
		}
		$out = array();
		foreach ( $t as $i => $token ) {
			if ( ! is_array( $token ) || ! in_array( $token[0], $names, true ) || ! isset( $t[ $i + 1 ] ) || '(' !== $t[ $i + 1 ] ) {
				continue;
			}
			$before = $i ? $t[ $i - 1 ] : null;
			if ( is_array( $before ) && T_NS_SEPARATOR === $before[0] ) {
				$before = $i > 1 ? $t[ $i - 2 ] : null; // PHP 7 reads "new \Name" as three tokens.
			}
			if ( is_array( $before ) && in_array( $before[0], $skip, true ) ) {
				continue;
			}
			$out[ strtolower( ltrim( $token[1], '\\' ) ) ] = true;
		}
		return array_keys( $out );
	}

	/** array( 'classes' => names checked, 'missing' => function => list of classes that call it ). */
	public static function scan() {
		$classes = array();
		foreach ( (array) glob( self::root() . 'tests/*.php' ) as $file ) {
			preg_match_all( '/\bSLC_([A-Za-z_]+)(?=::|\')/', (string) file_get_contents( $file ), $m );
			foreach ( $m[1] as $name ) {
				$classes[ strtolower( str_replace( '_', '-', $name ) ) ] = 'SLC_' . $name;
			}
		}
		$have    = self::defined_names();
		$missing = array();
		$checked = array();
		foreach ( $classes as $slug => $class ) {
			$main = self::root() . 'includes/class-slc-' . $slug . '.php';
			if ( ! is_file( $main ) ) {
				continue;
			}
			$checked[] = $class;
			foreach ( array_merge( array( $main ), (array) glob( self::root() . 'includes/*/trait-slc-' . $slug . '-*.php' ) ) as $file ) {
				$source = (string) file_get_contents( $file );
				foreach ( self::calls( $source ) as $name ) {
					if ( isset( $have[ $name ] ) || ( function_exists( $name ) && ( new ReflectionFunction( $name ) )->isInternal() ) ) {
						continue;
					}
					// The code asks first whether the function is there, so its absence is handled.
					if ( preg_match( '/function_exists\(\s*[\'"]' . preg_quote( $name, '/' ) . '[\'"]/i', $source ) ) {
						continue;
					}
					$missing[ $name ][ $class ] = $class;
				}
			}
		}
		ksort( $missing );
		sort( $checked );
		return array( 'classes' => $checked, 'missing' => array_map( 'array_values', $missing ) );
	}
}
