<?php
/**
 * Which saved pages a content change clears.
 */
class PurgeLogicTest extends SLC_TestCase {

	protected function setUp(): void {
		parent::setUp();
		update_option( 'home', 'http://example.test' );
		$this->settings( array( 'cache_preload' => 0, 'purge_always_urls' => '' ) );
		$this->reset_statics( 'SLC_Purge', array( 'all_pending' => false, 'min_too' => false, 'done' => array(), 'always_done' => false ) );
	}

	private function pages( array $paths ) {
		$out = array();
		foreach ( $paths as $path ) {
			$out[ $path ] = $this->make_page( 'example.test', $path, '' );
		}
		return $out;
	}

	private function assert_cleared( array $files, array $cleared ) {
		foreach ( $files as $path => $file ) {
			$this->assertSame( ! in_array( $path, $cleared, true ), file_exists( $file ), $path );
		}
	}

	private function full_purge_queued() {
		return $this->static_value( 'SLC_Purge', 'all_pending' );
	}

	public function test_a_post_clears_itself_and_every_list_that_shows_it() {
		$this->fake_post( 5 );
		$lists = array( '/post-5/', '/', '/page/2/', '/category/news/', '/author/1/', '/2026/', '/2026/03/', '/2026/03/05/' );
		$files = $this->pages( array_merge( $lists, array( '/about/', '/post-6/' ) ) );

		SLC_Purge::purge_post( 5 );

		$this->assert_cleared( $files, $lists );
		$this->assertFalse( $this->full_purge_queued() );
	}

	public function test_a_tag_with_more_posts_than_the_limit_clears_every_page() {
		$files                     = $this->pages( array( '/old-post/' ) );
		$GLOBALS['slc_test_posts'] = range( 1, 500 );

		SLC_API::run_purge( array( 'tags' => array( 'author:1' ), 'preload' => false ) );
		unset( $GLOBALS['slc_test_posts'] );

		$this->assert_cleared( $files, array( '/old-post/' ) );
	}

	/** @dataProvider ignored_posts */
	public function test_changes_nobody_can_see_clear_nothing( array $post ) {
		$this->fake_post( 5, $post );
		$files = $this->pages( array( '/', '/post-5/' ) );

		SLC_Purge::purge_post( 5 );

		$this->assert_cleared( $files, array() );
		$this->assertFalse( $this->full_purge_queued() );
	}

	public function ignored_posts() {
		return array(
			'a revision'           => array( array( 'post_type' => 'revision' ) ),
			'a private post type'  => array( array( 'post_type' => 'shop_order' ) ),
			'a draft template'     => array( array( 'post_type' => 'elementor_library', 'post_status' => 'draft' ) ),
		);
	}

	public function test_a_published_template_queues_a_full_purge() {
		$this->fake_post( 5, array( 'post_type' => 'elementor_library' ) );
		SLC_Purge::purge_post( 5 );
		$this->assertTrue( $this->full_purge_queued() );
		$this->assertCount( 1, $GLOBALS['slc_hooks']['shutdown'] );
	}

	public function test_approved_comments_clear_the_post_and_pending_ones_do_not() {
		$this->fake_post( 5 );
		$files = $this->pages( array( '/post-5/' ) );

		SLC_Purge::on_insert_comment( 1, (object) array( 'comment_approved' => '0', 'comment_post_ID' => 5 ) );
		SLC_Purge::on_insert_comment( 2, (object) array( 'comment_approved' => 'spam', 'comment_post_ID' => 5 ) );
		$this->assert_cleared( $files, array() );

		SLC_Purge::on_insert_comment( 3, (object) array( 'comment_approved' => '1', 'comment_post_ID' => 5 ) );
		$this->assert_cleared( $files, array( '/post-5/' ) );
	}

	public function test_a_term_change_clears_the_term_and_home_only() {
		$files = $this->pages( array( '/', '/category/news/', '/about/' ) );
		SLC_Purge::on_term( 3, 3, 'category' );
		$this->assert_cleared( $files, array( '/', '/category/news/' ) );
	}

	public function test_always_clear_list_takes_this_site_only() {
		$this->settings( array( 'purge_always_urls' => "/offers/\nhttp://other.test/x/\nhttp://example.test/menu/" ) );
		$this->assertSame( array( 'http://example.test/offers/', 'http://example.test/menu/' ), SLC_Purge::always_urls() );
	}

	public function test_acf_saves_on_users_and_terms_do_not_purge() {
		foreach ( array( 12, 'user_1', 'term_4', 'comment_2', '' ) as $id ) {
			SLC_Purge::on_acf_save( $id );
		}
		$this->assertFalse( $this->full_purge_queued() );
		SLC_Purge::on_acf_save( 'options' );
		$this->assertTrue( $this->full_purge_queued() );
	}
}
