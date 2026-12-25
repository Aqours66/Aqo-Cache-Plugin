<?php
/**
 * Expiry and leftovers: pages past their lifespan, copies whose page is gone, half-written temporary
 * files, old lock files, and the size limit.
 */
class StaleFilesTest extends SLC_TestCase {

	protected function setUp(): void {
		parent::setUp();
		update_option( 'home', 'http://example.test' );
		$this->settings( array( 'cache_lifespan' => 10, 'cache_swr' => 0 ) );
	}

	/* ---------------------------------------------------------------- is_fresh / lifespan */

	public function test_is_fresh() {
		$fresh = $this->make_page( 'example.test', '/a/', '', 60 );
		$old   = $this->make_page( 'example.test', '/b/', '', 11 * HOUR_IN_SECONDS );
		$this->assertTrue( SLC_Cache::is_fresh( $fresh ) );
		$this->assertFalse( SLC_Cache::is_fresh( $old ) );
		$this->assertFalse( SLC_Cache::is_fresh( SLC_PAGES_DIR . '/missing.html' ) );
		$this->assertFalse( SLC_Cache::is_fresh( false ) );
	}

	public function test_lifespan_zero_means_pages_never_expire() {
		$this->settings( array( 'cache_lifespan' => 0 ) );
		$old = $this->make_page( 'example.test', '/a/', '', 400 * DAY_IN_SECONDS );
		$this->assertTrue( SLC_Cache::is_fresh( $old ) );
		$this->assertSame( 0, SLC_Cache::expire() );
		$this->assertFileExists( $old );
	}

	public function test_lifespan_rules_apply_per_address() {
		$this->settings( array( 'cache_lifespan' => 10, 'cache_lifespan_rules' => "/news/* = 1h\n/about/$ = 0\nhome = 2d" ) );
		$news  = $this->make_page( 'example.test', '/news/today/', '', 2 * HOUR_IN_SECONDS );
		$about = $this->make_page( 'example.test', '/about/', '', 90 * DAY_IN_SECONDS );
		$home  = $this->make_page( 'example.test', '/', '', 30 * HOUR_IN_SECONDS );
		$other = $this->make_page( 'example.test', '/misc/', '', 30 * HOUR_IN_SECONDS );

		$this->assertSame( HOUR_IN_SECONDS, SLC_Cache::lifespan_seconds( $news ) );
		$this->assertSame( 0, SLC_Cache::lifespan_seconds( $about ) );
		$this->assertSame( 2 * DAY_IN_SECONDS, SLC_Cache::lifespan_seconds( $home ) );
		$this->assertSame( 10 * HOUR_IN_SECONDS, SLC_Cache::lifespan_seconds( $other ), 'no rule: the general lifespan' );

		SLC_Cache::expire();

		$this->assertFileDoesNotExist( $news );
		$this->assertFileExists( $about );
		$this->assertFileExists( $home );
		$this->assertFileDoesNotExist( $other );
	}

	public function test_a_lifespan_rule_that_cannot_be_read_is_skipped() {
		$this->settings( array( 'cache_lifespan_rules' => "nonsense\n/x/ = soon\n/ok/ = 3h" ) );
		$this->assertCount( 1, SLC_Cache::lifespan_rules() );
	}

	/* ---------------------------------------------------------------- expire() */

	public function test_expire_deletes_old_pages_and_their_copies_and_keeps_fresh_ones() {
		$old = $this->make_page( 'example.test', '/old/', '-https', 12 * HOUR_IN_SECONDS );
		file_put_contents( $old . '.gz', 'gz' );
		file_put_contents( $old . '.br', 'br' );
		$new = $this->make_page( 'example.test', '/new/', '-https', 60 );
		file_put_contents( $new . '.gz', 'gz' );

		$deleted = SLC_Cache::expire();

		$this->assertSame( 1, $deleted );
		$this->assertSame( array( 'example.test/new/index-https.html', 'example.test/new/index-https.html.gz' ), $this->tree( SLC_PAGES_DIR ) );
	}

