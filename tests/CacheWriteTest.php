<?php
/**
 * Saving a page: all or nothing. A visitor must get the old page or the new page, never half of one,
 * and a failed save must not leave debris behind.
 */
class CacheWriteTest extends SLC_TestCase {

	protected function setUp(): void {
		parent::setUp();
		update_option( 'home', 'http://example.test' );
		$this->settings( array( 'precompress' => 0 ) );
		FullDiskStream::register();
	}

	private function page( $body = 'x' ) {
		return '<!doctype html><html><head><title>t</title></head><body>' . str_repeat( $body, 300 ) . '</body></html>';
	}

	private function file() {
		return SLC_Cache::file_for( 'example.test', '/a/', '-https' );
	}

	/* ---------------------------------------------------------------- put_file() */

	public function test_put_file_writes_exactly_the_given_bytes() {
		$file = $this->file();
		wp_mkdir_p( dirname( $file ) );
		$this->assertTrue( SLC_Cache::put_file( $file, $this->page() ) );
		$this->assertSame( $this->page(), file_get_contents( $file ) );
		$this->assertSame( array( 'example.test/a/index-https.html' ), $this->tree( SLC_PAGES_DIR ) );
	}

	public function test_put_file_replaces_an_older_page() {
		$file = $this->file();
		wp_mkdir_p( dirname( $file ) );
		SLC_Cache::put_file( $file, $this->page( 'old' ) );
		SLC_Cache::put_file( $file, $this->page( 'new' ) );
		$this->assertSame( $this->page( 'new' ), file_get_contents( $file ) );
	}

	public function test_put_file_gives_the_file_normal_permissions() {
		$file = $this->file();
		wp_mkdir_p( dirname( $file ) );
		SLC_Cache::put_file( $file, 'x' );
		clearstatcache();
		$this->assertSame( 0644, fileperms( $file ) & 0777 );
	}

	public function test_put_file_accepts_an_empty_string() {
		$file = $this->file();
		wp_mkdir_p( dirname( $file ) );
		$this->assertTrue( SLC_Cache::put_file( $file, '' ) );
		$this->assertSame( '', file_get_contents( $file ) );
	}

	public function test_put_file_into_a_missing_folder_fails_cleanly_and_is_reported() {
		$this->assertFalse( SLC_Cache::put_file( SLC_PAGES_DIR . '/no/such/dir/index.html', 'x' ) );
		$err = SLC_Cache::fs_errors();
		$this->assertSame( 'write', $err['op'] );
	}

	public function test_put_file_that_cannot_replace_the_target_leaves_no_temporary_file() {
		$target = $this->file();
		wp_mkdir_p( $target . '/not-empty' ); // A folder where the page should go: rename() refuses.
		$this->assertFalse( SLC_Cache::put_file( $target, 'x' ) );
		$this->assertSame( array(), array_filter( $this->tree( dirname( $target ) ), function ( $f ) {
			return false !== strpos( $f, '.tmp' );
		} ) );
		$this->assertSame( 'rename', SLC_Cache::fs_errors()['op'] );
	}

	public function test_a_full_disk_keeps_the_old_page_and_leaves_no_partial_file() {
		$file = 'slcfull://pages/index.html';
		FullDiskStream::$files[ $file ] = 'OLD PAGE';
		FullDiskStream::$space          = 10; // The disk fills up after 10 bytes.

		$this->assertFalse( SLC_Cache::put_file( $file, str_repeat( 'N', 500 ) ) );

		$this->assertSame( array( $file => 'OLD PAGE' ), FullDiskStream::$files, 'the old page is untouched and the unfinished temporary file is gone' );
		$this->assertSame( 'write', SLC_Cache::fs_errors()['op'] );
	}

	public function test_the_same_stream_works_when_there_is_room() {
		$file = 'slcfull://pages/index.html';
		$this->assertTrue( SLC_Cache::put_file( $file, 'NEW PAGE' ) );
		$this->assertSame( array( $file => 'NEW PAGE' ), FullDiskStream::$files );
	}

