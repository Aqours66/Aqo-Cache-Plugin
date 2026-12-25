<?php
/**
 * Database cleanup deletes rows for good, so every test checks what is left, not only the count removed.
 */
require_once __DIR__ . '/FakeWpdb.php';

class DBCleanTest extends SLC_TestCase {

	private $db;

	protected function setUp(): void {
		parent::setUp();
		if ( ! extension_loaded( 'pdo_sqlite' ) ) {
			$this->markTestSkipped( 'Needs the pdo_sqlite PHP extension.' );
		}
		$this->db        = new SLC_Fake_Wpdb();
		$GLOBALS['wpdb'] = $this->db;
		$GLOBALS['slc_filters']['slc_dbclean_pause'] = 0;
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	private function post( $id, $type, $status, $age = 0 ) {
		$this->db->insert( 'posts', array( 'ID' => $id, 'post_type' => $type, 'post_status' => $status, 'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', time() - $age ) ) );
		$this->db->insert( 'postmeta', array( 'post_id' => $id, 'meta_key' => 'k' ) );
		$this->db->insert( 'term_relationships', array( 'object_id' => $id, 'term_taxonomy_id' => 1 ) );
	}

	private function assertPostsLeft( array $ids ) {
		$this->assertEquals( $ids, $this->db->column( 'posts', 'ID' ) );
		$this->assertEquals( $ids, $this->db->column( 'postmeta', 'post_id' ), 'post meta' );
		$this->assertEquals( $ids, $this->db->column( 'term_relationships', 'object_id' ), 'term links' );
	}

	public function test_revisions_only_removes_revisions() {
		$this->post( 1, 'post', 'publish' );
		$this->post( 2, 'revision', 'inherit' );
		$this->post( 3, 'page', 'draft' );
		$this->assertSame( 1, SLC_DBClean::count( 'revisions' ) );
		$this->assertSame( 1, SLC_DBClean::clean( 'revisions' ) );
		$this->assertPostsLeft( array( 1, 3 ) );
	}

	public function test_auto_drafts_keeps_todays() {
		$this->post( 1, 'post', 'auto-draft', 2 * DAY_IN_SECONDS );
		$this->post( 2, 'post', 'auto-draft', HOUR_IN_SECONDS );
		$this->post( 3, 'post', 'draft', 2 * DAY_IN_SECONDS );
		$this->assertSame( 1, SLC_DBClean::clean( 'auto_drafts' ) );
		$this->assertPostsLeft( array( 2, 3 ) );
	}

	public function test_trashed_posts_keeps_media_and_woocommerce_orders() {
		$this->post( 1, 'post', 'trash' );
		$this->post( 2, 'attachment', 'trash' );
		$this->post( 3, 'shop_order', 'trash' );
		$this->post( 4, 'shop_order_refund', 'trash' );
		$this->post( 5, 'post', 'publish' );
		$this->assertSame( 1, SLC_DBClean::clean( 'trashed_posts' ) );
		$this->assertPostsLeft( array( 2, 3, 4, 5 ) );
	}

	public function test_comment_cleanup_keeps_approved_and_pending() {
		foreach ( array( 1 => '1', 2 => '0', 3 => 'spam', 4 => 'trash', 5 => 'post-trashed' ) as $id => $state ) {
			$this->db->insert( 'comments', array( 'comment_ID' => $id, 'comment_approved' => $state ) );
			$this->db->insert( 'commentmeta', array( 'comment_id' => $id ) );
		}
		$this->assertSame( 1, SLC_DBClean::clean( 'spam_comments' ) );
		$this->assertEquals( array( 1, 2, 4, 5 ), $this->db->column( 'comments', 'comment_ID' ) );
		$this->assertSame( 2, SLC_DBClean::clean( 'trashed_comments' ) );
		$this->assertEquals( array( 1, 2 ), $this->db->column( 'comments', 'comment_ID' ) );
		$this->assertEquals( array( 1, 2 ), $this->db->column( 'commentmeta', 'comment_id' ) );
	}

	public function test_orphan_meta_keeps_meta_that_has_an_owner() {
		$this->post( 1, 'post', 'publish' );
		$this->db->insert( 'postmeta', array( 'post_id' => 99, 'meta_key' => 'k' ) );
		$this->db->insert( 'comments', array( 'comment_ID' => 1, 'comment_approved' => '1' ) );
		$this->db->insert( 'commentmeta', array( 'comment_id' => 1 ) );
		$this->db->insert( 'commentmeta', array( 'comment_id' => 99 ) );
		$this->assertSame( 1, SLC_DBClean::clean( 'orphan_postmeta' ) );
		$this->assertSame( 1, SLC_DBClean::clean( 'orphan_commentmeta' ) );
		$this->assertEquals( array( 1 ), $this->db->column( 'postmeta', 'post_id' ) );
		$this->assertEquals( array( 1 ), $this->db->column( 'commentmeta', 'comment_id' ) );
	}