	public function test_expire_removes_a_copy_whose_page_is_gone() {
		$orphan = SLC_Cache::file_for( 'example.test', '/lost/', '-https' ) . '.gz';
		wp_mkdir_p( dirname( $orphan ) );
		file_put_contents( $orphan, 'gz' );
		SLC_Cache::expire();
		$this->assertFileDoesNotExist( $orphan, 'a copy next to no page could be served as if it were that page' );
	}

	public function test_expire_leaves_temporary_files_to_the_sweep() {
		$page = $this->make_page( 'example.test', '/a/', '' );
		$tmp  = $page . '.k3j9x2ab.tmp';
		file_put_contents( $tmp, 'half' );
		touch( $tmp, time() - 30 * HOUR_IN_SECONDS );
		SLC_Cache::expire();
		$this->assertFileExists( $tmp, 'expire() must not delete a file another request may still be writing' );
	}

	public function test_expire_with_no_pages_folder_is_harmless() {
		slc_test_rmdir( SLC_PAGES_DIR );
		$this->assertSame( 0, SLC_Cache::expire() );
	}

	/* ---------------------------------------------------------------- temporary files */

	public function test_is_temp_file() {
		$this->assertTrue( SLC_Cache::is_temp_file( '/x/index.html.k3j9x2ab.tmp' ) );
		$this->assertFalse( SLC_Cache::is_temp_file( '/x/index.html' ) );
		$this->assertFalse( SLC_Cache::is_temp_file( '/x/index.html.gz' ) );
		$this->assertFalse( SLC_Cache::is_temp_file( '/x/tmp.html' ) );
	}

	public function test_sweep_deletes_old_temporary_files_everywhere_and_keeps_young_ones() {
		$old_page = SLC_PAGES_DIR . '/example.test/a/index.html.AAAAAAAA.tmp';
		$young    = SLC_PAGES_DIR . '/example.test/a/index.html.BBBBBBBB.tmp';
		$old_min  = SLC_MIN_DIR . '/abc.css.CCCCCCCC.tmp';
		$old_font = SLC_FONTS_DIR . '/f.woff2.DDDDDDDD.tmp';
		$real     = $this->make_page( 'example.test', '/a/', '' );
		foreach ( array( $old_page, $young, $old_min, $old_font ) as $f ) {
			wp_mkdir_p( dirname( $f ) );
			file_put_contents( $f, 'partial' );
		}
		foreach ( array( $old_page, $old_min, $old_font ) as $f ) {
			touch( $f, time() - 3 * HOUR_IN_SECONDS );
		}

		$this->assertSame( 3, SLC_Cache::sweep_temp_files() );

		$this->assertFileDoesNotExist( $old_page );
		$this->assertFileDoesNotExist( $old_min );
		$this->assertFileDoesNotExist( $old_font );
		$this->assertFileExists( $young, 'a write may be in progress' );
		$this->assertFileExists( $real, 'real pages are never touched' );
	}

	public function test_sweep_never_deletes_files_that_only_look_similar() {
		$odd = SLC_MIN_DIR . '/atmp';
		wp_mkdir_p( SLC_MIN_DIR );
		file_put_contents( $odd, 'x' );
		touch( $odd, time() - 5 * HOUR_IN_SECONDS );
		SLC_Cache::sweep_temp_files();
		$this->assertFileExists( $odd );
	}

	public function test_housekeeping_runs_the_sweep() {
		$tmp = SLC_PAGES_DIR . '/example.test/index.html.ZZZZZZZZ.tmp';
		wp_mkdir_p( dirname( $tmp ) );
		file_put_contents( $tmp, 'x' );
		touch( $tmp, time() - 2 * HOUR_IN_SECONDS );
		SLC_Cache::housekeeping();
		$this->assertFileDoesNotExist( $tmp );
	}

	/* ---------------------------------------------------------------- lock files and minified files */

	public function test_housekeeping_removes_old_idle_locks_but_not_a_held_one() {
		wp_mkdir_p( SLC_LOCK_DIR );
		$idle = SLC_LOCK_DIR . '/idle.lock';
		$held = SLC_LOCK_DIR . '/held.lock';
		$new  = SLC_LOCK_DIR . '/new.lock';
		foreach ( array( $idle, $held, $new ) as $f ) {
			file_put_contents( $f, '' );
		}
		touch( $idle, time() - 3 * HOUR_IN_SECONDS );
		touch( $held, time() - 3 * HOUR_IN_SECONDS );
		$fp = fopen( $held, 'c' );
		flock( $fp, LOCK_EX );

		SLC_Cache::housekeeping();
		flock( $fp, LOCK_UN );
		fclose( $fp );

		$this->assertFileDoesNotExist( $idle );
		$this->assertFileExists( $held, 'its waiters would be locking a file with no name' );
		$this->assertFileExists( $new );
	}

