<?php
/**
 * Writing .htaccess: one step, never half a file, never losing the owner's own rules.
 */
class HtaccessWriteTest extends SLC_TestCase {

	private $file;

	protected function setUp(): void {
		parent::setUp();
		update_option( 'home', 'http://example.test' );
		$this->settings( array() );
		$this->file = SLC_Htaccess::file();
		SLC_Cache::ensure_dirs();
	}

	private function leftovers() {
		return array_values( array_filter( scandir( dirname( $this->file ) ), function ( $n ) {
			return false !== strpos( $n, '.tmp' );
		} ) );
	}

	private function wordpress_rules() {
		return "# BEGIN WordPress\n<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteRule . /index.php [L]\n</IfModule>\n# END WordPress\n";
	}

	public function test_creates_the_file_when_there_is_none() {
		$this->assertTrue( SLC_Htaccess::write() );
		$this->assertStringStartsWith( SLC_Htaccess::BEGIN, file_get_contents( $this->file ) );
		$this->assertSame( array(), $this->leftovers() );
	}

	public function test_puts_the_block_first_and_keeps_every_other_line() {
		file_put_contents( $this->file, $this->wordpress_rules() );
		$this->assertTrue( SLC_Htaccess::write() );
		$now = file_get_contents( $this->file );
		$this->assertStringStartsWith( SLC_Htaccess::BEGIN, $now, 'it must run before WordPress\'s own rules' );
		$this->assertStringEndsWith( $this->wordpress_rules(), $now );
	}

	public function test_writing_twice_gives_the_same_file() {
		file_put_contents( $this->file, $this->wordpress_rules() );
		SLC_Htaccess::write();
		$first = file_get_contents( $this->file );
		$this->assertTrue( SLC_Htaccess::write() );
		$this->assertSame( $first, file_get_contents( $this->file ) );
		$this->assertSame( 1, substr_count( $first, SLC_Htaccess::BEGIN ) );
	}

	public function test_an_unchanged_file_is_not_rewritten() {
		SLC_Htaccess::write();
		$inode = fileinode( $this->file );
		clearstatcache();
		SLC_Htaccess::write();
		clearstatcache();
		$this->assertSame( $inode, fileinode( $this->file ) );
	}

	public function test_a_changed_setting_replaces_the_old_block() {
		file_put_contents( $this->file, $this->wordpress_rules() );
		SLC_Htaccess::write();
		$this->settings( array( 'gzip' => 0 ) );
		SLC_Htaccess::write();
		$now = file_get_contents( $this->file );
		$this->assertSame( 1, substr_count( $now, SLC_Htaccess::BEGIN ) );
		$this->assertStringNotContainsString( 'mod_deflate', $now );
		$this->assertStringEndsWith( $this->wordpress_rules(), $now );
	}

	public function test_the_file_is_replaced_in_one_step_and_no_temporary_file_stays() {
		file_put_contents( $this->file, $this->wordpress_rules() );
		clearstatcache();
		$before = fileinode( $this->file );
		SLC_Htaccess::write();
		clearstatcache();
		$this->assertNotSame( $before, fileinode( $this->file ), 'a new file was renamed over the old one, not rewritten in place' );
		$this->assertSame( array(), $this->leftovers() );
	}

	public function test_the_permissions_of_the_existing_file_are_kept() {
		file_put_contents( $this->file, $this->wordpress_rules() );
		chmod( $this->file, 0640 );
		SLC_Htaccess::write();
		clearstatcache();
		$this->assertSame( 0640, fileperms( $this->file ) & 0777 );
	}

	public function test_a_symbolic_link_stays_a_link() {
		$real = dirname( $this->file ) . '/real-rules';
		file_put_contents( $real, $this->wordpress_rules() );
		if ( ! @symlink( $real, $this->file ) ) {
			$this->markTestSkipped( 'Symbolic links are not available here.' );
		}
		$this->assertTrue( SLC_Htaccess::write() );
		$this->assertTrue( is_link( $this->file ), 'the link must not be replaced by a plain file' );
		$this->assertStringStartsWith( SLC_Htaccess::BEGIN, file_get_contents( $real ) );
	}

