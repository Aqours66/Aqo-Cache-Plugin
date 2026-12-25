<?php
use PHPUnit\Framework\TestCase;

/**
 * Base class: every test starts with an empty cache folder, no saved options, default settings and a
 * blank request.
 */
abstract class SLC_TestCase extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['slc_options']    = array();
		$GLOBALS['slc_transients'] = array();
		$GLOBALS['slc_http']       = array( 'status' => 200, 'calls' => 0 );
		$_SERVER                   = array( 'HTTP_HOST' => 'example.test', 'REQUEST_URI' => '/', 'QUERY_STRING' => '', 'DOCUMENT_ROOT' => rtrim( ABSPATH, '/' ) );
		$_COOKIE                   = array();
		$GLOBALS['slc_throw_in_build'] = false;
		foreach ( array( 'slc_hooks', 'slc_posts', 'slc_is', 'slc_dequeued', 'slc_requests', 'slc_replies', 'slc_meta', 'slc_filters', 'slc_scheduled', 'slc_can', 'slc_user' ) as $name ) {
			$GLOBALS[ $name ] = array();
		}
		slc_test_rmdir( rtrim( ABSPATH, '/' ) ); // The whole fake site, so the root .htaccess does not leak between tests.
		mkdir( WP_CONTENT_DIR, 0777, true );
		SLC_Settings::override( array() );
		SLC_Cache::reset_runtime();
		$this->reset_cache_statics();
		SLC_Cache::ensure_dirs();
	}

	protected function tearDown(): void {
		SLC_Settings::override( array() );
		parent::tearDown();
	}

	/** Change settings for this test only. */
	protected function settings( array $over ) {
		SLC_Settings::override( $over );
		SLC_Cache::reset_runtime();
		$this->reset_cache_statics();
	}

	/** Statics SLC_Cache keeps for the length of a request. */
	private function reset_cache_statics() {
		$ref = new ReflectionClass( 'SLC_Cache' );
		foreach ( array( 'life_rules' => null ) as $name => $value ) {
			if ( $ref->hasProperty( $name ) ) {
				$p = $ref->getProperty( $name );
				$p->setAccessible( true );
				$p->setValue( null, $value );
			}
		}
	}

	/** Put a class's static properties back, so one "request" does not carry into the next test. */
	protected function reset_statics( $class, array $values ) {
		$ref = new ReflectionClass( $class );
		foreach ( $values as $name => $value ) {
			$p = $ref->getProperty( $name );
			$p->setAccessible( true );
			$p->setValue( null, $value );
		}
	}

	protected function static_value( $class, $name ) {
		$p = ( new ReflectionClass( $class ) )->getProperty( $name );
		$p->setAccessible( true );
		return $p->getValue();
	}

	/** A post in the fake database. */
	protected function fake_post( $id, array $over = array() ) {
		$GLOBALS['slc_posts'][ $id ] = (object) array_merge(
			array(
				'ID'          => $id,
				'post_type'   => 'post',
				'post_status' => 'publish',
				'post_parent' => 0,
				'post_author' => 1,
				'post_date'   => '2026-03-05 10:00:00',
				'link'        => 'http://example.test/post-' . $id . '/',
			),
			$over
		);
		return $GLOBALS['slc_posts'][ $id ];
	}

	/** Call a private static method. */
	protected function call_private( $class, $method, array $args = array() ) {
		$m = new ReflectionMethod( $class, $method );
		$m->setAccessible( true );
		return $m->invokeArgs( null, $args );
	}

	/** Save a page file the way the plugin names it, and (optionally) back-date it. */
	protected function make_page( $host, $path, $suffix = '', $age = 0, $html = null ) {
		$file = SLC_Cache::file_for( $host, $path, $suffix );
		wp_mkdir_p( dirname( $file ) );
		file_put_contents( $file, null === $html ? '<html><body>' . $path . $suffix . '</body></html>' : $html );
		if ( $age ) {
			touch( $file, time() - $age );
		}
		return $file;
	}

	/** Paths of every file below $dir, relative to it, sorted. */
	protected function tree( $dir ) {
		$out = array();
		if ( ! is_dir( $dir ) ) {
			return $out;
		}
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) ) as $f ) {
			if ( $f->isFile() || $f->isLink() ) {
				$out[] = ltrim( substr( $f->getPathname(), strlen( $dir ) ), '/' );
			}
		}
		sort( $out );
		return $out;
	}
}