	public function test_housekeeping_removes_minified_files_unused_for_30_days() {
		wp_mkdir_p( SLC_MIN_DIR );
		$orphan = SLC_MIN_DIR . '/old.css';
		$used   = SLC_MIN_DIR . '/used.css';
		file_put_contents( $orphan, 'a{}' );
		file_put_contents( $used, 'b{}' );
		touch( $orphan, time() - 31 * DAY_IN_SECONDS );
		SLC_Cache::housekeeping();
		$this->assertFileDoesNotExist( $orphan );
		$this->assertFileExists( $used );
	}

	/* ---------------------------------------------------------------- size limit */

	public function test_size_limit_deletes_the_oldest_pages_first_and_their_copies() {
		$a = $this->make_page( 'example.test', '/a/', '', 3000, str_repeat( 'a', 400 ) );
		$b = $this->make_page( 'example.test', '/b/', '', 2000, str_repeat( 'b', 400 ) );
		$c = $this->make_page( 'example.test', '/c/', '', 1000, str_repeat( 'c', 400 ) );
		file_put_contents( $a . '.gz', str_repeat( 'z', 100 ) );

		// 1300 bytes in total, limit 700: it must drop to 80% (560), so the two oldest go (500 + 400 bytes).
		list( $count, $freed ) = SLC_Cache::enforce_size_cap( SLC_PAGES_DIR, 700 );

		$this->assertSame( 2, $count );
		$this->assertSame( 900, $freed );
		$this->assertFileDoesNotExist( $a );
		$this->assertFileDoesNotExist( $a . '.gz' );
		$this->assertFileDoesNotExist( $b );
		$this->assertFileExists( $c );
	}

	public function test_size_limit_stops_as_soon_as_it_is_down_to_80_percent() {
		$a = $this->make_page( 'example.test', '/a/', '', 3000, str_repeat( 'a', 400 ) );
		$b = $this->make_page( 'example.test', '/b/', '', 2000, str_repeat( 'b', 400 ) );
		$c = $this->make_page( 'example.test', '/c/', '', 1000, str_repeat( 'c', 400 ) );
		list( $count ) = SLC_Cache::enforce_size_cap( SLC_PAGES_DIR, 1000 ); // 1200 -> 800 after one page.
		$this->assertSame( 1, $count );
		$this->assertFileDoesNotExist( $a );
		$this->assertFileExists( $b );
		$this->assertFileExists( $c );
	}

	public function test_size_limit_does_nothing_while_under_the_limit() {
		$a = $this->make_page( 'example.test', '/a/', '', 0, str_repeat( 'a', 100 ) );
		$this->assertSame( array( 0, 0 ), SLC_Cache::enforce_size_cap( SLC_PAGES_DIR, 1000 ) );
		$this->assertFileExists( $a );
	}

	public function test_size_limit_zero_means_no_limit() {
		$a = $this->make_page( 'example.test', '/a/', '', 0, str_repeat( 'a', 100 ) );
		$this->assertSame( array( 0, 0 ), SLC_Cache::enforce_size_cap() );
		$this->assertFileExists( $a );
	}

	public function test_size_limit_removes_copies_of_pages_that_are_gone() {
		$page   = $this->make_page( 'example.test', '/a/', '', 0, str_repeat( 'a', 600 ) );
		$orphan = SLC_Cache::file_for( 'example.test', '/gone/', '' ) . '.gz';
		wp_mkdir_p( dirname( $orphan ) );
		file_put_contents( $orphan, str_repeat( 'z', 500 ) );
		SLC_Cache::enforce_size_cap( SLC_PAGES_DIR, 1000 );
		$this->assertFileDoesNotExist( $orphan );
		$this->assertFileExists( $page, 'removing the orphan was enough' );
	}
}
