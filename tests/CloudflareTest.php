<?php
/**
 * What is sent to Cloudflare. No request leaves the machine: wp_remote_request() is a stand-in that records calls.
 */
class CloudflareTest extends SLC_TestCase {

	protected function setUp(): void {
		parent::setUp();
		update_option( 'home', 'http://example.test' );
		$this->cf();
		$this->reset_statics( 'SLC_Cloudflare', array( 'urls' => array(), 'prefixes' => array(), 'tags' => array(), 'everything' => false, 'scheduled' => false, 'suspended' => false ) );
	}

	private function cf( array $over = array() ) {
		$this->settings( array_merge( array( 'cf_enabled' => 1, 'cf_auth' => 'token', 'cf_token' => 'tok', 'cf_zone' => 'zone1', 'cf_mode' => 'smart', 'cache_mobile' => 0, 'cache_exclude_urls' => '', 'cache_exclude_cookies' => '' ), $over ) );
	}

	/** The JSON bodies that were sent. */
	private function bodies() {
		return array_map(
			function ( $r ) {
				return isset( $r['body'] ) ? json_decode( $r['body'], true ) : null;
			},
			$GLOBALS['slc_requests']
		);
	}

	private function urls( $count ) {
		$out = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$out[] = "http://example.test/p$i/";
		}
		return $out;
	}

	public function test_urls_go_in_batches_of_30_with_the_token() {
		list( $ok ) = SLC_Cloudflare::purge_urls( $this->urls( 65 ) );

		$this->assertTrue( $ok );
		$this->assertSame( array( 30, 30, 5 ), array_map( function ( $b ) { return count( $b['files'] ); }, $this->bodies() ) );
		$this->assertSame( 'Bearer tok', $GLOBALS['slc_requests'][0]['headers']['Authorization'] );
		$this->assertStringEndsWith( '/zones/zone1/purge_cache', $GLOBALS['slc_requests'][0]['url'] );
	}

	public function test_a_separate_phone_copy_purges_every_device_type() {
		$this->cf( array( 'cache_mobile' => 1 ) );
		SLC_Cloudflare::purge_urls( array( 'http://example.test/a/' ) );

		$files = $this->bodies()[0]['files'];
		$this->assertSame( array( 'desktop', 'mobile', 'tablet' ), array_map( function ( $f ) { return $f['headers']['CF-Device-Type']; }, $files ) );
	}

	public function test_a_refused_request_stops_and_is_remembered() {
		$GLOBALS['slc_replies'] = array( array( 403, array( 'success' => false, 'errors' => array( array( 'message' => 'Nope', 'code' => 10000 ) ) ) ) );

		list( $ok, $msg ) = SLC_Cloudflare::purge_urls( $this->urls( 65 ) );

		$this->assertFalse( $ok );
		$this->assertStringContainsString( 'Nope (code 10000)', $msg );
		$this->assertStringContainsString( 'token permissions', $msg );
		$this->assertCount( 1, $GLOBALS['slc_requests'] );
		$this->assertFalse( SLC_Cloudflare::last()['ok'] );
	}

	public function test_cleared_urls_are_collected_and_sent_once() {
		SLC_Cloudflare::on_url_deleted( 'http://example.test/a/' );
		SLC_Cloudflare::on_url_deleted( 'http://example.test/a/' );
		SLC_Cloudflare::on_url_deleted( 'http://example.test/blog/', true );
		$this->assertSame( array(), $GLOBALS['slc_requests'], 'nothing before shutdown' );

		SLC_Cloudflare::flush( false );
		SLC_Cloudflare::flush( false );

		$this->assertCount( 1, $GLOBALS['slc_requests'] );
		$files = $this->bodies()[0]['files'];
		$this->assertCount( 7, $files ); // /a/, /blog/ and pages 2 to 6.
		$this->assertContains( 'http://example.test/blog/page/6/', $files );
	}

	public function test_too_many_urls_become_one_purge_of_everything() {
		foreach ( $this->urls( 121 ) as $url ) {
			SLC_Cloudflare::on_url_deleted( $url );
		}
		SLC_Cloudflare::flush( false );
		$this->assertSame( array( array( 'purge_everything' => true ) ), $this->bodies() );
	}

	public function test_everything_mode_never_sends_single_urls() {
		$this->cf( array( 'cf_mode' => 'everything' ) );
		SLC_Cloudflare::on_url_deleted( 'http://example.test/a/' );
		SLC_Cloudflare::flush( false );
		$this->assertSame( array( array( 'purge_everything' => true ) ), $this->bodies() );
	}

	public function test_nothing_is_sent_when_suspended_or_not_set_up() {
		SLC_Cloudflare::suspend();
		SLC_Cloudflare::on_url_deleted( 'http://example.test/a/' );
		SLC_Cloudflare::on_pages_cleared();
		SLC_Cloudflare::suspend( false );
		$this->cf( array( 'cf_zone' => '' ) );
		SLC_Cloudflare::on_pages_cleared();
		SLC_Cloudflare::flush( false );

		$this->assertSame( array(), $GLOBALS['slc_requests'] );
	}

	public function test_the_zone_with_the_longest_matching_name_wins() {
		$GLOBALS['slc_replies'] = array(
			array(
				200,
				array(
					'success' => true,
					'result'  => array(
						array( 'id' => 'a', 'name' => 'test' ),
						array( 'id' => 'b', 'name' => 'example.test' ),
						array( 'id' => 'c', 'name' => 'ample.test' ),
					),
				),
			),
		);
		$this->assertSame( 'b', SLC_Cloudflare::detect_zone()[0] );
	}

	public function test_the_cache_rule_keeps_private_pages_at_the_origin() {
		$this->cf( array( 'cache_exclude_urls' => "/cart/\n/shop/*/private", 'cache_exclude_cookies' => 'my"cookie' ) );
		$rule = SLC_Cloudflare::cache_rule_expression();

		foreach ( array( '/wp-admin', '/wp-json', '/cart/', '/shop/' ) as $path ) {
			$this->assertStringContainsString( 'not starts_with(http.request.uri.path, "' . $path . '")', $rule );
		}
		$this->assertStringContainsString( 'not http.cookie contains "wordpress_logged_in_"', $rule );
		$this->assertStringContainsString( 'not http.cookie contains "mycookie"', $rule, 'a quote cannot break out of the expression' );
	}

	public function test_creating_the_rule_adds_to_the_zone_and_leaves_other_rules() {
		$GLOBALS['slc_replies'] = array( array( 200, array( 'success' => true, 'result' => array( 'id' => 'set1', 'rules' => array( array( 'id' => 'r9', 'description' => 'Someone else' ) ) ) ) ) );

		$this->assertTrue( SLC_Cloudflare::apply_cache_rule()[0] );

		$this->assertSame( array( 'GET', 'POST' ), array_column( $GLOBALS['slc_requests'], 'method' ) );
		$this->assertStringEndsWith( '/rulesets/set1/rules', $GLOBALS['slc_requests'][1]['url'] );
	}

	public function test_removing_deletes_only_our_rule() {
		$rules                  = array( array( 'id' => 'r9', 'description' => 'Someone else' ), array( 'id' => 'r1', 'description' => SLC_Cloudflare::RULE_NAME ) );
		$GLOBALS['slc_replies'] = array( array( 200, array( 'success' => true, 'result' => array( 'id' => 'set1', 'rules' => $rules ) ) ) );

		$this->assertTrue( SLC_Cloudflare::remove_cache_rule()[0] );

		$this->assertSame( 'DELETE', $GLOBALS['slc_requests'][1]['method'] );
		$this->assertStringEndsWith( '/rules/r1', $GLOBALS['slc_requests'][1]['url'] );
	}
}
