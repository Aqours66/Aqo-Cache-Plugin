<?php
/**
 * Per-page switches: a page that must not be cached has to stay out of the cache.
 */
class PageExcludeTest extends SLC_TestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->settings( array( 'cache_preload' => 0 ) );
		$this->fake_post( 5 );
		$GLOBALS['slc_can'] = true;
		$_POST              = array();
	}

	protected function tearDown(): void {
		$_POST = array();
		parent::tearDown();
	}

	private function save( array $post, $id = 5 ) {
		$_POST = array_merge( array( 'slc_page_exclude_nonce' => 'test-nonce' ), $post );
		SLC_Page_Exclude::save_box( $id, get_post( $id ) );
	}

	public function test_excluded_by_meta_box_or_elementor_setting() {
		$this->assertFalse( SLC_Page_Exclude::is_excluded( 5 ) );
		update_post_meta( 5, '_elementor_page_settings', array( 'slc_no_cache' => 'yes' ) );
		$this->assertTrue( SLC_Page_Exclude::is_excluded( 5 ) );
		update_post_meta( 5, '_elementor_page_settings', array() );
		update_post_meta( 5, SLC_Page_Exclude::META, '1' );
		$this->assertTrue( SLC_Page_Exclude::is_excluded( 5 ) );
		$this->assertFalse( SLC_Page_Exclude::is_excluded( 0 ) );
	}

	public function test_skips_come_from_both_places_once_and_unknown_keys_are_dropped() {
		update_post_meta( 5, SLC_Page_Exclude::SKIP_META, array( 'js', 'lazy', 'junk' ) );
		update_post_meta( 5, '_elementor_page_settings', array( 'slc_skip_js' => 'yes', 'slc_skip_cdn' => 'yes', 'slc_skip_minify' => '' ) );
		$this->assertSame( array( 'lazy', 'js', 'cdn' ), SLC_Page_Exclude::skipped( 5 ) );
	}

	public function test_set_skip_turns_one_feature_off_and_back() {
		$this->assertTrue( SLC_Page_Exclude::set_skip( 5, 'js', true ) );
		$this->assertTrue( SLC_Page_Exclude::set_skip( 5, 'lazy', true ) );
		$this->assertTrue( SLC_Page_Exclude::set_skip( 5, 'js', false ) );
		$this->assertSame( array( 'lazy' ), SLC_Page_Exclude::skipped( 5 ) );
		$this->assertFalse( SLC_Page_Exclude::set_skip( 5, 'junk', true ) );
	}

	public function test_overrides_switch_off_every_setting_of_a_feature() {
		$this->assertSame( array( 'defer_js' => 0, 'delay_js' => 0 ), SLC_Page_Exclude::overrides( array( 'js', 'junk' ) ) );
	}

	public function test_request_uses_the_switches_stored_by_url() {
		$_SERVER['REQUEST_URI'] = '/a/?x=1';
		SLC_Guard::set_manual( '/a/', 'js', true );
		$this->assertSame( array( 'js' ), SLC_Page_Exclude::disabled_for_request() );
	}

	public function test_saving_stores_the_boxes_and_clears_the_cached_page() {
		$file = $this->make_page( 'example.test', '/post-5/' );
		$this->save( array( 'slc_no_cache' => '1', 'slc_skip' => array( 'js', 'junk' ) ) );
		$this->assertTrue( SLC_Page_Exclude::is_excluded( 5 ) );
		$this->assertSame( array( 'js' ), SLC_Page_Exclude::skipped( 5 ) );
		$this->assertFileDoesNotExist( $file );

		$this->save( array() );
		$this->assertFalse( SLC_Page_Exclude::is_excluded( 5 ) );
		$this->assertSame( array(), SLC_Page_Exclude::skipped( 5 ) );
	}

	public function test_saving_without_nonce_permission_or_on_a_revision_changes_nothing() {
		update_post_meta( 5, SLC_Page_Exclude::META, '1' );
		SLC_Page_Exclude::save_box( 5, get_post( 5 ) ); // Quick edit, REST, another plugin's save.
		$GLOBALS['slc_can'] = false;
		$this->save( array() );
		$this->assertTrue( SLC_Page_Exclude::is_excluded( 5 ) );

		$GLOBALS['slc_can'] = true;
		$this->fake_post( 6, array( 'post_type' => 'revision' ) );
		$this->save( array( 'slc_no_cache' => '1' ), 6 );
		$this->assertFalse( SLC_Page_Exclude::is_excluded( 6 ) );
	}

	public function test_turning_the_elementor_switches_off_after_a_save_takes_effect() {
		update_post_meta( 5, '_elementor_page_settings', array( 'slc_no_cache' => 'yes', 'slc_skip_js' => 'yes' ) );
		$this->save( array() ); // The boxes are locked, so the browser sends nothing for them.
		$this->assertTrue( SLC_Page_Exclude::is_excluded( 5 ) );
		update_post_meta( 5, '_elementor_page_settings', array() );
		$this->assertFalse( SLC_Page_Exclude::is_excluded( 5 ) );
		$this->assertSame( array(), SLC_Page_Exclude::skipped( 5 ) );
	}

	public function test_a_save_keeps_meta_box_choices_that_elementor_also_has() {
		$this->save( array( 'slc_no_cache' => '1', 'slc_skip' => array( 'js' ) ) );
		update_post_meta( 5, '_elementor_page_settings', array( 'slc_no_cache' => 'yes', 'slc_skip_js' => 'yes' ) );
		$this->save( array() );
		update_post_meta( 5, '_elementor_page_settings', array() );
		$this->assertTrue( SLC_Page_Exclude::is_excluded( 5 ) );
		$this->assertSame( array( 'js' ), SLC_Page_Exclude::skipped( 5 ) );
	}

	public function test_meta_box_locks_what_elementor_controls() {
		update_post_meta( 5, '_elementor_page_settings', array( 'slc_skip_js' => 'yes' ) );
		ob_start();
		SLC_Page_Exclude::render_box( get_post( 5 ) );
		$html = ob_get_clean();
		$this->assertSame( 1, substr_count( $html, ' disabled> ' ) );
		$this->assertMatchesRegularExpression( '/value="js"[^>]* disabled>/', $html );
	}
}
