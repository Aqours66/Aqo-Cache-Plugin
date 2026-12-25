<?php
/**
 * Deleting saved pages: one URL, a whole section, everything. Deleting too little serves old content;
 * deleting too much (or outside the cache folder) is worse.
 */
class PurgeTest extends SLC_TestCase {

	protected function setUp(): void {
		parent::setUp();
		update_option( 'home', 'http://example.test' );
		SLC_Cache::reset_runtime();
	}

	public function test_delete_url_removes_every_variant_and_copy_of_that_page_only() {
		$a      = $this->make_page( 'example.test', '/a/', '' );
		$a_s    = $this->make_page( 'example.test', '/a/', '-https' );
		$a_m    = $this->make_page( 'example.test', '/a/', '-https.mobile' );
		$a_q    = $this->make_page( 'example.test', '/a/', '-https.q-lang~fr' );
		$a_gz   = $a_s . '.gz';
		$a_br   = $a_s . '.br';
		file_put_contents( $a_gz, 'gz' );
		file_put_contents( $a_br, 'br' );
		$other  = $this->make_page( 'example.test', '/b/', '-https' );
		$child  = $this->make_page( 'example.test', '/a/child/', '-https' );

		SLC_Cache::delete_url( 'https://example.test/a/' );

		foreach ( array( $a, $a_s, $a_m, $a_q, $a_gz, $a_br ) as $gone ) {
			$this->assertFileDoesNotExist( $gone );
		}
		$this->assertFileExists( $other, 'a different page stays' );
		$this->assertFileExists( $child, 'a page below it stays unless pagination is asked for' );
	}

	public function test_delete_url_with_pagination_removes_page_n_but_not_other_children() {
		$home  = $this->make_page( 'example.test', '/', '-https' );
		$p2    = $this->make_page( 'example.test', '/page/2/', '-https' );
		$post  = $this->make_page( 'example.test', '/some-post/', '-https' );

		SLC_Cache::delete_url( 'https://example.test/', true );

		$this->assertFileDoesNotExist( $home );
		$this->assertFileDoesNotExist( $p2 );
		$this->assertFileExists( $post );
	}

	public function test_delete_url_ignores_a_url_with_a_query() {
		$page = $this->make_page( 'example.test', '/a/', '-https' );
		SLC_Cache::delete_url( 'https://example.test/a/?x=1' );
		$this->assertFileExists( $page );
	}

	public function test_delete_url_cannot_leave_the_pages_folder() {
		$outside = SLC_CACHE_DIR . '/keep/index.html';
		wp_mkdir_p( dirname( $outside ) );
		file_put_contents( $outside, 'x' );
		SLC_Cache::delete_url( 'https://example.test/../../keep/' );
		SLC_Cache::delete_url( 'https://example.test/a/%2e%2e/%2e%2e/keep/' );
		$this->assertFileExists( $outside );
	}

	public function test_delete_url_for_a_page_that_was_never_saved_is_harmless() {
		SLC_Cache::delete_url( 'https://example.test/never/' );
		$this->assertTrue( true );
	}

	public function test_delete_url_clears_the_cached_statistics() {
		set_transient( 'slc_stats', array( 'pages' => 9 ) );
		SLC_Cache::delete_url( 'https://example.test/a/' );
		$this->assertFalse( get_transient( 'slc_stats' ) );
	}

	/* ---------------------------------------------------------------- delete_prefix */

	public function test_delete_prefix_removes_a_section_and_counts_pages() {
		$this->make_page( 'example.test', '/blog/', '-https' );
		$this->make_page( 'example.test', '/blog/post/', '-https' );
		$this->make_page( 'example.test', '/blog/post/', '-https.mobile' );
		$this->make_page( 'example.test', '/blog/page/2/', '' );
		$keep = $this->make_page( 'example.test', '/shop/', '-https' );
		$this->make_page( 'example.test', '/blogger/', '-https' );

		$count = SLC_Cache::delete_prefix( '/blog/' );

		$this->assertSame( 4, $count );
		$this->assertFileExists( $keep );
		$this->assertFileExists( SLC_Cache::file_for( 'example.test', '/blogger/', '-https' ), '"/blog/" must not match "/blogger/"' );
		$this->assertDirectoryDoesNotExist( SLC_PAGES_DIR . '/example.test/blog' );
	}

	public function test_delete_prefix_accepts_a_path_without_slashes() {
		$this->make_page( 'example.test', '/news/a/', '' );
		$this->assertSame( 1, SLC_Cache::delete_prefix( 'news' ) );
	}