	public function test_a_backup_of_the_original_is_made_once() {
		file_put_contents( $this->file, $this->wordpress_rules() );
		SLC_Htaccess::write();
		$this->settings( array( 'gzip' => 0 ) );
		SLC_Htaccess::write();
		$this->assertSame( $this->wordpress_rules(), file_get_contents( $this->file . '.slc-backup' ), 'the first backup is the owner\'s own file and is never overwritten' );
	}

	public function test_a_server_error_after_writing_puts_the_old_file_back() {
		file_put_contents( $this->file, $this->wordpress_rules() );
		$GLOBALS['slc_http']['status'] = 500;
		$res = SLC_Htaccess::write();
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertStringContainsString( 'rolled back', $res->get_error_message() );
		$this->assertSame( $this->wordpress_rules(), file_get_contents( $this->file ) );
		$this->assertNotEmpty( get_option( 'slc_htaccess_error' ) );
		$this->assertSame( array(), $this->leftovers() );
	}

	public function test_a_server_error_with_no_file_before_leaves_an_empty_file_not_our_rules() {
		$GLOBALS['slc_http']['status'] = 503;
		$res = SLC_Htaccess::write();
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertStringNotContainsString( SLC_Htaccess::BEGIN, (string) file_get_contents( $this->file ) );
	}

	public function test_a_client_error_is_not_a_reason_to_roll_back() {
		$GLOBALS['slc_http']['status'] = 404;
		$this->assertTrue( SLC_Htaccess::write() );
		$this->assertStringContainsString( SLC_Htaccess::BEGIN, file_get_contents( $this->file ) );
	}

	public function test_a_successful_write_clears_an_earlier_error() {
		update_option( 'slc_htaccess_error', 'old problem' );
		SLC_Htaccess::write();
		$this->assertFalse( get_option( 'slc_htaccess_error', false ) );
	}

	public function test_the_block_is_not_checked_against_the_server_when_it_is_empty() {
		$this->settings( array( 'cache_enabled' => 0, 'browser_cache' => 0, 'gzip' => 0 ) );
		$GLOBALS['slc_http']['calls'] = 0;
		SLC_Htaccess::write();
		$this->assertSame( 0, $GLOBALS['slc_http']['calls'] );
	}

	public function test_command_line_run_keeps_the_fast_rules_when_the_web_root_is_unknown() {
		SLC_Htaccess::write();
		$before = file_get_contents( $this->file );
		$this->assertStringContainsString( 'E=SLC_HIT:1', $before );
		unset( $_SERVER['DOCUMENT_ROOT'] );
		delete_option( SLC_Htaccess::DOCROOT_OPTION );
		// Home URL in a sub-folder makes the fallback fail too: nothing can be worked out.
		$this->assertTrue( SLC_Htaccess::write() );
		$this->assertSame( $before, file_get_contents( $this->file ) );
	}

	/* ---------------------------------------------------------------- remove() */

	public function test_remove_takes_out_only_our_block() {
		file_put_contents( $this->file, $this->wordpress_rules() );
		SLC_Htaccess::write();
		$this->assertTrue( SLC_Htaccess::remove() );
		$this->assertSame( $this->wordpress_rules(), file_get_contents( $this->file ) );
		$this->assertFalse( SLC_Htaccess::has_block() );
		$this->assertSame( array(), $this->leftovers() );
	}

	public function test_remove_without_a_file_is_false_and_harmless() {
		$this->assertFalse( SLC_Htaccess::remove() );
		$this->assertFileDoesNotExist( $this->file );
	}

	/* ---------------------------------------------------------------- write_file() */

	public function test_write_file_writes_exactly_what_it_is_given() {
		$target = dirname( $this->file ) . '/x-rules';
		$this->assertTrue( SLC_Htaccess::write_file( $target, "a\nb\n" ) );
		$this->assertSame( "a\nb\n", file_get_contents( $target ) );
		$this->assertSame( array(), $this->leftovers() );
	}