	public function test_only_expired_transients_go_and_lookalike_options_stay() {
		$past   = time() - 100;
		$future = time() + 1000;
		$rows   = array(
			'_transient_timeout_old'      => $past,
			'_transient_old'              => 'v',
			'_transient_timeout_new'      => $future,
			'_transient_new'              => 'v',
			'_transient_no_timeout'       => 'v',
			'_site_transient_timeout_old' => $past,
			'_site_transient_old'         => 'v',
			'xtransient_timeout_old'      => $past, // "_" in LIKE must not act as a wildcard.
			'old'                         => 'a real option',
		);
		foreach ( $rows as $name => $value ) {
			$this->db->insert( 'options', array( 'option_name' => $name, 'option_value' => $value ) );
		}
		$this->assertSame( 2, SLC_DBClean::clean( 'expired_transients' ) );
		$this->assertEqualsCanonicalizing(
			array( '_transient_new', '_transient_no_timeout', '_transient_timeout_new', 'old', 'xtransient_timeout_old' ),
			$this->db->column( 'options', 'option_name' )
		);
	}

	public function test_oembed_cache_keeps_other_meta() {
		foreach ( array( '_oembed_abc', '_oembed_time_abc', 'x_oembed_', '_oembedx', '_price' ) as $key ) {
			$this->db->insert( 'postmeta', array( 'post_id' => 1, 'meta_key' => $key ) );
		}
		$this->assertSame( 2, SLC_DBClean::clean( 'oembed_cache' ) );
		$this->assertEqualsCanonicalizing( array( '_oembedx', '_price', 'x_oembed_' ), $this->db->column( 'postmeta', 'meta_key' ) );
	}

	public function test_action_scheduler_keeps_pending_failed_and_recent() {
		$old = gmdate( 'Y-m-d H:i:s', time() - 40 * DAY_IN_SECONDS );
		$new = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
		foreach ( array( 1 => array( 'complete', $old ), 2 => array( 'canceled', $old ), 3 => array( 'pending', $old ), 4 => array( 'failed', $old ), 5 => array( 'complete', $new ) ) as $id => $a ) {
			$this->db->insert( 'actionscheduler_actions', array( 'action_id' => $id, 'status' => $a[0], 'scheduled_date_gmt' => $a[1] ) );
			$this->db->insert( 'actionscheduler_logs', array( 'action_id' => $id ) );
		}
		$this->assertSame( 2, SLC_DBClean::clean( 'action_scheduler' ) );
		$this->assertEquals( array( 3, 4, 5 ), $this->db->column( 'actionscheduler_actions', 'action_id' ) );
		$this->assertEquals( array( 3, 4, 5 ), $this->db->column( 'actionscheduler_logs', 'action_id' ) );
	}

	public function test_more_rows_than_one_group_are_all_removed() {
		$GLOBALS['slc_filters']['slc_dbclean_batch_size'] = 50;
		for ( $i = 1; $i <= 120; $i++ ) {
			$this->post( $i, 'revision', 'inherit' );
		}
		$this->assertSame( array( 'revisions' => 120 ), SLC_DBClean::run( array( 'revisions' ) ) );
		$this->assertPostsLeft( array() );
	}

	public function test_time_limit_stops_early_and_schedules_the_rest() {
		$this->settings( array( 'db_schedule' => 'daily' ) );
		$GLOBALS['slc_filters'] = array(
			'slc_dbclean_batch_size' => 50,
			'slc_dbclean_seconds'    => 1,
			'slc_dbclean_pause'      => 1000000, // One second: the clock runs out after the second group.
		);
		for ( $i = 1; $i <= 150; $i++ ) {
			$this->post( $i, 'revision', 'inherit' );
		}
		SLC_DBClean::cron_more( array( 'revisions' ) );
		$this->assertCount( 50, $this->db->column( 'posts', 'ID' ) );
		$this->assertContains( array( SLC_DBClean::HOOK_MORE, array( array( 'revisions' ) ) ), $GLOBALS['slc_scheduled'] );
	}

	public function test_a_failing_delete_ends_the_run_and_keeps_the_posts() {
		$GLOBALS['slc_filters']['slc_dbclean_batch_size'] = 50;
		for ( $i = 1; $i <= 60; $i++ ) {
			$this->post( $i, 'revision', 'inherit' );
		}
		$this->db->fail_on = 'DELETE FROM wp_posts';
		$this->assertSame( 0, SLC_DBClean::clean( 'revisions' ) );
		$this->assertCount( 60, $this->db->column( 'posts', 'ID' ) );
	}

	public function test_unknown_keys_delete_nothing() {
		$this->post( 1, 'revision', 'inherit' );
		$this->assertSame( array(), SLC_DBClean::run( array( 'everything', 'posts' ) ) );
		$this->assertPostsLeft( array( 1 ) );
	}

	public function test_schedule_off_means_cron_deletes_nothing() {
		$this->settings( array( 'db_schedule' => 'off', 'db_auto_revisions' => 1 ) );
		$this->post( 1, 'revision', 'inherit' );
		SLC_DBClean::cron_run();
		SLC_DBClean::cron_more( array( 'revisions' ) );
		$this->assertPostsLeft( array( 1 ) );
	}

	public function test_cron_cleans_only_the_ticked_items() {
		$off = array();
		foreach ( array_keys( SLC_DBClean::items() ) as $key ) {
			$off[ 'db_auto_' . $key ] = 0;
		}
		$this->settings( array_merge( $off, array( 'db_schedule' => 'daily', 'db_auto_revisions' => 1 ) ) );
		$this->post( 1, 'revision', 'inherit' );
		$this->post( 2, 'post', 'trash' );
		SLC_DBClean::cron_run();
		$this->assertPostsLeft( array( 2 ) );
	}
}