	/** @dataProvider refused_prefixes */
	public function test_delete_prefix_refuses_unusable_paths( $prefix ) {
		$page = $this->make_page( 'example.test', '/x/', '' );
		$this->assertFalse( SLC_Cache::delete_prefix( $prefix ) );
		$this->assertFileExists( $page );
	}

	public function refused_prefixes() {
		return array(
			'the whole site'  => array( '/' ),
			'empty'           => array( '' ),
			'traversal'       => array( '/../' ),
			'nested traversal' => array( '/a/../../' ),
			'double slash'    => array( '/a//b/' ),
		);
	}

	/* ---------------------------------------------------------------- clearing everything */

	public function test_clear_pages_keeps_minified_files_and_records_the_time() {
		$this->make_page( 'example.test', '/a/', '' );
		wp_mkdir_p( SLC_MIN_DIR );
		file_put_contents( SLC_MIN_DIR . '/abc.css', 'a{}' );

		SLC_Cache::clear_pages();

		$this->assertSame( array(), $this->tree( SLC_PAGES_DIR ) );
		$this->assertFileExists( SLC_MIN_DIR . '/abc.css' );
		$this->assertGreaterThan( 0, (int) get_option( 'slc_last_purge' ) );
	}

	public function test_clear_all_also_removes_minified_files() {
		$this->make_page( 'example.test', '/a/', '' );
		wp_mkdir_p( SLC_MIN_DIR );
		file_put_contents( SLC_MIN_DIR . '/abc.css', 'a{}' );

		SLC_Cache::clear_all();

		$this->assertSame( array(), $this->tree( SLC_PAGES_DIR ) );
		$this->assertSame( array(), $this->tree( SLC_MIN_DIR ) );
	}

	public function test_clearing_leaves_the_folder_safety_files_in_place() {
		SLC_Cache::clear_all();
		$this->assertFileExists( SLC_CACHE_DIR . '/.htaccess', 'the no-PHP rule must survive a purge' );
		$this->assertFileExists( SLC_CACHE_DIR . '/index.php' );
	}

	/* ---------------------------------------------------------------- rrmdir safety */

	public function test_rrmdir_refuses_folders_outside_the_cache() {
		$outside = dirname( WP_CONTENT_DIR ) . '/precious';
		wp_mkdir_p( $outside );
		file_put_contents( $outside . '/file.txt', 'x' );
		SLC_Cache::rrmdir( $outside );
		$this->assertFileExists( $outside . '/file.txt' );
		SLC_Cache::rrmdir( SLC_CACHE_DIR . '/../../precious' );
		$this->assertFileExists( $outside . '/file.txt', 'a path with ".." is refused' );
	}

	public function test_rrmdir_does_not_follow_a_link_out_of_the_cache() {
		$outside = dirname( WP_CONTENT_DIR ) . '/precious-link';
		wp_mkdir_p( $outside );
		file_put_contents( $outside . '/file.txt', 'x' );
		wp_mkdir_p( SLC_PAGES_DIR . '/example.test' );
		if ( ! @symlink( $outside, SLC_PAGES_DIR . '/example.test/link' ) ) {
			$this->markTestSkipped( 'Symbolic links are not available here.' );
		}
		SLC_Cache::rrmdir( SLC_PAGES_DIR );
		$this->assertFileExists( $outside . '/file.txt', 'the link goes, what it points to stays' );
		$this->assertDirectoryDoesNotExist( SLC_PAGES_DIR );
	}

	public function test_rrmdir_can_keep_the_root() {
		$this->make_page( 'example.test', '/a/', '' );
		SLC_Cache::rrmdir( SLC_PAGES_DIR, true );
		$this->assertDirectoryExists( SLC_PAGES_DIR );
		$this->assertSame( array(), $this->tree( SLC_PAGES_DIR ) );
	}

	/* ---------------------------------------------------------------- failures are reported, not hidden */

	public function test_fs_unlink_is_true_for_a_file_that_is_already_gone() {
		$this->assertTrue( SLC_Cache::fs_unlink( SLC_PAGES_DIR . '/nope.html' ) );
		$this->assertNull( SLC_Cache::fs_errors() );
	}

	public function test_a_failed_delete_is_recorded_for_the_dashboard() {
		// A non-empty folder cannot be unlinked, on any system and for any user (root included).
		$dir = SLC_PAGES_DIR . '/stuck';
		wp_mkdir_p( $dir );
		file_put_contents( $dir . '/inner', 'x' );
		$this->assertFalse( SLC_Cache::fs_unlink( $dir ) );
		$err = SLC_Cache::fs_errors();
		$this->assertIsArray( $err );
		$this->assertSame( 'delete', $err['op'] );
		$this->assertStringContainsString( 'stuck', $err['path'] );
	}
}