	public function test_write_file_new_file_gets_the_normal_permissions() {
		$target = dirname( $this->file ) . '/x-rules';
		SLC_Htaccess::write_file( $target, 'x' );
		clearstatcache();
		$this->assertSame( 0644, fileperms( $target ) & 0777 );
	}

	public function test_write_file_reports_a_folder_that_does_not_exist() {
		$res = SLC_Htaccess::write_file( dirname( $this->file ) . '/missing/x', 'x' );
		$this->assertIsString( $res );
	}

	public function test_an_unreadable_file_is_not_the_same_as_an_empty_one() {
		$this->assertFalse( $this->call_private( 'SLC_Htaccess', 'read_file', array( dirname( $this->file ) . '/missing' ) ) );
		file_put_contents( $this->file, '' );
		$this->assertSame( '', $this->call_private( 'SLC_Htaccess', 'read_file', array( $this->file ) ) );
	}

	/* ---------------------------------------------------------------- locking */

	public function test_the_lock_is_given_back_after_a_write() {
		SLC_Htaccess::write();
		$fp = fopen( SLC_LOCK_DIR . '/htaccess.lock', 'c' );
		$this->assertTrue( flock( $fp, LOCK_EX | LOCK_NB ), 'a later write must not wait for a lock that was never released' );
		fclose( $fp );
	}

	public function test_a_write_waits_for_another_request_that_holds_the_lock() {
		if ( ! function_exists( 'pcntl_fork' ) ) {
			$this->markTestSkipped( 'Needs pcntl to run a second process.' );
		}
		file_put_contents( $this->file, $this->wordpress_rules() );
		wp_mkdir_p( SLC_LOCK_DIR );
		$fp = fopen( SLC_LOCK_DIR . '/htaccess.lock', 'c' );
		flock( $fp, LOCK_EX );
		$pid = pcntl_fork();
		if ( 0 === $pid ) { // The other request.
			SLC_Htaccess::write();
			exit( 0 );
		}
		usleep( 500000 );
		$this->assertSame( $this->wordpress_rules(), file_get_contents( $this->file ), 'it must not write while the lock is held' );
		flock( $fp, LOCK_UN );
		pcntl_waitpid( $pid, $status );
		$this->assertStringStartsWith( SLC_Htaccess::BEGIN, file_get_contents( $this->file ) );
	}

	/* ---------------------------------------------------------------- uploads folder copy */

	public function test_uploads_block_is_written_and_removed_without_touching_other_rules() {
		$this->settings( array( 'img_webp' => 1 ) );
		$up = SLC_Htaccess::uploads_file();
		wp_mkdir_p( dirname( $up ) );
		file_put_contents( $up, "Options -Indexes\n" );
		$this->assertTrue( SLC_Htaccess::write_uploads() );
		$this->assertTrue( SLC_Htaccess::has_uploads_block() );
		$this->assertStringContainsString( 'Options -Indexes', file_get_contents( $up ) );
		$this->assertTrue( SLC_Htaccess::remove_uploads() );
		$this->assertSame( "Options -Indexes\n", file_get_contents( $up ) );
	}

	public function test_a_file_that_only_held_our_uploads_block_is_deleted_again() {
		$this->settings( array( 'img_webp' => 1 ) );
		$up = SLC_Htaccess::uploads_file();
		wp_mkdir_p( dirname( $up ) );
		SLC_Htaccess::write_uploads();
		$this->assertFileExists( $up );
		SLC_Htaccess::remove_uploads();
		$this->assertFileDoesNotExist( $up );
	}

	public function test_the_uploads_block_follows_the_main_block_when_it_exists() {
		$this->settings( array( 'img_webp' => 1 ) );
		$up = SLC_Htaccess::uploads_file();
		wp_mkdir_p( dirname( $up ) );
		SLC_Htaccess::write_uploads();
		$this->settings( array( 'img_webp' => 1, 'img_avif' => 1 ) );
		SLC_Htaccess::write();
		$this->assertStringContainsString( 'image/avif', file_get_contents( $up ) );
	}
}
