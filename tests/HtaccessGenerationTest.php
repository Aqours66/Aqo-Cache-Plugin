<?php
/**
 * The text of the Speedlane block in .htaccess. The Apache rules must pick the same saved copy PHP would.
 */
class HtaccessGenerationTest extends SLC_TestCase {

	protected function setUp(): void {
		parent::setUp();
		update_option( 'home', 'http://example.test' );
		$this->settings( array() );
	}

	private function block() {
		return SLC_Htaccess::build_block();
	}

	public function test_block_is_wrapped_in_its_markers() {
		$block = $this->block();
		$this->assertStringStartsWith( SLC_Htaccess::BEGIN . "\n", $block );
		$this->assertStringEndsWith( "\n" . SLC_Htaccess::END, $block );
	}

	public function test_block_serves_pages_from_the_cache_folder_relative_to_the_web_root() {
		$block = $this->block();
		$this->assertStringContainsString( 'RewriteRule .* "/wp-content/cache/speedlane/pages/%{HTTP_HOST}%{REQUEST_URI}index%{ENV:SLC_SSL}.html', $block );
		$this->assertStringContainsString( 'E=SLC_HIT:1', $block );
		$this->assertStringContainsString( 'RewriteCond %{REQUEST_METHOD} GET', $block );
	}

	public function test_block_leaves_logged_in_and_cart_visitors_to_php() {
		$block = $this->block();
		foreach ( array( 'wordpress_logged_in_', 'wp-postpass_', 'comment_author_', 'woocommerce_items_in_cart', 'wp_woocommerce_session_' ) as $cookie ) {
			$this->assertStringContainsString( $cookie, $block );
		}
	}

	public function test_extra_cookie_and_agent_exclusions_are_added_and_made_safe() {
		$this->settings( array( 'cache_exclude_cookies' => "my_cart\nbad cookie;(", 'cache_exclude_agents' => "BadBot\n.*" ) );
		$block = $this->block();
		$this->assertStringContainsString( '|my_cart', $block );
		$this->assertStringContainsString( 'badcookie', $block, 'characters that mean something in a regex are stripped' );
		$this->assertStringNotContainsString( 'bad cookie', $block );
		$this->assertStringContainsString( 'HTTP_USER_AGENT} !(BadBot', $block );
		$this->assertStringNotContainsString( '.*)', $block, 'a user-agent word of only symbols must not become a match-everything rule' );
	}

	public function test_block_has_no_serving_rules_when_the_page_cache_is_off() {
		$this->settings( array( 'cache_enabled' => 0 ) );
		$this->assertStringNotContainsString( 'SLC_HIT', $this->block() );
	}

	public function test_block_is_empty_when_everything_is_off() {
		$this->settings( array( 'cache_enabled' => 0, 'browser_cache' => 0, 'gzip' => 0, 'img_webp' => 0, 'img_avif' => 0 ) );
		$this->assertSame( '', $this->block() );
	}

	public function test_no_serving_rules_when_the_pages_folder_is_outside_the_web_root() {
		$_SERVER['DOCUMENT_ROOT'] = sys_get_temp_dir() . '/elsewhere-' . getmypid();
		wp_mkdir_p( $_SERVER['DOCUMENT_ROOT'] );
		$block = $this->block();
		rmdir( $_SERVER['DOCUMENT_ROOT'] );
		$this->assertStringNotContainsString( 'SLC_HIT', $block, 'a path Apache cannot map must not be written' );
	}

	public function test_phone_copy_adds_the_device_part_to_the_file_name() {
		$this->assertStringNotContainsString( 'SLC_DEV', $this->block() );
		$this->settings( array( 'cache_mobile' => 1 ) );
		$block = $this->block();
		$this->assertStringContainsString( 'E=SLC_DEV:.mobile', $block );
		$this->assertStringContainsString( 'index%{ENV:SLC_SSL}%{ENV:SLC_DEV}.html', $block );
		$this->assertStringContainsString( 'Header merge Vary User-Agent', $block );
	}

	public function test_precompressed_copies_only_when_switched_on() {
		$this->settings( array( 'precompress' => 0 ) );
		$this->assertStringNotContainsString( 'SLC_EXT', $this->block() );
		$this->settings( array( 'precompress' => 1 ) );
		$this->assertStringContainsString( 'E=SLC_EXT:.gz', $this->block() );
	}

	public function test_every_ifmodule_is_closed() {
		foreach ( array(
			array(),
			array( 'cache_mobile' => 1, 'precompress' => 1, 'img_webp' => 1, 'img_avif' => 1, 'cf_cache_tags' => 1 ),
			array( 'browser_cache' => 0, 'gzip' => 0 ),
		) as $over ) {
			$this->settings( $over );
			$block = $this->block();
			$this->assertSame( substr_count( $block, '<IfModule' ), substr_count( $block, '</IfModule>' ), 'unbalanced <IfModule> for ' . json_encode( $over ) );
			$this->assertSame( substr_count( $block, '<FilesMatch' ), substr_count( $block, '</FilesMatch>' ) );
		}
	}

	public function test_block_is_the_same_every_time() {
		$this->assertSame( $this->block(), $this->block() );
	}

	public function test_image_rules_follow_the_formats_that_are_on() {
		$this->settings( array( 'img_webp' => 1, 'img_avif' => 0 ) );
		$block = $this->block();
		$this->assertStringContainsString( 'HTTP_ACCEPT} image/webp', $block );
		$this->assertStringNotContainsString( 'HTTP_ACCEPT} image/avif', $block );
		$this->settings( array( 'img_webp' => 1, 'img_avif' => 1 ) );
		$block = $this->block();
		$this->assertStringContainsString( 'HTTP_ACCEPT} image/avif', $block );
		$this->assertLessThan( strpos( $block, 'HTTP_ACCEPT} image/webp' ), strpos( $block, 'HTTP_ACCEPT} image/avif' ), 'AVIF is tried first: it is the smaller one' );
	}

