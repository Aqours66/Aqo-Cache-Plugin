<?php
/**
 * Real HTTP requests to admin-ajax.php for every AJAX action found in the source.
 * Usage: php permissions.php <site-url> <plugin-dir> <post-id>
 */
list( , $site, $plugin, $post ) = $argv;

// Which nonce each action expects. A new action fails the check until it is listed here.
$nonces = array(
	'slc_clear_post' => "slc_clear_post_$post",
	'slc_img_'       => 'slc_img',
	'slc_unused_'    => 'slc_critical',
	'slc_css_'       => 'slc_critical',
	'slc_critical_'  => 'slc_critical',
);

$actions = array();
$fail    = 0;
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $plugin, FilesystemIterator::SKIP_DOTS ) ) as $f ) {
	$path = $f->getPathname();
	if ( '.php' !== substr( $path, -4 ) || preg_match( '#/(tests|tools|vendor)/#', substr( $path, strlen( $plugin ) ) ) && false === strpos( $path, '/includes/tests/' ) ) {
		continue;
	}
	if ( preg_match_all( '/add_action\(\s*[\'"]wp_ajax_([^\'"]*)[\'"]\s*([.,])/', file_get_contents( $path ), $m, PREG_SET_ORDER ) ) {
		foreach ( $m as $hit ) {
			// Reviewed: public on purpose (fresh nonces for cached pages). Checked separately below.
			if ( 'nopriv_slc_nonces' === $hit[1] && ',' === $hit[2] ) {
				continue;
			}
			if ( '.' === $hit[2] || 0 === strpos( $hit[1], 'nopriv_' ) ) {
				echo "FAIL $path: dynamic or logged-out AJAX action '{$hit[1]}', review it\n";
				++$fail;
				continue;
			}
			$actions[ $hit[1] ] = true;
		}
	}
}

function request( $url, $jar, $fields ) {
	$c = curl_init( $url );
	curl_setopt_array( $c, array( CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar, CURLOPT_POSTFIELDS => http_build_query( $fields ) ) );
	$body = curl_exec( $c );
	$code = curl_getinfo( $c, CURLINFO_HTTP_CODE );
	curl_close( $c );
	return array( $code, trim( (string) $body ) );
}

$jars = array( 'logged out' => tempnam( sys_get_temp_dir(), 'slc' ) );
foreach ( array( 'subscriber', 'editor', 'admin' ) as $user ) {
	$jars[ $user ] = tempnam( sys_get_temp_dir(), 'slc' );
	request( "$site/wp-login.php", $jars[ $user ], array( 'log' => $user, 'pwd' => 'pw', 'testcookie' => 1 ) );
}
$ajax  = "$site/wp-admin/admin-ajax.php";
$nonce = function ( $user, $for ) use ( $ajax, $jars ) {
	list( $code, $body ) = request( $ajax, $jars[ $user ], array( 'action' => 'slc_rc_nonce', 'for' => $for ) );
	if ( 200 !== $code || ! preg_match( '/^[0-9a-f]{10}$/', $body ) ) {
		fwrite( STDERR, "FAIL: could not log in as $user\n" );
		exit( 1 );
	}
	return $body;
};

foreach ( array_keys( $actions ) as $action ) {
	$for = null;
	foreach ( $nonces as $prefix => $name ) {
		if ( 0 === strpos( $action, $prefix ) ) {
			$for = $name;
		}
	}
	if ( null === $for ) {
		echo "FAIL $action: new action, add its nonce to permissions.php\n";
		++$fail;
		continue;
	}
	$base = array( 'action' => $action, 'post' => $post );
	// Editors may edit the test post, so clearing its cache is allowed for them by design.
	$low  = 'slc_clear_post' === $action ? array( 'subscriber' ) : array( 'subscriber', 'editor' );
	$bad  = array();

	list( $code ) = request( $ajax, $jars['logged out'], $base );
	if ( ! in_array( $code, array( 400, 403 ), true ) ) {
		$bad[] = "logged out got $code";
	}
	foreach ( $low as $user ) {
		// With a VALID nonce, so only the capability check can stop them.
		list( $code ) = request( $ajax, $jars[ $user ], $base + array( 'nonce' => $nonce( $user, $for ) ) );
		if ( 403 !== $code ) {
			$bad[] = "$user got $code";
		}
	}
	list( $code, $body ) = request( $ajax, $jars['admin'], $base + array( 'nonce' => 'wrong' ) );
	if ( 403 !== $code || '-1' !== $body ) {
		$bad[] = "admin with a bad nonce got $code";
	}
	// Control: proves the action exists and the refusals above mean something.
	list( $code, $body ) = request( $ajax, $jars['admin'], $base + array( 'nonce' => $nonce( 'admin', $for ) ) );
	if ( 403 === $code || in_array( $body, array( '0', '-1', '' ), true ) || $code >= 500 ) {
		$bad[] = "admin with a good nonce got $code";
	}
	echo ( $bad ? 'FAIL' : 'ok  ' ) . " $action " . implode( '; ', $bad ) . "\n";
	$fail += $bad ? 1 : 0;
}
// The public nonce action must never sign a name that no page has used.
list( $code, $body ) = request( "$ajax?a[]=slc_rc_unlisted", $jars['logged out'], array( 'action' => 'slc_nonces' ) );
$bad   = ! in_array( $code, array( 200, 403 ), true ) || false !== strpos( $body, 'slc_rc_unlisted' );
$fail += $bad ? 1 : 0;
echo ( $bad ? 'FAIL' : 'ok  ' ) . " slc_nonces refuses unlisted names\n";

echo count( $actions ) . " actions, $fail problem(s)\n";
exit( $fail || ! $actions ? 1 : 0 );
