<?php
/**
 * The safety net switches optimizations off by itself, on the word of anonymous browsers.
 */
class GuardTest extends SLC_TestCase {

	const KEY = '/a/';

	protected function setUp(): void {
		parent::setUp();
		update_option( 'home', 'http://example.test' );
		$this->guard_settings();
		$this->cache_page( self::KEY );
	}

	private function guard_settings( array $over = array() ) {
		$this->settings( array_merge( array( 'guard_enabled' => 1, 'guard_auto' => 1, 'guard_threshold' => 2, 'minify_js' => 1, 'defer_js' => 1, 'cache_preload' => 0 ), $over ) );
	}

	private function cache_page( $key ) {
		$this->make_page( 'example.test', $key );
	}

	private function report( $client, $src = '', $type = 'error', $key = self::KEY, $message = 'boom', $signature = null ) {
		SLC_Guard::handle_report(
			array(
				'p' => $key,
				's' => null === $signature ? SLC_Guard::signature( $key ) : $signature,
				'r' => array( array( 't' => $type, 's' => $src, 'm' => $message ) ),
			),
			$client
		);
	}

	/** Two different visitors report the same thing, against a freshly cached page. */
	private function two_visitors( $src = '', $key = self::KEY ) {
		$this->cache_page( $key );
		$this->report( 'v1', $src, 'error', $key );
		$this->report( 'v2', $src, 'error', $key );
	}

	public function test_one_visitor_however_often_changes_nothing() {
		$this->guard_settings( array( 'guard_threshold' => 1 ) ); // Never fewer than two, whatever is saved.
		for ( $i = 0; $i < 5; $i++ ) {
			$this->report( 'v1' );
		}
		$this->assertSame( array(), SLC_Guard::skips( self::KEY ) );
	}

	public function test_reports_that_prove_nothing_are_ignored() {
		wp_mkdir_p( SLC_MIN_DIR );
		file_put_contents( SLC_MIN_DIR . '/here.js', '' );
		foreach ( array( 'v1', 'v2', 'v3' ) as $client ) {
			$this->report( $client, 'https://other.example/x.js' );
			$this->report( $client, '', 'error', self::KEY, 'ResizeObserver loop limit exceeded' );
			$this->report( $client, content_url( 'cache/speedlane/min/here.js' ), 'asset' );
		}
		$this->assertNotSame( array(), $this->tree( SLC_PAGES_DIR ), 'a file that exists must not get the page rebuilt' );
		$this->report( 'v4', '', 'error', self::KEY, 'boom', 'minify' ); // Out of date copy.
		$this->report( 'v5', '', 'error', self::KEY, 'boom', 'minify' );
		$this->report( 'v6', '', 'error', '/never-cached/' );
		$this->report( 'v7', '', 'error', '/never-cached/' );
		$this->assertSame( array(), SLC_Guard::pages() );
	}

	public function test_missing_merged_file_rebuilds_first_then_turns_minify_off() {
		$src = content_url( 'cache/speedlane/min/gone.js' );
		$this->report( 'v1', $src, 'asset' );
		$this->assertSame( array(), SLC_Guard::auto_steps( self::KEY ) );
		$this->assertSame( array(), $this->tree( SLC_PAGES_DIR ), 'page is deleted to be built again' );
		$this->cache_page( self::KEY );
		$this->report( 'v2', $src, 'asset' );
		$this->assertSame( array( 'minify' ), SLC_Guard::auto_steps( self::KEY ) );
	}

	public function test_site_errors_alone_only_alert() {
		$this->two_visitors();
		$this->assertSame( array(), SLC_Guard::auto_steps( self::KEY ) );
		$this->assertNotSame( '', SLC_Guard::entry( self::KEY )['alert'] );
	}