	/* ---------------------------------------------------------------- query string rule */

	public function test_query_regex_with_no_ignored_names_matches_only_an_empty_query() {
		$this->settings( array( 'cache_ignore_params' => '' ) );
		$this->assertSame( '^$', SLC_Htaccess::query_regex() );
	}

	public function test_query_regex_matches_empty_and_tracking_only_queries() {
		$re = '#' . str_replace( '#', '\#', SLC_Htaccess::query_regex() ) . '#i';
		foreach ( array( '', 'utm_source=a', 'utm_source=a&fbclid=b', 'UTM_SOURCE=A&gclid=', 'gclid' ) as $qs ) {
			$this->assertSame( 1, preg_match( $re, $qs ), "'$qs' should reach the saved page" );
		}
	}

	public function test_query_regex_never_matches_what_php_would_not_ignore() {
		$re = '#' . str_replace( '#', '\#', SLC_Htaccess::query_regex() ) . '#i';
		foreach ( array( 's=shoes', 'utm_source=a&s=1', 'utm_sourcex=1', 'xutm_source=1', 'a[]=1', 'utm_source=a&&fbclid=b', '&utm_source=a', 'utm_source[]=a' ) as $qs ) {
			$this->assertSame( 0, preg_match( $re, $qs ), "'$qs' must go to PHP" );
		}
	}

	public function test_query_regex_leaves_out_names_that_get_their_own_copy() {
		$this->settings( array( 'cache_vary_params' => 'gclid' ) );
		$re = '#' . str_replace( '#', '\#', SLC_Htaccess::query_regex() ) . '#i';
		$this->assertSame( 0, preg_match( $re, 'gclid=1' ), 'Apache must not serve the plain page for a name that has per-value copies' );
		$this->assertSame( 1, preg_match( $re, 'fbclid=1' ) );
	}

	public function test_query_regex_leaves_out_names_php_would_rewrite() {
		$this->settings( array( 'cache_ignore_params' => "good_one\nhas.dot\nbad name\nal$" ) );
		$regex = SLC_Htaccess::query_regex();
		$this->assertStringContainsString( 'good_one', $regex );
		$this->assertStringNotContainsString( 'has.dot', $regex, 'parse_str() turns the dot into an underscore' );
		$this->assertStringNotContainsString( 'bad name', $regex );
	}

	/* ---------------------------------------------------------------- Accept-Encoding */

	public function test_accept_regex_matches_an_accepted_encoding_and_catches_q_zero() {
		list( $yes, $no ) = SLC_Htaccess::accept_regex( 'gzip' );
		$y = '#' . str_replace( '#', '\#', $yes ) . '#i';
		$n = '#' . str_replace( '#', '\#', $no ) . '#i';
		$this->assertSame( 1, preg_match( $y, 'gzip, deflate, br' ) );
		$this->assertSame( 1, preg_match( $y, 'deflate,gzip;q=0.5' ) );
		$this->assertSame( 0, preg_match( $y, 'identity' ) );
		$this->assertSame( 0, preg_match( $y, 'xgzip' ) );
		$this->assertSame( 1, preg_match( $n, 'gzip;q=0' ) );
		$this->assertSame( 1, preg_match( $n, 'br, gzip; q = 0.0' ) );
		$this->assertSame( 0, preg_match( $n, 'gzip;q=0.5' ) );
		$this->assertSame( 0, preg_match( $n, 'gzip' ) );
	}

	public function test_accept_regex_strips_anything_that_is_not_an_encoding_name() {
		list( $yes ) = SLC_Htaccess::accept_regex( 'g(zip)|.*' );
		$this->assertStringNotContainsString( '|.*', $yes );
	}

	/* ---------------------------------------------------------------- uploads-folder copy */

	public function test_merge_uploads_puts_the_block_first_and_keeps_other_lines() {
		$block = SLC_Htaccess::uploads_block( array( 'webp' ) );
		$out   = SLC_Htaccess::merge_uploads( "Options -Indexes\n", $block );
		$this->assertStringStartsWith( SLC_Htaccess::IMG_BEGIN, $out );
		$this->assertStringContainsString( "Options -Indexes", $out );
	}

	public function test_merge_uploads_is_idempotent_and_replaces_the_old_block() {
		$one = SLC_Htaccess::uploads_block( array( 'webp' ) );
		$two = SLC_Htaccess::uploads_block( array( 'webp', 'avif' ) );
		$a   = SLC_Htaccess::merge_uploads( "Options -Indexes\n", $one );
		$this->assertSame( $a, SLC_Htaccess::merge_uploads( $a, $one ) );
		$b = SLC_Htaccess::merge_uploads( $a, $two );
		$this->assertSame( 1, substr_count( $b, SLC_Htaccess::IMG_BEGIN ) );
		$this->assertStringContainsString( 'image/avif', $b );
	}

	public function test_merge_uploads_with_an_empty_block_removes_ours_and_nothing_else() {
		$block = SLC_Htaccess::uploads_block( array( 'webp' ) );
		$with  = SLC_Htaccess::merge_uploads( "Options -Indexes\n", $block );
		$this->assertSame( "Options -Indexes\n", SLC_Htaccess::merge_uploads( $with, '' ) );
		$this->assertSame( '', trim( SLC_Htaccess::merge_uploads( $block, '' ) ) );
	}

	public function test_uploads_block_is_empty_without_a_format() {
		$this->assertSame( '', SLC_Htaccess::uploads_block( array() ) );
	}
}