	public function test_a_failed_write_is_recorded_once_a_minute_not_every_time() {
		$bad = SLC_PAGES_DIR . '/no/such/dir/index.html';
		SLC_Cache::put_file( $bad, 'x' );
		$first = get_option( SLC_Cache::FILE_ERRORS );
		$first['path'] = 'first';
		update_option( SLC_Cache::FILE_ERRORS, $first );
		SLC_Cache::put_file( $bad, 'x' );
		$this->assertSame( 'first', get_option( SLC_Cache::FILE_ERRORS )['path'], 'a broken folder must not write to the database on every request' );
	}

	public function test_an_old_error_is_forgotten() {
		update_option( SLC_Cache::FILE_ERRORS, array( 't' => time() - DAY_IN_SECONDS, 'op' => 'delete', 'path' => 'x', 'why' => '' ) );
		$this->assertNull( SLC_Cache::fs_errors() );
	}

	/* ---------------------------------------------------------------- store() */

	public function test_store_saves_the_page() {
		$this->assertTrue( SLC_Cache::store( $this->file(), $this->page() ) );
		$this->assertSame( $this->page(), file_get_contents( $this->file() ) );
	}

	public function test_store_never_saves_an_empty_page() {
		$this->assertFalse( SLC_Cache::store( $this->file(), '' ) );
		$this->assertFalse( SLC_Cache::store( $this->file(), null ) );
		$this->assertFileDoesNotExist( $this->file() );
		$this->assertDirectoryDoesNotExist( dirname( $this->file() ) );
	}

	public function test_store_reports_a_folder_it_cannot_create() {
		file_put_contents( SLC_PAGES_DIR . '/example.test', 'a file where a folder should be' );
		$this->assertFalse( SLC_Cache::store( $this->file(), $this->page() ) );
		$this->assertSame( 'create folder', SLC_Cache::fs_errors()['op'] );
	}

	public function test_store_removes_copies_of_the_previous_page_even_with_precompression_off() {
		$file = $this->file();
		wp_mkdir_p( dirname( $file ) );
		file_put_contents( $file, 'old' );
		file_put_contents( $file . '.gz', 'old gz' );
		file_put_contents( $file . '.br', 'old br' );
		SLC_Cache::store( $file, $this->page() );
		$this->assertFileDoesNotExist( $file . '.gz' );
		$this->assertFileDoesNotExist( $file . '.br' );
	}

	public function test_store_makes_a_matching_gzip_copy_when_precompression_is_on() {
		if ( ! function_exists( 'gzdecode' ) ) {
			$this->markTestSkipped( 'zlib is not available.' );
		}
		$this->settings( array( 'precompress' => 1 ) );
		$file = $this->file();
		$this->assertTrue( SLC_Cache::store( $file, $this->page() ) );
		$this->assertFileExists( $file . '.gz' );
		$this->assertSame( $this->page(), gzdecode( file_get_contents( $file . '.gz' ) ) );
	}

	public function test_a_second_store_replaces_the_gzip_copy_too() {
		if ( ! function_exists( 'gzdecode' ) ) {
			$this->markTestSkipped( 'zlib is not available.' );
		}
		$this->settings( array( 'precompress' => 1 ) );
		$file = $this->file();
		SLC_Cache::store( $file, $this->page( 'one' ) );
		SLC_Cache::store( $file, $this->page( 'two' ) );
		$this->assertSame( $this->page( 'two' ), gzdecode( file_get_contents( $file . '.gz' ) ) );
	}

	/* ---------------------------------------------------------------- two requests building the same page */

	public function test_a_copy_of_an_older_page_is_not_left_next_to_a_newer_page() {
		if ( ! function_exists( 'gzencode' ) ) {
			$this->markTestSkipped( 'zlib is not available.' );
		}
		$this->settings( array( 'precompress' => 1 ) );
		$file = $this->file();
		wp_mkdir_p( dirname( $file ) );
		file_put_contents( $file, $this->page( 'NEWER' ) ); // The faster request has already saved its page...

		$made = $this->call_private( 'SLC_Cache', 'write_companions', array( $file, $this->page( 'older' ) ) ); // ...the slower one now saves its copies.

		$this->assertSame( array(), $made );
		$this->assertFileDoesNotExist( $file . '.gz', 'a copy that looks newer than its page would be sent to visitors' );
	}