	public function test_errors_go_down_the_ladder_then_restore_and_mute() {
		$min = content_url( 'cache/speedlane/min/a.js' );
		$this->two_visitors( $min );
		$this->assertSame( array( 'minify' ), SLC_Guard::auto_steps( self::KEY ) );
		$this->two_visitors( $min );
		$this->assertSame( array( 'minify', 'js' ), SLC_Guard::auto_steps( self::KEY ) );
		$this->two_visitors(); // Still failing with both off, and no merged file left to blame.
		$this->assertSame( array(), SLC_Guard::auto_steps( self::KEY ) );
		$this->assertGreaterThan( time(), SLC_Guard::entry( self::KEY )['mute'] );
		$this->two_visitors();
		$this->assertSame( array(), SLC_Guard::auto_steps( self::KEY ), 'muted' );
	}

	public function test_with_automatic_fallback_off_it_only_alerts() {
		$this->guard_settings( array( 'guard_auto' => 0 ) );
		$this->two_visitors();
		$this->assertSame( array(), SLC_Guard::skips( self::KEY ) );
		$this->assertNotSame( '', SLC_Guard::entry( self::KEY )['alert'] );
	}

	public function test_reports_for_pages_that_are_not_cached_do_not_use_up_the_limit() {
		$this->guard_settings();
		for ( $i = 0; $i < 20; $i++ ) {
			$this->report( 'v1', '', 'error', '/not-cached/' );
		}
		$this->assertFalse( get_transient( 'slc_gr_all' ) );
	}

	public function test_no_more_than_three_automatic_steps_an_hour() {
		foreach ( array( '/a/', '/b/', '/c/', '/d/' ) as $key ) {
			$this->two_visitors( content_url( 'cache/speedlane/min/a.js' ), $key );
		}
		$this->assertSame( array( 'minify' ), SLC_Guard::auto_steps( '/c/' ) );
		$this->assertSame( array(), SLC_Guard::auto_steps( '/d/' ) );
		$this->assertStringContainsString( 'Too many pages', SLC_Guard::entry( '/d/' )['alert'] );
	}

	public function test_a_visitor_is_limited_to_ten_reports() {
		set_transient( 'slc_gr_v1', 10 );
		$this->report( 'v1' );
		$this->report( 'v2' );
		$this->assertSame( array(), SLC_Guard::auto_steps( self::KEY ) );
	}

	public function test_expiry_removes_only_old_automatic_steps() {
		SLC_Guard::set_manual( self::KEY, 'lazy', true );
		$this->two_visitors( content_url( 'cache/speedlane/min/a.js' ) );
		SLC_Guard::expire_due();
		$this->assertSame( array( 'minify' ), SLC_Guard::auto_steps( self::KEY ), 'too young' );

		$all = get_option( SLC_Guard::OPTION );
		$all[ self::KEY ]['at'] = time() - 8 * DAY_IN_SECONDS;
		update_option( SLC_Guard::OPTION, $all );
		SLC_Guard::expire_due();
		$this->assertSame( array( 'lazy' ), SLC_Guard::skips( self::KEY ) );
	}

	public function test_ipv6_visitors_count_by_block() {
		$this->assertSame( SLC_Guard::network( '2001:db8:1:2::1' ), SLC_Guard::network( '2001:db8:1:2:ffff::9' ) );
		$this->assertNotSame( SLC_Guard::network( '2001:db8:1:2::1' ), SLC_Guard::network( '2001:db8:1:3::1' ) );
		$this->assertSame( '', SLC_Guard::network( 'junk' ) );
	}

	public function test_the_page_limit_keeps_the_administrators_switches() {
		SLC_Guard::set_manual( '/mine/', 'lazy', true );
		$all = get_option( SLC_Guard::OPTION );
		for ( $i = 0; $i < SLC_Guard::MAX_PAGES; $i++ ) {
			$all[ "/p$i/" ] = array( 'auto' => array( 'js' ), 'at' => time() );
		}
		update_option( SLC_Guard::OPTION, $all );
		SLC_Guard::set_manual( '/one-more/', 'lazy', true );
		$this->assertCount( SLC_Guard::MAX_PAGES, get_option( SLC_Guard::OPTION ) );
		$this->assertSame( array( 'lazy' ), SLC_Guard::skips( '/mine/' ) );
	}
}