	public function test_copies_are_kept_when_the_page_still_matches() {
		if ( ! function_exists( 'gzencode' ) ) {
			$this->markTestSkipped( 'zlib is not available.' );
		}
		$this->settings( array( 'precompress' => 1 ) );
		$file = $this->file();
		wp_mkdir_p( dirname( $file ) );
		file_put_contents( $file, $this->page() );
		$made = $this->call_private( 'SLC_Cache', 'write_companions', array( $file, $this->page() ) );
		$this->assertContains( 'gzip', $made );
		$this->assertFileExists( $file . '.gz' );
	}

	/* ---------------------------------------------------------------- choosing a pre-compressed copy */

	private function with_copy( $page_age, $copy_age ) {
		$file = $this->file();
		wp_mkdir_p( dirname( $file ) );
		file_put_contents( $file, $this->page() );
		file_put_contents( $file . '.gz', 'gzbytes' );
		touch( $file, time() - $page_age );
		touch( $file . '.gz', time() - $copy_age );
		return $file;
	}

	public function test_a_copy_at_least_as_new_as_its_page_is_used() {
		$this->settings( array( 'precompress' => 1 ) );
		$file                            = $this->with_copy( 100, 100 );
		$_SERVER['HTTP_ACCEPT_ENCODING'] = 'gzip, deflate';
		$this->assertSame( array( $file . '.gz', 'gzip' ), SLC_Cache::companion_for_request( $file ) );
	}

	public function test_a_copy_older_than_its_page_is_never_used() {
		$this->settings( array( 'precompress' => 1 ) );
		$file                            = $this->with_copy( 100, 500 );
		$_SERVER['HTTP_ACCEPT_ENCODING'] = 'gzip';
		$this->assertFalse( SLC_Cache::companion_for_request( $file ) );
	}

	public function test_no_copy_without_precompression_or_acceptance() {
		$file                            = $this->with_copy( 100, 100 );
		$_SERVER['HTTP_ACCEPT_ENCODING'] = 'gzip';
		$this->assertFalse( SLC_Cache::companion_for_request( $file ), 'feature off' );
		$this->settings( array( 'precompress' => 1 ) );
		$_SERVER['HTTP_ACCEPT_ENCODING'] = 'gzip;q=0';
		$this->assertFalse( SLC_Cache::companion_for_request( $file ), 'q=0 means not acceptable' );
		$_SERVER['HTTP_ACCEPT_ENCODING'] = 'identity';
		$this->assertFalse( SLC_Cache::companion_for_request( $file ) );
		unset( $_SERVER['HTTP_ACCEPT_ENCODING'] );
		$this->assertFalse( SLC_Cache::companion_for_request( $file ) );
	}

	public function test_parse_accept_encoding() {
		$this->assertSame( array( 'gzip' => 1.0, 'br' => 0.5, 'deflate' => 0.0 ), SLC_Cache::parse_accept_encoding( 'GZIP, br;q=0.5, deflate;q=0' ) );
		$this->assertSame( array( 'gzip' => 1.0 ), SLC_Cache::parse_accept_encoding( 'x-gzip' ) );
		$this->assertSame( array(), SLC_Cache::parse_accept_encoding( ' , ' ) );
	}

	public function test_is_companion() {
		$this->assertTrue( SLC_Cache::is_companion( '/p/index.html.gz' ) );
		$this->assertTrue( SLC_Cache::is_companion( '/p/index-https.mobile.html.br' ) );
		$this->assertFalse( SLC_Cache::is_companion( '/p/index.html' ) );
		$this->assertFalse( SLC_Cache::is_companion( '/p/file.gz' ) );
	}

	/* ---------------------------------------------------------------- minified files (served by URL, cached for a year) */

	public function test_a_failed_write_of_an_asset_file_leaves_nothing_a_later_request_would_reuse() {
		FullDiskStream::$space = 5;
		$this->assertFalse( SLC_Cache::put_file( 'slcfull://min/abc.css', 'a{color:red}' ) );
		$this->assertArrayNotHasKey( 'slcfull://min/abc.css', FullDiskStream::$files, 'the optimizer reuses a file that exists: it must not exist half-written' );
	}
}
